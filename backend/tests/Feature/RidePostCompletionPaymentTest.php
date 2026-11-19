<?php

namespace Tests\Feature;

use App\Infrastructure\Providers\Payments\MockPaymentProvider;
use App\Models\AppSetting;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\FareRule;
use App\Models\Payment;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Must-have #1: a ride's money is settled against its FINAL fare.
 *  - an online ride left unpaid can complete; the customer then pays the
 *    amount due from the app (Razorpay checkout or wallet);
 *  - a final fare above what was paid collects only the difference (online,
 *    wallet debit, or cash the driver collects and settles);
 *  - a final fare below what was paid is credited to the customer wallet.
 */
class RidePostCompletionPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const PICKUP = ['lat' => 26.9124, 'lng' => 75.7873];

    private const DESTINATION = ['lat' => 26.949, 'lng' => 75.8017];

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::where('key', 'cash_float_required')->update(['value' => '1']);
        Cache::flush();

        config(['integrations.mode' => 'mock']);
        config(['integrations.provider.maps' => 'google']);
        config(['integrations.credentials.maps.server_key' => null]);
        config(['integrations.credentials.maps.browser_key' => null]);
        config(['ride.offer_timeout_seconds' => 45]);
        config(['ride.max_radius_km' => 10]);
        config(['ride.max_candidates' => 8]);
        config(['ride.location_freshness_minutes' => null]);
    }

    public function test_unpaid_online_ride_completes_with_an_amount_due_the_customer_pays_online_afterwards(): void
    {
        [$user, $driver, $rideId, $ride] = $this->assignedRide('online', 'in_progress');
        $fare = (float) $ride->estimated_fare;

        $this->complete($driver, $rideId)->assertOk()->assertJsonPath('data.status', Ride::STATUS_COMPLETED);

        $completed = Ride::find($rideId);
        $this->assertSame(Ride::PAYMENT_STATUS_PENDING, $completed->payment_status);
        $this->assertSame(1, DriverEarning::where('ride_id', $rideId)->count());

        $this->getJson("/api/v1/rides/{$rideId}", $this->headers($user))
            ->assertOk()
            ->assertJsonPath('data.payment_summary.amount_due', $fare)
            ->assertJsonPath('data.payment_summary.payable_now', true);

        // Ride history carries the same "Pay now" state.
        $this->getJson('/api/v1/orders?module=rides', $this->headers($user))
            ->assertOk()
            ->assertJsonPath('data.data.0.payment_summary.payable_now', true);

        $initiate = $this->initiate($user, $rideId, 'ride:pay:'.$rideId)->assertStatus(201);
        $this->assertSame($fare, (float) $initiate->json('data.amount'));
        $this->verify($user, $initiate)->assertOk()->assertJsonPath('data.status', 'SUCCESS');

        $paid = Ride::find($rideId);
        $this->assertSame(Ride::PAYMENT_STATUS_PAID, $paid->payment_status);
        $this->assertArrayHasKey('settled_at', $paid->meta['payment_due']);

        $this->getJson("/api/v1/rides/{$rideId}", $this->headers($user))
            ->assertOk()
            ->assertJsonPath('data.payment_summary.amount_due', 0)
            ->assertJsonPath('data.payment_summary.payable_now', false);

        // Replaying the verification changes nothing; a new checkout is refused.
        $this->verify($user, $initiate)->assertOk()->assertJsonPath('data.already_processed', true);
        $this->initiate($user, $rideId, 'ride:pay:again:'.$rideId)->assertStatus(422);
        $this->assertSame(1, Payment::where('payable_type', Ride::class)->where('payable_id', $rideId)->where('status', 'SUCCESS')->count());
    }

    public function test_customer_pays_the_amount_due_from_the_wallet_exactly_once(): void
    {
        [$user, $driver, $rideId, $ride] = $this->assignedRide('online', 'in_progress');
        $fare = (float) $ride->estimated_fare;
        $this->complete($driver, $rideId)->assertOk();
        app(WalletService::class)->credit($user, 'customer', 1000, 'TOP_UP', null, null, 'Test top-up');

        $this->postJson("/api/v1/rides/{$rideId}/pay", ['payment_method' => 'wallet'], $this->headers($user))
            ->assertOk()
            ->assertJsonPath('data.already_paid', false)
            ->assertJsonPath('data.amount', $fare)
            ->assertJsonPath('data.ride.payment_summary.amount_due', 0);

        $this->assertSame(Ride::PAYMENT_STATUS_PAID, Ride::find($rideId)->payment_status);
        $this->assertEqualsWithDelta(1000 - $fare, app(WalletService::class)->getBalance($user, 'customer'), 0.001);

        $this->postJson("/api/v1/rides/{$rideId}/pay", ['payment_method' => 'wallet'], $this->headers($user))
            ->assertOk()
            ->assertJsonPath('data.already_paid', true)
            ->assertJsonPath('data.amount', 0);

        $this->assertSame(1, $this->rideWalletDebits($rideId));
        $this->assertEqualsWithDelta(1000 - $fare, app(WalletService::class)->getBalance($user, 'customer'), 0.001);
    }

    public function test_wallet_payment_of_the_amount_due_is_refused_when_the_wallet_is_short(): void
    {
        [$user, $driver, $rideId] = $this->assignedRide('online', 'in_progress');
        $this->complete($driver, $rideId)->assertOk();
        app(WalletService::class)->credit($user, 'customer', 5, 'TOP_UP', null, null, 'Test top-up');

        $this->postJson("/api/v1/rides/{$rideId}/pay", ['payment_method' => 'wallet'], $this->headers($user))
            ->assertStatus(422);

        $this->assertSame(0, $this->rideWalletDebits($rideId));
        $this->assertSame(5.0, app(WalletService::class)->getBalance($user, 'customer'));
        $this->assertSame(Ride::PAYMENT_STATUS_PENDING, Ride::find($rideId)->payment_status);
    }

    public function test_another_customer_cannot_pay_or_see_the_amount_due_on_a_ride(): void
    {
        [$user, $driver, $rideId] = $this->assignedRide('online', 'in_progress');
        $this->complete($driver, $rideId)->assertOk();

        $intruder = User::factory()->create(['user_type' => 'customer']);
        app(WalletService::class)->credit($intruder, 'customer', 1000, 'TOP_UP', null, null, 'Test top-up');

        $this->postJson("/api/v1/rides/{$rideId}/pay", ['payment_method' => 'wallet'], $this->headers($intruder))
            ->assertNotFound();
        $this->getJson("/api/v1/rides/{$rideId}", $this->headers($intruder))->assertNotFound();
        $this->initiate($intruder, $rideId, 'intruder:'.$rideId)->assertStatus(422);

        $this->assertSame(1000.0, app(WalletService::class)->getBalance($intruder, 'customer'));
        $this->assertSame(Ride::PAYMENT_STATUS_PENDING, Ride::find($rideId)->payment_status);
        $this->assertSame(0, Payment::where('payable_type', Ride::class)->where('payable_id', $rideId)->count());
    }

    public function test_paying_from_the_app_is_refused_before_completion_and_for_cancelled_rides(): void
    {
        [$user, , $rideId] = $this->assignedRide('online', 'in_progress');
        app(WalletService::class)->credit($user, 'customer', 1000, 'TOP_UP', null, null, 'Test top-up');

        $this->postJson("/api/v1/rides/{$rideId}/pay", ['payment_method' => 'wallet'], $this->headers($user))
            ->assertStatus(409);

        [$other, , $cancelledId] = $this->assignedRide('online', 'assigned');
        $this->postJson("/api/v1/rides/{$cancelledId}/cancel", [], $this->headers($other))->assertOk();
        app(WalletService::class)->credit($other, 'customer', 1000, 'TOP_UP', null, null, 'Test top-up');

        $this->postJson("/api/v1/rides/{$cancelledId}/pay", ['payment_method' => 'wallet'], $this->headers($other))
            ->assertStatus(409);
        $this->postJson("/api/v1/rides/{$rideId}/pay", ['payment_method' => 'card'], $this->headers($user))
            ->assertStatus(422);

        $this->assertSame(0, $this->rideWalletDebits($rideId) + $this->rideWalletDebits($cancelledId));
    }

    public function test_a_new_booking_waits_until_the_unpaid_completed_ride_is_paid(): void
    {
        $vt = $this->vehicleTypeWithFare();
        [$user, $driver, $rideId] = $this->assignedRide('online', 'in_progress', vt: $vt);
        $this->complete($driver, $rideId)->assertOk();

        $this->book($user, $vt, 'cash')
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, Ride::find($rideId)->ride_number));

        app(WalletService::class)->credit($user, 'customer', 1000, 'TOP_UP', null, null, 'Test top-up');
        $this->postJson("/api/v1/rides/{$rideId}/pay", ['payment_method' => 'wallet'], $this->headers($user))->assertOk();

        $this->book($user, $vt, 'cash')->assertStatus(201);
    }

    public function test_final_fare_above_a_prepaid_estimate_collects_only_the_difference_online(): void
    {
        [$user, $driver, $rideId, $ride] = $this->assignedRide('online', 'in_progress');
        $estimate = (float) $ride->estimated_fare;
        $this->payOnline($user, $rideId, 'ride:pay:'.$rideId);

        $this->setLiveRoute($rideId, 14.0, 35);
        $this->complete($driver, $rideId)->assertOk()->assertJsonPath('data.status', Ride::STATUS_COMPLETED);

        $completed = Ride::find($rideId);
        $finalFare = (float) $completed->final_fare;
        $difference = round($finalFare - $estimate, 2);
        $this->assertGreaterThan(0, $difference);
        $this->assertSame('partial_paid', $completed->payment_status);

        // The customer app keys the checkout by the amount due, so the earlier
        // (captured) checkout is never replayed for the difference.
        $initiate = $this->initiate($user, $rideId, 'ride:pay:'.$rideId.':'.(int) round($difference * 100))->assertStatus(201);
        $this->assertEqualsWithDelta($difference, (float) $initiate->json('data.amount'), 0.001);
        $this->verify($user, $initiate)->assertOk();

        $paid = Ride::find($rideId);
        $this->assertSame(Ride::PAYMENT_STATUS_PAID, $paid->payment_status);
        $this->assertEqualsWithDelta($finalFare, (float) Payment::where('payable_type', Ride::class)->where('payable_id', $rideId)->where('status', 'SUCCESS')->sum('amount'), 0.001);
        $this->assertEqualsWithDelta($finalFare, (float) DriverEarning::where('ride_id', $rideId)->value('trip_fare'), 0.001);
    }

    public function test_final_fare_above_the_estimate_is_debited_in_full_from_the_wallet(): void
    {
        [$user, $driver, $rideId, $ride] = $this->assignedRide('wallet', 'in_progress', customerBalance: 2000);
        $this->setLiveRoute($rideId, 14.0, 35);

        $this->complete($driver, $rideId)->assertOk();

        $completed = Ride::find($rideId);
        $this->assertGreaterThan((float) $ride->estimated_fare, (float) $completed->final_fare);
        $this->assertSame(Ride::PAYMENT_STATUS_PAID, $completed->payment_status);
        $this->assertSame(1, $this->rideWalletDebits($rideId));
        $this->assertEqualsWithDelta(2000 - (float) $completed->final_fare, app(WalletService::class)->getBalance($user, 'customer'), 0.001);
    }

    public function test_cash_collected_during_the_trip_is_the_final_fare(): void
    {
        [, $driver, $rideId, $ride] = $this->assignedRide('cash', 'in_progress', driverBalance: 2000);
        $this->setLiveRoute($rideId, 14.0, 35);

        $collect = $this->postJson("/api/v1/driver/rides/{$rideId}/cash-collect", ['method' => 'cash'], $this->headers($driver['user']))->assertOk();

        $collected = Ride::find($rideId);
        $this->assertGreaterThan((float) $ride->estimated_fare, (float) $collected->final_fare);
        $this->assertEqualsWithDelta((float) $collected->final_fare, (float) $collected->cash_collected_amount, 0.001);
        $this->assertEqualsWithDelta((float) $collected->final_fare, (float) $collect->json('data.payment.amount'), 0.001);

        $this->postJson("/api/v1/driver/rides/{$rideId}/cash-settle", [], $this->headers($driver['user']))->assertOk()->assertJsonPath('data.settled', true);
        $this->complete($driver, $rideId)->assertOk();
    }

    public function test_cash_difference_when_the_final_fare_exceeds_cash_collected_at_pickup(): void
    {
        [$user, $driver, $rideId, $ride] = $this->assignedRide('cash', 'driver_arrived', driverBalance: 2000);
        $estimate = (float) $ride->estimated_fare;
        $driverHeaders = $this->headers($driver['user']);

        $this->postJson("/api/v1/driver/rides/{$rideId}/cash-collect", ['method' => 'cash'], $driverHeaders)->assertOk();
        $this->postJson("/api/v1/driver/rides/{$rideId}/cash-settle", [], $driverHeaders)->assertOk()->assertJsonPath('data.settled', true);
        $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => $ride->otp], $driverHeaders)->assertOk();
        $this->setLiveRoute($rideId, 14.0, 35);

        $refused = $this->complete($driver, $rideId)->assertStatus(409);
        $stuck = Ride::find($rideId);
        $finalFare = (float) $stuck->final_fare;
        $difference = round($finalFare - $estimate, 2);
        $this->assertGreaterThan(0, $difference);
        $this->assertSame(Ride::STATUS_IN_PROGRESS, $stuck->status);
        $this->assertStringContainsString('Collect ₹'.number_format($difference, 2).' more in cash', $refused->json('message'));

        $this->getJson('/api/v1/driver/trips/active', $driverHeaders)
            ->assertOk()
            ->assertJsonPath('data.payment.amount_due', $difference);

        $this->postJson("/api/v1/driver/rides/{$rideId}/cash-collect", ['method' => 'cash'], $driverHeaders)
            ->assertOk()
            ->assertJsonPath('data.payment.amount', $difference);
        $this->assertFalse(Ride::find($rideId)->cash_settled);

        // The difference can only be collected once.
        $this->postJson("/api/v1/driver/rides/{$rideId}/cash-collect", ['method' => 'cash'], $driverHeaders)->assertOk();
        $this->assertEqualsWithDelta($finalFare, (float) Ride::find($rideId)->cash_collected_amount, 0.001);

        $this->postJson("/api/v1/driver/rides/{$rideId}/cash-settle", [], $driverHeaders)
            ->assertOk()
            ->assertJsonPath('data.settled', true)
            ->assertJsonPath('data.payment.amount', $difference);
        $this->postJson("/api/v1/driver/rides/{$rideId}/cash-settle", [], $driverHeaders)->assertOk();

        $this->complete($driver, $rideId)->assertOk()->assertJsonPath('data.status', Ride::STATUS_COMPLETED);

        $settlements = WalletTransaction::where('user_id', $driver['user']->id)->where('type', 'SETTLEMENT')->where('direction', 'debit');
        $this->assertSame(2, (clone $settlements)->count());
        $this->assertEqualsWithDelta($finalFare, (float) (clone $settlements)->sum('amount'), 0.001);
        $this->assertSame(Ride::PAYMENT_STATUS_PAID, Ride::find($rideId)->payment_status);
    }

    public function test_final_fare_below_a_prepaid_estimate_credits_the_difference_to_the_wallet_once(): void
    {
        [$user, $driver, $rideId, $ride] = $this->assignedRide('online', 'in_progress');
        $estimate = (float) $ride->estimated_fare;
        $this->payOnline($user, $rideId, 'ride:pay:'.$rideId);

        $this->setLiveRoute($rideId, 1.0, 3);
        $this->complete($driver, $rideId)->assertOk();
        $this->complete($driver, $rideId)->assertOk();

        $completed = Ride::find($rideId);
        $credit = round($estimate - (float) $completed->final_fare, 2);
        $this->assertGreaterThan(0, $credit);
        $this->assertSame(Ride::PAYMENT_STATUS_PAID, $completed->payment_status);

        $credits = WalletTransaction::where('user_id', $user->id)->where('reference_type', Ride::class)->where('reference_id', $rideId)->where('type', 'REFUND');
        $this->assertSame(1, (clone $credits)->count());
        $this->assertEqualsWithDelta($credit, (float) (clone $credits)->value('amount'), 0.001);
        $this->assertEqualsWithDelta($credit, app(WalletService::class)->getBalance($user, 'customer'), 0.001);
        $this->assertEqualsWithDelta($credit, (float) $completed->meta['fare_adjustment']['credited'], 0.001);

        $this->getJson("/api/v1/rides/{$rideId}", $this->headers($user))
            ->assertOk()
            ->assertJsonPath('data.payment_summary.amount_due', 0);
    }

    public function test_a_checkout_captured_after_a_lower_final_fare_credits_the_overpayment_once(): void
    {
        [$user, $driver, $rideId, $ride] = $this->assignedRide('online', 'in_progress');
        $estimate = (float) $ride->estimated_fare;

        // Checkout opened for the estimate during the trip, captured only
        // after the trip completed at a lower fare.
        $initiate = $this->initiate($user, $rideId, 'ride:pay:'.$rideId)->assertStatus(201);
        $this->setLiveRoute($rideId, 1.0, 3);
        $this->complete($driver, $rideId)->assertOk();

        $this->verify($user, $initiate)->assertOk();
        $this->verify($user, $initiate)->assertOk()->assertJsonPath('data.already_processed', true);

        $completed = Ride::find($rideId);
        $credit = round($estimate - (float) $completed->final_fare, 2);
        $this->assertSame(Ride::PAYMENT_STATUS_PAID, $completed->payment_status);
        $this->assertSame(1, WalletTransaction::where('reference_type', Ride::class)->where('reference_id', $rideId)->where('type', 'REFUND')->count());
        $this->assertEqualsWithDelta($credit, app(WalletService::class)->getBalance($user, 'customer'), 0.001);
    }

    public function test_cash_ride_still_cannot_complete_before_the_cash_is_collected(): void
    {
        [, $driver, $rideId] = $this->assignedRide('cash', 'in_progress', driverBalance: 500);

        $this->complete($driver, $rideId)
            ->assertStatus(400)
            ->assertJsonPath('message', 'Ride payment must be completed before the ride can be marked as completed.');

        $this->assertSame(Ride::STATUS_IN_PROGRESS, Ride::find($rideId)->status);
    }

    private function complete(array $driver, int $rideId): TestResponse
    {
        return $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'completed'], $this->headers($driver['user']));
    }

    private function initiate(User $user, int $rideId, string $key): TestResponse
    {
        return $this->postJson('/api/v1/payments/initiate', [
            'payable_type' => 'ride',
            'payable_id' => $rideId,
            'payment_method' => 'card',
            'idempotency_key' => $key,
        ], $this->headers($user));
    }

    private function verify(User $user, TestResponse $initiate): TestResponse
    {
        $providerOrderId = $initiate->json('data.provider_order_id');

        return $this->postJson('/api/v1/payments/verify', [
            'payment_number' => $initiate->json('data.payment_number'),
            'provider_order_id' => $providerOrderId,
            'provider_payment_id' => MockPaymentProvider::paymentIdForOrder($providerOrderId),
            'signature' => 'mock',
        ], $this->headers($user));
    }

    private function payOnline(User $user, int $rideId, string $key): void
    {
        $this->verify($user, $this->initiate($user, $rideId, $key)->assertStatus(201))->assertOk();
    }

    private function setLiveRoute(int $rideId, float $distanceKm, int $durationMin): void
    {
        Ride::whereKey($rideId)->first()->update([
            'route' => ['source' => 'live', 'distance_km' => $distanceKm, 'duration_min' => $durationMin],
        ]);
    }

    private function rideWalletDebits(int $rideId): int
    {
        return WalletTransaction::where('reference_type', Ride::class)
            ->where('reference_id', $rideId)
            ->where('direction', 'debit')
            ->whereIn('type', ['DEBIT', 'PURCHASE'])
            ->count();
    }

    private function book(User $user, VehicleType $vt, string $paymentMethod): TestResponse
    {
        return $this->postJson('/api/v1/rides', [
            'pickup_latitude' => self::PICKUP['lat'],
            'pickup_longitude' => self::PICKUP['lng'],
            'destination_latitude' => self::DESTINATION['lat'],
            'destination_longitude' => self::DESTINATION['lng'],
            'vehicle_type_id' => $vt->id,
            'payment_method' => $paymentMethod,
        ], $this->headers($user));
    }

    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    private function vehicleTypeWithFare(): VehicleType
    {
        $suffix = substr((string) uniqid(), -6);

        $vt = VehicleType::create([
            'name' => 'Cab Mini '.$suffix,
            'code' => 'cab_mini_'.$suffix,
            'icon' => 'vehicle-cab',
            'description' => 'Compact hatchback',
            'capacity' => 4,
            'ac' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        FareRule::create([
            'vehicle_type_id' => $vt->id,
            'base_fare' => 80,
            'per_km' => 15,
            'per_minute' => 2,
            'minimum_fare' => 80,
            'booking_fee' => 15,
            'platform_fee' => 10,
            'tax_rate' => 5,
            'surge_multiplier_max' => 2.00,
            'waiting_charge_per_min' => 2,
            'cancellation_fee' => 25,
            'driver_earn_percentage' => 75,
            'is_active' => true,
        ]);

        return $vt->fresh();
    }

    private function driverNear(VehicleType $vt): array
    {
        $user = User::factory()->create(['user_type' => 'driver']);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        $driver = Driver::create([
            'user_id' => $user->id,
            'vehicle_type_id' => $vt->id,
            'status' => 'approved',
            'vehicle_number' => 'RJ14PD'.random_int(1000, 9999),
            'vehicle_model' => 'Maruti Alto',
            'vehicle_color' => 'White',
            'license_number' => 'RJ14'.random_int(100000000, 999999999),
            'license_expiry' => now()->addYears(3),
            'is_online' => true,
            'is_busy' => false,
            'is_verified' => true,
            'latitude' => self::PICKUP['lat'],
            'longitude' => self::PICKUP['lng'],
            'last_location_at' => now(),
            'rating' => 4.5,
        ]);

        return ['user' => $user, 'driver' => $driver];
    }

    /**
     * Book a ride, accept it, and advance it to the requested stage.
     *
     * @return array{0: User, 1: array{user: User, driver: Driver}, 2: int, 3: Ride}
     */
    private function assignedRide(string $paymentMethod, string $stage, float $driverBalance = 0.0, float $customerBalance = 0.0, ?VehicleType $vt = null): array
    {
        $vt ??= $this->vehicleTypeWithFare();
        $driver = $this->driverNear($vt);
        $user = User::factory()->create(['user_type' => 'customer']);

        if ($driverBalance > 0) {
            app(WalletService::class)->credit($driver['user'], 'driver', $driverBalance, 'CREDIT', null, null, 'Test funding');
        }

        if ($customerBalance > 0) {
            app(WalletService::class)->credit($user, 'customer', $customerBalance, 'TOP_UP', null, null, 'Test top-up');
        }

        $rideId = $this->book($user, $vt, $paymentMethod)->assertStatus(201)->json('data.id');
        $ride = Ride::find($rideId);

        $offer = RideRequest::where('ride_id', $rideId)->where('status', 'pending')->firstOrFail();
        $this->postJson("/api/v1/driver/requests/{$offer->id}/accept", [], $this->headers($driver['user']))->assertOk();

        if (in_array($stage, ['driver_arrived', 'in_progress'], true)) {
            $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'arriving'], $this->headers($driver['user']))->assertOk();
            $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'arrived'], $this->headers($driver['user']))->assertOk();
        }

        if ($stage === 'in_progress') {
            $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => $ride->otp], $this->headers($driver['user']))->assertOk();
        }

        return [$user, $driver, (int) $rideId, Ride::find($rideId)];
    }
}
