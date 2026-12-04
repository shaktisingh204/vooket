<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Driver;
use App\Models\PartnerPenalty;
use App\Models\PartnerPenaltyReason;
use App\Models\User;
use App\Services\PartnerPenaltyService;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R4-9d: once a driver / partner crosses the admin-set daily cancellation
 * cap, a secondary `daily_cancel_cap` penalty fires. Idempotent per
 * (party, day).
 */
class PartnerDailyCancelCapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ConfigurationSeeder::class);

        // Switch auto-penalties on and enable both the primary release reason
        // and the cap reason so the service can act.
        AppSetting::updateOrCreate(
            ['group' => 'partner_penalties', 'key' => 'auto_penalties_enabled'],
            ['label' => 'Auto penalties enabled', 'value' => 'true', 'type' => 'boolean', 'sort_order' => 1]
        );
        AppSetting::updateOrCreate(
            ['group' => 'partner_penalties', 'key' => 'daily_cancel_cap'],
            ['label' => 'Daily cancellation cap', 'value' => '3', 'type' => 'number', 'sort_order' => 20]
        );

        PartnerPenaltyReason::updateOrCreate(
            ['code' => 'daily_cancel_cap'],
            [
                'label' => 'Daily cancellation cap exceeded',
                'applies_to' => 'all',
                'charge_type' => 'fixed',
                'amount' => 100,
                'min_amount' => 0,
                'max_amount' => 0,
                'is_enabled' => true,
                'requires_note' => false,
                'auto_trigger' => PartnerPenaltyReason::TRIGGER_DAILY_CANCEL_CAP,
                'auto_apply' => true,
                'is_system' => true,
                'sort_order' => 90,
            ]
        );
    }

    public function test_cap_penalty_fires_only_after_threshold_is_crossed(): void
    {
        $driver = $this->driver();
        $service = app(PartnerPenaltyService::class);

        // Three prior same-day cancels — still at the cap of 3, so the
        // penalty must not fire (R4-9d: "on the 4th").
        $this->preloadCancels($driver, 3);
        $this->assertNull($service->evaluateDailyCancelCap(PartnerPenalty::PARTY_DRIVER, $driver));

        // The fourth cancel takes the count past the cap — penalty fires.
        $this->preloadCancels($driver, 1);
        $penalty = $service->evaluateDailyCancelCap(PartnerPenalty::PARTY_DRIVER, $driver);

        $this->assertNotNull($penalty);
        $this->assertSame(PartnerPenaltyReason::TRIGGER_DAILY_CANCEL_CAP, $penalty->trigger);
    }

    public function test_cap_penalty_fires_once_per_day(): void
    {
        $driver = $this->driver();
        $service = app(PartnerPenaltyService::class);

        // Four same-day cancels — one over the cap. The first evaluate
        // fires the penalty; the second finds the dedupe row and returns
        // null (idempotent per (party, day)).
        $this->preloadCancels($driver, 4);
        $first = $service->evaluateDailyCancelCap(PartnerPenalty::PARTY_DRIVER, $driver);
        $second = $service->evaluateDailyCancelCap(PartnerPenalty::PARTY_DRIVER, $driver);

        $this->assertNotNull($first);
        $this->assertNull($second, 'Evaluator must be idempotent per (party, day).');
    }

    public function test_cap_disabled_when_setting_is_zero(): void
    {
        AppSetting::where('key', 'daily_cancel_cap')->update(['value' => '0']);

        $driver = $this->driver();
        $this->preloadCancels($driver, 5);

        $this->assertNull(app(PartnerPenaltyService::class)->evaluateDailyCancelCap(PartnerPenalty::PARTY_DRIVER, $driver));
    }

    private function driver(): Driver
    {
        $user = User::factory()->create(['user_type' => 'driver']);

        return Driver::create([
            'user_id' => $user->id,
            'name' => 'Test Driver',
            'phone' => '9100000001',
            'vehicle_type' => 'bike',
            'vehicle_number' => 'KA01AB1234',
            'status' => 'approved',
            'is_active' => true,
        ]);
    }

    private function preloadCancels(Driver $driver, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            PartnerPenalty::create([
                'penalty_number' => 'TEST'.uniqid().$i,
                'party_type' => PartnerPenalty::PARTY_DRIVER,
                'driver_id' => $driver->id,
                'reason_id' => PartnerPenaltyReason::where('code', 'rejected_after_accept')->value('id'),
                'reason_code' => 'rejected_after_accept',
                'reason_label' => 'Rejected after accept',
                'trigger' => PartnerPenaltyReason::TRIGGER_REJECTED_AFTER_ACCEPT,
                'amount' => 50,
                'status' => PartnerPenalty::STATUS_APPLIED,
                'source' => PartnerPenalty::SOURCE_AUTO,
                'event_key' => 'test:'.uniqid().$i,
                'description' => 'Test cancel',
            ]);
        }
    }
}
