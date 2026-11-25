<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\DriverRankTier;
use App\Models\FareRule;
use App\Models\Permission;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Zone;
use App\Services\DriverRankService;
use App\Services\Ride\DriverEligibilityService;
use App\Services\Ride\RideDispatchService;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Rider (ride driver) ranks: Starter / Pro / Elite reached by completed
 * rides, rating, acceptance % and a maximum cancellation %, with an
 * incentive % on ride earnings and a dispatch priority, configured in
 * Admin → Ranks and shown to the driver.
 */
class DriverRankTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_rider_ladder_is_seeded_with_benefits(): void
    {
        $tiers = DriverRankTier::orderBy('sort_order')->get();

        $this->assertSame(['starter', 'pro', 'elite'], $tiers->pluck('slug')->all());
        $this->assertEqualsWithDelta(0.0, (float) $tiers[0]->incentive_percent, 0.001);
        $this->assertGreaterThan(0, (float) $tiers[1]->incentive_percent);
        $this->assertNotEmpty($tiers[2]->benefits);
    }

    public function test_rank_is_computed_from_rides_rating_acceptance_and_cancellations(): void
    {
        $this->smallLadder();
        $vehicleType = VehicleType::factory()->create();
        $customer = User::factory()->create(['user_type' => 'customer']);

        $good = Driver::factory()->create(['vehicle_type_id' => $vehicleType->id, 'rating' => 4.8, 'rating_count' => 10]);
        $this->completedRides($good, $customer, 3);
        $this->requests($good, $customer, accepted: 3, declined: 1);

        // Same rides and rating, but released two of the five rides it accepted.
        $canceller = Driver::factory()->create(['vehicle_type_id' => $vehicleType->id, 'rating' => 4.8, 'rating_count' => 10]);
        $this->completedRides($canceller, $customer, 3);
        $this->requests($canceller, $customer, accepted: 5, declined: 0, released: 2);

        $ranks = app(DriverRankService::class)->rankMany([$good, $canceller]);

        $this->assertSame('pro', $ranks[$good->id]['slug']);
        $this->assertSame(3, $ranks[$good->id]['stats']['rides']);
        $this->assertEqualsWithDelta(75.0, $ranks[$good->id]['stats']['acceptance_percent'], 0.01);
        $this->assertEqualsWithDelta(0.0, $ranks[$good->id]['stats']['cancellation_percent'], 0.01);
        $this->assertSame('elite', $ranks[$good->id]['next']['slug']);

        $this->assertSame('starter', $ranks[$canceller->id]['slug']);
        $this->assertEqualsWithDelta(40.0, $ranks[$canceller->id]['stats']['cancellation_percent'], 0.01);
    }

    public function test_admin_saves_rider_ranks_with_validation_and_pins_a_driver_rank(): void
    {
        Sanctum::actingAs($this->makeAdmin(['users.view']), ['*']);
        $this->getJson('/api/v1/admin/ranks')->assertForbidden();

        Sanctum::actingAs($this->makeAdmin(['loyalty.view', 'loyalty.update', 'drivers.update']), ['*']);
        $this->getJson('/api/v1/admin/ranks')->assertOk()->assertJsonCount(3, 'data.driver.tiers');

        $this->putJson('/api/v1/admin/ranks/driver', ['tiers' => [
            ['slug' => 'starter', 'name' => 'Starter', 'min_rides' => 0, 'min_rating' => 0, 'min_acceptance_percent' => 0, 'max_cancellation_percent' => 100, 'incentive_percent' => 0, 'dispatch_priority' => 0, 'benefits' => ['Standard earnings', ' ']],
            ['slug' => 'pro', 'name' => 'Pro', 'min_rides' => 50, 'min_rating' => 4.2, 'min_acceptance_percent' => 60, 'max_cancellation_percent' => 15, 'incentive_percent' => 3, 'dispatch_priority' => 1],
        ]])->assertOk()->assertJsonCount(2, 'data.tiers');

        $this->assertSame(['Standard earnings'], DriverRankTier::where('slug', 'starter')->first()->benefits);
        $this->assertEqualsWithDelta(3.0, (float) DriverRankTier::where('slug', 'pro')->first()->incentive_percent, 0.001);
        $this->assertNull(DriverRankTier::where('slug', 'elite')->first());

        // A higher rank may not allow more cancellations than the one below.
        $this->putJson('/api/v1/admin/ranks/driver', ['tiers' => [
            ['slug' => 'starter', 'name' => 'Starter', 'min_rides' => 0, 'min_rating' => 0, 'min_acceptance_percent' => 0, 'max_cancellation_percent' => 10],
            ['slug' => 'pro', 'name' => 'Pro', 'min_rides' => 50, 'min_rating' => 4.2, 'min_acceptance_percent' => 60, 'max_cancellation_percent' => 20],
        ]])->assertStatus(422);

        $driver = Driver::factory()->create();
        $this->putJson("/api/v1/admin/drivers/{$driver->id}/rank", ['rank' => 'pro', 'reason' => 'Top rider this month'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'pro')
            ->assertJsonPath('data.is_override', true);
        $this->assertSame('pro', $driver->fresh()->rank_override);

        $this->putJson("/api/v1/admin/drivers/{$driver->id}/rank", ['rank' => 'pro', 'reason' => 'short'])->assertStatus(422);
    }

    public function test_driver_sees_their_own_rank_and_the_chart_without_admin_fields(): void
    {
        $driverUser = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
        $driverUser->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));
        $driver = Driver::factory()->create(['user_id' => $driverUser->id]);
        $driver->forceFill(['rank_override' => 'pro'])->save();

        Sanctum::actingAs($driver->user, ['*']);
        $response = $this->getJson('/api/v1/driver/rank')->assertOk();

        $response->assertJsonPath('data.rank.slug', 'pro')
            ->assertJsonMissingPath('data.rank.is_override')
            ->assertJsonMissingPath('data.rank.computed_slug')
            ->assertJsonCount(3, 'data.tiers');
        $this->assertTrue(collect($response->json('data.tiers'))->firstWhere('slug', 'pro')['is_current']);

        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']), ['*']);
        $this->getJson('/api/v1/driver/rank')->assertStatus(403);
    }

    public function test_rank_incentive_is_added_to_the_ride_earning(): void
    {
        Cache::flush();
        config(['integrations.mode' => 'mock', 'integrations.provider.maps' => 'nominatim', 'ride.location_freshness_minutes' => null]);
        AppSetting::create(['group' => 'commission', 'key' => 'ride_commission', 'label' => 'Ride Commission %', 'value' => '20', 'type' => 'number']);
        DriverRankTier::where('slug', 'pro')->update(['incentive_percent' => 2]);

        $cab = VehicleType::factory()->create(['code' => 'cab_mini', 'name' => 'Cab Mini', 'is_active' => true]);
        $this->rideZone();
        FareRule::factory()->create(['vehicle_type_id' => $cab->id, 'is_active' => true, 'base_fare' => 100, 'per_km' => 10, 'driver_earn_percentage' => null]);

        $customer = User::factory()->create(['user_type' => 'customer']);
        $booked = $this->postJson('/api/v1/rides', [
            'pickup_latitude' => 26.9124, 'pickup_longitude' => 75.7873,
            'destination_latitude' => 26.949, 'destination_longitude' => 75.8017,
            'vehicle_type_id' => $cab->id, 'payment_method' => 'cash',
        ], ['Authorization' => 'Bearer '.$customer->createToken('t')->plainTextToken])->assertCreated();
        $this->app['auth']->forgetGuards();

        $driver = Driver::factory()->create(['vehicle_type_id' => $cab->id, 'is_busy' => true]);
        $driver->forceFill(['rank_override' => 'pro'])->save();

        $ride = Ride::findOrFail($booked->json('data.id'));
        $ride->update([
            'driver_id' => $driver->id,
            'status' => Ride::STATUS_IN_PROGRESS,
            'payment_method' => 'online',
            'payment_status' => Ride::PAYMENT_STATUS_PAID,
            'otp_verified' => true,
            'otp_verified_at' => now(),
            'trip_started_at' => now()->subMinutes(15),
        ]);

        app(RideService::class)->completeRide($ride->fresh());

        $earning = DriverEarning::where('ride_id', $ride->id)->firstOrFail();
        $base = (float) $earning->trip_fare - (float) $earning->commission_amount;
        $bonus = round($base * 0.02, 2);
        $this->assertGreaterThan(0, $bonus);
        $this->assertEqualsWithDelta($base + $bonus, (float) $earning->earning_amount, 0.01);
        $this->assertSame('pro', $earning->meta['rank_incentive']['rank']);
        $this->assertEqualsWithDelta($bonus, $earning->meta['rank_incentive']['amount'], 0.01);
    }

    public function test_higher_rank_is_offered_first_among_equally_near_drivers(): void
    {
        $vehicleType = VehicleType::factory()->create();
        $customer = User::factory()->create(['user_type' => 'customer']);
        $ride = Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => Ride::STATUS_REQUESTING,
            'pickup_address' => 'Pickup',
            'pickup_latitude' => 26.9124,
            'pickup_longitude' => 75.7873,
            'destination_address' => 'Drop',
            'destination_latitude' => 26.949,
            'destination_longitude' => 75.8017,
            'estimated_fare' => 200,
            'payment_method' => 'cash',
            'payment_status' => Ride::PAYMENT_STATUS_PENDING,
            'otp' => '1234',
        ]);

        // Both within the same half kilometre; the Starter driver is nearer.
        $starter = Driver::factory()->create(['vehicle_type_id' => $vehicleType->id, 'latitude' => 26.9125, 'longitude' => 75.7873]);
        $elite = Driver::factory()->create(['vehicle_type_id' => $vehicleType->id, 'latitude' => 26.9140, 'longitude' => 75.7873]);
        $elite->forceFill(['rank_override' => 'elite'])->save();
        // Further than the band: nearest-first still wins across bands.
        $far = Driver::factory()->create(['vehicle_type_id' => $vehicleType->id, 'latitude' => 26.9300, 'longitude' => 75.7873]);
        $far->forceFill(['rank_override' => 'elite'])->save();

        $this->mock(DriverEligibilityService::class, function (MockInterface $mock) use ($starter, $elite, $far) {
            $mock->shouldReceive('eligibleCandidates')->andReturn(collect([$far->fresh(), $starter->fresh(), $elite->fresh()]));
        });

        $method = new ReflectionMethod(RideDispatchService::class, 'rankedCandidates');
        $order = $method->invoke(app(RideDispatchService::class), $ride)->pluck('driver.id')->values()->all();

        $this->assertSame([$elite->id, $starter->id, $far->id], $order);
    }

    private function smallLadder(): void
    {
        DriverRankTier::where('slug', 'pro')->update(['min_rides' => 3, 'min_rating' => 4.5, 'min_acceptance_percent' => 70, 'max_cancellation_percent' => 10]);
        DriverRankTier::where('slug', 'elite')->update(['min_rides' => 50, 'min_rating' => 4.7, 'min_acceptance_percent' => 85, 'max_cancellation_percent' => 5]);
    }

    private function completedRides(Driver $driver, User $customer, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->makeRide($customer, $driver->vehicle_type_id, ['driver_id' => $driver->id, 'status' => Ride::STATUS_COMPLETED, 'final_fare' => 150]);
        }
    }

    private function requests(Driver $driver, User $customer, int $accepted, int $declined, int $released = 0): void
    {
        // Accepted requests on the driver's completed rides.
        $rides = Ride::where('driver_id', $driver->id)->where('status', Ride::STATUS_COMPLETED)->pluck('id');
        foreach ($rides->take($accepted - $released) as $rideId) {
            RideRequest::create(['ride_id' => $rideId, 'driver_id' => $driver->id, 'status' => RideRequest::STATUS_ACCEPTED]);
        }
        // Accepted, then released: the ride went back to searching.
        for ($i = 0; $i < $released; $i++) {
            $ride = $this->makeRide($customer, $driver->vehicle_type_id, ['driver_id' => null, 'status' => Ride::STATUS_REQUESTING, 'cancelled_by_type' => 'driver']);
            RideRequest::create(['ride_id' => $ride->id, 'driver_id' => $driver->id, 'status' => RideRequest::STATUS_ACCEPTED]);
        }
        for ($i = 0; $i < $declined; $i++) {
            $ride = $this->makeRide($customer, $driver->vehicle_type_id, ['status' => Ride::STATUS_REQUESTING]);
            RideRequest::create(['ride_id' => $ride->id, 'driver_id' => $driver->id, 'status' => RideRequest::STATUS_REJECTED]);
        }
        // An offer that timed out is not counted against the driver.
        $ride = $this->makeRide($customer, $driver->vehicle_type_id, ['status' => Ride::STATUS_REQUESTING]);
        RideRequest::create(['ride_id' => $ride->id, 'driver_id' => $driver->id, 'status' => RideRequest::STATUS_EXPIRED]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeRide(User $customer, int $vehicleTypeId, array $attributes): Ride
    {
        return Ride::create(array_merge([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vehicle_type_id' => $vehicleTypeId,
            'status' => Ride::STATUS_REQUESTING,
            'pickup_address' => 'Pickup',
            'pickup_latitude' => 26.9124,
            'pickup_longitude' => 75.7873,
            'destination_address' => 'Drop',
            'destination_latitude' => 26.949,
            'destination_longitude' => 75.8017,
            'estimated_fare' => 200,
            'payment_method' => 'cash',
            'payment_status' => Ride::PAYMENT_STATUS_PENDING,
            'otp' => '1234',
        ], $attributes));
    }

    private function rideZone(): Zone
    {
        $lat = 26.9124;
        $lng = 75.7873;
        $d = 0.2;

        return Zone::create([
            'name' => 'Jaipur Central',
            'code' => 'JAI',
            'type' => 'multi',
            'city' => 'Jaipur',
            'country' => 'IN',
            'ride_enabled' => true,
            'allow_ride_drop_outside_zone' => true,
            'priority' => 10,
            'is_active' => true,
            'polygon' => [
                ['lat' => $lat - $d, 'lng' => $lng - $d],
                ['lat' => $lat - $d, 'lng' => $lng + $d],
                ['lat' => $lat + $d, 'lng' => $lng + $d],
                ['lat' => $lat + $d, 'lng' => $lng - $d],
            ],
        ]);
    }

    /**
     * @param  list<string>  $slugs
     */
    private function makeAdmin(array $slugs): User
    {
        $role = Role::updateOrCreate(['slug' => 'ops_admin_'.Str::lower(Str::random(4))], ['name' => 'Ops Admin '.Str::random(6), 'is_system' => false]);
        $role->permissions()->sync(collect($slugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'module' => explode('.', $slug)[0]],
        )->id));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
