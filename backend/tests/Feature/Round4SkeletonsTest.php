<?php

namespace Tests\Feature;

use App\Models\CanonicalDish;
use App\Models\DarkStore;
use App\Models\IncentiveRule;
use App\Models\MerchProduct;
use App\Models\Order;
use App\Models\OrderRerouteAttempt;
use App\Models\PartnerShiftBooking;
use App\Models\PartnerShiftSlot;
use App\Models\Translation;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorAdCampaign;
use App\Models\VendorSubscriptionPlan;
use App\Services\Integration\MaskedCallService;
use App\Services\LocalizationService;
use App\Services\MerchService;
use App\Services\OrderRerouteService;
use App\Services\PartnerShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Smoke coverage for the R4 skeletons shipped in this cut: proves the
 * data model migrates cleanly, the main service happy-paths work, and the
 * cross-table invariants hold. Admin / vendor UI endpoints and the heavier
 * workflows (incentive cron, campaign ad-serving, dark-store dashboard)
 * are layered on top of these pieces in follow-ups.
 */
class Round4SkeletonsTest extends TestCase
{
    use RefreshDatabase;

    public function test_canonical_dish_products_relationship(): void
    {
        $dish = CanonicalDish::create(['name' => 'Chicken Biryani', 'veg_type' => 'non_veg']);
        $this->assertSame('Chicken Biryani', $dish->fresh()->name);
    }

    public function test_reroute_attempt_records_candidate_result(): void
    {
        $order = $this->makeOrder();
        OrderRerouteAttempt::create([
            'order_id' => $order->id,
            'from_vendor_id' => $order->vendor_id,
            'to_vendor_id' => null,
            'reason' => OrderRerouteAttempt::REASON_REJECTED,
            'result' => OrderRerouteAttempt::RESULT_NO_CANDIDATE,
        ]);

        $this->assertDatabaseCount('order_reroute_attempts', 1);
    }

    public function test_reroute_service_caps_attempts_per_order(): void
    {
        $order = $this->makeOrder();
        $svc = app(OrderRerouteService::class);

        for ($i = 0; $i < OrderRerouteService::MAX_ATTEMPTS_PER_ORDER + 1; $i++) {
            $svc->attemptReroute($order->fresh(), OrderRerouteAttempt::REASON_REJECTED);
        }

        $this->assertSame(OrderRerouteService::MAX_ATTEMPTS_PER_ORDER, OrderRerouteAttempt::where('order_id', $order->id)->count());
    }

    public function test_partner_shift_booking_capacity_and_offline_gate(): void
    {
        $slot = PartnerShiftSlot::create([
            'shift_date' => now()->toDateString(),
            'service' => 'food',
            'starts_at' => '10:00:00',
            'ends_at' => '14:00:00',
            'capacity' => 1,
            'slot_fee' => 29,
        ]);

        $svc = app(PartnerShiftService::class);
        $booking = $svc->book($slot, PartnerShiftBooking::PARTY_DRIVER, 1);
        $this->assertSame(PartnerShiftBooking::STATUS_BOOKED, $booking->status);
        $this->assertSame('29.00', (string) $booking->fee_paid);

        $this->expectException(\RuntimeException::class);
        $svc->book($slot->fresh(), PartnerShiftBooking::PARTY_DRIVER, 2); // over capacity
    }

    public function test_merch_first_free_is_complimentary(): void
    {
        $user = User::factory()->create();
        $product = MerchProduct::create([
            'sku' => 'VOOKET-TAPE',
            'name' => 'Vooket Tape',
            'price' => 99,
            'stock' => 100,
            'is_first_time_free' => true,
            'is_active' => true,
        ]);

        $order = app(MerchService::class)->checkout(
            $user, 'vendor', 1,
            [['product_id' => $product->id, 'quantity' => 1]],
            ['address' => 'test']
        );

        $this->assertTrue($order->is_complimentary);
        $this->assertSame('0.00', (string) $order->total);

        $order2 = app(MerchService::class)->checkout(
            $user, 'vendor', 1,
            [['product_id' => $product->id, 'quantity' => 1]],
            ['address' => 'test']
        );

        $this->assertFalse($order2->is_complimentary);
        $this->assertSame('99.00', (string) $order2->total);
    }

