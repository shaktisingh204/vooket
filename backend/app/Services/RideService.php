<?php

namespace App\Services;

use App\Exceptions\RideActionException;
use App\Exceptions\ZoneServiceClosedException;
use App\Infrastructure\Interfaces\MapProviderInterface;
use App\Models\Commission;
use App\Models\Coupon;
use App\Models\DispatchLog;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\FareRule;
use App\Models\Refund;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\RideStatusHistory;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\Zone;
use App\Services\Integration\IntegrationConfigResolver;
use App\Services\Integration\IntegrationManager;
use App\Services\Integration\WebhookNotifier;
use App\Services\Maps\RouteEstimator;
use App\Services\Maps\ZoneService;
use App\Services\Ride\RideDispatchService;
use App\Services\Ride\RidePaymentService;
use App\Support\CashFloatPolicy;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class RideService
{
    public function __construct(
        private WebhookNotifier $webhookNotifier,
        private RideDispatchService $dispatch,
        private IntegrationManager $integrationManager,
        private IntegrationConfigResolver $resolver,
        private WalletService $walletService,
        private PaymentService $paymentService,
        private FareCalculationService $fareCalculation,
        private ZoneService $zoneService,
        private JournalService $journalService,
        private RouteEstimator $routeEstimator,
        private CouponService $couponService,
    ) {}

    /**
     * Fare quote for a route: the pickup zone's fare rule (fallback to the
     * global rule), peak-period surge and night fare applied. createRide()
     * stores exactly this breakdown so the fare is locked at booking.
     *
     * Surge and night fare are evaluated at the pickup time: the scheduled
     * time for a scheduled ride (data.scheduled_at), otherwise now. A caller
     * quoting several vehicle types for one route passes the already
     * computed $trip so the route is only fetched once.
     *
     * A coupon discount (already validated by quoteWithCoupon) is taken off
     * the fare before tax, exactly like the fare engine applies it.
     *
     * @param  array{source: string, distance_km: float, duration_min: int}|null  $trip
     */
    public function estimateFare(array $data, ?Zone $pickupZone = null, ?CarbonInterface $at = null, ?array $trip = null, float $discount = 0.0): array
    {
        $pickupLat = (float) $data['pickup_latitude'];
        $pickupLng = (float) $data['pickup_longitude'];
        $vehicleTypeId = $data['vehicle_type_id'] ?? null;

        $trip ??= $this->routeFor($data);
        $at ??= $this->pricingTime($data);
        $distanceKm = $trip['distance_km'];
        $durationMin = $trip['duration_min'];

        $pickupZone ??= $this->zoneService->resolve($pickupLat, $pickupLng, ZoneService::SERVICE_RIDE);
        $fareRule = $this->fareCalculation->resolveRule($vehicleTypeId ? (int) $vehicleTypeId : null, $pickupZone);

        if (! $fareRule) {
            throw new \InvalidArgumentException('No fare rule available for this route');
        }

        $vehicleType = $fareRule->vehicleType;

        return array_merge(
            $this->fareCalculation->quote($fareRule, $distanceKm, $durationMin, $pickupZone, $at, $discount),
            [
                'vehicle_type' => $vehicleType,
                'distance_km' => round($distanceKm, 2),
                'distance_source' => $trip['source'],
                'duration_min' => $durationMin,
                'currency' => config('ride.currency', 'INR'),
                'fare_rule_id' => $fareRule->id,
                'zone_id' => $pickupZone?->id,
                'priced_at' => ($at ?? Carbon::now())->toISOString(),
            ]
        );
    }

    /**
     * Fare quote with a ride coupon applied.
     *
     * The coupon is validated against the server state for the `rides`
     * service, the pickup zone/city, the chosen payment method and the
     * customer's usage limits, with the pre-discount fare (before tax) as the
     * order amount. The discount is then priced into the fare. When
     * `$redeem` is true the coupon row is locked for the booking transaction
     * so concurrent bookings cannot exceed its usage limits.
     *
     * @param  array{source: string, distance_km: float, duration_min: int}  $trip
     * @return array{estimate: array<string, mixed>, coupon: Coupon, discount: Money}
     *
     * @throws RuntimeException with a customer-safe message when the coupon cannot be used
     */
    public function quoteWithCoupon(User $user, array $data, ?Zone $pickupZone, array $trip, string $code, bool $redeem = false): array
    {
        $estimate = $this->estimateFare($data, $pickupZone, null, $trip);
        $fareBeforeDiscount = Money::fromMajor($estimate['subtotal']);
        // A booking without a payment method is a cash ride (createRide's
        // default), so a payment-restricted coupon is checked against cash
        // rather than skipped.
        $paymentMethod = $data['payment_method'] ?? Ride::PAYMENT_METHOD_CASH;

        $context = [
            'service' => 'rides',
            'payment_method' => (string) $paymentMethod,
            'zone_id' => $pickupZone?->id,
            'city' => $pickupZone?->city,
        ];

        if ($redeem) {
            [$coupon, $discount] = $this->couponService->resolveForRedemption($code, $fareBeforeDiscount, $user, $context);
        } else {
            $coupon = Coupon::where('code', $code)->first();

            if (! $coupon) {
                throw new RuntimeException('Invalid coupon code');
            }

            $this->couponService->validateForUser($coupon, $user, $fareBeforeDiscount, $context);
            $discount = $this->couponService->calculateDiscount($coupon, $fareBeforeDiscount);
        }

        // A store-specific coupon is funded for that store's orders; it is
        // never valid on a ride, whatever its service tag says.
        if ($coupon->vendor_id) {
            throw new RuntimeException('This coupon is not valid for rides');
        }

        $estimate = $this->estimateFare($data, $pickupZone, null, $trip, (float) $discount->major());
        $estimate['coupon_code'] = $coupon->code;

        return ['estimate' => $estimate, 'coupon' => $coupon, 'discount' => Money::fromMajor($estimate['discount_amount'])];
    }

    /**
     * Routed distance/duration for the booking's pickup and destination.
     *
     * @return array{source: string, distance_km: float, duration_min: int}
     */
    public function routeFor(array $data): array
    {
        return $this->distanceBetween(
            (float) $data['pickup_latitude'],
            (float) $data['pickup_longitude'],
            (float) $data['destination_latitude'],
            (float) $data['destination_longitude'],
        );
    }

    /**
     * The moment a ride is priced for: its scheduled pickup time when it is
     * scheduled, otherwise null (now).
     */
    public function pricingTime(array $data): ?CarbonInterface
    {
        return empty($data['scheduled_at']) ? null : Carbon::parse((string) $data['scheduled_at']);
    }

    public function createRide(User $user, array $data): Ride
    {
        // Resolve the route before opening the transaction so a slow maps
        // provider never holds the booking transaction (and its locks) open.
        $trip = $this->routeFor($data);

        return DB::transaction(function () use ($user, $data, $trip) {
            $idempotencyKey = $data['idempotency_key'] ?? null;
            $fingerprint = $idempotencyKey ? $this->fingerprint($data) : null;

            if ($idempotencyKey) {
                $existing = Ride::where('user_id', $user->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    $this->assertFingerprintMatches($existing, $fingerprint);

                    return $existing->fresh('vehicleType');
                }
            }

            // A completed online ride left unpaid must be settled first, so
            // unpaid trips cannot be stacked.
            $unpaid = $this->ridePayments()->unpaidCompletedRide($user);

            if ($unpaid) {
                throw new RideActionException('Please pay ₹'.number_format($this->ridePayments()->summary($unpaid)['amount_due'], 2).' due for ride '.$unpaid->ride_number.' before booking a new ride.', 422);
            }

            [$pickupZone, $destinationZone] = $this->assertRideServiceable($data);

            $couponCode = isset($data['coupon_code']) ? strtoupper(trim((string) $data['coupon_code'])) : '';
            $couponQuote = null;

            if ($couponCode !== '') {
                try {
                    $couponQuote = $this->quoteWithCoupon($user, $data, $pickupZone, $trip, $couponCode, true);
                } catch (RuntimeException $e) {
                    throw new RideActionException($e->getMessage(), 422);
                }

                $estimate = $couponQuote['estimate'];
            } else {
                $estimate = $this->estimateFare($data, $pickupZone, null, $trip);
            }

            // Unpaid cancellation fees from earlier cash/online rides are
            // carried onto this booking and collected with its fare.
            $carried = $this->outstandingCancellationFees($user, true);
            $carriedFee = $carried['total'];

            if ($carriedFee->paise() > 0) {
                $estimate['estimated_fare'] = (float) Money::fromMajor($estimate['estimated_fare'])->add($carriedFee)->major();
                $estimate['fare_breakdown']['cancellation_fee'] = (float) $carriedFee->major();
                $estimate['fare_breakdown']['total'] = $estimate['estimated_fare'];
            }

            $paymentMethod = $data['payment_method'] ?? 'cash';

            // A wallet ride is debited at completion; refuse the booking up
            // front when the wallet cannot cover the quoted fare.
            if ($paymentMethod === Ride::PAYMENT_METHOD_WALLET
                && $this->walletService->availableForUpdate($user, 'customer')->compareTo(Money::fromMajor($estimate['estimated_fare'])) < 0) {
                throw new RideActionException('Your wallet balance is not enough for this ride. Top up your wallet or choose another payment method.', 422);
            }

            $ride = Ride::create([
                'ride_number' => $this->generateRideNumber(),
                'idempotency_key' => $idempotencyKey,
                'idempotency_fingerprint' => $fingerprint,
                'user_id' => $user->id,
                'vehicle_type_id' => $data['vehicle_type_id'] ?? $estimate['vehicle_type']->id,
                'status' => Ride::STATUS_REQUESTING,
                'pickup_address' => $data['pickup_address'] ?? null,
                'pickup_latitude' => $data['pickup_latitude'],
                'pickup_longitude' => $data['pickup_longitude'],
                'destination_address' => $data['destination_address'] ?? null,
                'destination_latitude' => $data['destination_latitude'],
                'destination_longitude' => $data['destination_longitude'],
                'pickup_zone_id' => $pickupZone?->id,
                'destination_zone_id' => $destinationZone?->id,
                'distance_km' => $estimate['distance_km'],
                'duration_min' => $estimate['duration_min'],
                'base_fare' => $estimate['base_fare'],
                'distance_charge' => $estimate['distance_charge'],
                'time_charge' => $estimate['time_charge'],
                'booking_fee' => $estimate['booking_fee'],
                'platform_fee' => $estimate['platform_fee'],
                'surge_multiplier' => $estimate['surge_multiplier'],
                'surge_amount' => $estimate['surge_amount'],
                'tax_amount' => $estimate['tax_amount'],
                'discount_amount' => $estimate['discount_amount'],
                'coupon_code' => $couponQuote ? $couponQuote['coupon']->code : null,
                'estimated_fare' => $estimate['estimated_fare'],
                'payment_method' => $paymentMethod,
                'is_scheduled' => ! empty($data['scheduled_at']),
                // Normalised to the app timezone: a datetime column drops the
                // client's UTC offset, which would shift the pickup time.
                'scheduled_at' => $this->pricingTime($data)?->copy()->setTimezone((string) config('app.timezone')),
                'otp' => (string) random_int(100000, 999999),
                'meta' => [
                    'distance_source' => $estimate['distance_source'],
                    'dispatch' => ['status' => 'creating'],
                    // Fare locked at booking: the exact quote shown to the customer.
                    'fare' => [
                        'fare_rule_id' => $estimate['fare_rule_id'],
                        'zone_id' => $estimate['zone_id'],
                        'night_multiplier' => $estimate['night_multiplier'],
                        'night_charge' => $estimate['night_charge'],
                        'subtotal' => $estimate['subtotal'],
                        'breakdown' => $estimate['fare_breakdown'],
                        'priced_at' => $estimate['priced_at'],
                        'locked_at' => now()->toISOString(),
                        'outstanding_cancellation_fee' => (float) $carriedFee->major(),
                        'carried_cancellation_rides' => $carried['ride_ids'],
                    ],
                ],
            ]);

            if ($couponQuote !== null) {
                $this->couponService->recordRideRedemption($couponQuote['coupon'], $user, (int) $ride->id, $couponQuote['discount']);
            }

            RideStatusHistory::create([
                'ride_id' => $ride->id,
                'status' => Ride::STATUS_REQUESTING,
                'notes' => 'Ride requested',
                'changed_by' => $user->id,
            ]);

            $this->dispatch->dispatchForRide($ride);

            $this->webhookNotifier->rideRequested($ride);

            return $ride->fresh('vehicleType');
        });
    }

    /**
     * Resolve pickup/destination zones and enforce ride serviceability.
     * Returns null zones in bootstrap mode (no active zones defined).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Zone|null, 1: Zone|null}
     *
     * @throws \InvalidArgumentException when the pickup or drop is outside the ride service area
     */
    protected function assertRideServiceable(array $data): array
    {
        $pickup = $this->zoneService->isServiceable(
            (float) $data['pickup_latitude'],
            (float) $data['pickup_longitude'],
            ZoneService::SERVICE_RIDE
        );

        if ($pickup['reason'] === ZoneService::REASON_TEMPORARILY_CLOSED && $pickup['closure'] !== null) {
            throw new ZoneServiceClosedException($pickup['closure']);
        }

        if (! $pickup['serviceable'] && $pickup['reason'] !== ZoneService::REASON_NO_ZONE) {
            throw new \InvalidArgumentException('Rides are not available at this pickup location');
        }

        $pickupZone = $pickup['zone'] ? Zone::find($pickup['zone']['id']) : null;

        $destination = $this->zoneService->isServiceable(
            (float) $data['destination_latitude'],
            (float) $data['destination_longitude'],
            ZoneService::SERVICE_RIDE
        );

        // Rides into a zone where Ride is paused are refused as well.
        if ($destination['reason'] === ZoneService::REASON_TEMPORARILY_CLOSED && $destination['closure'] !== null) {
            throw new ZoneServiceClosedException($destination['closure']);
        }

        $destinationZone = $destination['zone'] ? Zone::find($destination['zone']['id']) : null;

        if ($pickupZone !== null && $destinationZone === null && ! $pickupZone->allow_ride_drop_outside_zone) {
            throw new \InvalidArgumentException('This destination is outside the ride service area');
        }

        return [$pickupZone, $destinationZone];
    }

    /**
     * Customer cancellation.
     *
     * A trip that has already started cannot be cancelled by the customer;
     * they are pointed to SOS / support instead. Before a driver is assigned
     * cancelling is free. Once a driver is on the way the vehicle type's
     * configured cancellation fee applies when the driver has arrived at the
     * pickup, or when the customer cancels after the free window that follows
     * the driver accepting (config ride.cancellation_free_window_seconds).
     *
     * @throws RideActionException when the ride is finished or already in progress
     */
    public function cancelRide(Ride $ride, User $user, ?string $reason = null): Ride
    {
        return DB::transaction(function () use ($ride, $user, $reason) {
            $ride = Ride::query()->lockForUpdate()->find($ride->id);

            if (! $ride) {
                throw new RideActionException('Ride not found', 404);
            }

            if (in_array($ride->status, [Ride::STATUS_COMPLETED, Ride::STATUS_CANCELLED], true)) {
                throw new RideActionException('Ride cannot be cancelled', 422);
            }

            if ($ride->status === Ride::STATUS_IN_PROGRESS || $ride->otp_verified) {
                throw new RideActionException(
                    'This trip is already in progress and cannot be cancelled. Use SOS or contact support if you need help.',
                    422
                );
            }

            // Cash already handed to the driver cannot be unwound by a plain
            // cancel (there is no automatic refund of driver-held cash), so
            // support has to resolve it.
            if ($ride->cash_collected) {
                throw new RideActionException(
                    'Payment for this ride has already been collected. Please contact support to cancel it.',
                    422
                );
            }

            $assigned = $ride->driver_id !== null;
            $phase = $this->cancellationPhase($ride);
            $fee = $this->cancellationFeeApplies($ride) ? $this->cancellationFee($ride) : 0.0;

            $meta = $ride->meta ?? [];
            $meta['cancellation'] = [
                'fee' => round($fee, 2),
                'applied' => $fee > 0,
                'phase' => $phase,
            ];

            RideRequest::where('ride_id', $ride->id)
                ->whereIn('status', [RideRequest::STATUS_PENDING, RideRequest::STATUS_SENT])
                ->update(['status' => RideRequest::STATUS_CANCELLED]);

            if ($assigned && $ride->driver) {
                $ride->driver->update(['is_busy' => false]);
            }

            $ride->update([
                'status' => Ride::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'cancelled_by_type' => 'customer',
                'cancelled_by' => $user->id,
                'meta' => $meta,
            ]);

            // A ride the customer already paid online for is refunded (minus
            // the cancellation fee, which is kept from the captured payment).
            // Otherwise the fee is charged to the wallet or left outstanding,
            // to be collected with the customer's next ride.
            $settlement = $this->refundCapturedPaymentsOnCancel($ride, Money::fromMajor($fee), 'Ride cancelled by customer'.($reason ? ': '.$reason : ''));

            if ($fee > 0) {
                $meta['cancellation'] = $settlement['fee_retained']
                    ? $this->recordFeeFromCapturedPayment($ride, $fee, $phase)
                    : $this->chargeCancellationFee($ride, $fee, $phase);
            }

            if ($settlement['refund_ids'] !== []) {
                $meta['cancellation']['refund'] = [
                    'amount' => (float) $settlement['refunded']->major(),
                    'refund_ids' => $settlement['refund_ids'],
                ];
            }

            $ride->update(['meta' => $meta]);

            RideStatusHistory::create([
                'ride_id' => $ride->id,
                'status' => Ride::STATUS_CANCELLED,
                'notes' => $reason ?? 'Cancelled by customer',
                'changed_by' => $user->id,
            ]);

            // Customer cancellations count towards the automatic COD rule
            // (evaluated once this transaction commits).
            app(CodCancellationRuleService::class)->handleCustomerCancellation($user);

            return $ride->fresh('vehicleType');
        });
    }

    /**
     * Where the ride was in its lifecycle when the customer cancelled.
     */
    private function cancellationPhase(Ride $ride): string
    {
        if ($ride->driver_id === null) {
            return 'searching';
        }

        return $ride->status === Ride::STATUS_DRIVER_ARRIVED ? 'driver_arrived' : 'driver_assigned';
    }

    /**
     * Whether a customer cancellation right now incurs the cancellation fee:
     * once the driver has arrived at the pickup (an arrival the server
     * verified against the driver's location), and after the free window once
     * a driver has accepted and is on the way. Never while still searching.
     *
     * An "arrived" status without a verified arrival (e.g. one set before the
     * location check existed) does not skip the free window: it is treated
     * like a driver still on the way.
     */
    private function cancellationFeeApplies(Ride $ride): bool
    {
        if ($ride->driver_id === null) {
            return false;
        }

        if ($ride->status === Ride::STATUS_DRIVER_ARRIVED && ($ride->meta['arrival']['verified'] ?? false) === true) {
            return true;
        }

        if (! in_array($ride->status, [Ride::STATUS_DRIVER_ASSIGNED, Ride::STATUS_DRIVER_ARRIVING, Ride::STATUS_DRIVER_ARRIVED], true)) {
            return false;
        }

        $freeWindow = max(0, (int) config('ride.cancellation_free_window_seconds', 120));
        $assignedAt = $ride->driver_assigned_at;

        return $assignedAt === null || $assignedAt->lte(now()->subSeconds($freeWindow));
    }

    /**
     * Charge a configured cancellation fee against the customer.
     *
     * Only money the platform actually holds may be captured, so the fee is
     * debited from the customer wallet when the ride is wallet-paid. For any
     * other method (cash, online not yet paid) no money is held at
     * cancellation time, so the fee is recorded as "outstanding" and added
     * to the customer's next booking. A short wallet is treated the same way.
     *
     * @return array{fee: float, applied: bool, phase: string, collected: bool, deferred: bool, method: string|null}
     */
    private function chargeCancellationFee(Ride $ride, float $fee, string $phase): array
    {
        // An uncollected fee stays "outstanding" and is carried onto the
        // customer's next booking (see outstandingCancellationFees()).
        $state = [
            'fee' => round($fee, 2),
            'applied' => true,
            'phase' => $phase,
            'collected' => false,
            'deferred' => true,
            'status' => 'outstanding',
            'method' => $ride->payment_method,
        ];

        if ($ride->payment_method !== Ride::PAYMENT_METHOD_WALLET || ! $ride->user) {
            return $state;
        }

        $amount = Money::fromMajor($fee);

        try {
            $this->walletService->debit(
                $ride->user,
                'customer',
                $amount->major(),
                'DEBIT',
                Ride::class,
                $ride->id,
                "Ride cancellation fee ({$ride->ride_number})",
                'ride-cancellation-fee:'.$ride->ride_number,
                ['service' => 'ride', 'ride_number' => $ride->ride_number, 'kind' => 'cancellation_fee']
            );
        } catch (RuntimeException) {
            return $state;
        }

        $this->postCancellationFeeJournal($ride, $amount, 'wallet');

        $state['collected'] = true;
        $state['deferred'] = false;
        $state['status'] = 'collected';
        $state['collected_via'] = 'wallet';

        return $state;
    }

    /**
     * Record a cancellation fee kept back from the customer's captured online
     * payment (the rest of that payment is refunded).
     *
     * @return array<string, mixed>
     */
    private function recordFeeFromCapturedPayment(Ride $ride, float $fee, string $phase): array
    {
        $this->postCancellationFeeJournal($ride, Money::fromMajor($fee), 'online');

        return [
            'fee' => round($fee, 2),
            'applied' => true,
            'phase' => $phase,
            'collected' => true,
            'deferred' => false,
            'status' => 'collected',
            'collected_via' => 'online_payment',
            'method' => $ride->payment_method,
        ];
    }

    private function postCancellationFeeJournal(Ride $ride, Money $amount, string $method, ?string $collectedOn = null): void
    {
        $this->journalService->post(
            sourceType: Ride::class,
            sourceId: $ride->id,
            entryType: 'ride_cancellation_fee',
            lines: [
                ['account' => 'ride_revenue_clearing', 'direction' => 'debit', 'amount' => $amount, 'memo' => 'Cancellation fee for ride #'.$ride->ride_number],
                ['account' => 'platform_revenue', 'direction' => 'credit', 'amount' => $amount, 'party_type' => 'platform', 'memo' => 'Cancellation fee for ride #'.$ride->ride_number],
            ],
            idempotencyKey: 'ride:cancellation-fee:'.$ride->ride_number,
            description: 'Cancellation fee for ride #'.$ride->ride_number,
            meta: array_filter(['fee' => (float) $amount->major(), 'method' => $method, 'collected_on' => $collectedOn], fn ($v) => $v !== null)
        );
    }

    /**
     * Refund the customer's captured online payments for a ride that is
     * being cancelled, keeping back $retainFee (the cancellation fee) when
     * the captured amount covers it. Must run inside the cancelling
     * transaction with the ride row locked; the refund rows are created
     * there and the gateway is only called after the transaction commits.
     *
     * A payment still in flight when the ride is cancelled is refunded
     * automatically when it is captured (PaymentService rejects payment for
     * a cancelled ride).
     *
     * @return array{captured: Money, refunded: Money, fee_retained: bool, refund_ids: list<int>}
     */
    public function refundCapturedPaymentsOnCancel(Ride $ride, Money $retainFee, string $reason): array
    {
        $payments = $ride->payments()
            ->whereIn('status', ['SUCCESS', 'PARTIALLY_REFUNDED'])
            ->whereNull('duplicate_of_payment_id')
            ->orderBy('id')
            ->get();

        $refundService = app(RefundService::class);
        $refundable = $payments->mapWithKeys(fn ($payment) => [$payment->id => $refundService->refundableAmount($payment)]);
        $captured = $refundable->reduce(fn (Money $sum, Money $amount) => $sum->add($amount), Money::zero());

        $feeRetained = $retainFee->paise() > 0 && $captured->compareTo($retainFee) >= 0;
        $toKeep = $feeRetained ? $retainFee : Money::zero();
        $refunded = Money::zero();
        $refundIds = [];

        foreach ($payments as $payment) {
            $amount = $refundable[$payment->id];

            if ($toKeep->paise() > 0) {
                $kept = $amount->compareTo($toKeep) < 0 ? $amount : $toKeep;
                $amount = $amount->sub($kept);
                $toKeep = $toKeep->sub($kept);
            }

            if ($amount->paise() <= 0 || ! $payment->user) {
                continue;
            }

            $refund = $refundService->request(
                $payment->user,
                $payment,
                $amount,
                $reason,
                'Automatic refund on cancellation of ride '.$ride->ride_number,
                'ride-cancel-refund:'.$payment->payment_number,
                RefundService::DESTINATION_ORIGINAL
            );

            $refunded = $refunded->add($amount);
            $refundIds[] = $refund->id;
        }

        if ($refundIds !== []) {
            DB::afterCommit(function () use ($refundIds, $refundService, $ride) {
                foreach ($refundIds as $refundId) {
                    $refund = Refund::find($refundId);

                    if (! $refund) {
                        continue;
                    }

                    try {
                        $refundService->process($refund);
                    } catch (\Throwable $e) {
                        // Left REQUESTED/FAILED in the refund queue for an admin retry.
                        Log::error('Automatic ride cancellation refund failed', [
                            'ride_number' => $ride->ride_number,
                            'refund_id' => $refundId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });
        }

        return [
            'captured' => $captured,
            'refunded' => $refunded,
            'fee_retained' => $feeRetained,
            'refund_ids' => $refundIds,
        ];
    }

    /**
     * Cancellation fees the customer still owes from earlier cancelled
     * rides (cash/online rides, or a wallet that was short). A fee is owed
     * until a later ride that carries it completes; fees carried by a ride
     * that is still active are not counted again.
     *
     * @return array{total: Money, ride_ids: list<int>}
     */
    public function outstandingCancellationFees(User $user, bool $lock = false): array
    {
        $query = Ride::query()
            ->where('user_id', $user->id)
            ->where('status', Ride::STATUS_CANCELLED)
            ->whereNotNull('meta')
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $owed = $query->get()->filter(fn (Ride $ride) => ($ride->meta['cancellation']['status'] ?? null) === 'outstanding'
            && (float) ($ride->meta['cancellation']['fee'] ?? 0) > 0);

        if ($owed->isEmpty()) {
            return ['total' => Money::zero(), 'ride_ids' => []];
        }

        $activeQuery = Ride::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', [Ride::STATUS_COMPLETED, Ride::STATUS_CANCELLED]);

        if ($lock) {
            $activeQuery->lockForUpdate();
        }

        $alreadyCarried = $activeQuery->get()
            ->flatMap(fn (Ride $ride) => (array) ($ride->meta['fare']['carried_cancellation_rides'] ?? []))
            ->map(fn ($id) => (int) $id)
            ->all();

        $owed = $owed->reject(fn (Ride $ride) => in_array((int) $ride->id, $alreadyCarried, true));

        return [
            'total' => $owed->reduce(fn (Money $sum, Ride $ride) => $sum->add(Money::fromMajor($ride->meta['cancellation']['fee'])), Money::zero()),
            'ride_ids' => $owed->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }

    /**
     * Cancellation fees from earlier rides that this ride's fare carries.
     */
    private function carriedCancellationFee(Ride $ride): Money
    {
        return Money::fromMajor($ride->meta['fare']['outstanding_cancellation_fee'] ?? 0);
    }

    /**
     * Mark the earlier rides' outstanding cancellation fees carried by $ride
     * as collected (the carrying ride was paid) and book them as platform
     * revenue.
     */
    private function settleCarriedCancellationFees(Ride $ride): void
    {
        $ids = (array) ($ride->meta['fare']['carried_cancellation_rides'] ?? []);

        if ($ids === []) {
            return;
        }

        foreach (Ride::query()->whereIn('id', $ids)->lockForUpdate()->get() as $source) {
            $meta = $source->meta ?? [];

            if (($meta['cancellation']['status'] ?? null) !== 'outstanding') {
                continue;
            }

            $fee = Money::fromMajor($meta['cancellation']['fee'] ?? 0);

            if ($fee->paise() > 0) {
                $this->postCancellationFeeJournal($source, $fee, (string) $ride->payment_method, $ride->ride_number);
            }

            $meta['cancellation'] = array_merge($meta['cancellation'], [
                'status' => 'collected',
                'collected' => true,
                'deferred' => false,
                'collected_via' => 'next_ride',
                'collected_on_ride' => $ride->ride_number,
                'collected_at' => now()->toISOString(),
            ]);

            $source->update(['meta' => $meta]);
        }
    }

    /**
     * Release an assigned ride back into the search pool (driver cancelled
     * before pickup). The ride is re-dispatched to the remaining candidates.
     */
    public function releaseAssignment(Ride $ride, Driver $driver, ?string $reason = null): Ride
    {
        return DB::transaction(function () use ($ride, $driver, $reason) {
            $ride = Ride::query()->lockForUpdate()->find($ride->id);

            if (! $ride) {
                throw new \InvalidArgumentException('Ride not found');
            }

            if ($ride->otp_verified || in_array($ride->status, [Ride::STATUS_IN_PROGRESS, Ride::STATUS_COMPLETED, Ride::STATUS_CANCELLED], true)) {
                throw new \InvalidArgumentException('Ride can no longer be released');
            }

            if ((int) $ride->driver_id !== (int) $driver->id) {
                throw new \InvalidArgumentException('Ride is not assigned to this driver');
            }

            if ($ride->cash_collected) {
                throw new RideActionException('Cash has already been collected for this ride. Contact support to cancel it.', 422);
            }

            $driver = Driver::query()->lockForUpdate()->find($driver->id) ?? $driver;
            $driver->update(['is_busy' => false]);
            $driver->increment('rejected_rides');

            RideRequest::where('ride_id', $ride->id)
                ->where('driver_id', $driver->id)
                ->whereIn('status', [RideRequest::STATUS_PENDING, RideRequest::STATUS_SENT])
                ->update(['status' => RideRequest::STATUS_CANCELLED, 'responded_at' => now()]);

            $meta = $ride->meta ?? [];
            unset($meta['arrival']);
            $assignedAt = $ride->driver_assigned_at?->toIso8601String();

            $ride->update([
                'meta' => $meta,
                'driver_id' => null,
                'status' => Ride::STATUS_REQUESTING,
                'driver_assigned_at' => null,
                'driver_arriving_at' => null,
                'driver_arrived_at' => null,
                'cancel_reason' => $reason,
                'cancelled_by_type' => 'driver',
                'cancelled_by' => $driver->user_id,
            ]);

            RideStatusHistory::create([
                'ride_id' => $ride->id,
                'status' => Ride::STATUS_REQUESTING,
                'notes' => 'Driver released assignment. Searching for a new driver.'.($reason ? " Reason: {$reason}" : ''),
                'changed_by' => $driver->user_id,
            ]);

            $this->dispatch->dispatchForRide($ride->fresh());

            // Released after accepting: an automatic penalty when the admin
            // has switched it on (PartnerPenaltyService; off by default).
            $releasedRide = $ride;
            DB::afterCommit(fn () => app(PartnerPenaltyService::class)->chargeForRideRelease($releasedRide->fresh() ?? $releasedRide, $driver, $assignedAt));

            return $ride->fresh('vehicleType');
        });
    }

    /**
     * Statuses a driver can be on while committed to a ride.
     *
     * @var list<string>
     */
    public const DRIVER_ACTIVE_STATUSES = [
        Ride::STATUS_DRIVER_ASSIGNED,
        Ride::STATUS_DRIVER_ARRIVING,
        Ride::STATUS_DRIVER_ARRIVED,
        Ride::STATUS_IN_PROGRESS,
    ];

    /**
     * Statuses before pickup during which the assigned driver may verify the
     * customer's start OTP.
     *
     * @var list<string>
     */
    public const OTP_START_STATUSES = [
        Ride::STATUS_DRIVER_ASSIGNED,
        Ride::STATUS_DRIVER_ARRIVING,
        Ride::STATUS_DRIVER_ARRIVED,
    ];

    /**
     * A driver accepts a ride offer.
     *
     * The offer, the ride and the driver are locked (in that order) so two
     * drivers racing for the same ride, or one driver racing two offers,
     * produce exactly one assignment. The driver must be online, approved,
     * not busy and not already on another trip, and the offer must be their
     * own, still pending and unexpired.
     *
     * @throws RideActionException when the offer or the driver cannot accept
     */
    public function acceptOffer(int $rideRequestId, Driver $driver, int $actorUserId): Ride
    {
        $rideId = RideRequest::whereKey($rideRequestId)->where('driver_id', $driver->id)->value('ride_id');

        if (! $rideId) {
            throw new RideActionException('Request not found or expired', 404);
        }

        // Lock order matches the dispatcher (ride first, then its offers).
        $outcome = DB::transaction(function () use ($rideId, $rideRequestId, $driver, $actorUserId) {
            $ride = Ride::query()->lockForUpdate()->find($rideId);
            $rideRequest = RideRequest::query()->lockForUpdate()->find($rideRequestId);

            if (! $ride || ! $rideRequest || (int) $rideRequest->driver_id !== (int) $driver->id || $rideRequest->status !== RideRequest::STATUS_PENDING) {
                throw new RideActionException('Request not found or expired', 404);
            }

            if ($this->dispatch->isOfferExpired($rideRequest)) {
                $rideRequest->update([
                    'status' => RideRequest::STATUS_EXPIRED,
                    'responded_at' => now(),
                ]);

                return ['outcome' => 'expired', 'ride' => $ride];
            }

            if ($ride->driver_id || ! in_array($ride->status, [Ride::STATUS_REQUESTING, Ride::STATUS_NO_DRIVER_FOUND], true)) {
                RideRequest::where('ride_id', $ride->id)
                    ->whereIn('status', [RideRequest::STATUS_PENDING, RideRequest::STATUS_SENT])
                    ->update(['status' => RideRequest::STATUS_EXPIRED]);

                return ['outcome' => 'unavailable', 'ride' => $ride];
            }

            $driver = Driver::query()->lockForUpdate()->find($driver->id);

            if (! $driver) {
                throw new RideActionException('Driver profile not found', 404);
            }

            if (in_array($driver->status, ['pending', 'rejected', 'suspended'], true) || ! $driver->is_verified) {
                throw new RideActionException('Your driver account is not approved to accept rides', 403);
            }

            if (! $driver->is_online) {
                throw new RideActionException('Go online to accept ride requests', 409);
            }

            $onAnotherTrip = Ride::where('driver_id', $driver->id)
                ->where('id', '!=', $ride->id)
                ->whereIn('status', self::DRIVER_ACTIVE_STATUSES)
                ->exists();

            if ($driver->is_busy || $onAnotherTrip) {
                throw new RideActionException('Finish your current trip before accepting another ride', 409);
            }

            $rideRequest->update([
                'status' => RideRequest::STATUS_ACCEPTED,
                'responded_at' => now(),
            ]);

            RideRequest::where('ride_id', $ride->id)
                ->where('id', '!=', $rideRequest->id)
                ->whereIn('status', [RideRequest::STATUS_PENDING, RideRequest::STATUS_SENT])
                ->update(['status' => RideRequest::STATUS_EXPIRED]);

            $ride->update([
                'driver_id' => $driver->id,
                'status' => Ride::STATUS_DRIVER_ASSIGNED,
                'driver_assigned_at' => now(),
            ]);

            RideStatusHistory::firstOrCreate(
                ['ride_id' => $ride->id, 'status' => Ride::STATUS_DRIVER_ASSIGNED],
                [
                    'status' => Ride::STATUS_DRIVER_ASSIGNED,
                    'notes' => 'Driver accepted request',
                    'changed_by' => $actorUserId,
                ]
            );

            DispatchLog::create([
                'dispatch_type' => 'ride',
                'ride_id' => $ride->id,
                'candidate_id' => $driver->id,
                'candidate_type' => 'driver',
                'distance_km' => $rideRequest->distance_km,
                'status' => 'assigned',
                'meta' => ['accepted_at' => now()->toISOString()],
            ]);

            $driver->update(['is_busy' => true]);

            return ['outcome' => 'accepted', 'ride' => $ride];
        });

        if ($outcome['outcome'] === 'expired') {
            // The expiry is committed before the next candidate is offered.
            $this->dispatch->promoteNextIfNeeded($outcome['ride']->fresh());

            throw new RideActionException('Request expired', 410);
        }

        if ($outcome['outcome'] === 'unavailable') {
            throw new RideActionException('Ride is no longer available. Another driver may have accepted it.', 409);
        }

        return $outcome['ride']->fresh(['driver', 'vehicleType']);
    }

    /**
     * The assigned driver records arriving / arrived on the way to pickup.
     *
     * @throws RideActionException when the transition is not allowed from the current status
     */
    public function advanceToPickup(Ride $ride, Driver $driver, string $step, int $actorUserId): Ride
    {
        $transitions = [
            'arriving' => [Ride::STATUS_DRIVER_ASSIGNED, Ride::STATUS_DRIVER_ARRIVING, 'driver_arriving_at'],
            'arrived' => [Ride::STATUS_DRIVER_ARRIVING, Ride::STATUS_DRIVER_ARRIVED, 'driver_arrived_at'],
        ];

        if (! isset($transitions[$step])) {
            throw new RideActionException("Cannot move to {$step}", 422);
        }

        [$from, $to, $timestampField] = $transitions[$step];

        return DB::transaction(function () use ($ride, $driver, $step, $from, $to, $timestampField, $actorUserId) {
            $ride = Ride::query()->lockForUpdate()->find($ride->id);

            if (! $ride || (int) $ride->driver_id !== (int) $driver->id) {
                throw new RideActionException('Ride not found', 404);
            }

            if ($ride->status !== $from) {
                throw new RideActionException("Cannot move to {$step} from current status {$ride->status}", 422);
            }

            $updates = [
                'status' => $to,
                $timestampField => now(),
            ];

            if ($step === 'arrived') {
                $meta = $ride->meta ?? [];
                $meta['arrival'] = $this->verifyArrivalAtPickup($ride, $driver);
                $updates['meta'] = $meta;
            }

            $ride->update($updates);

            RideStatusHistory::create([
                'ride_id' => $ride->id,
                'status' => $to,
                'notes' => "Status updated to {$step}",
                'changed_by' => $actorUserId,
            ]);

            return $ride->fresh('vehicleType');
        });
    }

    /**
     * A driver may only mark "arrived" from a fresh location fix close to the
     * pickup point. Arrival ends the customer's free cancellation window, so
     * a driver must not be able to claim it from kilometres away.
     *
     * @return array{verified: bool, distance_m: int, location_at: string, verified_at: string}
     *
     * @throws RideActionException when the driver's location is missing, stale or too far from the pickup
     */
    private function verifyArrivalAtPickup(Ride $ride, Driver $driver): array
    {
        $driver = Driver::query()->find($driver->id) ?? $driver;
        $maxAge = max(1, (int) config('ride.arrival_location_max_age_seconds', 120));
        $radius = max(1, (int) config('ride.arrival_radius_meters', 250));

        if ($driver->latitude === null || $driver->longitude === null || $driver->last_location_at === null
            || $driver->last_location_at->lt(now()->subSeconds($maxAge))) {
            throw new RideActionException('Your location is not up to date. Turn on location sharing and try again when you reach the pickup point.', 422);
        }

        if ($ride->pickup_latitude === null || $ride->pickup_longitude === null) {
            throw new RideActionException('This ride has no pickup location to verify your arrival against. Please contact support.', 422);
        }

        $distanceMeters = $this->haversineMeters(
            (float) $driver->latitude,
            (float) $driver->longitude,
            (float) $ride->pickup_latitude,
            (float) $ride->pickup_longitude
        );

        if ($distanceMeters > $radius) {
            throw new RideActionException(
                sprintf('You are %d m from the pickup point. Mark arrived once you are within %d m of it.', (int) round($distanceMeters), $radius),
                422
            );
        }

        return [
            'verified' => true,
            'distance_m' => (int) round($distanceMeters),
            'location_at' => $driver->last_location_at->toISOString(),
            'verified_at' => now()->toISOString(),
        ];
    }

    /**
     * The assigned driver starts the trip with the customer's OTP. Only the
     * driver assigned to the ride can start it, and only before pickup: a
     * cancelled, completed or already-started ride can never be (re)started.
     *
     * @return Ride|null the started ride, or null when the OTP does not match
     *
     * @throws RideActionException when the ride is not startable by this driver
     */
    public function startTripWithOtp(Ride $ride, Driver $driver, string $otp, int $actorUserId): ?Ride
    {
        return DB::transaction(function () use ($ride, $driver, $otp, $actorUserId) {
            $ride = Ride::query()->lockForUpdate()->find($ride->id);

            if (! $ride || (int) $ride->driver_id !== (int) $driver->id) {
                throw new RideActionException('Ride not found', 404);
            }

            $this->assertTripStartable($ride);

            if (blank($ride->otp) || ! hash_equals((string) $ride->otp, $otp)) {
                return null;
            }

            $ride->update([
                'otp_verified' => true,
                'otp_verified_at' => now(),
                'status' => Ride::STATUS_IN_PROGRESS,
                'trip_started_at' => now(),
            ]);

            RideStatusHistory::create([
                'ride_id' => $ride->id,
                'status' => Ride::STATUS_IN_PROGRESS,
                'notes' => 'Customer OTP verified',
                'changed_by' => $actorUserId,
            ]);

            return $ride->fresh();
        });
    }

    /**
     * @throws RideActionException when the ride is not waiting for its start OTP
     */
    public function assertTripStartable(Ride $ride): void
    {
        if ($ride->cancelled_at !== null || in_array($ride->status, [Ride::STATUS_CANCELLED, Ride::STATUS_COMPLETED], true)) {
            throw new RideActionException('This ride is no longer active', 409);
        }

        if ($ride->otp_verified || ! in_array($ride->status, self::OTP_START_STATUSES, true)) {
            throw new RideActionException('The trip cannot be started from its current status', 409);
        }
    }

    /**
     * Finalize a completed trip: final fare, payment settlement, driver
     * earnings. Idempotent — completing an already-completed ride returns the
     * stored result without double-charging or double-crediting.
     *
     * Only an IN_PROGRESS ride that was never cancelled, whose start OTP was
     * verified and (when $driver is given) that is assigned to that driver can
     * be completed and charged. A cancelled ride can never be completed.
     */
    public function completeRide(Ride $ride, ?Driver $driver = null): Ride
    {
        $result = DB::transaction(function () use ($ride, $driver) {
            $ride = Ride::query()->lockForUpdate()->find($ride->id);

            if (! $ride) {
                throw new \InvalidArgumentException('Ride not found');
            }

            if ($driver !== null && (int) $ride->driver_id !== (int) $driver->id) {
                throw new RideActionException('Ride is not assigned to this driver', 403);
            }

            if ($ride->status === Ride::STATUS_COMPLETED) {
                return $ride->fresh(['vehicleType', 'driver.vehicleType']);
            }

            if ($ride->status === Ride::STATUS_CANCELLED || $ride->cancelled_at !== null) {
                throw new RideActionException('This ride was cancelled and cannot be completed', 409);
            }

            if ($ride->status !== Ride::STATUS_IN_PROGRESS) {
                throw new \InvalidArgumentException('Ride is not in progress');
            }

            if (! $ride->driver_id) {
                throw new \InvalidArgumentException('No driver assigned to this ride');
            }

            if (! $ride->otp_verified) {
                throw new \InvalidArgumentException('Ride start OTP must be verified before the ride can be completed.');
            }

            $finalFare = $this->currentFare($ride);

            $updates = [
                'status' => Ride::STATUS_COMPLETED,
                'trip_completed_at' => $ride->trip_completed_at ?? now(),
                'final_fare' => $finalFare,
            ];

            // Every money check below runs against the final fare.
            $ride->final_fare = $finalFare;
            $ridePayments = $this->ridePayments();

            if ($ride->payment_method === Ride::PAYMENT_METHOD_WALLET && ! $ride->cash_collected) {
                // Only what is still owed is debited (normally the whole fare).
                $walletDue = Money::fromMajor($ridePayments->summary($ride)['amount_due']);

                if ($walletDue->paise() > 0) {
                    try {
                        $this->walletService->debit(
                            $ride->user,
                            'customer',
                            $walletDue->major(),
                            'DEBIT',
                            Ride::class,
                            $ride->id,
                            "Ride fare ({$ride->ride_number})",
                            "ride:{$ride->id}",
                            ['ride_number' => $ride->ride_number]
                        );
                    } catch (RuntimeException) {
                        // The wallet can no longer cover the fare (spent since
                        // booking, or the live route cost more). Switch the ride
                        // to cash so the driver can collect it, and commit that
                        // switch: throwing here would roll it back and leave the
                        // trip stuck in progress.
                        return $this->switchShortWalletRideToCash($ride, $finalFare, (float) $walletDue->major());
                    }
                }
            }

            // The trip may only reach COMPLETED once the cash side is
            // satisfied: collected cash settled against the driver wallet and
            // covering the final fare, or no cash owed at all. An online ride
            // may complete with an amount due: the customer pays it from the
            // app afterwards (and cannot book again until they do).
            $summary = $ridePayments->summary($ride);
            $due = Money::fromMajor($summary['amount_due']);

            if ($ride->cash_collected) {
                if (! $ride->cash_settled) {
                    throw new RuntimeException('Ride payment must be completed before the ride can be marked as completed.');
                }

                if ($due->paise() > 0) {
                    // The final fare came out above the cash collected: keep
                    // the final fare so the driver's next cash collection
                    // asks for exactly the difference.
                    $ride->update(['final_fare' => $finalFare]);

                    return ['reason' => 'cash_difference', 'amount' => (float) $due->major(), 'fare' => $finalFare];
                }
            } elseif ($due->paise() > 0 && $ride->payment_method !== Ride::PAYMENT_METHOD_ONLINE) {
                throw new RuntimeException('Ride payment must be completed before the ride can be marked as completed.');
            }

            if ($due->paise() > 0) {
                $meta = $ride->meta ?? [];
                $meta['payment_due'] = [
                    'amount' => (float) $due->major(),
                    'final_fare' => $finalFare,
                    'paid' => $summary['paid'],
                    'at' => now()->toISOString(),
                ];
                $updates['meta'] = $meta;
                $updates['payment_status'] = $summary['paid'] > 0 ? 'partial_paid' : Ride::PAYMENT_STATUS_PENDING;
            } else {
                $updates['payment_status'] = Ride::PAYMENT_STATUS_PAID;
            }

            $ride->update($updates);

            // A final fare below what was already paid is credited back.
            $ridePayments->creditExcess($ride);

            if (! RideStatusHistory::where('ride_id', $ride->id)->where('status', Ride::STATUS_COMPLETED)->exists()) {
                RideStatusHistory::create([
                    'ride_id' => $ride->id,
                    'status' => Ride::STATUS_COMPLETED,
                    'notes' => 'Trip completed',
                    'changed_by' => $ride->driver?->user_id,
                ]);
            }

            // Cancellation fees carried from earlier rides are platform
            // revenue, not part of this trip's fare: they are excluded from
            // the driver's earning and commission base.
            $carriedFee = $this->carriedCancellationFee($ride);
            $paid = Money::fromMajor($finalFare)->sub($carriedFee);
            $paid = $paid->isNegative() ? Money::zero() : $paid;
            $this->settleCarriedCancellationFees($ride);

            [$commissionRate, $commissionSource] = $this->rideCommission($ride);
            $commission = $commissionRate > 0 ? $paid->percent((string) $commissionRate) : Money::zero();
            $earning = $paid->sub($commission);
            $baseEarning = $earning;

            // Rank benefit: the driver's rank incentive % on top of the
            // earning (platform-funded; commission and fare are unchanged).
            $rankIncentive = $ride->driver
                ? app(DriverRankService::class)->incentiveFor($ride->driver, (float) $earning->major())
                : null;
            if ($rankIncentive !== null) {
                $earning = $earning->add(Money::fromMajor($rankIncentive['amount']));
            }

            // Earnings are write-once: a replayed completion reuses the row
            // already booked for this ride instead of rewriting its amounts.
            $earned = DriverEarning::firstOrCreate(
                ['ride_id' => $ride->id],
                [
                    'driver_id' => $ride->driver_id,
                    'trip_fare' => $paid->major(),
                    'driver_percentage' => round(100 - $commissionRate, 2),
                    'commission_percentage' => round($commissionRate, 2),
                    'commission_amount' => $commission->major(),
                    'earning_amount' => $earning->major(),
                    'currency' => 'INR',
                    'status' => DriverEarning::STATUS_PENDING,
                    'meta' => [
                        'payment_method' => $ride->payment_method,
                        'payment_status' => $ride->payment_status,
                        ...$commissionSource,
                        'carried_cancellation_fee' => (float) $carriedFee->major(),
                        ...($rankIncentive !== null ? ['rank_incentive' => $rankIncentive] : []),
                    ],
                ]
            );

            $this->walletService->creditEarning(
                user: $ride->driver->user,
                walletType: 'driver',
                amount: Money::fromMajor($earning),
                service: 'ride',
                referenceType: DriverEarning::class,
                referenceId: $earned->id,
                description: "Ride earning for ride #{$ride->ride_number}",
                meta: [
                    'ride_number' => $ride->ride_number,
                    'earning_id' => $earned->id,
                ],
            );

            // New earnings: recover any rider penalty carried forward.
            $earningDriverId = (int) $ride->driver_id;
            DB::afterCommit(fn () => app(PartnerPenaltyService::class)->recoverOutstandingSafely('driver', $earningDriverId));

            if ($commission->paise() > 0) {
                Commission::firstOrCreate(
                    [
                        'party_type' => 'driver',
                        'source_type' => 'ride',
                        'source_id' => $ride->id,
                    ],
                    [
                        'commission_number' => 'CMM_'.date('YmdHis').'_'.strtoupper(substr(md5(microtime(true)), 0, 6)),
                        'service' => 'ride',
                        'party_type' => 'driver',
                        'driver_id' => $ride->driver_id,
                        'source_type' => 'ride',
                        'source_id' => $ride->id,
                        'gross_amount' => $paid->major(),
                        'commission_amount' => $commission->major(),
                        'commission_rate' => round($commissionRate, 2),
                        'commission_type' => 'percentage',
                        'net_amount' => $baseEarning->major(),
                        'status' => 'calculated',
                        'breakdown' => [
                            'ride_number' => $ride->ride_number,
                            'payment_method' => $ride->payment_method,
                            ...$commissionSource,
                            'earning_id' => $earned->id,
                        ],
                    ]
                );

                $this->journalService->post(
                    sourceType: Ride::class,
                    sourceId: $ride->id,
                    entryType: 'ride_commission_accrued',
                    lines: [
                        ['account' => 'ride_revenue_clearing', 'direction' => 'debit', 'amount' => $commission, 'memo' => 'Commission for ride #'.$ride->ride_number],
                        ['account' => 'platform_revenue', 'direction' => 'credit', 'amount' => $commission, 'party_type' => 'platform', 'memo' => 'Commission for ride #'.$ride->ride_number],
                    ],
                    idempotencyKey: 'commission:accrued:ride:'.$ride->id,
                    description: 'Platform commission for ride #'.$ride->ride_number,
                    meta: ['rate' => round($commissionRate, 2), 'service' => 'ride']
                );
            }

            if ($ride->driver) {
                $ride->driver->update(['is_busy' => false]);
                $ride->driver->increment('total_trips');
                $ride->driver->increment('accepted_rides');
            }

            $this->webhookNotifier->rideCompleted($ride);

            return $ride->fresh(['vehicleType', 'driver.vehicleType']);
        });

        if (is_array($result) && ($result['reason'] ?? null) === 'cash_difference') {
            throw new RideActionException(
                'The final fare is ₹'.number_format($result['fare'], 2).'. Collect ₹'.number_format($result['amount'], 2).' more in cash, then complete the trip.',
                409
            );
        }

        if (is_array($result)) {
            throw new RideActionException(
                'The customer\'s wallet balance does not cover this fare. Collect ₹'.number_format($result['amount'], 2).' in cash, then complete the trip.',
                409
            );
        }

        return $result;
    }

    /**
     * The fare the trip costs right now: recomputed from the live routed
     * distance when one was recorded, otherwise the stored final fare or the
     * booking estimate. Completion and the driver's cash collection both use
     * it, so the driver collects exactly the fare the trip completes at.
     */
    public function currentFare(Ride $ride): float
    {
        $route = $ride->route ?? [];
        $fare = round((float) ($ride->final_fare ?? $ride->estimated_fare), 2);

        if (($route['source'] ?? null) === 'live') {
            $fare = $this->finalFareFromLiveRoute($ride, $route, $fare);
        }

        return $fare;
    }

    private function ridePayments(): RidePaymentService
    {
        return app(RidePaymentService::class);
    }

    /**
     * A wallet ride whose wallet is short at completion becomes a cash ride
     * for the full fare. The change is returned (not thrown) so the
     * surrounding transaction commits it; the driver then collects the cash
     * and completes the trip as a cash ride.
     *
     * @return array{wallet_shortfall: true, amount: float}
     */
    private function switchShortWalletRideToCash(Ride $ride, float $finalFare, ?float $due = null): array
    {
        $due ??= $finalFare;
        $meta = $ride->meta ?? [];
        $meta['wallet_shortfall'] = [
            'fare' => $finalFare,
            'available' => (float) $this->walletService->available($ride->user, 'customer')->major(),
            'switched_to' => Ride::PAYMENT_METHOD_CASH,
            'at' => now()->toISOString(),
        ];

        $ride->update([
            'final_fare' => $finalFare,
            'payment_method' => Ride::PAYMENT_METHOD_CASH,
            'payment_status' => Ride::PAYMENT_STATUS_PENDING,
            'meta' => $meta,
        ]);

        RideStatusHistory::create([
            'ride_id' => $ride->id,
            'status' => $ride->status,
            'notes' => 'Wallet balance short at completion; switched to cash collection',
            'changed_by' => $ride->driver?->user_id,
        ]);

        return ['wallet_shortfall' => true, 'amount' => $due];
    }

    /**
     * Record a driver-side cash collection for a ride at the door.
     *
     * Confirmation is deliberately wallet-neutral: the collected cash is the
     * customer's money remitted to the platform, NOT a driver earning, so it
     * is NEVER credited to the spendable driver wallet. It is recorded on the
     * ride (cash_collected / cash_collected_amount / payment_status=paid) as
     * the auditable cash-collection ledger. The driver accounts for the
     * collected amount through the separate, explicit settle step.
     *
     * Idempotent: replaying an already-recorded collection returns the current
     * ride and settlement state without any additional effect.
     *
     * @return array{ride: Ride, payment: array}
     */
    public function confirmCashCollection(Ride $ride, Driver $driver): array
    {
        return DB::transaction(function () use ($ride, $driver) {
            $locked = Ride::query()->lockForUpdate()->find($ride->id);

            if (! $locked) {
                throw new RuntimeException('Ride not found');
            }

            if ((int) $locked->driver_id !== (int) $driver->id) {
                throw new RuntimeException('Ride is not assigned to this driver');
            }

            if (! in_array($locked->status, [Ride::STATUS_DRIVER_ARRIVED, Ride::STATUS_IN_PROGRESS], true)) {
                throw new RuntimeException('Cash can only be collected while the ride is in progress');
            }

            // Once the trip is running the driver collects the fare the trip
            // will complete at (the live-route final fare), not the estimate.
            if ($locked->status === Ride::STATUS_IN_PROGRESS) {
                $fare = $this->currentFare($locked);

                if (abs($fare - (float) $locked->payableAmount()) >= 0.005) {
                    $locked->update(['final_fare' => $fare]);
                }
            }

            $alreadyCollected = $locked->cash_collected ? Money::fromMajor($locked->cash_collected_amount ?? 0) : Money::zero();
            $remaining = Money::fromMajor($locked->payableAmount())
                ->sub($this->paymentService->paidForPayable($locked))
                ->sub($alreadyCollected);

            if ($remaining->paise() <= 0) {
                if (! $locked->cash_collected) {
                    throw new RuntimeException('No cash to collect for this ride');
                }

                // Replay of a collection already recorded: no new effect.
                if (! CashFloatPolicy::floatRequired() && ! $locked->cash_settled) {
                    return $this->settleCashCollection($locked, $driver);
                }

                return [
                    'ride' => $locked->fresh(),
                    'payment' => $this->paymentState($locked->fresh(), $alreadyCollected),
                ];
            }

            $collectedTotal = $alreadyCollected->add($remaining);

            $locked->update([
                'cash_collected' => true,
                'cash_collected_amount' => $collectedTotal->major(),
                'cash_collected_at' => $locked->cash_collected_at ?? now(),
                'cash_collected_via' => 'cash',
                'payment_method' => Ride::PAYMENT_METHOD_CASH,
                'payment_status' => Ride::PAYMENT_STATUS_PAID,
                // A further collection (the final fare came out above the
                // cash already taken) has to be settled as well.
                'cash_settled' => $alreadyCollected->paise() > 0 ? false : $locked->cash_settled,
                'cash_settled_at' => $alreadyCollected->paise() > 0 ? null : $locked->cash_settled_at,
            ]);

            $this->journalService->post(
                sourceType: Ride::class,
                sourceId: $locked->id,
                entryType: 'cash_collected',
                lines: [
                    ['account' => 'driver_cash_receivable', 'direction' => 'debit', 'amount' => $remaining, 'memo' => 'Cash collected for ride #'.$locked->ride_number],
                    ['account' => 'ride_revenue_clearing', 'direction' => 'credit', 'amount' => $remaining, 'memo' => 'Cash collected for ride #'.$locked->ride_number],
                ],
                idempotencyKey: 'ride:cash-collection:'.$locked->ride_number.($alreadyCollected->paise() > 0 ? ':'.$collectedTotal->paise() : ''),
                description: 'Cash collected for ride #'.$locked->ride_number,
                meta: ['method' => 'cash', 'role' => 'driver']
            );

            // No cash float required: book the collected cash as a payable on
            // the driver wallet immediately so the trip can complete.
            if (! CashFloatPolicy::floatRequired() && ! $locked->cash_settled) {
                return $this->settleCashCollection($locked, $driver);
            }

            return [
                'ride' => $locked->fresh(),
                'payment' => $this->paymentState($locked->fresh(), $remaining),
            ];
        });
    }

    /**
     * Settle the collected cash for a ride against the driver wallet.
     *
     * The driver funds the equal SETTLEMENT debit from their OWN wallet
     * balance (their earnings and top-ups). The customer's collected cash is
     * never parked as a spendable credit, so there is exactly one financial
     * effect per ride cash settlement: a single SETTLEMENT debit. When the
     * balance cannot cover the amount, settlement stays pending with the
     * shortfall surfaced to the UI so the driver can top up through the
     * existing Razorpay flow.
     *
     * Idempotent: already-settled rides return the current state without a
     * second debit, and the SETTLEMENT wallet transaction is keyed by
     * ride-cash-settlement:{ride_number}, so even concurrent duplicate
     * requests can only produce one debit.
     *
     * @return array{ride: Ride, payment: array, settled: bool}
     */
    public function settleCashCollection(Ride $ride, Driver $driver): array
    {
        return DB::transaction(function () use ($ride, $driver) {
            $locked = Ride::query()->lockForUpdate()->find($ride->id);

            if (! $locked) {
                throw new RuntimeException('Ride not found');
            }

            if ((int) $locked->driver_id !== (int) $driver->id) {
                throw new RuntimeException('Ride is not assigned to this driver');
            }

            if (! in_array($locked->status, [Ride::STATUS_DRIVER_ARRIVED, Ride::STATUS_IN_PROGRESS], true)) {
                throw new RuntimeException('Cash can only be settled while the ride is in progress');
            }

            if (! $locked->cash_collected) {
                throw new RuntimeException('Cash must be collected before it can be settled');
            }

            if ($locked->cash_settled) {
                return [
                    'ride' => $locked->fresh(),
                    'payment' => $this->paymentState($locked->fresh(), Money::fromMajor($locked->cash_collected_amount ?? 0)),
                    'settled' => true,
                ];
            }

            // Only cash not yet settled: a later collection of a fare
            // difference settles just that difference.
            $alreadySettled = $this->cashSettledForRide($locked, $driver);
            $amount = Money::fromMajor($locked->cash_collected_amount ?? $locked->payableAmount())->sub($alreadySettled);

            if ($amount->paise() <= 0) {
                if ($alreadySettled->paise() > 0) {
                    $locked->update(['cash_settled' => true, 'cash_settled_at' => $locked->cash_settled_at ?? now()]);

                    return [
                        'ride' => $locked->refresh(),
                        'payment' => $this->paymentState($locked->refresh(), Money::zero(), true),
                        'settled' => true,
                    ];
                }

                throw new RuntimeException('Nothing to settle for this ride');
            }

            $wallet = $this->walletService->ensureWallet($driver->user, 'driver');
            $wallet = Wallet::whereKey($wallet->id)->lockForUpdate()->first() ?? $wallet;

            // Without a required cash float the driver may go negative (the
            // collected cash becomes a payable) down to the configured limit.
            $overdraftPaise = CashFloatPolicy::overdraftPaise();
            $ownFunds = Money::fromMajor($wallet->balance)->sub(Money::fromMajor($wallet->pending_balance ?? 0))->add(Money::fromPaise($overdraftPaise));

            if ($ownFunds->compareTo($amount) < 0) {
                return [
                    'ride' => $locked->fresh(),
                    'payment' => $this->paymentState($locked->fresh(), $amount, false, $ownFunds),
                    'settled' => false,
                ];
            }

            $this->walletService->debit(
                $driver->user,
                'driver',
                $amount->major(),
                'SETTLEMENT',
                Ride::class,
                $locked->id,
                "Cash settlement for ride #{$locked->ride_number}",
                'ride-cash-settlement:'.$locked->ride_number.($alreadySettled->paise() > 0 ? ':'.Money::fromMajor($locked->cash_collected_amount)->paise() : ''),
                ['service' => 'ride', 'ride_number' => $locked->ride_number, 'method' => 'cash'],
                $overdraftPaise
            );

            $locked->update([
                'cash_settled' => true,
                'cash_settled_at' => now(),
            ]);

            return [
                'ride' => $locked->refresh(),
                'payment' => $this->paymentState($locked->refresh(), $amount, true),
                'settled' => true,
            ];
        });
    }

    /**
     * Cash already settled against the driver wallet for a ride (the sum of
     * its SETTLEMENT debits).
     */
    private function cashSettledForRide(Ride $ride, Driver $driver): Money
    {
        return WalletTransaction::where('user_id', $driver->user_id)
            ->where('reference_type', Ride::class)
            ->where('reference_id', $ride->id)
            ->where('type', 'SETTLEMENT')
            ->where('direction', 'debit')
            ->where('status', 'completed')
            ->get()
            ->reduce(fn (Money $carry, WalletTransaction $row) => $carry->add(Money::fromMajor($row->amount)), Money::zero());
    }

    /**
     * Driver-facing payment state for a ride, mirroring the food/grocery
     * cash settlement payload so the partner UI can reuse the same wallet
     * shortfall/top-up treatment.
     *
     * @return array{amount: float, collected_at: string|null, settlement: string, settled_at: string|null, required: float, available: float, shortfall: float, wallet_balance: float, payment_method: string|null, payment_status: string|null, fare: float, amount_due: float}
     */
    public function paymentState(Ride $ride, ?Money $amount = null, ?bool $settled = null, ?Money $available = null): array
    {
        $balance = 0.0;

        if ($ride->driver?->user) {
            $wallet = $this->walletService->ensureWallet($ride->driver->user, 'driver');
            $balance = (float) $wallet->balance;
        }

        $required = $amount ?? Money::fromMajor($ride->cash_collected_amount ?? $ride->payableAmount());

        // Collected cash partly settled already (a fare difference collected
        // later): only the unsettled part is still required.
        if ($amount === null && $ride->cash_collected && ! $ride->cash_settled && $ride->driver) {
            $required = $required->sub($this->cashSettledForRide($ride, $ride->driver));
            $required = $required->isNegative() ? Money::zero() : $required;
        }

        $isSettled = $settled ?? (bool) $ride->cash_settled;
        $availableAmount = (float) ($available?->major() ?? $balance);
        $shortfall = $isSettled ? 0.0 : (float) max(0, round($required->major() - $availableAmount, 2));
        $summary = $this->ridePayments()->summary($ride);

        return [
            'amount' => (float) $required->major(),
            'collected_at' => $ride->cash_collected_at?->toISOString(),
            'settlement' => $isSettled ? 'settled' : 'pending',
            'settled_at' => $ride->cash_settled_at?->toISOString(),
            'required' => (float) $required->major(),
            'available' => $availableAmount,
            'shortfall' => $shortfall,
            'wallet_balance' => $balance,
            'payment_method' => $ride->payment_method,
            'payment_status' => $ride->payment_status,
            // The customer's side: the fare and what is still unpaid on it
            // (online, wallet and cash already collected all count).
            'fare' => $summary['fare'],
            'amount_due' => $summary['amount_due'],
        ];
    }

    /**
     * Directions for the requested route. Uses the routed provider when a
     * real Google provider is active; otherwise the client receives an OK
     * straight-line (haversine) estimate with no polyline.
     *
     * @param  array{latitude: float, longitude: float}  $pickup
     * @param  array{latitude: float, longitude: float}  $destination
     * @return array{distance_km: float, duration_min: int, polyline: string|null, source: string, status: string}
     */
    public function directionsForRoute(array $pickup, array $destination): array
    {
        if ($this->resolver->provider('maps') === 'google') {
            try {
                $result = $this->maps()->directions(
                    $this->latLng($pickup),
                    $this->latLng($destination),
                    ['mode' => 'driving']
                );

                $route = $result['routes'][0] ?? null;

                if ($route) {
                    $leg = $route['legs'][0] ?? null;

                    return [
                        'distance_km' => round(($leg['distance']['value'] ?? 0) / 1000, 2),
                        'duration_min' => (int) round(($leg['duration']['value'] ?? 0) / 60),
                        'polyline' => $route['overview_polyline']['points'] ?? null,
                        'source' => 'google',
                        'status' => $result['status'] ?? 'OK',
                    ];
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $trip = $this->distanceBetween(
            (float) $pickup['latitude'],
            (float) $pickup['longitude'],
            (float) $destination['latitude'],
            (float) $destination['longitude']
        );

        return [
            'distance_km' => $trip['distance_km'],
            'duration_min' => $trip['duration_min'],
            'polyline' => null,
            'source' => $trip['source'],
            'status' => 'OK',
        ];
    }

    /**
     * Privacy-safe list of nearby eligible drivers for the customer UI.
     * Coordinates are rounded so exact driver positions are never exposed.
     *
     * @return array<int, array{id: int, vehicle_type_id: int, vehicle_type_name: string|null, latitude: float, longitude: float, distance_km: float, eta_min: int, rating: float}>
     */
    public function nearbyDrivers(float $latitude, float $longitude, ?int $vehicleTypeId = null, ?float $radiusKm = null): array
    {
        $radiusKm = $radiusKm ?? (float) config('ride.initial_radius_km', 4);
        $maxRadius = (float) config('ride.max_radius_km', 10);
        $radiusKm = min($radiusKm, $maxRadius);

        $query = Driver::query()
            ->with('vehicleType')
            ->whereNotIn('status', ['pending', 'rejected', 'suspended'])
            ->where('is_online', true)
            ->where('is_busy', false)
            ->where('is_verified', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude');

        if ($vehicleTypeId) {
            $query->where('vehicle_type_id', $vehicleTypeId);
        }

        $freshnessMinutes = config('ride.location_freshness_minutes');

        if ($freshnessMinutes !== null) {
            $query->where('last_location_at', '>=', now()->subMinutes((int) $freshnessMinutes));
        }

        return $query->get()
            ->map(function (Driver $driver) use ($latitude, $longitude) {
                return [
                    'driver' => $driver,
                    'distance_km' => $this->haversineKm($latitude, $longitude, (float) $driver->latitude, (float) $driver->longitude),
                ];
            })
            ->reject(fn (array $candidate) => $candidate['distance_km'] > $radiusKm)
            ->sortBy('distance_km')
            ->take(20)
            ->values()
            ->map(fn (array $candidate) => $this->privacySafeDriver($candidate['driver'], $candidate['distance_km']))
            ->all();
    }

    /**
     * Lazily advance a ride's offer chain when nothing is active — called on
     * customer polling of an unassigned ride.
     */
    public function ensureSearching(Ride $ride): void
    {
        $fresh = $ride->fresh();

        if (! $fresh || $fresh->driver_id) {
            return;
        }

        if (! in_array($fresh->status, [Ride::STATUS_REQUESTING, Ride::STATUS_NO_DRIVER_FOUND], true)) {
            return;
        }

        $this->dispatch->promoteNextIfNeeded($fresh);
    }

    public function cancellationFee(Ride $ride): float
    {
        $fareRule = $this->fareRuleForRide($ride);

        return (float) ($fareRule?->cancellation_fee ?? 0);
    }

    /**
     * Recompute the final fare from the live routed distance recorded on the
     * ride (only possible when a real maps provider was active).
     */
    private function finalFareFromLiveRoute(Ride $ride, array $route, float $fallback): float
    {
        $fareRule = $this->fareRuleForRide($ride);

        if (! $fareRule) {
            return $fallback;
        }

        $distanceKm = (float) ($route['distance_km'] ?? (float) $ride->distance_km);
        $durationMin = max(1, (int) ($route['duration_min'] ?? $this->routeEstimator->minutesForKm($distanceKm)));

        // The surge / night multipliers locked at booking still apply.
        $quote = $this->fareCalculation->calculate(
            $fareRule->toArray(),
            $distanceKm,
            $durationMin,
            (float) ($ride->surge_multiplier ?: 1),
            (float) ($ride->meta['fare']['night_multiplier'] ?? 1),
            (float) $ride->discount_amount,
        );

        $extras = (float) $ride->waiting_charge + (float) $ride->tip_amount;
        $subtotal = $quote['subtotal'] + $extras;
        $taxRate = app(TaxRuleResolver::class)->effectivePercent((float) $fareRule->tax_rate, 'ride');
        $tax = round($subtotal * $taxRate / 100, 2);

        $tripFare = max($subtotal + $tax, (float) $fareRule->minimum_fare);

        return round($tripFare + (float) $this->carriedCancellationFee($ride)->major(), 2);
    }

    /**
     * The fare rule locked on the ride at booking, falling back to the
     * current zone/global rule for rides booked before fares were locked.
     */
    private function fareRuleForRide(Ride $ride): ?FareRule
    {
        $lockedId = $ride->meta['fare']['fare_rule_id'] ?? null;
        $locked = $lockedId ? FareRule::find($lockedId) : null;

        if ($locked) {
            return $locked;
        }

        $zone = $ride->pickup_zone_id ? Zone::find($ride->pickup_zone_id) : null;

        return $this->fareCalculation->resolveRule($ride->vehicle_type_id ? (int) $ride->vehicle_type_id : null, $zone);
    }

    /**
     * @return array{source: string, distance_km: float, duration_min: int}
     */
    private function distanceBetween(float $lat1, float $lng1, float $lat2, float $lng2): array
    {
        return $this->routeEstimator->estimate($lat1, $lng1, $lat2, $lng2);
    }

    private function maps(): MapProviderInterface
    {
        return $this->integrationManager->maps();
    }

    /**
     * @return array{latitude: float, longitude: float}
     */
    private function latLng(array $point): array
    {
        return [
            'latitude' => (float) $point['latitude'],
            'longitude' => (float) $point['longitude'],
        ];
    }

    /**
     * @return array{id: int, vehicle_type_id: int, vehicle_type_name: string|null, latitude: float, longitude: float, distance_km: float, eta_min: int, rating: float}
     */
    private function privacySafeDriver(Driver $driver, float $distanceKm): array
    {
        return [
            'id' => (int) $driver->id,
            'vehicle_type_id' => (int) $driver->vehicle_type_id,
            'vehicle_type_name' => $driver->vehicleType?->name,
            'latitude' => round((float) $driver->latitude, 4),
            'longitude' => round((float) $driver->longitude, 4),
            'distance_km' => round($distanceKm, 2),
            'eta_min' => $this->routeEstimator->minutesForKm($distanceKm * $this->routeEstimator->roadFactor(), 2),
            'rating' => (float) $driver->rating,
        ];
    }

    private function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return round($earthRadius * $c, 2);
    }

    private function generateRideNumber(): string
    {
        return 'RIDE_'.date('Ymd').'_'.strtoupper(Str::random(8));
    }

    /**
     * Stable hash of the booking-defining fields. Two requests carrying the same
     * idempotency key but a different ride must be rejected rather than silently
     * returning the first ride.
     *
     * @param  array<string, mixed>  $data
     */
    private function fingerprint(array $data): string
    {
        $canonical = [
            'pickup_latitude' => $data['pickup_latitude'] ?? null,
            'pickup_longitude' => $data['pickup_longitude'] ?? null,
            'destination_latitude' => $data['destination_latitude'] ?? null,
            'destination_longitude' => $data['destination_longitude'] ?? null,
            'vehicle_type_id' => $data['vehicle_type_id'] ?? null,
            'payment_method' => $data['payment_method'] ?? null,
            'scheduled_at' => isset($data['scheduled_at']) ? (string) $data['scheduled_at'] : null,
        ];

        // Only part of the fingerprint when used, so keys of rides booked
        // without a coupon keep their original fingerprint.
        if (! empty($data['coupon_code'])) {
            $canonical['coupon_code'] = strtoupper(trim((string) $data['coupon_code']));
        }

        ksort($canonical);

        return hash('sha256', json_encode($canonical));
    }

    private function assertFingerprintMatches(Ride $existing, ?string $fingerprint): void
    {
        if ($fingerprint !== null && $existing->idempotency_fingerprint !== null
            && $existing->idempotency_fingerprint !== $fingerprint) {
            throw new \Exception('Idempotency key already used with a different payload');
        }
    }

    /**
     * What the driver is expected to take home from a ride, worked out the
     * same way trip completion books it (estimated fare less any carried
     * cancellation fee, less the ride commission). Shown on the ride offer so
     * the driver sees net earning, not the customer's gross fare.
     *
     * @return array{fare: float, commission_percentage: float, commission: float, earning: float}
     */
    public function estimatedDriverEarning(Ride $ride): array
    {
        $fare = Money::fromMajor($ride->estimated_fare ?? 0)->sub($this->carriedCancellationFee($ride));
        $fare = $fare->isNegative() ? Money::zero() : $fare;
        [$commissionRate] = $this->rideCommission($ride);
        $commission = $commissionRate > 0 ? $fare->percent((string) $commissionRate) : Money::zero();

        return [
            'fare' => (float) $fare->major(),
            'commission_percentage' => round($commissionRate, 2),
            'commission' => (float) $commission->major(),
            'earning' => (float) $fare->sub($commission)->major(),
        ];
    }

    /**
     * The ride commission percentage and where it came from, for the earning
     * / commission audit trail.
     *
     * The ride's fare rule is the one locked at booking: the pickup zone's
     * rule, else the global rule. A zone rule with an explicit commission
     * wins; otherwise the `app_settings` row (group "commission", key
     * "ride_commission") is read live so an Admin change applies to the next
     * ride immediately. A missing setting resolves to 0 (no commission),
     * never a hardcoded fallback. The rate is charged on the trip's final
     * fare (see FareCalculationService::COMMISSION_BASE).
     *
     * @return array{0: float, 1: array{commission_source: string, commission_key?: string, fare_rule_id?: int, zone_id?: int|null}}
     */
    private function rideCommission(?Ride $ride = null): array
    {
        $rule = $ride ? $this->fareRuleForRide($ride) : null;
        $effective = $this->fareCalculation->effectiveCommission($rule);

        if ($effective['source'] === 'zone_fare_rule') {
            return [$effective['percent'], [
                'commission_source' => 'zone_fare_rule',
                'fare_rule_id' => (int) $rule->id,
                'zone_id' => $this->fareCalculation->zoneForKey($rule->zone_id)?->id,
            ]];
        }

        return [$effective['percent'], ['commission_source' => 'app_settings', 'commission_key' => 'ride_commission']];
    }
}
