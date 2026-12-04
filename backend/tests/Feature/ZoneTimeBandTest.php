<?php

namespace Tests\Feature;

use App\Exceptions\PaymentMethodNotAllowedException;
use App\Models\Role;
use App\Models\User;
use App\Models\Zone;
use App\Models\ZoneTimeBand;
use App\Services\Maps\ZoneService;
use App\Services\Maps\ZoneTimeBandService;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Time-of-day bands (R4-1): a band narrows a zone's effective delivery
 * radius for a service and restricts payment methods inside that window.
 */
class ZoneTimeBandTest extends TestCase
{
    use RefreshDatabase;

    private Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->seed(ConfigurationSeeder::class);

        $this->zone = Zone::create([
            'name' => 'Central',
            'code' => 'CEN-'.Str::upper(Str::random(5)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            'center_latitude' => 12.9716,
            'center_longitude' => 77.5946,
            'radius_km' => 10,
            'food_partner_search_radius_km' => 10,
            'grocery_partner_search_radius_km' => 10,
            'is_active' => true,
        ]);
    }

    public function test_current_band_matches_only_within_window(): void
    {
        ZoneTimeBand::factory()->for($this->zone)->covering('16:30', '17:30')->create();

        $service = app(ZoneTimeBandService::class);

        $this->assertNull($service->currentBand($this->zone, 'food', Carbon::parse('2026-11-29 15:00')));
        $this->assertNotNull($service->currentBand($this->zone, 'food', Carbon::parse('2026-11-29 17:00')));
        $this->assertNull($service->currentBand($this->zone, 'food', Carbon::parse('2026-11-29 17:30')));
    }

    public function test_effective_radius_narrows_but_never_widens(): void
    {
        ZoneTimeBand::factory()->for($this->zone)->covering('16:30', '17:30')->create([
            'radius_km' => 7,
        ]);

        $service = app(ZoneTimeBandService::class);

        // Outside the band the baseline is returned unchanged.
        $this->assertSame(10.0, $service->effectiveRadiusKm($this->zone, 'food', 10.0, Carbon::parse('2026-11-29 09:00')));

        // Inside, the band's 7 km caps the baseline.
        $this->assertSame(7.0, $service->effectiveRadiusKm($this->zone, 'food', 10.0, Carbon::parse('2026-11-29 17:00')));

        // Baseline tighter than the band wins: the band never widens.
        $this->assertSame(5.0, $service->effectiveRadiusKm($this->zone, 'food', 5.0, Carbon::parse('2026-11-29 17:00')));
    }

    public function test_cod_blocked_during_online_only_band(): void
    {
        ZoneTimeBand::factory()->for($this->zone)->covering('16:30', '17:30')->codBlocked()->create();

        $service = app(ZoneTimeBandService::class);

        // Outside the band: COD is allowed.
        $service->assertPaymentAllowed($this->zone, 'food', 'cash_on_delivery', Carbon::parse('2026-11-29 15:00'));

        $this->expectException(PaymentMethodNotAllowedException::class);
        $service->assertPaymentAllowed($this->zone, 'food', 'cash_on_delivery', Carbon::parse('2026-11-29 17:00'));
    }

    public function test_online_allowed_during_cod_blocked_band(): void
    {
        ZoneTimeBand::factory()->for($this->zone)->covering('16:30', '17:30')->codBlocked()->create();

        $service = app(ZoneTimeBandService::class);

        // Online is still fine inside the band.
        $service->assertPaymentAllowed($this->zone, 'food', 'online', Carbon::parse('2026-11-29 17:00'));

        // Wallet is never blocked by a band.
        $service->assertPaymentAllowed($this->zone, 'food', 'wallet', Carbon::parse('2026-11-29 17:00'));

        $this->assertTrue(true);
    }

