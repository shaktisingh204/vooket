<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorSubscription;
use App\Models\VendorSubscriptionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R4-4: covers the `vendor.plan` middleware wired to POST /vendor/ad-campaigns
 * (402 without an active subscription, 403 when the plan does not list the
 * `ads` feature, 201 happy path) and the self-service subscribe endpoint.
 */
class VendorSubscriptionEnforcementTest extends TestCase
{
    use RefreshDatabase;

    public function test_vendor_without_subscription_cannot_create_ad_campaign(): void
    {
        $vendor = $this->makeVendor();
        Sanctum::actingAs($vendor->user);

        $response = $this->postJson('/api/v1/vendor/ad-campaigns', [
            'type' => 'search_boost',
            'budget' => 500,
        ]);

        $response->assertStatus(402);
    }

    public function test_vendor_without_plan_feature_is_rejected(): void
    {
        $vendor = $this->makeVendor();
        $plan = VendorSubscriptionPlan::create([
            'name' => 'Starter',
            'slug' => 'starter-'.uniqid(),
            'monthly_price' => 199,
            'features' => ['priority_rank' => 1],
            'is_active' => true,
        ]);
        VendorSubscription::create([
            'vendor_id' => $vendor->id,
            'plan_id' => $plan->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'status' => VendorSubscription::STATUS_ACTIVE,
        ]);

        Sanctum::actingAs($vendor->user);

        $response = $this->postJson('/api/v1/vendor/ad-campaigns', [
            'type' => 'search_boost',
            'budget' => 500,
        ]);

        $response->assertStatus(403);
    }

    public function test_vendor_with_plan_feature_can_create_ad_campaign(): void
    {
        $vendor = $this->makeVendor();
        $plan = VendorSubscriptionPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-'.uniqid(),
            'monthly_price' => 999,
            'features' => ['ads' => true, 'priority_rank' => 2],
            'is_active' => true,
        ]);
        VendorSubscription::create([
            'vendor_id' => $vendor->id,
            'plan_id' => $plan->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'status' => VendorSubscription::STATUS_ACTIVE,
        ]);

        Sanctum::actingAs($vendor->user);

        $response = $this->postJson('/api/v1/vendor/ad-campaigns', [
            'type' => 'search_boost',
            'budget' => 500,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('vendor_ad_campaigns', [
            'vendor_id' => $vendor->id,
            'type' => 'search_boost',
        ]);
    }

    public function test_vendor_can_subscribe_to_an_active_plan(): void
    {
        $vendor = $this->makeVendor();
        $plan = VendorSubscriptionPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-'.uniqid(),
            'monthly_price' => 999,
            'features' => ['ads' => true],
            'is_active' => true,
        ]);

        Sanctum::actingAs($vendor->user);

        $response = $this->postJson('/api/v1/vendor/subscriptions', [
            'plan_id' => $plan->id,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('vendor_subscriptions', [
            'vendor_id' => $vendor->id,
            'plan_id' => $plan->id,
            'status' => VendorSubscription::STATUS_ACTIVE,
        ]);
    }

    private function makeVendor(): Vendor
    {
        $role = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $user = User::factory()->create(['user_type' => 'vendor']);
        $user->roles()->attach($role->id);
        $vendor = Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Spice Villa '.uniqid(),
            'vendor_type' => 'restaurant',
            'owner_name' => 'Owner',
            'phone' => '9100000'.str_pad((string) random_int(100, 999), 3, '0'),
            'status' => 'approved',
        ]);
        $user->setRelation('vendor', $vendor);

        return $vendor;
    }
}
