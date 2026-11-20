<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Commission;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\FareRule;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Zone;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Fare rules vary by service zone, and our ride commission is set per zone:
 * a ride is priced and commissioned by the rule of the zone its pickup is
 * in, falling back to the global rule and the global ride commission.
 */
class ZoneFareRuleCommissionTest extends TestCase
{
    use RefreshDatabase;

    private const JAIPUR = ['lat' => 26.9124, 'lng' => 75.7873];

    private const JAIPUR_DROP = ['lat' => 26.949, 'lng' => 75.8017];

    private const DELHI = ['lat' => 28.6139, 'lng' => 77.209];

    private const DELHI_DROP = ['lat' => 28.6448, 'lng' => 77.2167];

    private const PUNE = ['lat' => 18.5204, 'lng' => 73.8567];

    private const PUNE_DROP = ['lat' => 18.5502, 'lng' => 73.8721];

    private VehicleType $cab;

    private Zone $jaipur;

    private Zone $delhi;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['integrations.mode' => 'mock']);
        config(['integrations.provider.maps' => 'nominatim']);
        config(['ride.location_freshness_minutes' => null]);
        Carbon::setTestNow(Carbon::parse('2026-11-18 14:00:00', 'Asia/Kolkata'));

        AppSetting::create(['group' => 'commission', 'key' => 'ride_commission', 'label' => 'Ride Commission %', 'value' => '20', 'type' => 'number']);

        $this->cab = VehicleType::factory()->create(['code' => 'cab_mini', 'name' => 'Cab Mini', 'is_active' => true]);
        $this->jaipur = $this->zone('Jaipur Central', 'JAI', self::JAIPUR);
        $this->delhi = $this->zone('Delhi NCR', 'DEL', self::DELHI);

        $this->rule(['base_fare' => 50, 'per_km' => 10, 'driver_earn_percentage' => null]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_ride_in_zone_a_is_priced_booked_and_completed_with_zone_a_fare_and_commission(): void
    {
        $rule = $this->rule(['zone_id' => (string) $this->jaipur->id, 'base_fare' => 120, 'per_km' => 14, 'driver_earn_percentage' => 88]);

        $estimate = $this->postJson('/api/v1/rides/estimate', $this->body(self::JAIPUR, self::JAIPUR_DROP))->assertOk()->json('data.0');
        $this->assertEquals(120, $estimate['base_fare']);

        $ride = $this->bookAndStart(self::JAIPUR, self::JAIPUR_DROP);
        $this->assertSame($rule->id, $ride->meta['fare']['fare_rule_id']);
        $this->assertSame($this->jaipur->id, $ride->meta['fare']['zone_id']);
        $this->assertEquals($estimate['estimated_fare'], (float) $ride->estimated_fare);

        $offer = app(RideService::class)->estimatedDriverEarning($ride);
        $this->assertSame(12.0, $offer['commission_percentage']);

        app(RideService::class)->completeRide($ride);

        $fare = (float) $ride->fresh()->final_fare;
        $earning = DriverEarning::where('ride_id', $ride->id)->firstOrFail();
        $this->assertSame(12.0, (float) $earning->commission_percentage);
        $this->assertSame(88.0, (float) $earning->driver_percentage);
        $this->assertEqualsWithDelta(round($fare * 0.12, 2), (float) $earning->commission_amount, 0.01);
        $this->assertEqualsWithDelta($fare - (float) $earning->commission_amount, (float) $earning->earning_amount, 0.01);
        $this->assertSame('zone_fare_rule', $earning->meta['commission_source']);
        $this->assertSame($this->jaipur->id, $earning->meta['zone_id']);

        $commission = Commission::where('source_type', 'ride')->where('source_id', $ride->id)->firstOrFail();
        $this->assertSame(12.0, (float) $commission->commission_rate);

        Sanctum::actingAs($this->admin(), ['*']);
        $byZone = collect($this->getJson('/api/v1/admin/reports?from=2026-11-18&to=2026-11-18&service=ride')->assertOk()->json('data.by_zone'))->keyBy('zone_id');
        $this->assertEqualsWithDelta((float) $earning->commission_amount, (float) $byZone[$this->jaipur->id]['commission'], 0.01);
    }

    public function test_ride_in_zone_b_uses_zone_b_values_not_zone_a(): void
    {
        $this->rule(['zone_id' => (string) $this->jaipur->id, 'base_fare' => 120, 'driver_earn_percentage' => 88]);
        $delhiRule = $this->rule(['zone_id' => (string) $this->delhi->id, 'base_fare' => 200, 'driver_earn_percentage' => 75]);

        $this->postJson('/api/v1/rides/estimate', $this->body(self::DELHI, self::DELHI_DROP))
            ->assertOk()
            ->assertJsonPath('data.0.base_fare', 200);

        $ride = $this->bookAndStart(self::DELHI, self::DELHI_DROP);
        $this->assertSame($delhiRule->id, $ride->meta['fare']['fare_rule_id']);

        app(RideService::class)->completeRide($ride);

        $earning = DriverEarning::where('ride_id', $ride->id)->firstOrFail();
        $this->assertSame(25.0, (float) $earning->commission_percentage);
        $this->assertSame($this->delhi->id, $earning->meta['zone_id']);
    }

    public function test_zone_without_its_own_rule_uses_the_global_rule_and_global_commission(): void
    {
        $this->rule(['zone_id' => (string) $this->jaipur->id, 'base_fare' => 120, 'driver_earn_percentage' => 88]);
        $pune = $this->zone('Pune', 'PUN', self::PUNE);

        $this->postJson('/api/v1/rides/estimate', $this->body(self::PUNE, self::PUNE_DROP))
            ->assertOk()
            ->assertJsonPath('data.0.base_fare', 50);

        $ride = $this->bookAndStart(self::PUNE, self::PUNE_DROP);
        $this->assertSame($pune->id, $ride->meta['fare']['zone_id']);

        app(RideService::class)->completeRide($ride);

        $earning = DriverEarning::where('ride_id', $ride->id)->firstOrFail();
        $this->assertSame(20.0, (float) $earning->commission_percentage);
        $this->assertSame('app_settings', $earning->meta['commission_source']);
    }

    public function test_zone_rule_without_a_commission_uses_its_fare_but_the_global_commission(): void
    {
        $this->rule(['zone_id' => (string) $this->jaipur->id, 'base_fare' => 120, 'driver_earn_percentage' => null]);

        $ride = $this->bookAndStart(self::JAIPUR, self::JAIPUR_DROP);
        $this->assertEquals(120, (float) $ride->base_fare);

        app(RideService::class)->completeRide($ride);

        $earning = DriverEarning::where('ride_id', $ride->id)->firstOrFail();
        $this->assertSame(20.0, (float) $earning->commission_percentage);
        $this->assertSame('app_settings', $earning->meta['commission_source']);
    }

    public function test_admin_list_shows_zone_names_effective_commission_and_filters_by_zone(): void
    {
        $this->rule(['zone_id' => (string) $this->jaipur->id, 'driver_earn_percentage' => 88]);
        $this->rule(['zone_id' => (string) $this->delhi->id, 'driver_earn_percentage' => null]);
        Sanctum::actingAs($this->admin(), ['*']);

        $res = $this->getJson('/api/v1/admin/fare-rules')->assertOk()->assertJsonPath('meta.global_commission_percent', 20);
        $rows = collect($res->json('data'));

        $this->assertSame(['All zones (global)', 'Delhi NCR', 'Jaipur Central'], $rows->pluck('zone_name')->all());
        $jaipur = $rows->firstWhere('zone_name', 'Jaipur Central');
        $this->assertEquals(12, $jaipur['commission_percent']);
        $this->assertEquals(88, $jaipur['driver_earn_percent']);
        $this->assertEquals(12, $jaipur['effective_commission_percent']);
        $this->assertSame($this->jaipur->id, $jaipur['zone']['id']);
        $delhi = $rows->firstWhere('zone_name', 'Delhi NCR');
        $this->assertNull($delhi['commission_percent']);
        $this->assertEquals(20, $delhi['effective_commission_percent']);
        $this->assertSame('app_settings', $delhi['commission_source']);
        $this->assertTrue($rows->first()['is_global']);

        $this->getJson('/api/v1/admin/fare-rules?zone_id='.$this->jaipur->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.zone_name', 'Jaipur Central');
        $this->getJson('/api/v1/admin/fare-rules?zone_id=global')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_global', true);
        $this->getJson('/api/v1/admin/fare-rules?zone_id=999999')->assertStatus(422)->assertJsonValidationErrors('zone_id', 'errors');
    }

    public function test_admin_creates_a_zone_rule_by_zone_id_with_commission_percent(): void
    {
        Sanctum::actingAs($this->admin(), ['*']);

        $this->postJson('/api/v1/admin/fare-rules', $this->payload(['zone_id' => $this->jaipur->id, 'commission_percent' => 12.5]))
            ->assertCreated()
            ->assertJsonPath('data.zone_id', (string) $this->jaipur->id)
            ->assertJsonPath('data.zone_name', 'Jaipur Central')
            ->assertJsonPath('data.commission_percent', 12.5)
            ->assertJsonPath('data.driver_earn_percent', 87.5)
            ->assertJsonPath('data.city', 'Jaipur');

        // A legacy zone code is accepted and stored as the zone id.
        $this->postJson('/api/v1/admin/fare-rules', $this->payload(['zone_id' => 'del']))
            ->assertCreated()
            ->assertJsonPath('data.zone_id', (string) $this->delhi->id);
    }

    public function test_unknown_zone_is_rejected(): void
    {
        Sanctum::actingAs($this->admin(), ['*']);

        $this->postJson('/api/v1/admin/fare-rules', $this->payload(['zone_id' => 999999]))->assertStatus(422)->assertJsonValidationErrors('zone_id', 'errors');
        $this->postJson('/api/v1/admin/fare-rules', $this->payload(['zone_id' => 'jaipur-typo']))->assertStatus(422);

        $rule = $this->rule(['zone_id' => (string) $this->jaipur->id]);
        $this->putJson("/api/v1/admin/fare-rules/{$rule->id}", ['zone_id' => 999999])->assertStatus(422);
        $this->assertSame((string) $this->jaipur->id, $rule->fresh()->zone_id);
    }

    public function test_only_one_active_rule_per_vehicle_type_and_zone(): void
    {
        Sanctum::actingAs($this->admin(), ['*']);
        $this->rule(['zone_id' => (string) $this->jaipur->id]);

        $this->postJson('/api/v1/admin/fare-rules', $this->payload(['zone_id' => $this->jaipur->id]))->assertStatus(422)->assertJsonValidationErrors('zone_id', 'errors');
        // Same zone through its legacy code is still a duplicate.
        $this->postJson('/api/v1/admin/fare-rules', $this->payload(['zone_id' => 'JAI']))->assertStatus(422);
        // A second global rule is a duplicate too.
        $this->postJson('/api/v1/admin/fare-rules', $this->payload())->assertStatus(422);

        // Another zone, or an inactive draft in the same zone, is fine.
        $this->postJson('/api/v1/admin/fare-rules', $this->payload(['zone_id' => $this->delhi->id]))->assertCreated();
        $this->postJson('/api/v1/admin/fare-rules', $this->payload(['zone_id' => $this->jaipur->id, 'is_active' => false]))->assertCreated();
        $this->assertSame(1, FareRule::where('zone_id', (string) $this->jaipur->id)->where('is_active', true)->count());
    }

    public function test_copy_to_zone_clones_global_rules_with_the_zone_commission(): void
    {
        $bike = VehicleType::factory()->create(['code' => 'bike', 'name' => 'Bike', 'is_active' => true]);
        $this->rule(['vehicle_type_id' => $bike->id, 'base_fare' => 25, 'driver_earn_percentage' => null]);
        Sanctum::actingAs($this->admin(), ['*']);

        $res = $this->postJson('/api/v1/admin/fare-rules/copy-to-zone', ['zone_id' => $this->jaipur->id, 'commission_percent' => 15])
            ->assertCreated()
            ->assertJsonCount(2, 'data.created')
            ->assertJsonCount(0, 'data.skipped');

        $copies = FareRule::where('zone_id', (string) $this->jaipur->id)->get();
        $this->assertCount(2, $copies);
        $this->assertTrue($copies->every(fn (FareRule $r) => $r->is_active && (float) $r->driver_earn_percentage === 85.0 && $r->city === 'Jaipur'));
        $this->assertEquals(25, (float) $copies->firstWhere('vehicle_type_id', $bike->id)->base_fare);
        $this->assertEquals(15, $res->json('data.created.0.effective_commission_percent'));

        // Running it again skips what exists unless overwrite is asked for.
        $this->postJson('/api/v1/admin/fare-rules/copy-to-zone', ['zone_id' => $this->jaipur->id, 'commission_percent' => 10])
            ->assertOk()
            ->assertJsonCount(0, 'data.created')
            ->assertJsonCount(2, 'data.skipped')
            ->assertJsonPath('data.skipped.0.reason', 'already_exists');
        $this->assertSame(85.0, (float) $copies->first()->fresh()->driver_earn_percentage);

        $this->postJson('/api/v1/admin/fare-rules/copy-to-zone', ['zone_id' => $this->jaipur->id, 'vehicle_type_ids' => [$bike->id], 'overwrite' => true, 'commission_percent' => 10])
            ->assertOk()
            ->assertJsonCount(1, 'data.updated');
        $this->assertSame(90.0, (float) FareRule::where('zone_id', (string) $this->jaipur->id)->where('vehicle_type_id', $bike->id)->value('driver_earn_percentage'));
        $this->assertSame(85.0, (float) FareRule::where('zone_id', (string) $this->jaipur->id)->where('vehicle_type_id', $this->cab->id)->value('driver_earn_percentage'));
        $this->assertSame(2, FareRule::where('zone_id', (string) $this->jaipur->id)->count());
    }

    public function test_copy_to_zone_from_another_zone_keeps_its_fares_and_commission(): void
    {
        $this->rule(['zone_id' => (string) $this->jaipur->id, 'base_fare' => 120, 'driver_earn_percentage' => 88]);
        Sanctum::actingAs($this->admin(), ['*']);

        $this->postJson('/api/v1/admin/fare-rules/copy-to-zone', ['zone_id' => $this->delhi->id, 'source_zone_id' => $this->jaipur->id])
            ->assertCreated()
            ->assertJsonPath('data.source.name', 'Jaipur Central')
            ->assertJsonPath('data.created.0.zone_name', 'Delhi NCR')
            ->assertJsonPath('data.created.0.commission_percent', 12);

        $copy = FareRule::where('zone_id', (string) $this->delhi->id)->firstOrFail();
        $this->assertEquals(120, (float) $copy->base_fare);

        // A copy without a commission falls back to the global setting.
        $pune = $this->zone('Pune', 'PUN', self::PUNE);
        $this->postJson('/api/v1/admin/fare-rules/copy-to-zone', ['zone_id' => $pune->id, 'commission_percent' => null])
            ->assertCreated()
            ->assertJsonPath('data.created.0.commission_percent', null)
            ->assertJsonPath('data.created.0.effective_commission_percent', 20);
    }

    public function test_copy_to_zone_rejects_bad_input(): void
    {
        Sanctum::actingAs($this->admin(), ['*']);

        $this->postJson('/api/v1/admin/fare-rules/copy-to-zone', [])->assertStatus(422);
        $this->postJson('/api/v1/admin/fare-rules/copy-to-zone', ['zone_id' => 999999])->assertStatus(422)->assertJsonValidationErrors('zone_id', 'errors');
        $this->postJson('/api/v1/admin/fare-rules/copy-to-zone', ['zone_id' => $this->jaipur->id, 'source_zone_id' => $this->jaipur->id])->assertStatus(422)->assertJsonValidationErrors('source_zone_id', 'errors');
        $this->postJson('/api/v1/admin/fare-rules/copy-to-zone', ['zone_id' => $this->jaipur->id, 'commission_percent' => 120])->assertStatus(422);
        // Delhi has no rules of its own to copy.
        $this->postJson('/api/v1/admin/fare-rules/copy-to-zone', ['zone_id' => $this->jaipur->id, 'source_zone_id' => $this->delhi->id])->assertStatus(422);
        $this->assertSame(0, FareRule::whereNotNull('zone_id')->count());
    }

    public function test_copy_to_zone_requires_an_admin(): void
    {
        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']), ['*']);

        $this->postJson('/api/v1/admin/fare-rules/copy-to-zone', ['zone_id' => $this->jaipur->id])->assertForbidden();
        $this->assertSame(0, FareRule::whereNotNull('zone_id')->count());
    }

    public function test_migration_links_free_text_zone_keys_to_zone_ids(): void
    {
        $byCode = $this->rule(['zone_id' => 'jai', 'driver_earn_percentage' => 80]);
        $byName = $this->rule(['zone_id' => 'Delhi NCR', 'vehicle_type_id' => VehicleType::factory()->create(['code' => 'auto'])->id]);
        $unknown = $this->rule(['zone_id' => 'mars', 'vehicle_type_id' => VehicleType::factory()->create(['code' => 'suv'])->id]);
        $newer = $this->rule(['zone_id' => (string) $this->jaipur->id, 'driver_earn_percentage' => 90]);

        $migration = require database_path('migrations/2026_11_26_090000_link_fare_rules_to_service_zones.php');
        $migration->down();
        $migration->up();

        $this->assertSame((string) $this->jaipur->id, $byCode->fresh()->zone_id);
        $this->assertSame((string) $this->delhi->id, $byName->fresh()->zone_id);
        $this->assertSame('mars', $unknown->fresh()->zone_id);
        // Two active Jaipur rules for one vehicle: the newest stays active.
        $this->assertFalse($byCode->fresh()->is_active);
        $this->assertTrue($newer->fresh()->is_active);
    }

    public function test_migration_keeps_the_rule_riders_were_already_priced_by(): void
    {
        // The id-keyed rule priced Delhi rides; a newer rule typed with the
        // zone name was never applied by the fare engine.
        $applied = $this->rule(['zone_id' => (string) $this->delhi->id, 'base_fare' => 90]);
        $byName = $this->rule(['zone_id' => ' delhi ncr ', 'base_fare' => 300]);
        $blank = $this->rule(['zone_id' => '   ', 'is_active' => false]);

        $migration = require database_path('migrations/2026_11_26_090000_link_fare_rules_to_service_zones.php');
        $migration->down();
        $migration->up();

        $this->assertSame((string) $this->delhi->id, $byName->fresh()->zone_id);
        $this->assertTrue($applied->fresh()->is_active);
        $this->assertFalse($byName->fresh()->is_active);
        $this->assertNull($blank->fresh()->zone_id);

        $this->postJson('/api/v1/rides/estimate', $this->body(self::DELHI, self::DELHI_DROP))
            ->assertOk()
            ->assertJsonPath('data.0.base_fare', 90);
    }

    /**
     * Book through the customer API (fare locked from the pickup zone), then
     * hand the ride to a driver mid-trip and paid online.
     *
     * @param  array{lat: float, lng: float}  $pickup
     * @param  array{lat: float, lng: float}  $drop
     */
    private function bookAndStart(array $pickup, array $drop): Ride
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $booked = $this->postJson('/api/v1/rides', $this->body($pickup, $drop) + ['payment_method' => 'cash'], $this->headers($customer))->assertCreated();
        $this->app['auth']->forgetGuards();

        $driverUser = User::factory()->create(['user_type' => 'driver']);
        $driver = Driver::create([
            'user_id' => $driverUser->id,
            'vehicle_type_id' => $this->cab->id,
            'status' => 'approved',
            'is_online' => true,
            'is_busy' => true,
            'is_verified' => true,
            'vehicle_number' => 'RJ14PD'.random_int(1000, 9999),
            'vehicle_model' => 'Maruti Alto',
            'vehicle_color' => 'White',
            'license_number' => 'RJ14'.random_int(100000, 999999),
            'license_expiry' => now()->addYears(3),
        ]);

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

        return $ride->fresh();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function rule(array $overrides = []): FareRule
    {
        return FareRule::factory()->create(array_merge(['vehicle_type_id' => $this->cab->id, 'is_active' => true], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'vehicle_type_id' => $this->cab->id,
            'base_fare' => 80,
            'per_km' => 15,
            'per_minute' => 2,
            'minimum_fare' => 80,
        ], $overrides);
    }

    /**
     * @param  array{lat: float, lng: float}  $center
     */
    private function zone(string $name, string $code, array $center): Zone
    {
        $d = 0.2;

        return Zone::create([
            'name' => $name,
            'code' => $code,
            'type' => 'multi',
            'city' => explode(' ', $name)[0],
            'country' => 'IN',
            'ride_enabled' => true,
            'allow_ride_drop_outside_zone' => true,
            'priority' => 10,
            'is_active' => true,
            'polygon' => [
                ['lat' => $center['lat'] - $d, 'lng' => $center['lng'] - $d],
                ['lat' => $center['lat'] - $d, 'lng' => $center['lng'] + $d],
                ['lat' => $center['lat'] + $d, 'lng' => $center['lng'] + $d],
                ['lat' => $center['lat'] + $d, 'lng' => $center['lng'] - $d],
            ],
        ]);
    }

    /**
     * @param  array{lat: float, lng: float}  $pickup
     * @param  array{lat: float, lng: float}  $drop
     * @return array<string, mixed>
     */
    private function body(array $pickup, array $drop): array
    {
        return [
            'pickup_latitude' => $pickup['lat'],
            'pickup_longitude' => $pickup['lng'],
            'destination_latitude' => $drop['lat'],
            'destination_longitude' => $drop['lng'],
            'vehicle_type_id' => $this->cab->id,
        ];
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
    }

    /**
     * @return array<string, string>
     */
    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }
}
