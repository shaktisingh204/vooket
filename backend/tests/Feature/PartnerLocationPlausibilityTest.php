<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PartnerLocationPlausibilityTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_LAT = 12.9716;

    private const BASE_LNG = 77.5946;

    /** Roughly 5 km north of the base point. */
    private const FAR_LAT = 13.0166;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        config([
            'tracking.location_min_interval_seconds' => 0,
            'tracking.max_plausible_speed_kmh' => 150,
            'tracking.location_jump_tolerance_km' => 0.5,
            'tracking.location_reanchor_after_pings' => 3,
        ]);
    }

    public function test_long_move_after_time_offline_is_accepted(): void
    {
        // 5 km in 10 minutes is 30 km/h; the old fixed 1.5 km cap rejected it forever.
        $partner = $this->makePartner(lastSeen: now()->subMinutes(10));

        $this->ping($partner, self::FAR_LAT, self::BASE_LNG)->assertOk();

        $this->assertEqualsWithDelta(self::FAR_LAT, (float) $partner->fresh()->latitude, 0.00001);
    }

    public function test_partner_who_moved_far_overnight_is_not_locked_out(): void
    {
        $partner = $this->makePartner(lastSeen: now()->subDay());

        $this->ping($partner, 13.3000, 77.9000)->assertOk();
    }

    public function test_implausible_jump_is_rejected_and_logged(): void
    {
        Log::spy();
        $partner = $this->makePartner(lastSeen: now()->subSeconds(10));

        $this->ping($partner, self::FAR_LAT, self::BASE_LNG)->assertStatus(422);

        $this->assertEqualsWithDelta(self::BASE_LAT, (float) $partner->fresh()->latitude, 0.00001);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => str_contains($message, 'implausible')
                && $context['partner_id'] === $partner->id
                && $context['implied_speed_kmh'] > 150)
            ->once();
    }

    public function test_small_gps_jitter_is_accepted_even_on_back_to_back_pings(): void
    {
        $partner = $this->makePartner(lastSeen: now()->subSecond());

        // ~300 m: within the noise tolerance.
        $this->ping($partner, self::BASE_LAT + 0.0027, self::BASE_LNG)->assertOk();
    }

    public function test_reported_accuracy_widens_the_tolerance(): void
    {
        $partner = $this->makePartner(lastSeen: now()->subSecond());

        // ~1.1 km with a 800 m accuracy circle is plausible noise.
        $this->ping($partner, self::BASE_LAT + 0.0099, self::BASE_LNG, accuracy: 800)->assertOk();
    }

    public function test_repeated_consistent_jumps_reanchor_instead_of_locking_out(): void
    {
        $partner = $this->makePartner(lastSeen: now());

        $this->ping($partner, self::FAR_LAT, self::BASE_LNG)->assertStatus(422);
        $this->travel(10)->seconds();
        $this->ping($partner, self::FAR_LAT + 0.0005, self::BASE_LNG)->assertStatus(422);
        $this->travel(10)->seconds();
        $this->ping($partner, self::FAR_LAT, self::BASE_LNG)->assertOk();

        $this->assertEqualsWithDelta(self::FAR_LAT, (float) $partner->fresh()->latitude, 0.00001);
    }

    public function test_inconsistent_garbage_pings_do_not_reanchor(): void
    {
        $partner = $this->makePartner(lastSeen: now());

        $this->ping($partner, self::FAR_LAT, self::BASE_LNG)->assertStatus(422);
        $this->ping($partner, 55.7558, 37.6173)->assertStatus(422);
        $this->ping($partner, self::FAR_LAT, self::BASE_LNG)->assertStatus(422);

        $this->assertEqualsWithDelta(self::BASE_LAT, (float) $partner->fresh()->latitude, 0.00001);
    }

    private function ping(DeliveryPartner $partner, float $latitude, float $longitude, ?float $accuracy = null)
    {
        Sanctum::actingAs($partner->user, ['*']);

        return $this->postJson('/api/v1/delivery-partner/location', array_filter([
            'latitude' => $latitude,
            'longitude' => $longitude,
            'accuracy' => $accuracy,
        ], fn ($value) => $value !== null));
    }

    private function makePartner($lastSeen): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => false,
            'latitude' => self::BASE_LAT,
            'longitude' => self::BASE_LNG,
            'last_location_at' => $lastSeen,
        ]);
    }

    public function test_offline_partner_without_active_job_cannot_stream_location(): void
    {
        $partner = $this->makePartner(lastSeen: now()->subMinutes(10));
        $partner->update(['is_online' => false]);

        $this->ping($partner, self::BASE_LAT + 0.001, self::BASE_LNG)->assertStatus(409);

        $this->assertEqualsWithDelta(self::BASE_LAT, (float) $partner->fresh()->latitude, 0.00001);
    }
}
