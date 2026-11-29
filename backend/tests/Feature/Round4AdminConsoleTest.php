<?php

namespace Tests\Feature;

use App\Models\CanonicalDish;
use App\Models\IncentiveRule;
use App\Models\PushToken;
use App\Models\Role;
use App\Models\Translation;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorAdCampaign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Smoke coverage for the Round 4 admin console API: list + create for the
 * tabs that back it, so a regression in routing or validation shows up.
 */
class Round4AdminConsoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_merch_product_crud(): void
    {
        $this->asAdmin();

        $create = $this->postJson('/api/v1/admin/merch/products', [
            'sku' => 'TEST-SKU',
            'name' => 'Vooket Tape',
            'price' => 99,
            'stock' => 50,
            'is_first_time_free' => true,
            'is_active' => true,
        ])->assertCreated()->json('data.product');

        $this->assertDatabaseHas('merch_products', ['id' => $create['id'], 'sku' => 'TEST-SKU']);

        $this->getJson('/api/v1/admin/merch/products')
            ->assertOk()
            ->assertJsonPath('data.products.0.sku', 'TEST-SKU');
    }

    public function test_subscription_plan_create_and_list(): void
    {
        $this->asAdmin();

        $this->postJson('/api/v1/admin/vendor-subscription-plans', [
            'name' => 'Growth',
            'monthly_price' => 999,
            'features' => ['priority_rank' => 2],
            'is_active' => true,
        ])->assertCreated();

        $this->getJson('/api/v1/admin/vendor-subscription-plans')
            ->assertOk()
            ->assertJsonCount(1, 'data.plans');
    }

    public function test_ad_campaign_review_flow(): void
    {
        $this->asAdmin();

        $vendor = Vendor::create([
            'user_id' => User::factory()->create()->id,
            'business_name' => 'Spice '.uniqid(),
            'owner_name' => 'Owner',
            'phone' => '9100000001',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);

        $campaign = VendorAdCampaign::create([
            'vendor_id' => $vendor->id,
            'type' => VendorAdCampaign::TYPE_SEARCH_BOOST,
            'budget' => 500,
            'starts_at' => now(),
            'ends_at' => now()->addDay(),
            'status' => VendorAdCampaign::STATUS_PENDING_APPROVAL,
        ]);

        $this->postJson("/api/v1/admin/vendor-ad-campaigns/{$campaign->id}/review", ['action' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.campaign.status', 'active');

        $this->assertNotNull($campaign->fresh()->approved_at);
    }

    public function test_incentive_rule_create(): void
    {
        $this->asAdmin();

        $this->postJson('/api/v1/admin/incentive-rules', [
            'name' => 'Weekend boost',
            'effective_from' => now()->toDateString(),
            'service' => 'food',
            'trigger' => IncentiveRule::TRIGGER_ORDERS_COMPLETED,
            'threshold' => 10,
            'bonus_amount' => 300,
            'is_active' => true,
        ])->assertCreated();

        $this->assertDatabaseCount('incentive_rules', 1);
    }

    public function test_shift_slot_create_and_delete(): void
    {
        $this->asAdmin();

        $id = $this->postJson('/api/v1/admin/partner-shift-slots', [
            'shift_date' => now()->toDateString(),
            'service' => 'food',
            'starts_at' => '10:00:00',
            'ends_at' => '14:00:00',
            'capacity' => 5,
            'slot_fee' => 29,
        ])->assertCreated()->json('data.slot.id');

        $this->deleteJson("/api/v1/admin/partner-shift-slots/{$id}")->assertOk();
        $this->assertDatabaseMissing('partner_shift_slots', ['id' => $id]);
    }

    public function test_canonical_dish_create(): void
    {
        $this->asAdmin();

        $this->postJson('/api/v1/admin/canonical-dishes', [
            'name' => 'Chicken Biryani',
            'veg_type' => CanonicalDish::NON_VEG,
        ])->assertCreated();

        $this->assertDatabaseCount('canonical_dishes', 1);
    }

    public function test_translation_upsert_and_delete(): void
    {
        $this->asAdmin();

        $this->postJson('/api/v1/admin/translations', [
            'namespace' => 'notification',
            'key' => 'order.placed',
            'locale' => 'hi',
            'title' => 'ऑर्डर प्लेस हो गया',
            'body' => 'ऑर्डर #{num} प्लेस हो गया है।',
        ])->assertOk();

        $this->postJson('/api/v1/admin/translations', [
            'namespace' => 'notification',
            'key' => 'order.placed',
            'locale' => 'hi',
            'title' => 'Updated title',
            'body' => 'Updated body',
        ])->assertOk();

        $this->assertDatabaseCount('translations', 1);
        $this->assertSame('Updated title', Translation::first()->title);
    }

    public function test_masked_calls_index(): void
    {
        $this->asAdmin();
        $this->getJson('/api/v1/admin/masked-calls')->assertOk();
    }

    public function test_push_test_reports_provider_state(): void
    {
        $admin = $this->asAdmin();

        $user = User::factory()->create();
        PushToken::create([
            'user_id' => $user->id,
            'token' => 'ExponentPushToken[abc123]',
            'provider' => 'expo',
            'platform' => 'android',
            'app_id' => 'customer',
            'last_used_at' => null,
        ]);

        $resp = $this->postJson('/api/v1/admin/push-test', [
            'user_id' => $user->id,
        ])->assertOk();

        $resp->assertJsonStructure([
            'data' => ['user', 'tokens', 'sent_to', 'provider_configured'],
        ]);
    }

    private function asAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super admin', 'description' => 'Super admin', 'is_system' => true]);
        $admin->roles()->syncWithoutDetaching([$role->id]);

        Sanctum::actingAs($admin);

        return $admin;
    }
}
