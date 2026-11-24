<?php

namespace App\Http\Controllers\API;

use App\Exceptions\OnlinePaymentUnavailableException;
use App\Exceptions\PaymentMethodNotAllowedException;
use App\Exceptions\RideActionException;
use App\Exceptions\ZoneServiceClosedException;
use App\Models\Driver;
use App\Models\Review;
use App\Models\Ride;
use App\Models\User;
use App\Models\VehicleType;
use App\Services\CustomerPaymentPermissionService;
use App\Services\Integration\GoLiveChecker;
use App\Services\Maps\ZoneClosureService;
use App\Services\Maps\ZoneService;
use App\Services\Ride\CustomerRidePresenter;
use App\Services\Ride\RidePaymentService;
use App\Services\Ride\SosIncidentService;
use App\Services\RideService;
use App\Services\Tracking\RideTrackingService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

class RideController extends BaseController
{
    public function __construct(
        private RideService $rideService,
        private RideTrackingService $trackingService,
    ) {}

    public function vehicleTypes()
    {
        $vehicleTypes = VehicleType::where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        return $this->success($vehicleTypes);
    }

    public function estimate(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'pickup_latitude' => 'required|numeric',
            'pickup_longitude' => 'required|numeric',
            'destination_latitude' => 'required|numeric',
            'destination_longitude' => 'required|numeric',
            'vehicle_type_id' => 'sometimes|exists:vehicle_types,id',
            'scheduled_at' => 'sometimes|date|after:now',
            'coupon_code' => 'sometimes|nullable|string|max:50',
            'payment_method' => 'sometimes|in:cash,wallet,online',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        // Ride paused by an admin in the pickup zone: show the reason and the
        // expected reopen time instead of fares that cannot be booked.
        $pickupClosure = app(ZoneClosureService::class)->activeClosure(
            app(ZoneService::class)->resolve((float) $request->input('pickup_latitude'), (float) $request->input('pickup_longitude'), ZoneService::SERVICE_RIDE),
            ZoneService::SERVICE_RIDE
        );

        if ($pickupClosure !== null) {
            return ZoneServiceClosedException::for($pickupClosure)->render();
        }

        try {
            $estimates = [];
            $couponCode = strtoupper(trim((string) $request->input('coupon_code', '')));

            $vehicleTypes = VehicleType::where('is_active', true)->get();

            // One route lookup per request, shared by every vehicle type.
            $trip = $this->rideService->routeFor($request->all());

            // A signed-in customer sees the cancellation fees they still owe,
            // which their next booking adds to the fare.
            $customer = auth('sanctum')->user();
            $outstanding = $customer ? $this->rideService->outstandingCancellationFees($customer)['total'] : Money::zero();

            foreach ($vehicleTypes as $vt) {
                try {
                    $data = $request->all();
                    $data['vehicle_type_id'] = $vt->id;
                    $estimate = $this->rideService->estimateFare($data, null, null, $trip);

                    if ($couponCode !== '') {
                        $estimate['coupon'] = $this->couponPreview($customer, $data, $trip, $couponCode, $estimate);
                    }

                    if ($outstanding->paise() > 0) {
                        $estimate['outstanding_cancellation_fee'] = (float) $outstanding->major();
                        $estimate['estimated_fare'] = (float) Money::fromMajor($estimate['estimated_fare'])->add($outstanding)->major();
                        $estimate['fare_breakdown']['cancellation_fee'] = (float) $outstanding->major();
                        $estimate['fare_breakdown']['total'] = $estimate['estimated_fare'];
                    }

                    $estimates[] = $estimate;
                } catch (\Exception $e) {
                    continue;
                }
            }

            if (empty($estimates)) {
                return $this->error('No fare estimates available for this route', null, 404);
            }

            return $this->success($estimates);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * Price a ride coupon into one vehicle type's estimate. A coupon that
     * cannot be used leaves the fare unchanged and reports why, so the
     * booking sheet can show the reason next to the code.
     *
     * @param  array<string, mixed>  $data
     * @param  array{source: string, distance_km: float, duration_min: int}  $trip
     * @param  array<string, mixed>  $estimate  the undiscounted estimate, updated in place when the coupon applies
     * @return array{code: string, applied: bool, discount: float, message: string|null}
     */
    private function couponPreview(?User $customer, array $data, array $trip, string $code, array &$estimate): array
    {
        if (! $customer) {
            return ['code' => $code, 'applied' => false, 'discount' => 0.0, 'message' => 'Sign in to use a coupon'];
        }

        $pickupZone = app(ZoneService::class)->resolve(
            (float) $data['pickup_latitude'],
            (float) $data['pickup_longitude'],
            ZoneService::SERVICE_RIDE
        );

        try {
            $quote = $this->rideService->quoteWithCoupon($customer, $data, $pickupZone, $trip, $code);
        } catch (\RuntimeException $e) {
            return ['code' => $code, 'applied' => false, 'discount' => 0.0, 'message' => $e->getMessage()];
        }

        $estimate = array_merge($estimate, Arr::except($quote['estimate'], ['vehicle_type']));

        return ['code' => $quote['coupon']->code, 'applied' => true, 'discount' => (float) $quote['discount']->major(), 'message' => null];
    }

    public function index(Request $request)
    {
        $rides = Ride::where('user_id', $request->user()->id)
            ->latest()
            ->paginate($request->get('per_page', 15));

        return $this->success($rides->through(fn (Ride $ride) => $this->customerRide($ride)));
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'pickup_latitude' => 'required|numeric|between:-90,90',
            'pickup_longitude' => 'required|numeric|between:-180,180',
            'destination_latitude' => 'required|numeric|between:-90,90',
            'destination_longitude' => 'required|numeric|between:-180,180',
            'vehicle_type_id' => 'required|exists:vehicle_types,id',
            'pickup_address' => 'sometimes|string|max:255',
            'destination_address' => 'sometimes|string|max:255',
            'payment_method' => 'sometimes|in:cash,wallet,online',
            'scheduled_at' => 'sometimes|date|after:now',
            'idempotency_key' => 'sometimes|string|max:120',
            'coupon_code' => 'sometimes|nullable|string|max:50',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        if ($request->input('payment_method') === 'online' && ! app(GoLiveChecker::class)->onlinePaymentsAvailable()) {
            $unavailable = new OnlinePaymentUnavailableException;

            return $this->error($unavailable->getMessage(), OnlinePaymentUnavailableException::errors(), 422);
        }

        // Per-customer payment permissions. A booking without a method is a
        // cash ride (RideService::createRide's default).
        try {
            app(CustomerPaymentPermissionService::class)
                ->assertAllowed($request->user(), $request->input('payment_method', Ride::PAYMENT_METHOD_CASH));
        } catch (PaymentMethodNotAllowedException $e) {
            return $this->error($e->getMessage(), $e->errors(), 422);
        }

        try {
            $ride = $this->rideService->createRide($request->user(), $request->all());

            return $this->success($this->customerRide($ride), 'Ride requested', 201);
        } catch (RideActionException $e) {
            return $this->error($e->getMessage(), null, $e->status());
        } catch (ZoneServiceClosedException $e) {
            return $e->render();
        } catch (\Exception $e) {
            return $this->error($this->safeMessage($e), null, 400);
        }
    }

    public function show(Request $request, $id)
    {
        $ride = Ride::where('user_id', $request->user()->id)
            ->with(['driver.user', 'driver.vehicleType', 'vehicleType', 'statusHistory'])
            ->find($id);

        if (! $ride) {
            return $this->error('Ride not found', null, 404);
        }

        $this->rideService->ensureSearching($ride);

        return $this->success($this->customerRide($ride->fresh(['driver.user', 'driver.vehicleType', 'vehicleType', 'statusHistory'])));
    }

    /**
     * The customer's view of their own ride: includes the trip OTP, and the
     * driver only as a minimal, KYC-free projection.
     *
     * @return array<string, mixed>
     */
    private function customerRide(Ride $ride): array
    {
        return app(CustomerRidePresenter::class)->present($ride);
    }

    /**
     * Privacy-safe list of eligible drivers near the requested pickup,
     * refined by vehicle type so the booking sheet can show live availability
     * and pickup ETA before the customer books.
     */
    public function nearbyDrivers(Request $request)
    {
        $validator = Validator::make($request->all() + $request->query(), [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'vehicle_type_id' => 'sometimes|exists:vehicle_types,id',
            'radius_km' => 'sometimes|numeric|min:0.5|max:10',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $drivers = $this->rideService->nearbyDrivers(
                (float) $request->latitude,
                (float) $request->longitude,
                $request->filled('vehicle_type_id') ? (int) $request->vehicle_type_id : null,
                $request->filled('radius_km') ? (float) $request->radius_km : null,
            );

            return $this->success($drivers);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * Route between pickup and destination. Returns routed distance, duration
     * and an encoded polyline when a real maps provider is active; otherwise a
     * straight-line (haversine) estimate with no polyline.
     */
    public function route(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'pickup_latitude' => 'required|numeric|between:-90,90',
            'pickup_longitude' => 'required|numeric|between:-180,180',
            'destination_latitude' => 'required|numeric|between:-90,90',
            'destination_longitude' => 'required|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $route = $this->rideService->directionsForRoute([
                'latitude' => (float) $request->pickup_latitude,
                'longitude' => (float) $request->pickup_longitude,
            ], [
                'latitude' => (float) $request->destination_latitude,
                'longitude' => (float) $request->destination_longitude,
            ]);

            return $this->success($route);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function cancel(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'sometimes|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $ride = Ride::where('user_id', $request->user()->id)->find($id);

            if (! $ride) {
                return $this->error('Ride not found', null, 404);
            }

            $ride = $this->rideService->cancelRide($ride, $request->user(), $request->reason ?? null);

            return $this->success($this->customerRide($ride), 'Ride cancelled');
        } catch (RideActionException $e) {
            return $this->error($e->getMessage(), null, $e->status());
        } catch (\Exception $e) {
            return $this->error($this->safeMessage($e), null, 400);
        }
    }

    /**
     * Pay what is still due on a completed ride from the customer wallet.
     * Online payment of the same amount goes through POST /payments/initiate
     * (payable_type=ride), which charges exactly the amount due. A replay
     * after the ride is paid debits nothing.
     */
    public function pay(Request $request, $id, RidePaymentService $ridePayments)
    {
        $validator = Validator::make($request->all(), [
            'payment_method' => 'required|in:wallet',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $ride = Ride::where('user_id', $request->user()->id)->find($id);

        if (! $ride) {
            return $this->error('Ride not found', null, 404);
        }

        try {
            $result = $ridePayments->payDueFromWallet($ride, $request->user());
        } catch (RideActionException $e) {
            return $this->error($e->getMessage(), null, $e->status());
        }

        return $this->success([
            'ride' => $this->customerRide($result['ride']->load(['driver.user', 'driver.vehicleType', 'vehicleType'])),
            'amount' => $result['amount'],
            'already_paid' => $result['already_paid'],
        ], $result['already_paid'] ? 'Ride is already paid' : 'Ride paid from wallet');
    }

    public function rate(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'rating' => 'required|numeric|min:1|max:5',
            'comment' => 'sometimes|string|max:1000',
            'tip_amount' => 'sometimes|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $ride = Ride::where('user_id', $request->user()->id)->find($id);

            if (! $ride) {
                return $this->error('Ride not found', null, 404);
            }

            if ($ride->status !== 'COMPLETED') {
                return $this->error('Can only rate completed rides', null, 400);
            }

            $existingReview = Review::where('user_id', $request->user()->id)
                ->where('order_id', $ride->id)
                ->first();

            if ($existingReview) {
                return $this->error('Already rated this ride', null, 400);
            }

            $review = Review::create([
                'user_id' => $request->user()->id,
                'reviewable_type' => Driver::class,
                'reviewable_id' => $ride->driver_id,
                'order_id' => $ride->id,
                'rating' => $request->rating,
                'comment' => $request->comment,
                'status' => 'approved',
            ]);

            if ($ride->driver) {
                $driverReviews = Review::where('reviewable_type', Driver::class)
                    ->where('reviewable_id', $ride->driver_id)
                    ->where('status', 'approved');

                $avgRating = $driverReviews->avg('rating');
                $reviewCount = $driverReviews->count();

                $ride->driver->update([
                    'rating' => round($avgRating, 2),
                    'rating_count' => $reviewCount,
                ]);
            }

            return $this->success($review, 'Rating submitted', 201);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * Privacy-safe live tracking snapshot for a ride (customer, assigned
     * driver or admin only).
     */
    public function tracking(Request $request, $id)
    {
        $ride = Ride::with(['driver.user', 'driver.vehicleType', 'vehicleType'])->find($id);

        if (! $ride) {
            return $this->error('Ride not found', null, 404);
        }

        if (! $this->trackingService->canTrack($request->user(), $ride)) {
            return $this->error('Forbidden', null, 403);
        }

        return $this->success($this->trackingService->payload($ride));
    }

    /**
     * Records an SOS incident for the support team. This does not contact
     * emergency services, so the response says exactly that.
     */
    public function sos(Request $request, $id, SosIncidentService $sosIncidents)
    {
        $validator = Validator::make($request->all(), [
            'latitude' => 'sometimes|nullable|numeric|between:-90,90',
            'longitude' => 'sometimes|nullable|numeric|between:-180,180',
            'message' => 'sometimes|nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $ride = Ride::where('user_id', $request->user()->id)->find($id);

        if (! $ride) {
            return $this->error('Ride not found', null, 404);
        }

        if (! in_array($ride->status, SosIncidentService::ACTIVE_RIDE_STATUSES, true)) {
            return $this->error('SOS is only available for active rides', null, 400);
        }

        $result = $sosIncidents->raise($ride, $request->user(), $validator->validated());
        $incident = $result['incident'];

        return $this->success(
            [
                'sos_incident_id' => $incident->id,
                'status' => $incident->status,
                'emergency_number' => '112',
            ],
            'SOS recorded. Our support team has been alerted. If you are in danger, call 112 for emergency services.',
            $result['created'] ? 201 : 200,
        );
    }
}
