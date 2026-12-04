<?php

namespace App\Http\Controllers\API;

use App\Exceptions\OnlinePaymentUnavailableException;
use App\Exceptions\PartnerWalletBalanceException;
use App\Exceptions\RideActionException;
use App\Exceptions\VehicleRegistrationConflictException;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\PartnerShiftBooking;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\VehicleDocument;
use App\Models\WalletTransaction;
use App\Observers\Realtime\LocationRealtimeObserver;
use App\Services\DriverVehicleService;
use App\Services\Integration\IntegrationConfigResolver;
use App\Services\KycDocumentService;
use App\Services\Maps\ZoneService;
use App\Services\PartnerPersonalDetailsService;
use App\Services\PartnerShiftService;
use App\Services\PaymentService;
use App\Services\Ride\RideDispatchService;
use App\Services\RideService;
use App\Services\SettlementService;
use App\Services\Tracking\CustomerLiveLocationService;
use App\Services\Tracking\LiveEtaService;
use App\Services\WalletService;
use App\Services\WithdrawalService;
use App\Support\BankDetails;
use App\Support\CashFloatPolicy;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class DriverController extends BaseController
{
    public function __construct(
        private RideService $rideService,
        private RideDispatchService $dispatch,
        private ZoneService $zoneService,
    ) {}

    public function profile(Request $request)
    {
        $driver = Driver::where('user_id', $request->user()->id)
            ->with([
                'vehicleType',
                'vehicles',
                'vehicleDocuments' => fn ($query) => $query->select('id', 'driver_id', 'vehicle_id', 'type', 'filename', 'status', 'created_at')->latest(),
            ])
            ->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        $driver->setAttribute('profile_photo_url', app(PartnerPersonalDetailsService::class)->photoUrl($driver, $request->user()));

        return $this->success($driver->revealSensitive());
    }

    public function updateProfile(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'vehicle_type_id' => 'sometimes|exists:vehicle_types,id',
            'vehicle_number' => 'sometimes|string|max:20',
            'vehicle_model' => 'sometimes|string|max:100',
            'vehicle_color' => 'sometimes|string|max:50',
            'license_number' => 'sometimes|string|max:50',
            'license_expiry' => 'sometimes|date|after:today',
            'aadhar_number' => 'sometimes|string|max:20',
            'pan_number' => 'sometimes|string|max:20',
            // Home address shown to admins (personal details); never to customers.
            'address' => 'sometimes|nullable|string|max:500',
            'city' => 'sometimes|nullable|string|max:100',
            'state' => 'sometimes|nullable|string|max:100',
            'pincode' => ['sometimes', 'nullable', 'string', 'regex:/^[1-9][0-9]{5}$/'],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            $vehicles = app(DriverVehicleService::class);
            $data = $validator->validated();

            if (array_key_exists('vehicle_number', $data) && $vehicles->registrationTakenByAnotherDriver($driver, $data['vehicle_number'])) {
                return $this->error('Validation failed', ['vehicle_number' => ['This vehicle number is already registered to another driver.']], 422);
            }

            // A vehicle category change decides which rides (and fares) the
            // driver is offered, so it is never self-approved: an approved
            // driver goes offline and back to admin review.
            $vehicleTypeChanged = array_key_exists('vehicle_type_id', $data)
                && (int) $data['vehicle_type_id'] !== (int) $driver->vehicle_type_id;

            if ($vehicleTypeChanged && ($driver->is_busy || Ride::where('driver_id', $driver->id)->whereIn('status', RideService::DRIVER_ACTIVE_STATUSES)->exists())) {
                return $this->error('Finish your current ride before changing your vehicle type.', ['vehicle_type_id' => ['Finish your current ride before changing your vehicle type.']], 409);
            }

            $sentForReview = $vehicleTypeChanged && ! in_array($driver->status, ['pending', 'rejected', 'suspended'], true);

            if ($sentForReview) {
                $data['status'] = 'pending';
                $data['is_online'] = false;
            }

            DB::transaction(function () use ($driver, $data, $vehicles) {
                $driver->update($data);
                $vehicles->syncFromDriver($driver, failOnConflict: true);
            });

            return $this->success(
                $driver->fresh(['vehicleType', 'vehicles'])->revealSensitive(),
                $sentForReview ? 'Vehicle type changed. Your profile is back under review.' : 'Profile updated'
            );
        } catch (VehicleRegistrationConflictException $e) {
            return $this->error('Validation failed', ['vehicle_number' => [$e->getMessage()]], 422);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function uploadDocuments(Request $request)
    {
        $kycDocuments = app(KycDocumentService::class);
        $validator = Validator::make($request->all(), $kycDocuments->uploadRules(['license', 'insurance', 'rc', 'profile_photo', 'aadhar']));
        $kycDocuments->rejectNonImagePublicDocuments($validator);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            // Documents always belong to the driver and are linked to the
            // driver's vehicle when one is registered (created from the
            // profile's vehicle fields if it does not exist yet). Resolved
            // before any KYC file is written so a failed insert never leaves
            // orphaned files on disk.
            $vehicle = app(DriverVehicleService::class)->syncFromDriver($driver);

            $storedFiles = [];

            try {
                $uploadedDocs = DB::transaction(function () use ($request, $kycDocuments, $driver, $vehicle, &$storedFiles) {
                    $records = [];

                    foreach ($request->documents as $doc) {
                        $stored = $kycDocuments->store($doc['file'], $doc['type'], 'driver-documents');
                        $storedFiles[] = $stored;
                        $records[] = VehicleDocument::create([
                            'driver_id' => $driver->id,
                            'vehicle_id' => $vehicle?->id,
                            'type' => $doc['type'],
                            'file_path' => $stored['path'],
                            'filename' => $doc['file']->getClientOriginalName(),
                            'status' => 'pending',
                        ]);
                    }

                    return $records;
                });
            } catch (\Throwable $e) {
                foreach ($storedFiles as $stored) {
                    if (is_string($stored['path'] ?? null)) {
                        Storage::disk($stored['disk'])->delete($stored['path']);
                    }
                }

                throw $e;
            }

            return $this->success($uploadedDocs, 'Documents uploaded', 201);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function updateBank(Request $request)
    {
        $request->merge(BankDetails::normalize($request->only(['bank_account_name', 'bank_account_number', 'bank_ifsc'])));

        $validator = Validator::make($request->all(), BankDetails::rules(), BankDetails::messages());

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            $driver->update($validator->validated());

            return $this->success($driver->fresh()->revealSensitive(), 'Bank details updated');
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function toggleAvailability(Request $request)
    {
        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            // Optional explicit target ({online: false}) makes the call
            // idempotent, so a client can safely force "offline" (e.g. before
            // a role switch) without risking a toggle back online.
            $validator = Validator::make($request->all(), ['online' => 'sometimes|boolean']);

            if ($validator->fails()) {
                return $this->error('Validation failed', $validator->errors(), 422);
            }

            $requested = $request->has('online') ? $request->boolean('online') : null;

            if ($requested !== false && in_array($driver->status, ['pending', 'rejected', 'suspended'])) {
                return $this->error(
                    'Your application is '.$driver->status.'. You can go online only after it is approved.',
                    null,
                    422
                );
            }

            // Lock the driver row so the toggle serialises with acceptOffer
            // (which locks the same row): a driver can never end up offline
            // while assigned, and cannot go offline in the middle of a trip.
            $goingOnline = DB::transaction(function () use ($driver, $requested): bool {
                $locked = Driver::query()->lockForUpdate()->find($driver->id);
                $goingOnline = $requested ?? ! $locked->is_online;

                if ($requested !== null && $goingOnline === (bool) $locked->is_online) {
                    return $goingOnline;
                }

                if (! $goingOnline) {
                    $hasActiveRide = Ride::where('driver_id', $locked->id)
                        ->whereIn('status', RideService::DRIVER_ACTIVE_STATUSES)
                        ->exists();

                    if ($hasActiveRide) {
                        throw new RideActionException('Finish or release your current ride before going offline.', 409);
                    }

                    // R4-9b: block self-offline during a booked, in-window
                    // shift unless admin has approved the request.
                    if (! app(PartnerShiftService::class)->canGoOffline($locked, PartnerShiftBooking::PARTY_DRIVER)) {
                        throw new RideActionException('offline_requires_admin_approval', 403);
                    }
                }

                $locked->update(['is_online' => $goingOnline]);

                return $goingOnline;
            });

            // An offline driver must not keep holding offers: withdraw them so
            // each ride is offered to the next candidate right away.
            if (! $goingOnline) {
                $this->dispatch->withdrawDriverOffers($driver);
            }

            return $this->success([
                'is_online' => $driver->fresh()->is_online,
            ], 'Availability updated');
        } catch (RideActionException $e) {
            return $this->error($e->getMessage(), null, $e->status());
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function updateLocation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'heading' => 'sometimes|numeric|between:0,360',
            'speed' => 'sometimes|numeric|between:0,180',
            'accuracy' => 'sometimes|numeric|between:0,5000',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            // Location is accepted only while the driver is online or still on
            // an active ride; an offline, idle driver's fixes are refused so
            // they are neither stored nor broadcast (same rule as partners).
            if (! $driver->is_online && ! Ride::query()
                ->where('driver_id', $driver->id)
                ->whereIn('status', RideService::DRIVER_ACTIVE_STATUSES)
                ->exists()) {
                return $this->error('Go online to share your location', null, 409);
            }

            // Server-side floor on the update rate: a fix arriving sooner than
            // ride.location_min_interval_seconds after the last stored one is
            // acknowledged but ignored. The conditional update keeps this
            // correct when requests race.
            $minInterval = max(0, (int) config('ride.location_min_interval_seconds', 3));
            $now = now();
            $threshold = $now->copy()->subSeconds($minInterval);

            if ($driver->last_location_at !== null && $driver->last_location_at->gt($threshold)) {
                return $this->success(['accepted' => false], 'Location update ignored: too frequent');
            }

            $attributes = [
                'latitude' => $request->latitude,
                'longitude' => $request->longitude,
                'heading' => $request->filled('heading') ? (float) $request->heading : null,
                'speed' => $request->filled('speed') ? (float) $request->speed : null,
                'accuracy' => $request->filled('accuracy') ? (float) $request->accuracy : null,
                'current_zone_id' => $this->zoneService->resolve(
                    (float) $request->latitude,
                    (float) $request->longitude,
                    'ride'
                )?->id,
                'last_location_at' => $now,
                'updated_at' => $now,
            ];

            $accepted = Driver::whereKey($driver->id)
                ->where(function ($query) use ($threshold) {
                    $query->whereNull('last_location_at')
                        ->orWhere('last_location_at', '<=', $threshold);
                })
                ->update($attributes) > 0;

            if (! $accepted) {
                return $this->success(['accepted' => false], 'Location update ignored: too frequent');
            }

            // The conditional query-builder update above does not fire model
            // events, so hand the fresh position to the realtime observer
            // directly; otherwise the customer never receives 'location' on
            // ride.{id} and only sees the driver move via polling.
            $driver->forceFill($attributes);
            $driver->syncChanges();
            app(LocationRealtimeObserver::class)->updated($driver);

            return $this->success(['accepted' => true], 'Location updated');
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function incomingRequests(Request $request)
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        $this->dispatch->refreshOffersForDriver($driver);

        $requests = RideRequest::where('driver_id', $driver->id)
            ->where('status', RideRequest::STATUS_PENDING)
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->with(['ride' => fn ($q) => $q->with('vehicleType')])
            ->latest()
            ->get();

        // Net earning (after commission) so the offer is not judged on the gross fare.
        $requests->each(function (RideRequest $rideRequest): void {
            if ($rideRequest->ride) {
                $rideRequest->setAttribute('estimated_earning', $this->rideService->estimatedDriverEarning($rideRequest->ride));
            }
        });

        return $this->success($requests);
    }

    public function acceptRequest(Request $request, $rideRequestId)
    {
        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            $ride = $this->rideService->acceptOffer((int) $rideRequestId, $driver, $request->user()->id);

            return $this->success($ride, 'Request accepted');
        } catch (RideActionException $e) {
            return $this->error($e->getMessage(), null, $e->status());
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function rejectRequest(Request $request, $rideRequestId)
    {
        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            $rideRequest = RideRequest::where('id', $rideRequestId)
                ->where('driver_id', $driver->id)
                ->where('status', 'pending')
                ->first();

            if (! $rideRequest) {
                return $this->error('Request not found', null, 404);
            }

            $rideRequest->update([
                'status' => 'rejected',
                'responded_at' => now(),
            ]);

            $driver->increment('rejected_rides');

            // Hand the ride to the next queued candidate right away instead of
            // waiting for the rides:dispatch-requeue scheduler.
            $ride = Ride::find($rideRequest->ride_id);

            if ($ride) {
                $this->dispatch->promoteNextIfNeeded($ride);
            }

            return $this->success(null, 'Request rejected');
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function activeTrip(Request $request)
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        $ride = Ride::with('user', 'vehicleType')
            ->where('driver_id', $driver->id)
            ->whereNotIn('status', [Ride::STATUS_COMPLETED, Ride::STATUS_CANCELLED])
            ->latest()
            ->first();

        if ($ride) {
            $ride->setAttribute('payment', $this->rideService->paymentState($ride));

            // The same server ETA the customer's tracking screen shows.
            $ride->setRelation('driver', $driver);
            $ride->setAttribute('live_eta', app(LiveEtaService::class)->forRide($ride));
            $ride->unsetRelation('driver');

            // The rider's own live position, only when they agreed to share it
            // with their driver and it is fresh; null otherwise, so the app
            // falls back to the pickup point.
            $ride->setAttribute(
                'customer_live_location',
                app(CustomerLiveLocationService::class)->forDriver($ride, $driver)
            );
        }

        return $this->success($ride, $ride ? 'Active trip' : 'No active trip');
    }

    public function updateTripStatus(Request $request, $rideId)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:arriving,arrived,in_progress,completed,cancelled',
            'reason' => 'required_if:status,cancelled|string|max:255',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            $ride = Ride::where('id', $rideId)
                ->where('driver_id', $driver->id)
                ->first();

            if (! $ride) {
                return $this->error('Ride not found', null, 404);
            }

            if ($request->status === 'cancelled') {
                $ride = $this->rideService->releaseAssignment($ride, $driver, $request->reason);

                return $this->success($ride, 'Assignment released. Searching for a new driver.');
            }

            if ($request->status === 'completed') {
                $ride = $this->rideService->completeRide($ride, $driver);

                return $this->success($ride->fresh('vehicleType'), 'Ride completed');
            }

            if ($request->status === 'in_progress') {
                // The trip only starts through the customer's OTP
                // (verify-customer-otp); a bare status change cannot start it.
                if ($ride->status === Ride::STATUS_IN_PROGRESS) {
                    return $this->success($ride->fresh('vehicleType'), 'Status updated');
                }

                return $this->error('Ride start OTP must be verified before starting the trip', null, 422);
            }

            $ride = $this->rideService->advanceToPickup($ride, $driver, $request->status, $request->user()->id);

            return $this->success($ride, 'Status updated');
        } catch (RideActionException $e) {
            return $this->error($e->getMessage(), null, $e->status());
        } catch (\Exception $e) {
            return $this->error($this->safeMessage($e), null, 400);
        }
    }

    public function verifyCustomerOtp(Request $request, $rideId)
    {
        $validator = Validator::make($request->all(), [
            'otp' => 'required|digits:6',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            $ride = Ride::where('id', $rideId)
                ->where('driver_id', $driver->id)
                ->first();

            if (! $ride) {
                return $this->error('Ride not found', null, 404);
            }

            // Refuse before comparing codes: a cancelled, completed or
            // already-started ride can never be (re)started with its OTP.
            $this->rideService->assertTripStartable($ride);

            $failureKey = 'ride-otp-failures:'.$ride->id;

            $started = $this->rideService->startTripWithOtp($ride, $driver, (string) $request->otp, $request->user()->id);

            if (! $started) {
                RateLimiter::hit($failureKey, 3600);

                // Too many wrong guesses: rotate the code so earlier guesses are
                // worthless and the customer reads out the new one from their app.
                if (RateLimiter::attempts($failureKey) >= (int) config('auth.otp.throttle.ride_verify.max_failures', 5)) {
                    $ride->update(['otp' => (string) random_int(100000, 999999)]);
                    RateLimiter::clear($failureKey);

                    return $this->error('Too many incorrect OTP attempts. Ask the customer for the new OTP shown in their app.', null, 429);
                }

                return $this->error('Invalid OTP', null, 400);
            }

            RateLimiter::clear($failureKey);

            return $this->success($started, 'OTP verified');
        } catch (RideActionException $e) {
            return $this->error($e->getMessage(), null, $e->status());
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function earnings(Request $request)
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        $earnings = DriverEarning::where('driver_id', $driver->id);

        $todayEarnings = (clone $earnings)
            ->whereDate('created_at', today())
            ->sum('earning_amount');

        $weekEarnings = (clone $earnings)
            ->where('created_at', '>=', now()->startOfWeek())
            ->sum('earning_amount');

        $monthEarnings = (clone $earnings)
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('earning_amount');

        $totalEarnings = (clone $earnings)->sum('earning_amount');

        return $this->success([
            'today' => round($todayEarnings, 2),
            'this_week' => round($weekEarnings, 2),
            'this_month' => round($monthEarnings, 2),
            'total' => round($totalEarnings, 2),
            'total_trips' => $driver->total_trips,
            'payout' => $this->payoutOverview($request, 'driver'),
        ]);
    }

    /**
     * Wallet figures for the payout panel.
     *
     * Read through the withdrawal service so the ceiling shown to the rider is the
     * exact one `requestDriverWithdrawal` enforces, floor included. Nothing here
     * is trusted by the payout path; it exists so the UI never offers an amount
     * the server will refuse.
     *
     * @return array{wallet_balance: float, minimum_wallet_balance: float, available_withdrawable_amount: float}
     */
    private function payoutOverview(Request $request, string $walletType): array
    {
        $withdrawalService = app(WithdrawalService::class);

        return [
            'wallet_balance' => (float) app(WalletService::class)->available($request->user(), $walletType)->major(),
            'minimum_wallet_balance' => (float) $withdrawalService->partnerMinimumWalletBalance()->major(),
            'cash_payable' => CashFloatPolicy::payableFor(app(WalletService::class)->ensureWallet($request->user(), $walletType)->balance),
            'cash_payable_limit' => (float) CashFloatPolicy::negativeBalanceLimit()->major(),
            'available_withdrawable_amount' => (float) $withdrawalService->partnerMaximumPayout($request->user(), $walletType)->major(),
        ] + $this->settledTotals($request, $walletType);
    }

    /**
     * Settled totals for the payout panel: money actually transferred (payouts
     * marked paid), what is still awaiting transfer, and the last transfer's
     * bank reference.
     *
     * @return array{total_settled: float, pending_payouts: float, last_settled_at: string|null, last_settled_amount: float|null, last_utr: string|null}
     */
    private function settledTotals(Request $request, string $partyType): array
    {
        $subject = $partyType === 'driver'
            ? Driver::where('user_id', $request->user()->id)->first(['id'])
            : DeliveryPartner::where('user_id', $request->user()->id)->first(['id']);

        if (! $subject) {
            return ['total_settled' => 0.0, 'pending_payouts' => 0.0, 'last_settled_at' => null, 'last_settled_amount' => null, 'last_utr' => null];
        }

        $summary = app(SettlementService::class)->summary($partyType, $subject->id);

        return [
            'total_settled' => $summary['total_settled'],
            'pending_payouts' => $summary['pending_payouts'],
            'last_settled_at' => $summary['last_settled_at'],
            'last_settled_amount' => $summary['last_settled_amount'],
            'last_utr' => $summary['last_utr'],
        ];
    }

    public function withdrawals(Request $request)
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        $withdrawals = Payout::where('driver_id', $driver->id)
            ->with('linkedSettlements:settlements.id,settlements.settlement_number,settlements.period_start,settlements.period_end,settlements.status')
            ->latest()
            ->paginate($request->get('per_page', 15));

        return $this->success($withdrawals);
    }

    public function wallet(Request $request)
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        $walletService = app(WalletService::class);
        $walletService->reconcileFinalizedEarnings($request->user());

        $wallet = $walletService->ensureWallet($request->user(), 'driver');

        return $this->success([
            'wallet_type' => $wallet->wallet_type,
            'currency' => $wallet->currency,
            'balance' => (float) $wallet->balance,
            'pending_balance' => (float) $wallet->pending_balance,
            'available_balance' => (float) $walletService->available($request->user(), 'driver')->major(),
            'total_earned' => (float) $walletService->totalEarned($request->user(), 'driver')->major(),
            'cash_payable' => CashFloatPolicy::payableFor($wallet->balance),
            'cash_float_required' => CashFloatPolicy::floatRequired(),
            'total_credited' => (float) $wallet->total_credited,
            'total_debited' => (float) $wallet->total_debited,
            'status' => $wallet->status,
        ]);
    }

    public function walletTransactions(Request $request)
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'service' => 'sometimes|string|max:30',
            'direction' => 'sometimes|in:credit,debit',
            'type' => 'sometimes|string|max:30',
            'from' => 'sometimes|date',
            'to' => 'sometimes|date',
            'per_page' => 'sometimes|integer|min:1|max:50',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $walletService = app(WalletService::class);
        $walletService->reconcileFinalizedEarnings($request->user());

        $transactions = $walletService->getTransactions(
            $request->user(),
            'driver',
            $validator->validated(),
            $request->integer('per_page', 15)
        );

        return $this->success($transactions->through(fn (WalletTransaction $transaction) => $this->walletTransactionEntry($transaction)));
    }

    private function walletTransactionEntry(WalletTransaction $transaction): array
    {
        return [
            'transaction_id' => $transaction->transaction_id,
            'type' => $transaction->type,
            'service' => $transaction->service,
            'direction' => $transaction->direction,
            'amount' => (float) $transaction->amount,
            'balance_before' => (float) $transaction->balance_before,
            'balance_after' => (float) $transaction->balance_after,
            'currency' => $transaction->currency,
            'status' => $transaction->status,
            'reference' => $transaction->reference_type ? $transaction->reference_id : null,
            'description' => $transaction->description,
            'created_at' => $transaction->created_at?->toISOString(),
        ];
    }

    public function confirmCashCollection(Request $request, $rideId)
    {
        $validator = Validator::make($request->all(), [
            'method' => 'required|in:cash',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            $ride = Ride::where('driver_id', $driver->id)->find($rideId);

            if (! $ride) {
                return $this->error('Ride not found', null, 404);
            }

            $result = $this->rideService->confirmCashCollection($ride, $driver);

            return $this->success([
                'ride' => $result['ride'],
                'payment' => $result['payment'],
            ], 'Cash collected — settle the amount in your wallet');
        } catch (\Exception $e) {
            return $this->error($this->safeMessage($e), null, 400);
        }
    }

    public function settleCash(Request $request, $rideId)
    {
        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            $ride = Ride::where('driver_id', $driver->id)->find($rideId);

            if (! $ride) {
                return $this->error('Ride not found', null, 404);
            }

            $result = $this->rideService->settleCashCollection($ride, $driver);

            return $this->success([
                'ride' => $result['ride'],
                'payment' => $result['payment'],
                'settled' => $result['settled'],
            ], $result['settled'] ? 'Cash settlement complete' : 'Wallet balance is short of the settlement amount');
        } catch (\Exception $e) {
            return $this->error($this->safeMessage($e), null, 400);
        }
    }

    public function walletTopup(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|gt:0',
            'payment_method' => 'required|in:upi,card,net_banking,wallet',
            'idempotency_key' => 'sometimes|string|max:120',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            $payment = app(PaymentService::class)->initiateWalletTopup(
                $request->user(),
                Money::fromMajor($request->input('amount')),
                $request->input('payment_method'),
                $request->input('idempotency_key'),
                'driver'
            );

            return $this->success($this->walletCheckoutPayload($payment), 'Top-up initiated', 201);
        } catch (OnlinePaymentUnavailableException $e) {
            return $this->error($e->getMessage(), OnlinePaymentUnavailableException::errors(), 422);
        } catch (\Throwable $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }
    }

    public function verifyWalletTopup(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'payment_number' => 'required|string',
            'provider_payment_id' => 'required|string',
            'provider_order_id' => 'required|string',
            'signature' => 'required|string',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $result = app(PaymentService::class)->verifyPayment(
                $request->user(),
                $request->input('payment_number'),
                $request->input('provider_order_id'),
                $request->input('provider_payment_id'),
                $request->input('signature'),
                $request->ip(),
                $request->userAgent()
            );

            $walletService = app(WalletService::class);
            $wallet = $walletService->ensureWallet($request->user(), 'driver');

            return $this->success([
                'status' => $result['status'],
                'already_processed' => $result['already_processed'] ?? false,
                'payment_number' => $result['payment']->payment_number,
                'wallet' => [
                    'wallet_type' => $wallet->wallet_type,
                    'currency' => $wallet->currency,
                    'balance' => (float) $wallet->balance,
                    'pending_balance' => (float) $wallet->pending_balance,
                    'available_balance' => (float) $walletService->available($request->user(), 'driver')->major(),
                    'total_earned' => (float) $walletService->totalEarned($request->user(), 'driver')->major(),
                    'total_credited' => (float) $wallet->total_credited,
                    'total_debited' => (float) $wallet->total_debited,
                    'status' => $wallet->status,
                ],
            ], 'Wallet credited');
        } catch (OnlinePaymentUnavailableException $e) {
            return $this->error($e->getMessage(), OnlinePaymentUnavailableException::errors(), 422);
        } catch (\Throwable $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }
    }

    private function walletCheckoutPayload(Payment $payment): array
    {
        $gateway = app(PaymentService::class)->gateway();
        $isMock = str_contains(get_class($gateway), 'MockPaymentProvider');

        return [
            'payment_number' => $payment->payment_number,
            'provider_order_id' => $payment->provider_order_id,
            'amount_paise' => (int) $payment->amount_paise,
            'amount' => (float) $payment->amount,
            'currency' => $payment->currency ?: 'INR',
            'method' => $payment->method,
            'key_id' => $isMock ? 'mock' : (app(IntegrationConfigResolver::class)->credentials('payments')['key_id'] ?? null),
            'mock' => $isMock,
        ];
    }

    public function requestWithdrawal(Request $request)
    {
        $validator = Validator::make($request->all(), [
            // Positivity only. Any real threshold is the configured
            // `partner_min_wallet_balance` floor, enforced server-side, so a
            // small payout is still allowed when the balance stays above it.
            'amount' => 'required|numeric|min:0.01',
            'idempotency_key' => 'sometimes|string|max:120',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $driver = Driver::where('user_id', $request->user()->id)->first();

            if (! $driver) {
                return $this->error('Driver profile not found', null, 404);
            }

            if (! $driver->bank_account_number || ! $driver->bank_ifsc) {
                return $this->error('Please add bank details first', null, 400);
            }

            if (($bankProblem = BankDetails::problem($driver->bank_account_number, $driver->bank_ifsc)) !== null) {
                return $this->error($bankProblem, ['bank_details' => [$bankProblem]], 422);
            }

            $payout = app(WithdrawalService::class)->requestDriverWithdrawal(
                $request->user(),
                Money::fromMajor($request->input('amount')),
                $request->input('idempotency_key')
            );

            return $this->success($payout, 'Withdrawal request submitted', 201);
        } catch (PartnerWalletBalanceException $e) {
            // Surface the field so the client can attach the message to the
            // amount input rather than showing a bare toast.
            return $this->error($e->getMessage(), ['amount' => [$e->getMessage()]], 422);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }
}
