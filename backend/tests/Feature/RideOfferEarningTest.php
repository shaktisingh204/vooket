<?php

namespace Tests\Feature;

use App\Models\AppSetting;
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

class RideOfferEarningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['integrations.mode' => 'mock']);
        config(['integrations.provider.maps' => 'google']);
        config(['integrations.credentials.maps.server_key' => null]);
        config(['ride.max_radius_km' => 10]);
        config(['ride.location_freshness_minutes' => null]);
    }

    public function test_ride_offer_shows_the_drivers_net_earning_after_commission(): void
    {
        AppSetting::create(['group' => 'commission', 'key' => 'ride_commission', 'label' => 'Ride Commission %', 'value' => '20', 'type' => 'number']);
        $vehicleType = $this->vehicleTypeWithFare();
        $driver = $this->driverNear($vehicleType);
        $other = $this->driverNear($vehicleType, latitude: 28.6139, longitude: 77.2090);

        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']), ['*']);
        $rideId = $this->postJson('/api/v1/rides', [
            'pickup_latitude' => 26.9124,
            'pickup_longitude' => 75.7873,
            'destination_latitude' => 26.949,
            'destination_longitude' => 75.8017,
            'vehicle_type_id' => $vehicleType->id,
            'payment_method' => 'cash',
        ])->assertCreated()->json('data.id');
        $fare = (float) Ride::findOrFail($rideId)->estimated_fare;
        $this->assertGreaterThan(0, $fare);

        Sanctum::actingAs($driver->user, ['*']);
        $offer = $this->getJson('/api/v1/driver/incoming-requests')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data.0.estimated_earning');

        $this->assertEqualsWithDelta($fare, $offer['fare'], 0.01);
        $this->assertEqualsWithDelta(20.0, $offer['commission_percentage'], 0.001);
        $this->assertEqualsWithDelta(round($fare * 0.2, 2), $offer['commission'], 0.01);
        $this->assertEqualsWithDelta($fare - $offer['commission'], $offer['earning'], 0.01);

        // A driver who was not offered the ride sees nothing about it.
        Sanctum::actingAs($other->user, ['*']);
        $this->getJson('/api/v1/driver/incoming-requests')->assertOk()->assertJsonCount(0, 'data');
    }

    private function vehicleTypeWithFare(): VehicleType
    {
        $vehicleType = VehicleType::factory()->create(['is_active' => true]);

        FareRule::create([
            'vehicle_type_id' => $vehicleType->id,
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
            'is_active' => true,
        ]);

        return $vehicleType;
    }

    private function driverNear(VehicleType $vehicleType, float $latitude = 26.9124, float $longitude = 75.7873): Driver
    {
        $user = User::factory()->create(['user_type' => 'driver']);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        return Driver::create([
            'user_id' => $user->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => 'approved',
            'vehicle_number' => 'RJ14'.fake()->unique()->numerify('PD####'),
            'is_online' => true,
            'is_busy' => false,
            'is_verified' => true,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'last_location_at' => now(),
        ]);
    }
}
