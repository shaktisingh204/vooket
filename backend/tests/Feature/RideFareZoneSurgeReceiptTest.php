<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\FareRule;
use App\Models\PeakPeriod;
use App\Models\Ride;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Zone;
use App\Services\Maps\RouteEstimator;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class RideFareZoneSurgeReceiptTest extends TestCase
{
    use RefreshDatabase;

    private const PICKUP = ['lat' => 26.9124, 'lng' => 75.7873];

    private const DESTINATION = ['lat' => 26.949, 'lng' => 75.8017];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['integrations.mode' => 'mock']);
        config(['integrations.provider.maps' => 'nominatim']);
        config(['ride.location_freshness_minutes' => null]);
        Carbon::setTestNow(Carbon::parse('2026-11-18 14:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_estimate_uses_the_pickup_zone_rule_over_the_global_rule(): void
    {
        $vt = $this->vehicle();
        $zone = $this->zone();
        $this->rule($vt, ['base_fare' => 50]);
        $this->rule($vt, ['base_fare' => 120, 'zone_id' => (string) $zone->id]);

        $this->postJson('/api/v1/rides/estimate', $this->body($vt))
            ->assertOk()
            ->assertJsonPath('data.0.base_fare', 120);
    }

    public function test_estimate_falls_back_to_global_rule_outside_zone_rules(): void
    {
        $vt = $this->vehicle();
        $this->zone();
        $this->rule($vt, ['base_fare' => 50]);
        $this->rule($vt, ['base_fare' => 999, 'zone_id' => 'some-other-zone']);

        $this->postJson('/api/v1/rides/estimate', $this->body($vt))
            ->assertOk()
            ->assertJsonPath('data.0.base_fare', 50);
    }

    public function test_peak_period_surge_is_applied_capped_and_locked_on_the_booked_ride(): void
    {
        $vt = $this->vehicle();
        $zone = $this->zone();
        $this->rule($vt, ['surge_multiplier_max' => 1.5, 'tax_rate' => 5]);
        PeakPeriod::create(['name' => 'Lunch', 'zone_id' => (string) $zone->id, 'day_of_week' => 'all', 'start_time' => '13:00:00', 'end_time' => '15:00:00', 'surge_multiplier' => 2.0, 'is_active' => true]);
        PeakPeriod::create(['name' => 'Morning', 'zone_id' => null, 'day_of_week' => 'all', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'surge_multiplier' => 3.0, 'is_active' => true]);

        $estimate = $this->postJson('/api/v1/rides/estimate', $this->body($vt))->assertOk()->json('data.0');

        $this->assertSame(1.5, (float) $estimate['surge_multiplier']);
        $trip = $estimate['base_fare'] + $estimate['distance_charge'] + $estimate['time_charge'];
        $this->assertEqualsWithDelta(round($trip * 0.5, 2), (float) $estimate['surge_amount'], 0.01);
        $this->assertEqualsWithDelta((float) $estimate['surge_amount'], (float) $estimate['fare_breakdown']['surge'], 0.001);

        $customer = User::factory()->create(['user_type' => 'customer']);
        $booked = $this->postJson('/api/v1/rides', $this->body($vt) + ['payment_method' => 'cash'], $this->headers($customer))->assertCreated();

        $ride = Ride::findOrFail($booked->json('data.id'));
        $this->assertSame((float) $estimate['estimated_fare'], (float) $ride->estimated_fare);
        $this->assertSame(1.5, (float) $ride->surge_multiplier);
        $this->assertSame((float) $estimate['surge_amount'], (float) $ride->surge_amount);
        $this->assertSame((float) $estimate['tax_amount'], (float) $ride->tax_amount);
        $this->assertGreaterThan(0, (float) $ride->tax_amount);
        $this->assertSame($zone->id, $ride->meta['fare']['zone_id']);
    }

    public function test_no_surge_outside_peak_window_and_inactive_periods_are_ignored(): void
    {
        $vt = $this->vehicle();
        $this->rule($vt);
        PeakPeriod::create(['name' => 'Evening', 'zone_id' => null, 'day_of_week' => 'all', 'start_time' => '18:00:00', 'end_time' => '21:00:00', 'surge_multiplier' => 2.0, 'is_active' => true]);
        PeakPeriod::create(['name' => 'Off', 'zone_id' => null, 'day_of_week' => 'all', 'start_time' => '13:00:00', 'end_time' => '15:00:00', 'surge_multiplier' => 2.0, 'is_active' => false]);

        $estimate = $this->postJson('/api/v1/rides/estimate', $this->body($vt))->assertOk()->json('data.0');

        $this->assertSame(1.0, (float) $estimate['surge_multiplier']);
        $this->assertSame(0.0, (float) $estimate['surge_amount']);
    }

    public function test_night_fare_applies_across_midnight_from_rule_meta(): void
    {
        $vt = $this->vehicle();
        $this->rule($vt, ['meta' => ['night_fare_multiplier' => 1.25, 'night_start' => '22:00', 'night_end' => '05:00']]);

        $day = $this->postJson('/api/v1/rides/estimate', $this->body($vt))->json('data.0');
        $this->assertSame(0.0, (float) $day['night_charge']);

        Carbon::setTestNow(Carbon::parse('2026-11-18 23:30:00'));
        $night = $this->postJson('/api/v1/rides/estimate', $this->body($vt))->json('data.0');

        $this->assertSame(1.25, (float) $night['night_multiplier']);
        $this->assertGreaterThan(0, (float) $night['night_charge']);
        $this->assertGreaterThan((float) $day['estimated_fare'], (float) $night['estimated_fare']);
    }

    public function test_zone_rule_commission_overrides_global_setting_at_completion(): void
    {
        AppSetting::create(['group' => 'commission', 'key' => 'ride_commission', 'label' => 'Ride Commission %', 'value' => '15', 'type' => 'number']);
        $vt = $this->vehicle();
        $zone = $this->zone();
        $rule = $this->rule($vt, ['zone_id' => (string) $zone->id, 'driver_earn_percentage' => 70]);

        $ride = $this->completedRide($vt, ['meta' => ['fare' => ['fare_rule_id' => $rule->id]]], Ride::STATUS_IN_PROGRESS);
        app(RideService::class)->completeRide($ride);

        $earning = DriverEarning::where('ride_id', $ride->id)->firstOrFail();
        $this->assertSame(30.0, (float) $earning->commission_percentage);
        $this->assertSame(70.0, (float) $earning->driver_percentage);
    }

    public function test_global_rule_keeps_admin_commission_setting(): void
    {
        AppSetting::create(['group' => 'commission', 'key' => 'ride_commission', 'label' => 'Ride Commission %', 'value' => '15', 'type' => 'number']);
        $vt = $this->vehicle();
        $rule = $this->rule($vt, ['driver_earn_percentage' => 70]);

        $ride = $this->completedRide($vt, ['meta' => ['fare' => ['fare_rule_id' => $rule->id]]], Ride::STATUS_IN_PROGRESS);
        app(RideService::class)->completeRide($ride);

        $this->assertSame(15.0, (float) DriverEarning::where('ride_id', $ride->id)->value('commission_percentage'));
    }

    public function test_customer_gets_receipt_for_completed_ride(): void
    {
        $vt = $this->vehicle();
        $ride = $this->completedRide($vt);

        $this->getJson("/api/v1/rides/{$ride->id}/receipt", $this->headers($ride->user))
            ->assertOk()
            ->assertJsonStructure(['data' => [
                'ride' => ['id', 'ride_number', 'status'],
                'fare_breakdown' => ['base', 'distance', 'time', 'surge', 'tax', 'discount', 'total'],
                'payment' => ['method', 'status'],
                'driver' => ['name', 'vehicle'],
                'pickup', 'drop', 'distance_km', 'duration_min',
            ]])
            ->assertJsonPath('data.fare_breakdown.total', 250)
            ->assertJsonPath('data.fare_breakdown.tax', 12.5)
            ->assertJsonPath('data.fare_breakdown.surge', 20)
            ->assertJsonPath('data.duration_min', 18)
            ->assertJsonPath('data.driver.vehicle.number', 'RJ14PD1234')
            ->assertJsonMissingPath('data.driver.license_number');
    }

    public function test_receipt_is_private_and_only_for_completed_rides(): void
    {
        $vt = $this->vehicle();
        $ride = $this->completedRide($vt);
        $stranger = User::factory()->create(['user_type' => 'customer']);

        $this->getJson("/api/v1/rides/{$ride->id}/receipt")->assertUnauthorized();
        $this->getJson("/api/v1/rides/{$ride->id}/receipt", $this->headers($stranger))->assertNotFound();
        $this->app['auth']->forgetGuards();

        $ride->update(['status' => Ride::STATUS_IN_PROGRESS]);
        $this->getJson("/api/v1/rides/{$ride->id}/receipt", $this->headers($ride->user))->assertStatus(422);
    }

    public function test_route_estimator_uses_one_configurable_speed_and_road_factor(): void
    {
        config(['routing.average_speed_kmh' => 30, 'routing.road_factor' => 1.5]);
        $estimator = app(RouteEstimator::class);

        $estimate = $estimator->estimate(self::PICKUP['lat'], self::PICKUP['lng'], self::DESTINATION['lat'], self::DESTINATION['lng']);

        $this->assertSame('haversine', $estimate['source']);
        $this->assertSame(round(4.31 * 1.5, 2), $estimate['distance_km']);
        $this->assertSame((int) round(4.31 * 1.5 / 30 * 60), $estimate['duration_min']);
        $this->assertSame(
            $estimate['duration_min'],
            $estimator->quickEtaMinutes(self::PICKUP['lat'], self::PICKUP['lng'], self::DESTINATION['lat'], self::DESTINATION['lng'])
        );
    }

    private function completedRide(VehicleType $vt, array $overrides = [], string $status = Ride::STATUS_COMPLETED): Ride
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $driverUser = User::factory()->create(['user_type' => 'driver', 'name' => 'Ravi Driver']);
        $driver = Driver::create([
            'user_id' => $driverUser->id,
            'vehicle_type_id' => $vt->id,
            'status' => 'approved',
            'is_online' => true,
            'is_busy' => true,
            'is_verified' => true,
            'vehicle_number' => 'RJ14PD1234',
            'vehicle_model' => 'Maruti Alto',
            'vehicle_color' => 'White',
            'license_number' => 'RJ14201801234',
            'license_expiry' => now()->addYears(3),
        ]);

        return Ride::create(array_merge([
            'ride_number' => 'RIDE_TEST_'.uniqid(),
            'user_id' => $customer->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $vt->id,
            'status' => $status,
            'pickup_address' => 'Jaipur Gate',
            'pickup_latitude' => self::PICKUP['lat'],
            'pickup_longitude' => self::PICKUP['lng'],
            'destination_address' => 'C-Scheme',
            'destination_latitude' => self::DESTINATION['lat'],
            'destination_longitude' => self::DESTINATION['lng'],
            'distance_km' => 5.6,
            'duration_min' => 13,
            'base_fare' => 80,
            'distance_charge' => 84,
            'time_charge' => 26,
            'booking_fee' => 15,
            'platform_fee' => 10,
            'surge_multiplier' => 1.1,
            'surge_amount' => 20,
            'tax_amount' => 12.5,
            'estimated_fare' => 250,
            'final_fare' => 250,
            'payment_method' => 'online',
            'payment_status' => Ride::PAYMENT_STATUS_PAID,
            'otp_verified' => true,
            'otp_verified_at' => now(),
            'trip_started_at' => now()->subMinutes(18),
            'trip_completed_at' => $status === Ride::STATUS_COMPLETED ? now() : null,
        ], $overrides));
    }

    private function vehicle(): VehicleType
    {
        return VehicleType::factory()->create(['code' => 'cab_'.uniqid(), 'name' => 'Cab', 'is_active' => true]);
    }

    private function rule(VehicleType $vt, array $overrides = []): FareRule
    {
        return FareRule::factory()->create(array_merge(['vehicle_type_id' => $vt->id, 'is_active' => true], $overrides));
    }

    private function zone(): Zone
    {
        $d = 0.2;

        return Zone::create([
            'name' => 'Jaipur Central',
            'code' => 'JAI-'.uniqid(),
            'type' => 'multi',
            'city' => 'Jaipur',
            'country' => 'IN',
            'ride_enabled' => true,
            'allow_ride_drop_outside_zone' => true,
            'priority' => 10,
            'is_active' => true,
            'polygon' => [
                ['lat' => self::PICKUP['lat'] - $d, 'lng' => self::PICKUP['lng'] - $d],
                ['lat' => self::PICKUP['lat'] - $d, 'lng' => self::PICKUP['lng'] + $d],
                ['lat' => self::PICKUP['lat'] + $d, 'lng' => self::PICKUP['lng'] + $d],
                ['lat' => self::PICKUP['lat'] + $d, 'lng' => self::PICKUP['lng'] - $d],
            ],
        ]);
    }

    private function body(VehicleType $vt): array
    {
        return [
            'pickup_latitude' => self::PICKUP['lat'],
            'pickup_longitude' => self::PICKUP['lng'],
            'destination_latitude' => self::DESTINATION['lat'],
            'destination_longitude' => self::DESTINATION['lng'],
            'vehicle_type_id' => $vt->id,
        ];
    }

    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }
}