    public function test_higher_priority_band_wins_when_two_overlap_on_different_days(): void
    {
        ZoneTimeBand::factory()->for($this->zone)->covering('16:30', '17:30')->create([
            'day_of_week' => null,
            'priority' => 50,
            'radius_km' => 7,
        ]);
        ZoneTimeBand::factory()->for($this->zone)->covering('16:30', '17:30')->create([
            'day_of_week' => Carbon::parse('2026-11-29')->dayOfWeek,
            'priority' => 500,
            'radius_km' => 3,
        ]);

        $service = app(ZoneTimeBandService::class);

        // Sunday-specific override at priority 500 beats the everyday 50.
        $this->assertSame(3.0, $service->effectiveRadiusKm($this->zone, 'food', 10.0, Carbon::parse('2026-11-29 17:00')));
    }

    public function test_past_midnight_band_matches_both_sides(): void
    {
        ZoneTimeBand::factory()->for($this->zone)->covering('22:00', '02:00')->create();

        $service = app(ZoneTimeBandService::class);

        $this->assertNotNull($service->currentBand($this->zone, 'food', Carbon::parse('2026-11-29 23:30')));
        $this->assertNotNull($service->currentBand($this->zone, 'food', Carbon::parse('2026-11-30 01:00')));
        $this->assertNull($service->currentBand($this->zone, 'food', Carbon::parse('2026-11-30 03:00')));
    }

    public function test_band_message_without_label_has_no_duplicate_sentence(): void
    {
        ZoneTimeBand::factory()
            ->for($this->zone)
            ->covering('16:30', '17:30')
            ->codBlocked()
            ->create([
                'label' => null,
            ]);

        $service = app(ZoneTimeBandService::class);

        try {
            $service->assertPaymentAllowed($this->zone, 'food', 'cash_on_delivery', Carbon::parse('2026-11-29 17:00'));
            $this->fail('Expected PaymentMethodNotAllowedException was not thrown.');
        } catch (PaymentMethodNotAllowedException $exception) {
            $this->assertMatchesRegularExpression(
                '/^Cash on delivery is unavailable in this zone right now\. \(until .+?\)$/',
                $exception->getMessage()
            );
        }
    }

    public function test_admin_crud_endpoints_round_trip(): void
    {
        $admin = User::factory()->create();
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin->roles()->sync([$role->id]);
        Sanctum::actingAs($admin);

        $zoneId = $this->zone->id;

        // Create
        $create = $this->postJson("/api/v1/admin/zones/{$zoneId}/time-bands", [
            'service' => ZoneService::SERVICE_FOOD,
            'starts_at' => '16:30',
            'ends_at' => '17:30',
            'radius_km' => 7,
            'cod_enabled' => false,
            'online_enabled' => true,
            'label' => 'Online-only window',
            'priority' => 100,
            'is_active' => true,
        ])->assertCreated()->json('data');

        $this->assertSame('food', $create['service']);
        $bandId = $create['id'];

        // Index
        $this->getJson("/api/v1/admin/zones/{$zoneId}/time-bands")
            ->assertOk()
            ->assertJsonPath('data.bands.0.id', $bandId);

        // Reject an overlapping create.
        $this->postJson("/api/v1/admin/zones/{$zoneId}/time-bands", [
            'service' => ZoneService::SERVICE_FOOD,
            'starts_at' => '17:00',
            'ends_at' => '18:00',
            'radius_km' => 6,
        ])->assertStatus(422);

        // Update
        $this->putJson("/api/v1/admin/zones/{$zoneId}/time-bands/{$bandId}", [
            'service' => ZoneService::SERVICE_FOOD,
            'starts_at' => '16:30',
            'ends_at' => '17:30',
            'radius_km' => 6,
            'cod_enabled' => false,
            'online_enabled' => true,
            'priority' => 100,
            'is_active' => true,
        ])->assertOk()->assertJsonPath('data.radius_km', 6);

        // Destroy
        $this->deleteJson("/api/v1/admin/zones/{$zoneId}/time-bands/{$bandId}")->assertOk();
        $this->assertDatabaseMissing('zone_time_bands', ['id' => $bandId]);
    }
}
