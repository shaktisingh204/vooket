<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Driver;
use App\Models\FareRule;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RideCouponTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = [
        'pickup_latitude' => 26.9124,
        'pickup_longitude' => 75.7873,
        'destination_latitude' => 26.949,
        'destination_longitude' => 75.8017,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['integrations.mode' => 'mock']);
        config(['integrations.provider.maps' => 'google']);
        config(['integrations.credentials.maps.server_key' => null]);
        config(['ride.location_freshness_minutes' => null]);
    }

    private function vehicleType(): VehicleType
    {
        $vt = VehicleType::create([
            'name' => 'Cab Mini',
            'code' => 'cab_mini',
            'capacity' => 4,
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
            'tax_rate' => 0,
            'cancellation_fee' => 25,
            'driver_earn_percentage' => 75,
            'is_active' => true,
        ]);

        // An online driver at the pickup keeps the ride searching, so the
        // booking is not immediately closed as "no driver found".
        $driverUser = User::factory()->create(['user_type' => 'driver']);
        $driverUser->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));
        Driver::create([
            'user_id' => $driverUser->id,
            'vehicle_type_id' => $vt->id,
            'status' => 'approved',
            'vehicle_number' => 'RJ14PD1234',
            'license_number' => 'RJ14201801234',
            'license_expiry' => now()->addYears(3),
            'is_online' => true,
            'is_busy' => false,
            'is_verified' => true,
            'latitude' => self::ROUTE['pickup_latitude'],
            'longitude' => self::ROUTE['pickup_longitude'],
            'last_location_at' => now(),
        ]);

        return $vt;
    }

    private function coupon(array $attributes = []): Coupon
    {
        return Coupon::create(array_merge([
            'code' => 'RIDE50',
            'name' => 'Flat 50 off rides',
            'type' => 'fixed',
            'value' => '50',
            'min_order_amount' => '0',
            'service' => 'rides',
            'per_user_limit' => 1,
            'is_active' => true,
            'status' => 'active',
        ], $attributes));
    }

    private function book(User $customer, VehicleType $vt, array $extra = [])
    {
        Sanctum::actingAs($customer);

        return $this->postJson('/api/v1/rides', array_merge(self::ROUTE, [
            'vehicle_type_id' => $vt->id,
            'payment_method' => 'cash',
        ], $extra));
    }

    public function test_estimate_prices_a_valid_ride_coupon_into_the_fare(): void
    {
        $vt = $this->vehicleType();
        $this->coupon();
        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']));

        $plain = $this->postJson('/api/v1/rides/estimate', self::ROUTE)->assertOk()->json('data.0');
        $discounted = $this->postJson('/api/v1/rides/estimate', self::ROUTE + ['coupon_code' => 'ride50'])
            ->assertOk()
            ->json('data.0');

        $this->assertSame($vt->id, $discounted['vehicle_type']['id']);
        $this->assertTrue($discounted['coupon']['applied']);
        $this->assertEqualsWithDelta(50.0, (float) $discounted['discount_amount'], 0.001);
        $this->assertEqualsWithDelta((float) $plain['estimated_fare'] - 50, (float) $discounted['estimated_fare'], 0.001);
    }

    public function test_booking_with_a_coupon_locks_the_discount_and_records_one_redemption(): void
    {
        $vt = $this->vehicleType();
        $coupon = $this->coupon();
        $customer = User::factory()->create(['user_type' => 'customer']);

        $response = $this->book($customer, $vt, ['coupon_code' => 'RIDE50'])->assertCreated();

        $ride = Ride::findOrFail($response->json('data.id'));
        $this->assertSame('RIDE50', $ride->coupon_code);
        $this->assertEqualsWithDelta(50.0, (float) $ride->discount_amount, 0.001);
        $this->assertDatabaseHas('coupon_usages', [
            'coupon_id' => $coupon->id,
            'user_id' => $customer->id,
            'ride_id' => $ride->id,
            'order_id' => null,
            'status' => 'applied',
        ]);
        $this->assertSame(1, (int) $coupon->fresh()->total_uses);
    }

    public function test_a_ride_closed_with_no_driver_found_releases_its_coupon(): void
    {
        $vt = $this->vehicleType();
        $coupon = $this->coupon();
        $customer = User::factory()->create(['user_type' => 'customer']);
        $rideId = $this->book($customer, $vt, ['coupon_code' => 'RIDE50'])->assertCreated()->json('data.id');

        Ride::findOrFail($rideId)->update(['status' => Ride::STATUS_NO_DRIVER_FOUND]);

        $this->assertDatabaseHas('coupon_usages', ['ride_id' => $rideId, 'status' => 'reversed']);
        $this->assertSame(0, (int) $coupon->fresh()->total_uses);
    }

    public function test_a_coupon_for_another_service_is_rejected_at_booking(): void
    {
        $vt = $this->vehicleType();
        $this->coupon(['code' => 'FOOD50', 'service' => 'food']);
        $customer = User::factory()->create(['user_type' => 'customer']);

        $this->book($customer, $vt, ['coupon_code' => 'FOOD50'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This coupon is not valid for this service');

        $this->assertSame(0, Ride::count());
        $this->assertSame(0, CouponUsage::count());
    }

    public function test_the_per_user_limit_blocks_a_second_ride_with_the_same_coupon(): void
    {
        $vt = $this->vehicleType();
        $this->coupon();
        $customer = User::factory()->create(['user_type' => 'customer']);

        $first = $this->book($customer, $vt, ['coupon_code' => 'RIDE50'])->assertCreated();
        Ride::whereKey($first->json('data.id'))->update(['status' => Ride::STATUS_COMPLETED]);

        $this->book($customer, $vt, ['coupon_code' => 'RIDE50'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'You have reached the usage limit for this coupon');
    }

    public function test_cancelling_the_ride_releases_the_coupon_for_reuse(): void
    {
        $vt = $this->vehicleType();
        $coupon = $this->coupon();
        $customer = User::factory()->create(['user_type' => 'customer']);

        $rideId = $this->book($customer, $vt, ['coupon_code' => 'RIDE50'])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/rides/{$rideId}/cancel", ['reason' => 'Changed plans'])->assertOk();

        $this->assertDatabaseHas('coupon_usages', ['ride_id' => $rideId, 'status' => 'reversed']);
        $this->assertSame(0, (int) $coupon->fresh()->total_uses);

        $this->book($customer, $vt, ['coupon_code' => 'RIDE50'])->assertCreated();
    }

    public function test_a_guest_estimate_reports_the_coupon_without_discounting(): void
    {
        $this->vehicleType();
        $this->coupon();

        $estimate = $this->postJson('/api/v1/rides/estimate', self::ROUTE + ['coupon_code' => 'RIDE50'])
            ->assertOk()
            ->json('data.0');

        $this->assertFalse($estimate['coupon']['applied']);
        $this->assertEqualsWithDelta(0.0, (float) $estimate['discount_amount'], 0.001);
    }

    public function test_a_payment_restricted_coupon_cannot_be_booked_by_omitting_the_payment_method(): void
    {
        $vt = $this->vehicleType();
        $this->coupon(['code' => 'ONLINE50', 'payment_methods' => 'online']);
        $customer = User::factory()->create(['user_type' => 'customer']);
        Sanctum::actingAs($customer);

        // No payment_method means a cash ride, so the online-only coupon fails.
        $this->postJson('/api/v1/rides', self::ROUTE + ['vehicle_type_id' => $vt->id, 'coupon_code' => 'ONLINE50'])
            ->assertStatus(422);

        $estimate = $this->postJson('/api/v1/rides/estimate', self::ROUTE + ['coupon_code' => 'ONLINE50'])
            ->assertOk()
            ->json('data.0');
        $this->assertFalse($estimate['coupon']['applied']);

        $this->assertSame(0, Ride::count());
        $this->assertSame(0, CouponUsage::count());
    }

    public function test_a_store_specific_coupon_is_never_valid_on_a_ride(): void
    {
        $vt = $this->vehicleType();
        $this->coupon(['code' => 'STORE50', 'service' => 'all', 'vendor_id' => 987]);
        $customer = User::factory()->create(['user_type' => 'customer']);

        $this->book($customer, $vt, ['coupon_code' => 'STORE50'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This coupon is not valid for rides');

        $this->assertSame(0, Ride::count());
        $this->assertSame(0, CouponUsage::count());
    }
}