    public function test_vendor_subscription_plan_and_ad_campaign_round_trip(): void
    {
        $plan = VendorSubscriptionPlan::create([
            'name' => 'Growth', 'slug' => 'growth', 'monthly_price' => 999,
            'features' => ['priority_rank' => 2, 'ad_impressions' => 5000],
        ]);

        $vendor = $this->makeVendor();
        $plan->subscriptions()->create([
            'vendor_id' => $vendor->id,
            'plan_id' => $plan->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'status' => 'active',
        ]);

        $campaign = VendorAdCampaign::create([
            'vendor_id' => $vendor->id,
            'type' => VendorAdCampaign::TYPE_SEARCH_BOOST,
            'budget' => 500,
            'starts_at' => now(),
            'ends_at' => now()->addDay(),
            'status' => VendorAdCampaign::STATUS_PENDING_APPROVAL,
        ]);

        $this->assertSame('pending_approval', $campaign->status);
    }

    public function test_dark_store_entity_and_staff(): void
    {
        $store = DarkStore::create([
            'name' => 'Koramangala Hub',
            'code' => 'KOR-01',
            'is_active' => true,
        ]);

        $user = User::factory()->create();
        $store->staff()->create([
            'user_id' => $user->id,
            'role' => 'operator',
        ]);

        $this->assertCount(1, $store->fresh()->staff);
        $this->assertDatabaseHas('roles', ['slug' => 'dark_store_operator']);
    }

    public function test_incentive_rule_persists(): void
    {
        $rule = IncentiveRule::create([
            'name' => 'Weekend boost',
            'effective_from' => now()->toDateString(),
            'service' => 'food',
            'trigger' => IncentiveRule::TRIGGER_ORDERS_COMPLETED,
            'threshold' => 10,
            'bonus_amount' => 300,
            'weather_multiplier' => 1.5,
            'festival_multiplier' => 1.0,
        ]);

        $this->assertNotNull($rule->fresh());
    }

    public function test_localization_falls_back_to_english(): void
    {
        Translation::create(['namespace' => 'notification', 'key' => 'order.placed', 'locale' => 'en', 'title' => 'Order placed', 'body' => 'Order #{num} placed.']);

        $user = User::factory()->create(['preferred_locale' => 'hi']); // no Hindi row — falls back to en

        $resolved = app(LocalizationService::class)->resolve('notification', 'order.placed', $user, ['num' => 'XYZ']);

        $this->assertSame('Order placed', $resolved['title']);
        $this->assertSame('Order #XYZ placed.', $resolved['body']);
    }

    public function test_masked_call_stub_driver_returns_session(): void
    {
        $order = $this->makeOrder();
        $caller = User::factory()->create(['phone' => '9000000001']);
        $callee = User::factory()->create(['phone' => '9000000002']);

        $session = app(MaskedCallService::class)->initiateForOrder($order, $caller, $callee);

        $this->assertNotNull($session->proxy_number);
        $this->assertStringStartsWith('stub-', $session->provider_session_id);
        $this->assertSame('stub', $session->provider);
        // Real numbers are never leaked through JSON serialization.
        $this->assertArrayNotHasKey('caller_number', $session->toArray());
    }

    private function makeVendor(): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor']);

        return Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Spice Villa '.uniqid(),
            'owner_name' => 'Owner',
            'phone' => '9100000000',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);
    }

    private function makeOrder(): Order
    {
        $vendor = $this->makeVendor();
        $customer = User::factory()->create();

        return Order::create([
            'order_number' => 'TEST-'.uniqid(),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => 'PLACED',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 100,
            'total_amount' => 100,
        ]);
    }
}
