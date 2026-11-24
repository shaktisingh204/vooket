<?php

namespace Tests\Feature;

use App\Exceptions\DeliveryConfigurationException;
use App\Models\Address;
use App\Models\AppSetting;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\CustomerAccountEvent;
use App\Models\CustomerLevelTier;
use App\Models\CustomerMembership;
use App\Models\DeliveryPartner;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Services\Delivery\ZoneWeatherService;
use App\Services\DeliveryPartnerRankService;
use App\Services\GoldMembershipService;
use App\Services\OrderBillService;
use App\Services\OrderService;
use App\Services\Pricing\DeliveryDistanceRuleService;
use App\Services\Pricing\PricingOptionsService;
use App\Services\Pricing\ZoneDeliveryConfigService;
use App\Services\WalletService;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin Ranks section (customer + delivery partner ranks) and Vooket Gold:
 * plans, wallet purchase, admin grant/cancel, and the separate Gold
 * discount line in cart and order pricing.
 */
class RanksAndGoldMembershipTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 12.9716;

    private const LNG = 77.5946;

    public function test_ranks_need_loyalty_permissions_and_save_customer_rank_benefits(): void
    {
        Sanctum::actingAs($this->makeAdminWithPermissions('support_admin', ['users.view']), ['*']);
        $this->getJson('/api/v1/admin/ranks')->assertForbidden();

        Sanctum::actingAs($this->makeAdminWithPermissions('marketing_admin', ['loyalty.view', 'loyalty.update']), ['*']);
        $this->getJson('/api/v1/admin/ranks')
            ->assertOk()
            ->assertJsonCount(4, 'data.customer.tiers')
            ->assertJsonCount(3, 'data.delivery_partner.tiers')
            ->assertJsonPath('data.delivery_partner.on_time_minutes', 30);

        $this->putJson('/api/v1/admin/ranks/customer', ['tiers' => [
            ['slug' => 'bronze', 'name' => 'Bronze', 'min_completed' => 0, 'min_spend' => 0, 'benefits' => ['Member prices', ' '], 'color' => '#cd7f32'],
            ['slug' => 'silver', 'name' => 'Silver', 'min_completed' => 5, 'min_spend' => 1000, 'benefits' => ['Priority support']],
        ]])->assertOk()->assertJsonCount(2, 'data');

        $this->assertSame(['Member prices'], CustomerLevelTier::where('slug', 'bronze')->first()->benefits);
        $this->assertSame('#cd7f32', CustomerLevelTier::where('slug', 'bronze')->first()->color);

        $this->putJson('/api/v1/admin/ranks/customer', ['tiers' => [
            ['slug' => 'bronze', 'name' => 'Bronze', 'min_completed' => 0, 'min_spend' => 0, 'color' => 'gold'],
        ]])->assertStatus(422);
    }

    public function test_delivery_partner_rank_is_computed_from_deliveries_rating_and_on_time_and_shown_on_admin_screens(): void
    {
        $admin = $this->makeSuperAdmin();
        Sanctum::actingAs($admin, ['*']);

        $this->putJson('/api/v1/admin/ranks/delivery-partner', [
            'on_time_minutes' => 30,
            'tiers' => [
                ['slug' => 'starter', 'name' => 'Starter', 'min_deliveries' => 0, 'min_rating' => 0, 'min_on_time_percent' => 0],
                ['slug' => 'pro', 'name' => 'Pro', 'min_deliveries' => 3, 'min_rating' => 4, 'min_on_time_percent' => 60, 'incentive_percent' => 2, 'dispatch_priority' => 1, 'benefits' => ['2% extra on every delivery']],
                ['slug' => 'elite', 'name' => 'Elite', 'min_deliveries' => 3, 'min_rating' => 4, 'min_on_time_percent' => 90, 'incentive_percent' => 5, 'dispatch_priority' => 2],
            ],
        ])->assertOk()->assertJsonCount(3, 'data.tiers');

        $partner = $this->makePartner(rating: 4.5);
        $customer = $this->makeCustomer();
        $this->makeDeliveredOrder($customer, $partner, 20);
        $this->makeDeliveredOrder($customer, $partner, 25);
        $this->makeDeliveredOrder($customer, $partner, 50);

        $list = $this->getJson('/api/v1/admin/delivery-partners')->assertOk();
        $row = collect($list->json('data.data'))->firstWhere('id', $partner->id);
        $this->assertSame('pro', $row['rank']['slug']);
        $this->assertSame(3, $row['rank']['stats']['deliveries']);
        $this->assertEqualsWithDelta(66.7, $row['rank']['stats']['on_time_percent'], 0.05);
        $this->assertSame('elite', $row['rank']['next']['slug']);

        // A wider on-time window makes every delivery on time.
        AppSetting::query()->where('key', DeliveryPartnerRankService::ON_TIME_SETTING_KEY)->update(['value' => '60']);
        $this->getJson("/api/v1/admin/delivery-partners/{$partner->id}")
            ->assertOk()
            ->assertJsonPath('data.rank.slug', 'elite')
            ->assertJsonCount(3, 'data.rank_options');

        // Thresholds may not decrease from one rank to the next.
        $this->putJson('/api/v1/admin/ranks/delivery-partner', ['tiers' => [
            ['slug' => 'starter', 'name' => 'Starter', 'min_deliveries' => 10, 'min_rating' => 0, 'min_on_time_percent' => 0],
            ['slug' => 'pro', 'name' => 'Pro', 'min_deliveries' => 3, 'min_rating' => 4, 'min_on_time_percent' => 60],
        ]])->assertStatus(422);
    }

    public function test_delivery_partner_sees_their_own_rank_and_progress(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $this->putJson('/api/v1/admin/ranks/delivery-partner', [
            'on_time_minutes' => 30,
            'tiers' => [
                ['slug' => 'starter', 'name' => 'Starter', 'min_deliveries' => 0, 'min_rating' => 0, 'min_on_time_percent' => 0],
                ['slug' => 'pro', 'name' => 'Pro', 'min_deliveries' => 5, 'min_rating' => 4, 'min_on_time_percent' => 60, 'incentive_percent' => 2, 'benefits' => ['2% extra on every delivery']],
            ],
        ])->assertOk();

        $partner = $this->makePartner(rating: 4.5);
        $partner->user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));
        $customer = $this->makeCustomer();
        $this->makeDeliveredOrder($customer, $partner, 20);
        $this->makeDeliveredOrder($customer, $partner, 25);

        Sanctum::actingAs($partner->user, ['*']);
        $this->getJson('/api/v1/delivery-partner/rank')
            ->assertOk()
            ->assertJsonPath('data.rank.slug', 'starter')
            ->assertJsonPath('data.rank.stats.deliveries', 2)
            ->assertJsonPath('data.rank.next.slug', 'pro')
            ->assertJsonPath('data.rank.next.remaining_deliveries', 3)
            ->assertJsonPath('data.on_time_minutes', 30)
            ->assertJsonCount(2, 'data.tiers')
            ->assertJsonPath('data.tiers.0.is_current', true)
            ->assertJsonPath('data.tiers.1.benefits', ['2% extra on every delivery'])
            ->assertJsonMissingPath('data.rank.is_override');

        // Customers cannot read a partner rank.
        Sanctum::actingAs($customer, ['*']);
        $this->getJson('/api/v1/delivery-partner/rank')->assertForbidden();
    }

    public function test_admin_can_pin_a_partner_rank_with_a_reason(): void
    {
        Sanctum::actingAs($this->makeAdminWithPermissions('operations_admin', ['delivery_partners.view', 'delivery_partners.update']), ['*']);
        $partner = $this->makePartner(rating: 0);

        $this->putJson("/api/v1/admin/delivery-partners/{$partner->id}/rank", ['rank' => 'elite'])->assertStatus(422);
        $this->putJson("/api/v1/admin/delivery-partners/{$partner->id}/rank", ['rank' => 'elite', 'reason' => 'Fleet captain'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'elite')
            ->assertJsonPath('data.is_override', true)
            ->assertJsonPath('data.computed_slug', 'starter');

        $this->assertDatabaseHas('audit_logs', ['action' => 'delivery_partner_rank_overridden', 'entity_id' => $partner->id]);

        $this->putJson("/api/v1/admin/delivery-partners/{$partner->id}/rank", ['rank' => null, 'reason' => 'Back to computed'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'starter');
    }

    public function test_rank_incentive_is_added_to_the_partner_earning_and_priority_is_reported(): void
    {
        $partner = $this->makePartner(rating: 0);
        $partner->forceFill(['rank_override' => 'elite'])->save();
        $plain = $this->makePartner(rating: 0);

        $service = app(DeliveryPartnerRankService::class);
        $earning = $service->applyIncentive($partner->fresh(), ['amount' => 60.0, 'breakdown' => ['basis' => 'x']]);

        $this->assertEqualsWithDelta(63.0, $earning['amount'], 0.001);
        $this->assertSame('elite', $earning['breakdown']['rank_incentive']['rank']);
        $this->assertEqualsWithDelta(3.0, $earning['breakdown']['rank_incentive']['amount'], 0.001);

        $this->assertSame(60.0, $service->applyIncentive($plain, ['amount' => 60.0, 'breakdown' => []])['amount']);
        $this->assertSame([$partner->id => 2, $plain->id => 0], $service->dispatchPriorities([$partner->fresh(), $plain]));
    }

    public function test_admin_manages_gold_plans(): void
    {
        Sanctum::actingAs($this->makeAdminWithPermissions('marketing_admin', ['loyalty.view', 'loyalty.create', 'loyalty.update', 'loyalty.delete']), ['*']);

        $this->postJson('/api/v1/admin/membership-plans', ['name' => 'Gold', 'price' => 99])->assertStatus(422);

        $id = $this->postJson('/api/v1/admin/membership-plans', $this->planPayload([
            'rank_discounts' => [['rank' => 'gold', 'extra_discount_percent' => 5], ['rank' => 'silver', 'extra_discount_percent' => 0]],
            'included_ranks' => ['platinum'],
            'features' => ['Free delivery above ₹49', ''],
        ]))->assertCreated()->json('data.id');

        $plan = MembershipPlan::findOrFail($id);
        $this->assertSame([['rank' => 'gold', 'extra_discount_percent' => 5]], $plan->rank_discounts);
        $this->assertSame(['platinum'], $plan->included_ranks);
        $this->assertSame(['Free delivery above ₹49'], $plan->features);

        $this->postJson('/api/v1/admin/membership-plans', $this->planPayload(['rank_discounts' => [['rank' => 'diamond', 'extra_discount_percent' => 5]]]))
            ->assertStatus(422);

        $this->putJson("/api/v1/admin/membership-plans/{$id}", $this->planPayload(['price' => 149, 'is_active' => false]))
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->getJson('/api/v1/admin/membership-plans')->assertOk()->assertJsonPath('data.0.active_members_count', 0);

        // A plan customers bought can only be turned off.
        CustomerMembership::create([
            'user_id' => $this->makeCustomer()->id,
            'membership_plan_id' => $id,
            'source' => 'admin',
            'starts_at' => now(),
            'expires_at' => now()->addDays(30),
            'plan_snapshot' => $plan->snapshot(),
        ]);
        $this->deleteJson("/api/v1/admin/membership-plans/{$id}")->assertStatus(422);
    }

    public function test_customer_membership_screen_shows_rank_chart_and_plans(): void
    {
        $plan = MembershipPlan::create($this->planAttributes([
            'rank_discounts' => [['rank' => 'silver', 'extra_discount_percent' => 2]],
            'min_completed_orders' => 2,
        ]));
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer, ['*']);

        $response = $this->getJson('/api/v1/membership')->assertOk();
        $response->assertJsonPath('data.brand', 'Vooket Gold')
            ->assertJsonPath('data.rank.slug', 'bronze')
            ->assertJsonPath('data.rank.next.slug', 'silver')
            ->assertJsonCount(4, 'data.rank_chart')
            ->assertJsonPath('data.rank_chart.0.is_current', true)
            ->assertJsonPath('data.rank_chart.1.gold.0.extra_discount_percent', 2)
            ->assertJsonPath('data.plans.0.id', $plan->id)
            ->assertJsonPath('data.plans.0.can_buy', false)
            ->assertJsonPath('data.plans.0.ineligible_reason', 'Complete 2 more orders to unlock this plan.')
            ->assertJsonPath('data.plans.0.rank_benefits.1.total_discount_percent', 12)
            ->assertJsonPath('data.membership', null);

        $this->postJson('/api/v1/membership/purchase', ['plan_id' => $plan->id])
            ->assertStatus(422)
            ->assertJsonPath('reason', 'not_eligible');
    }

    public function test_customer_buys_gold_with_the_wallet_once_per_request_and_renewal_queues(): void
    {
        $plan = MembershipPlan::create($this->planAttributes(['price' => 99, 'validity_days' => 30]));
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer, ['*']);

        $this->postJson('/api/v1/membership/purchase', ['plan_id' => $plan->id])
            ->assertStatus(422)
            ->assertJsonPath('reason', 'insufficient_wallet_balance');

        app(WalletService::class)->credit($customer, 'customer', 250, 'CREDIT', null, null, 'Top up', 'test:topup:'.$customer->id);

        $first = $this->postJson('/api/v1/membership/purchase', ['plan_id' => $plan->id], ['Idempotency-Key' => 'buy-1'])
            ->assertCreated()
            ->assertJsonPath('data.membership.plan_name', 'Vooket Gold Monthly')
            ->assertJsonPath('data.membership.source', 'wallet');
        $this->postJson('/api/v1/membership/purchase', ['plan_id' => $plan->id], ['Idempotency-Key' => 'buy-1'])
            ->assertCreated()
            ->assertJsonPath('data.membership.id', $first->json('data.membership.id'));

        $this->assertEqualsWithDelta(151.0, (float) app(WalletService::class)->getAvailableBalance($customer, 'customer')->major(), 0.001);
        $this->assertSame(1, CustomerMembership::count());
        $this->assertDatabaseHas('customer_account_events', ['user_id' => $customer->id, 'event' => 'gold_membership_purchased']);

        // A second purchase starts when the first one ends.
        $this->postJson('/api/v1/membership/purchase', ['plan_id' => $plan->id], ['Idempotency-Key' => 'buy-2'])->assertCreated();
        $memberships = CustomerMembership::orderBy('id')->get();
        $this->assertTrue($memberships[1]->starts_at->equalTo($memberships[0]->expires_at));

        $this->getJson('/api/v1/membership')
            ->assertOk()
            ->assertJsonPath('data.membership.id', $memberships[0]->id)
            ->assertJsonPath('data.membership.days_left', 30)
            ->assertJsonCount(1, 'data.upcoming');
    }

    public function test_admin_grants_and_cancels_gold_with_a_reason_recorded_in_history(): void
    {
        $plan = MembershipPlan::create($this->planAttributes());
        $customer = $this->makeCustomer();
        Sanctum::actingAs($this->makeAdminWithPermissions('marketing_admin', ['loyalty.view', 'loyalty.create', 'loyalty.cancel']), ['*']);

        $this->postJson('/api/v1/admin/memberships', ['user_id' => $customer->id, 'plan_id' => $plan->id])->assertStatus(422);
        $id = $this->postJson('/api/v1/admin/memberships', ['user_id' => $customer->id, 'plan_id' => $plan->id, 'days' => 7, 'reason' => 'Service recovery'])
            ->assertCreated()
            ->assertJsonPath('data.source', 'admin')
            ->assertJsonPath('data.amount_paid', 0)
            ->json('data.id');

        $this->getJson("/api/v1/admin/memberships?user_id={$customer->id}&status=current")
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $id)
            ->assertJsonPath('data.data.0.days_left', 7);

        $this->postJson("/api/v1/admin/memberships/{$id}/cancel", ['reason' => 'Granted by mistake'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/v1/admin/memberships/{$id}/cancel", ['reason' => 'Granted by mistake'])->assertStatus(422);

        $events = CustomerAccountEvent::where('user_id', $customer->id)->pluck('event')->all();
        $this->assertContains('gold_membership_granted', $events);
        $this->assertContains('gold_membership_cancelled', $events);
    }

    public function test_gold_discount_is_a_separate_line_in_cart_and_order_with_free_delivery_and_a_cap(): void
    {
        [$zone, $vendor, $product] = $this->foodSetup();
        $plan = MembershipPlan::create($this->planAttributes(['discount_percent' => 10, 'max_discount_per_order' => 30, 'free_delivery_min_order' => 49]));
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->grant($customer, $plan);
        $this->makeFoodCart($customer, $vendor, $product);

        Sanctum::actingAs($customer, ['*']);
        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');

        $deliveryFee = (float) $cart['delivery_fee'];
        $deliveryGst = (float) $cart['delivery_gst_amount'];
        $this->assertGreaterThan(0, $deliveryFee);
        $this->assertEqualsWithDelta(30 + $deliveryFee + $deliveryGst, (float) $cart['gold_discount'], 0.001);
        $this->assertTrue($cart['pricing_quote']['gold']['free_delivery']);
        $this->assertEqualsWithDelta(30.0, $cart['pricing_quote']['gold']['items_discount'], 0.001);
        $this->assertEqualsWithDelta(370.0, (float) $cart['total'], 0.001);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->fresh();

        // The delivery fee stays on the order (partner earning is unchanged);
        // the Gold line pays for it, and the coupon discount is untouched.
        $this->assertEqualsWithDelta($deliveryFee, (float) $order->delivery_fee, 0.001);
        $this->assertEqualsWithDelta(30 + $deliveryFee + $deliveryGst, (float) $order->gold_discount, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $order->discount_amount, 0.001);
        $this->assertEqualsWithDelta(370.0, (float) $order->total_amount, 0.001);
        $this->assertSame($zone->id, $order->drop_zone_id);
        $this->assertNotNull($order->customer_membership_id);
        $this->assertSame('membership', $order->meta['gold']['source']);
    }

    /**
     * Bill order: base delivery fee -> extra distance charge -> weather
     * surcharge -> Gold discount -> coupon, each its own line. Gold is priced
     * on the item total before the coupon; Gold free delivery waives every
     * delivery charge but never the weather surcharge.
     */
    public function test_distance_weather_gold_and_coupon_lines_combine_in_order(): void
    {
        [$zone, $vendor, $product] = $this->foodSetup();
        foreach ([
            DeliveryDistanceRuleService::EXTRA_AFTER_KEY => '0.5',
            DeliveryDistanceRuleService::EXTRA_FEE_KEY => '10',
        ] as $key => $value) {
            AppSetting::updateOrCreate(['key' => $key], ['value' => $value, 'label' => $key, 'group' => 'delivery', 'type' => 'number']);
        }
        app(ZoneWeatherService::class)->setZoneSurcharge($zone, 'food', 25);
        $zone->update(['weather_mode' => 'rain']);
        Coupon::create([
            'code' => 'FLAT20',
            'name' => 'FLAT20',
            'type' => 'fixed',
            'value' => '20',
            'min_order_amount' => '0',
            'service' => 'food',
            'per_user_limit' => 5,
            'is_active' => true,
            'status' => 'active',
        ]);

        $plan = MembershipPlan::create($this->planAttributes(['discount_percent' => 10, 'max_discount_per_order' => null, 'free_delivery_min_order' => 49]));
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->grant($customer, $plan);
        $this->makeFoodCart($customer, $vendor, $product);

        Sanctum::actingAs($customer, ['*']);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'FLAT20', 'cart_type' => 'food'])->assertOk();
        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');

        $delivery = (float) $cart['delivery_fee'];
        $extra = (float) $cart['extra_distance_fee'];
        $weather = (float) $cart['weather_surcharge'];
        $gst = (float) $cart['delivery_gst_amount'];
        $this->assertGreaterThan(0, $delivery);
        $this->assertGreaterThan(0, $extra);
        $this->assertEqualsWithDelta(25.0, $weather, 0.001);
        $this->assertEqualsWithDelta(round(($delivery + $extra) * 0.05), $gst, 0.001);
        $this->assertFalse($cart['pricing_quote']['weather_surcharge_gst_included']);
        $this->assertSame(PricingOptionsService::GOLD_BEFORE_COUPON, $cart['pricing_quote']['gold']['applies']);

        // Gold: 10% of the full ₹400 items (not of ₹380 after the coupon),
        // plus free delivery on the base fee, extra distance and their GST.
        $this->assertEqualsWithDelta(40.0, $cart['pricing_quote']['gold']['items_discount'], 0.001);
        $this->assertEqualsWithDelta($delivery + $extra + $gst, $cart['pricing_quote']['gold']['delivery_waiver'], 0.001);
        $this->assertEqualsWithDelta(20.0, (float) $cart['discount'], 0.001);

        // The customer still pays the weather surcharge.
        $expectedTotal = 400 + $delivery + $extra + $weather + $gst - (40 + $delivery + $extra + $gst) - 20;
        $this->assertEqualsWithDelta(365.0, $expectedTotal, 0.001);
        $this->assertEqualsWithDelta($expectedTotal, (float) $cart['total'], 0.001);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'online',
            'address_id' => $address->id,
        ])->fresh();

        $this->assertEqualsWithDelta($extra, (float) $order->extra_distance_fee, 0.001);
        $this->assertEqualsWithDelta($weather, (float) $order->weather_surcharge, 0.001);
        $this->assertEqualsWithDelta(40 + $delivery + $extra + $gst, (float) $order->gold_discount, 0.001);
        $this->assertEqualsWithDelta(20.0, (float) $order->coupon_discount, 0.001);
        $this->assertEqualsWithDelta($expectedTotal, (float) $order->total_amount, 0.001);

        // The vendor's printed bill (A4 and thermal) carries every one of
        // these lines, and they add up to the grand total.
        foreach (['a4', 'thermal'] as $layout) {
            $bill = app(OrderBillService::class)->build($order, ['layout' => $layout, 'paper' => 80, 'kot' => false]);
            $lines = collect($bill['charges'])->pluck('amount', 'label');
            $this->assertEqualsWithDelta($extra, $lines['Extra distance charge'], 0.001);
            $this->assertEqualsWithDelta($weather, $lines['Weather surcharge'], 0.001);
            $this->assertEqualsWithDelta(-(40 + $delivery + $extra + $gst), $lines['Gold discount'], 0.001);
            $this->assertEqualsWithDelta(-20.0, $lines['Discount (FLAT20)'], 0.001);
            $this->assertEqualsWithDelta($bill['grand_total'], array_sum(array_column($bill['charges'], 'amount')), 0.001);
            $this->assertEqualsWithDelta($expectedTotal, $bill['grand_total'], 0.001);
        }
    }

    /**
     * Admin option ON: the weather surcharge joins the delivery GST base in
     * the cart quote and the order alike, the bills label the line, and Gold
     * free delivery still leaves the weather surcharge and its GST to pay.
     */
    public function test_delivery_gst_on_the_weather_surcharge_when_the_admin_turns_it_on(): void
    {
        [$zone, $vendor, $product] = $this->foodSetup();
        $this->setPricingOption(PricingOptionsService::WEATHER_GST_KEY, '1');
        foreach ([
            DeliveryDistanceRuleService::EXTRA_AFTER_KEY => '0.5',
            DeliveryDistanceRuleService::EXTRA_FEE_KEY => '10',
        ] as $key => $value) {
            AppSetting::updateOrCreate(['key' => $key], ['value' => $value, 'label' => $key, 'group' => 'delivery', 'type' => 'number']);
        }
        app(ZoneWeatherService::class)->setZoneSurcharge($zone, 'food', 30);
        $zone->update(['weather_mode' => 'rain']);

        $plan = MembershipPlan::create($this->planAttributes(['discount_percent' => 10, 'max_discount_per_order' => null, 'free_delivery_min_order' => 49]));
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->grant($customer, $plan);
        $this->makeFoodCart($customer, $vendor, $product);

        Sanctum::actingAs($customer, ['*']);
        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');

        $delivery = (float) $cart['delivery_fee'];
        $extra = (float) $cart['extra_distance_fee'];
        $this->assertEqualsWithDelta(30.0, (float) $cart['weather_surcharge'], 0.001);
        $gstOnDelivery = round(($delivery + $extra) * 0.05);
        $gst = round(($delivery + $extra + 30) * 0.05);
        $this->assertGreaterThan($gstOnDelivery, $gst);
        $this->assertEqualsWithDelta($gst, (float) $cart['delivery_gst_amount'], 0.001);
        $this->assertTrue($cart['pricing_quote']['weather_surcharge_gst_included']);
        $this->assertEqualsWithDelta($gst - $gstOnDelivery, $cart['pricing_quote']['weather_surcharge_gst_amount'], 0.001);

        // Gold free delivery waives the delivery charges and their GST only.
        $this->assertEqualsWithDelta($delivery + $extra + $gstOnDelivery, $cart['pricing_quote']['gold']['delivery_waiver'], 0.001);
        $expectedTotal = 400 + 30 + ($gst - $gstOnDelivery) - 40;
        $this->assertEqualsWithDelta($expectedTotal, (float) $cart['total'], 0.001);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'online',
            'address_id' => $address->id,
        ])->fresh();

        $this->assertEqualsWithDelta($gst, (float) $order->delivery_gst_amount, 0.001);
        $this->assertEqualsWithDelta(40 + $delivery + $extra + $gstOnDelivery, (float) $order->gold_discount, 0.001);
        $this->assertEqualsWithDelta($expectedTotal, (float) $order->total_amount, 0.001);
        $this->assertTrue($order->deliveryGstCoversWeatherSurcharge());

        $this->getJson("/api/v1/orders/{$order->id}/invoice")
            ->assertOk()
            ->assertJsonPath('data.delivery_gst_covers_weather_surcharge', true);

        foreach (['a4', 'thermal'] as $layout) {
            $bill = app(OrderBillService::class)->build($order, ['layout' => $layout, 'paper' => 80, 'kot' => false]);
            $lines = collect($bill['charges'])->pluck('amount', 'label');
            $this->assertEqualsWithDelta($gst, $lines['GST on delivery & weather surcharge (5%)'], 0.001);
            $this->assertEqualsWithDelta(30.0, $lines['Weather surcharge'], 0.001);
            $this->assertEqualsWithDelta($bill['grand_total'], array_sum(array_column($bill['charges'], 'amount')), 0.001);
            $this->assertEqualsWithDelta($expectedTotal, $bill['grand_total'], 0.001);
        }
    }

    public function test_weather_gst_stays_off_by_default_and_a_change_after_the_quote_asks_to_refresh(): void
    {
        [$zone, $vendor, $product] = $this->foodSetup();
        app(ZoneWeatherService::class)->setZoneSurcharge($zone, 'food', 30);
        $zone->update(['weather_mode' => 'rain']);
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->makeFoodCart($customer, $vendor, $product);

        Sanctum::actingAs($customer, ['*']);
        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');

        $this->assertFalse($cart['pricing_quote']['weather_surcharge_gst_included']);
        $this->assertEqualsWithDelta(round((float) $cart['delivery_fee'] * 0.05), (float) $cart['delivery_gst_amount'], 0.001);

        // The admin turns the option on after the customer saw the bill.
        $this->setPricingOption(PricingOptionsService::WEATHER_GST_KEY, '1');
        $this->expectException(DeliveryConfigurationException::class);
        app(OrderService::class)->createOrder($customer, ['order_type' => 'food', 'payment_method' => 'online', 'address_id' => $address->id]);
    }

    /**
     * Admin option "after coupon": the Gold % is taken on the item total left
     * after the coupon, in the cart quote and the order alike.
     */
    public function test_gold_discount_after_the_coupon_when_the_admin_chooses_it(): void
    {
        [, $vendor, $product] = $this->foodSetup();
        $this->setPricingOption(PricingOptionsService::GOLD_ORDER_KEY, PricingOptionsService::GOLD_AFTER_COUPON);
        $this->makeCoupon('FLAT20', 20);

        $plan = MembershipPlan::create($this->planAttributes(['discount_percent' => 10, 'max_discount_per_order' => null, 'free_delivery_min_order' => null]));
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->grant($customer, $plan);
        $this->makeFoodCart($customer, $vendor, $product);

        Sanctum::actingAs($customer, ['*']);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'FLAT20', 'cart_type' => 'food'])->assertOk();
        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');

        // 10% of ₹380 (₹400 items less the ₹20 coupon), not of ₹400.
        $this->assertEqualsWithDelta(38.0, (float) $cart['gold_discount'], 0.001);
        $this->assertSame(PricingOptionsService::GOLD_AFTER_COUPON, $cart['pricing_quote']['gold']['applies']);
        $this->assertEqualsWithDelta(380.0, $cart['pricing_quote']['gold']['discount_base'], 0.001);
        $delivery = (float) $cart['delivery_fee'] + (float) $cart['delivery_gst_amount'];
        $this->assertEqualsWithDelta(400 - 20 - 38 + $delivery, (float) $cart['total'], 0.001);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'online',
            'address_id' => $address->id,
        ])->fresh();

        $this->assertEqualsWithDelta(38.0, (float) $order->gold_discount, 0.001);
        $this->assertEqualsWithDelta(20.0, (float) $order->coupon_discount, 0.001);
        $this->assertEqualsWithDelta((float) $cart['total'], (float) $order->total_amount, 0.001);
        $this->assertSame(PricingOptionsService::GOLD_AFTER_COUPON, $order->meta['gold']['applies']);
        $this->assertEqualsWithDelta(38.0, $order->meta['gold']['items_discount'], 0.001);
    }

    /**
     * The plan's maximum discount per order caps the Gold line in both
     * modes, and a coupon that eats almost the whole item total never lets
     * the items go below zero.
     */
    public function test_gold_cap_and_zero_floor_hold_before_and_after_the_coupon(): void
    {
        [, $vendor, $product] = $this->foodSetup();
        $this->makeCoupon('FLAT20', 20);
        $this->makeCoupon('BIG395', 395);
        $plan = MembershipPlan::create($this->planAttributes(['discount_percent' => 10, 'max_discount_per_order' => 30, 'free_delivery_min_order' => null]));
        $gold = app(GoldMembershipService::class);
        $customer = $this->makeCustomer();
        $this->grant($customer, $plan);
        $zoneId = Zone::query()->value('id');

        foreach ([PricingOptionsService::GOLD_BEFORE_COUPON, PricingOptionsService::GOLD_AFTER_COUPON] as $mode) {
            $this->setPricingOption(PricingOptionsService::GOLD_ORDER_KEY, $mode);

            // ₹40 or ₹38 before the cap; the ₹30 plan cap wins either way.
            $capped = $gold->quote($customer, $zoneId, 400, 20, 0, 0);
            $this->assertEqualsWithDelta(30.0, $capped['items_discount'], 0.001, $mode);
            $this->assertSame($mode, $capped['applies']);

            // Only ₹5 of items is left after the coupon (a Gold line that
            // rounds to nothing is left off the bill).
            $floor = (float) ($gold->quote($customer, $zoneId, 400, 395, 0, 0)['items_discount'] ?? 0);
            $this->assertLessThanOrEqual(5.0, $floor, $mode);
            if ($mode === PricingOptionsService::GOLD_BEFORE_COUPON) {
                // ₹30 (capped) on the full total, cut back to the ₹5 left.
                $this->assertEqualsWithDelta(5.0, $floor, 0.001);
            }
            $this->assertGreaterThanOrEqual(0.0, 400 - 395 - $floor);
        }

        // End to end with the big coupon: the order total stays the delivery
        // charges, never negative.
        $address = $this->makeAddress($customer);
        $this->makeFoodCart($customer, $vendor, $product);
        Sanctum::actingAs($customer, ['*']);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'BIG395', 'cart_type' => 'food'])->assertOk();
        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');
        $items = 400 - (float) $cart['discount'] - (float) $cart['gold_discount'];
        $this->assertGreaterThanOrEqual(0.0, $items);
        $this->assertGreaterThanOrEqual(0.0, (float) $cart['total']);

        $order = app(OrderService::class)->createOrder($customer, ['order_type' => 'food', 'payment_method' => 'online', 'address_id' => $address->id])->fresh();
        $this->assertEqualsWithDelta((float) $cart['total'], (float) $order->total_amount, 0.001);
        $this->assertEqualsWithDelta((float) $cart['gold_discount'], (float) $order->gold_discount, 0.001);
    }

    /**
     * Every combination of the admin pricing options, each flipped through
     * the admin API: weather GST off/on x Gold before/after the coupon x
     * distance rules on globally / off globally (blank) / off in the zone x
     * Gold free delivery or not. For each one the cart quote equals the
     * placed order line for line, the lines add up to the total, the printed
     * bill adds up to the same total, and nothing goes negative.
     */
    public function test_every_pricing_option_combination_keeps_the_quote_equal_to_the_order(): void
    {
        [$zone, $vendor, $product] = $this->foodSetup();
        app(ZoneWeatherService::class)->setZoneSurcharge($zone, 'food', 25);
        $zone->update(['weather_mode' => 'rain']);
        $this->makeCoupon('FLAT20', 20);
        $admin = $this->makeSuperAdmin();

        $distanceKeys = [
            DeliveryDistanceRuleService::MAX_DISTANCE_KEY => '10',
            DeliveryDistanceRuleService::EXTRA_AFTER_KEY => '0.5',
            DeliveryDistanceRuleService::EXTRA_FEE_KEY => '10',
            DeliveryDistanceRuleService::COD_MAX_DISTANCE_KEY => '5',
        ];
        foreach (array_keys($distanceKeys) as $key) {
            AppSetting::updateOrCreate(['key' => $key], ['value' => '', 'label' => $key, 'group' => 'delivery_distance_rules', 'type' => 'number']);
        }
        $settingIds = AppSetting::query()
            ->whereIn('key', [...array_keys($distanceKeys), PricingOptionsService::WEATHER_GST_KEY, PricingOptionsService::GOLD_ORDER_KEY])
            ->pluck('id', 'key');
        $saveSetting = function (string $key, mixed $value) use ($admin, $settingIds): void {
            Sanctum::actingAs($admin, ['*']);
            $this->putJson("/api/v1/admin/app-settings/{$settingIds[$key]}", ['value' => $value])->assertOk();
        };

        // Gold 10% with a ₹39 cap: before the coupon 10% of ₹400 = ₹40 is
        // capped to ₹39; after the coupon 10% of ₹380 = ₹38 is under the cap.
        $freeDeliveryPlan = MembershipPlan::create($this->planAttributes(['discount_percent' => 10, 'max_discount_per_order' => 39, 'free_delivery_min_order' => 49]));
        $noFreeDeliveryPlan = MembershipPlan::create($this->planAttributes(['discount_percent' => 10, 'max_discount_per_order' => 39, 'free_delivery_min_order' => null]));

        $runs = 0;
        foreach (['0', '1'] as $weatherGst) {
            foreach (PricingOptionsService::GOLD_ORDER_OPTIONS as $goldOrder) {
                foreach (['global_on', 'global_off', 'zone_off'] as $distance) {
                    foreach ([true, false] as $freeDelivery) {
                        $label = "weather_gst={$weatherGst} gold={$goldOrder} distance={$distance} free_delivery=".($freeDelivery ? 'yes' : 'no');

                        $saveSetting(PricingOptionsService::WEATHER_GST_KEY, $weatherGst === '1');
                        $saveSetting(PricingOptionsService::GOLD_ORDER_KEY, $goldOrder);
                        foreach ($distanceKeys as $key => $value) {
                            $saveSetting($key, $distance === 'global_off' ? '' : $value);
                        }
                        $this->putJson("/api/v1/admin/zones/{$zone->id}/delivery-configs", [
                            'module' => 'food',
                            'delivery_mode' => 'standard',
                            'distance_rules_off' => $distance === 'zone_off' ? array_keys(DeliveryDistanceRuleService::RULE_FIELDS) : [],
                        ])->assertOk();

                        $customer = $this->makeCustomer();
                        $address = $this->makeAddress($customer);
                        $this->grant($customer, $freeDelivery ? $freeDeliveryPlan : $noFreeDeliveryPlan);
                        $this->makeFoodCart($customer, $vendor, $product);

                        Sanctum::actingAs($customer, ['*']);
                        $this->postJson('/api/v1/cart/coupon', ['code' => 'FLAT20', 'cart_type' => 'food'])->assertOk();
                        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');
                        $quote = $cart['pricing_quote'];

                        $delivery = (float) $cart['delivery_fee'];
                        $extra = (float) $cart['extra_distance_fee'];
                        $weather = (float) $cart['weather_surcharge'];
                        $gst = (float) $cart['delivery_gst_amount'];
                        $coupon = (float) $cart['discount'];
                        $goldLine = (float) $cart['gold_discount'];

                        // Each option is read by the cart quote.
                        $this->assertGreaterThan(0, $delivery, $label);
                        $this->assertEqualsWithDelta(25.0, $weather, 0.001, $label);
                        $this->assertEqualsWithDelta(20.0, $coupon, 0.001, $label);
                        $distance === 'global_on'
                            ? $this->assertGreaterThan(0, $extra, $label)
                            : $this->assertEqualsWithDelta(0.0, $extra, 0.001, $label);
                        $gstOnDelivery = round(($delivery + $extra) * 0.05);
                        $this->assertEqualsWithDelta($weatherGst === '1' ? round(($delivery + $extra + $weather) * 0.05) : $gstOnDelivery, $gst, 0.001, $label);
                        $this->assertSame($weatherGst === '1', $quote['weather_surcharge_gst_included'], $label);
                        $this->assertSame($goldOrder, $quote['gold']['applies'], $label);
                        $itemsDiscount = $goldOrder === PricingOptionsService::GOLD_AFTER_COUPON ? 38.0 : 39.0;
                        $this->assertEqualsWithDelta($itemsDiscount, $quote['gold']['items_discount'], 0.001, $label);
                        $waiver = $freeDelivery ? $delivery + $extra + $gstOnDelivery : 0.0;
                        $this->assertEqualsWithDelta($waiver, $quote['gold']['delivery_waiver'], 0.001, $label);
                        $this->assertEqualsWithDelta($itemsDiscount + $waiver, $goldLine, 0.001, $label);

                        // The quote's lines add up to its total, never negative.
                        $sum = 400 + $delivery + $extra + $weather + $gst + (float) $cart['packaging_fee'] + (float) $cart['handling_fee'] - $coupon - $goldLine;
                        $this->assertEqualsWithDelta($sum, (float) $cart['total'], 0.001, $label);
                        $this->assertGreaterThanOrEqual(0.0, (float) $cart['total'], $label);
                        $this->assertGreaterThanOrEqual(0.0, 400 - $coupon - $itemsDiscount, $label);
                        // Gold free delivery never waives the weather surcharge or its GST.
                        $this->assertGreaterThanOrEqual($weather + ($gst - $gstOnDelivery), $sum - (400 - $coupon - $itemsDiscount), $label);

                        // The placed order reads the same options and equals the quote.
                        $order = app(OrderService::class)->createOrder($customer, [
                            'order_type' => 'food',
                            'payment_method' => 'online',
                            'address_id' => $address->id,
                        ])->fresh();

                        foreach ([
                            'delivery_fee' => $delivery,
                            'extra_distance_fee' => $extra,
                            'weather_surcharge' => $weather,
                            'delivery_gst_amount' => $gst,
                            'coupon_discount' => $coupon,
                            'gold_discount' => $goldLine,
                            'total_amount' => (float) $cart['total'],
                        ] as $field => $expected) {
                            $this->assertEqualsWithDelta($expected, (float) $order->{$field}, 0.001, "{$label}: {$field}");
                        }
                        $this->assertSame($weatherGst === '1', $order->deliveryGstCoversWeatherSurcharge(), $label);
                        $this->assertSame($goldOrder, $order->meta['gold']['applies'], $label);

                        // The printed bill adds up to the same total.
                        $bill = app(OrderBillService::class)->build($order, ['layout' => 'a4', 'paper' => 80, 'kot' => false]);
                        $this->assertEqualsWithDelta($bill['grand_total'], array_sum(array_column($bill['charges'], 'amount')), 0.001, $label);
                        $this->assertEqualsWithDelta((float) $order->total_amount, $bill['grand_total'], 0.001, $label);
                        $runs++;
                    }
                }
            }
        }

        $this->assertSame(24, $runs);
    }

    public function test_admin_sets_pricing_options_from_settings_with_validation_and_audit(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $rows = collect($this->getJson('/api/v1/admin/app-settings?group=pricing_options')->assertOk()->json('data'))->keyBy('key');
        $this->assertSame('0', $rows[PricingOptionsService::WEATHER_GST_KEY]['value']);
        $this->assertSame('boolean', $rows[PricingOptionsService::WEATHER_GST_KEY]['type']);
        $this->assertSame(PricingOptionsService::GOLD_BEFORE_COUPON, $rows[PricingOptionsService::GOLD_ORDER_KEY]['value']);
        $this->assertSame(PricingOptionsService::GOLD_ORDER_OPTIONS, $rows[PricingOptionsService::GOLD_ORDER_KEY]['options']);

        $goldId = $rows[PricingOptionsService::GOLD_ORDER_KEY]['id'];
        $this->putJson("/api/v1/admin/app-settings/{$goldId}", ['value' => 'sometimes'])->assertStatus(422);
        $this->putJson("/api/v1/admin/app-settings/{$goldId}", ['value' => 'after_coupon'])->assertOk();
        $this->putJson('/api/v1/admin/app-settings/'.$rows[PricingOptionsService::WEATHER_GST_KEY]['id'], ['value' => true])->assertOk();

        $options = app(PricingOptionsService::class);
        $this->assertSame(PricingOptionsService::GOLD_AFTER_COUPON, $options->goldDiscountApplies());
        $this->assertTrue($options->weatherSurchargeHasDeliveryGst());
        $this->assertDatabaseHas('audit_logs', ['action' => 'pricing.options_updated', 'entity_id' => $goldId]);
    }

    /**
     * An admin can set a partner rank's incentive % to 0 (and change its
     * dispatch priority); 0 means no bonus is added to the earning.
     */
    public function test_admin_sets_a_partner_rank_incentive_to_zero_and_no_bonus_is_paid(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $tiers = fn (float $incentive, int $priority) => [
            ['slug' => 'starter', 'name' => 'Starter', 'min_deliveries' => 0, 'min_rating' => 0, 'min_on_time_percent' => 0, 'incentive_percent' => 0, 'dispatch_priority' => 0],
            ['slug' => 'pro', 'name' => 'Pro', 'min_deliveries' => 3, 'min_rating' => 4, 'min_on_time_percent' => 60, 'incentive_percent' => $incentive, 'dispatch_priority' => $priority],
        ];

        $this->putJson('/api/v1/admin/ranks/delivery-partner', ['tiers' => $tiers(4, 1)])->assertOk();
        $partner = $this->makePartner(rating: 0);
        $partner->forceFill(['rank_override' => 'pro'])->save();
        $this->assertEqualsWithDelta(52.0, app(DeliveryPartnerRankService::class)->applyIncentive($partner->fresh(), ['amount' => 50.0, 'breakdown' => []])['amount'], 0.001);

        $this->putJson('/api/v1/admin/ranks/delivery-partner', ['tiers' => $tiers(0, 3)])->assertOk();
        $this->getJson('/api/v1/admin/ranks')
            ->assertOk()
            ->assertJsonPath('data.delivery_partner.tiers.1.incentive_percent', '0.00')
            ->assertJsonPath('data.delivery_partner.tiers.1.dispatch_priority', 3);

        $service = app(DeliveryPartnerRankService::class);
        $earning = $service->applyIncentive($partner->fresh(), ['amount' => 50.0, 'breakdown' => []]);
        $this->assertSame(50.0, $earning['amount']);
        $this->assertArrayNotHasKey('rank_incentive', $earning['breakdown']);
        $this->assertSame([$partner->id => 3], $service->dispatchPriorities([$partner->fresh()]));
    }

    public function test_gold_respects_the_order_limit_and_the_plan_zones(): void
    {
        [$zone, $vendor, $product] = $this->foodSetup();
        $otherZone = $this->makeZone('Elsewhere', 20.0, 80.0);
        $plan = MembershipPlan::create($this->planAttributes(['order_limit' => 1, 'free_delivery_min_order' => null]));
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->grant($customer, $plan);

        $this->makeFoodCart($customer, $vendor, $product);
        $first = app(OrderService::class)->createOrder($customer, ['order_type' => 'food', 'payment_method' => 'cash_on_delivery', 'address_id' => $address->id]);
        $this->assertEqualsWithDelta(40.0, (float) $first->gold_discount, 0.001);

        $this->makeFoodCart($customer, $vendor, $product);
        $second = app(OrderService::class)->createOrder($customer, ['order_type' => 'food', 'payment_method' => 'cash_on_delivery', 'address_id' => $address->id]);
        $this->assertEqualsWithDelta(0.0, (float) $second->gold_discount, 0.001);
        $this->assertNull($second->customer_membership_id);

        // A plan limited to another zone gives nothing here, and the strip
        // only shows where a free-delivery plan runs.
        $zoned = MembershipPlan::create($this->planAttributes(['zone_ids' => [$otherZone->id], 'free_delivery_min_order' => 49]));
        $other = $this->makeCustomer();
        $otherAddress = $this->makeAddress($other);
        $this->grant($other, $zoned);
        $this->makeFoodCart($other, $vendor, $product);
        $order = app(OrderService::class)->createOrder($other, ['order_type' => 'food', 'payment_method' => 'cash_on_delivery', 'address_id' => $otherAddress->id]);
        $this->assertEqualsWithDelta(0.0, (float) $order->gold_discount, 0.001);

        $this->getJson('/api/v1/membership/strip?latitude='.self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->assertJsonPath('data', null);
        $this->getJson('/api/v1/membership/strip?latitude=20.0&longitude=80.0')
            ->assertOk()
            ->assertJsonPath('data.free_delivery_min_order', 49)
            ->assertJsonPath('data.text', 'FREE delivery with Gold above ₹49 at your location.');
    }

    public function test_included_rank_gets_gold_without_buying_and_a_lost_discount_asks_to_refresh(): void
    {
        [, $vendor, $product] = $this->foodSetup();
        $plan = MembershipPlan::create($this->planAttributes([
            'included_ranks' => ['bronze'],
            'rank_discounts' => [['rank' => 'bronze', 'extra_discount_percent' => 5]],
            'free_delivery_min_order' => null,
        ]));
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->makeFoodCart($customer, $vendor, $product);

        Sanctum::actingAs($customer, ['*']);
        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');
        $this->assertEqualsWithDelta(60.0, (float) $cart['gold_discount'], 0.001);
        $this->assertSame('rank', $cart['pricing_quote']['gold']['source']);

        // The plan is turned off after the cart was quoted: the order must not
        // silently charge more than the customer saw.
        $plan->update(['is_active' => false]);
        $this->expectException(DeliveryConfigurationException::class);
        app(OrderService::class)->createOrder($customer, ['order_type' => 'food', 'payment_method' => 'cash_on_delivery', 'address_id' => $address->id]);
    }

    private function setPricingOption(string $key, string $value): void
    {
        $this->assertSame(1, AppSetting::query()->where('key', $key)->update(['value' => $value]));
    }

    private function makeCoupon(string $code, float $value): Coupon
    {
        return Coupon::create([
            'code' => $code,
            'name' => $code,
            'type' => 'fixed',
            'value' => (string) $value,
            'min_order_amount' => '0',
            'service' => 'food',
            'per_user_limit' => 5,
            'is_active' => true,
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function planAttributes(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Vooket Gold Monthly',
            'price' => 0,
            'validity_days' => 30,
            'discount_percent' => 10,
            'free_delivery_min_order' => 49,
            'is_active' => true,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function planPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Vooket Gold Monthly',
            'price' => 99,
            'validity_days' => 30,
            'order_limit' => 10,
            'free_delivery_min_order' => 49,
            'discount_percent' => 10,
            'max_discount_per_order' => 50,
            'min_completed_orders' => 0,
        ], $overrides);
    }

    private function grant(User $customer, MembershipPlan $plan): CustomerMembership
    {
        return CustomerMembership::create([
            'user_id' => $customer->id,
            'membership_plan_id' => $plan->id,
            'status' => CustomerMembership::STATUS_ACTIVE,
            'source' => CustomerMembership::SOURCE_ADMIN,
            'starts_at' => now()->subMinute(),
            'expires_at' => now()->addDays(30),
            'plan_snapshot' => $plan->snapshot(),
        ]);
    }

    /**
     * @return array{0: Zone, 1: Vendor, 2: Product}
     */
    private function foodSetup(): array
    {
        $this->seed(ConfigurationSeeder::class);
        $zone = $this->makeZone('Zone A', self::LAT, self::LNG);
        app(ZoneDeliveryConfigService::class)->upsert($zone, 'food', 'standard', [
            'delivery_fee_per_km' => 20,
            'delivery_fee_paid_by_admin_per_km' => 4,
            'free_delivery_above' => null,
            'free_delivery_km' => 0,
            'delivery_gst_percent' => 5,
            'partner_free_distance_earning' => 10,
            'packaging_charge' => 0,
            'handling_fee' => 0,
        ]);

        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Kitchen '.Str::random(5),
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'zone_id' => $zone->id,
        ]);
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'name' => 'Burger '.Str::random(6),
            'slug' => 'burger-'.Str::lower(Str::random(8)),
            'sku' => 'SKU_'.Str::upper(Str::random(8)),
            'price' => 100,
            'type' => 'food',
            'tax_rate' => 0,
            'is_active' => true,
            'is_available' => true,
        ]);

        return [$zone, $vendor, $product];
    }

    private function makeZone(string $name, float $lat, float $lng): Zone
    {
        return Zone::create([
            'name' => $name,
            'code' => 'ZONE-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => false,
            'priority' => 10,
            'center_latitude' => $lat,
            'center_longitude' => $lng,
            'radius_km' => 3,
            'polygon' => [
                ['lat' => $lat - 0.03, 'lng' => $lng - 0.03],
                ['lat' => $lat - 0.03, 'lng' => $lng + 0.03],
                ['lat' => $lat + 0.03, 'lng' => $lng + 0.03],
                ['lat' => $lat + 0.03, 'lng' => $lng - 0.03],
            ],
            'is_active' => true,
        ]);
    }

    private function makeAddress(User $user): Address
    {
        return Address::create([
            'user_id' => $user->id,
            'label' => 'Home',
            'contact_name' => 'Customer',
            'contact_phone' => '9'.random_int(100000000, 999999999),
            'address_line_1' => '12, Main Road',
            'city' => 'Bengaluru',
            'state' => 'Karnataka',
            'postal_code' => '560001',
            'country' => 'IN',
            'latitude' => 12.9800,
            'longitude' => 77.6000,
            'type' => 'home',
            'is_default' => true,
        ]);
    }

    private function makeFoodCart(User $user, Vendor $vendor, Product $product): Cart
    {
        $cart = Cart::create([
            'user_id' => $user->id,
            'cart_type' => 'food',
            'vendor_id' => $vendor->id,
            'subtotal' => 0,
            'discount' => 0,
            'tax' => 0,
            'delivery_fee' => 0,
            'total' => 0,
            'items_count' => 0,
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'unit_price' => $product->price,
            'quantity' => 4,
            'line_total' => 400,
        ]);

        return $cart;
    }

    private function makePartner(float $rating): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'rating' => $rating,
            'rating_count' => $rating > 0 ? 10 : 0,
        ]);
    }

    private function makeDeliveredOrder(User $customer, DeliveryPartner $partner, int $minutesAfterPickup): Order
    {
        $pickedUp = now()->subHours(2);

        return Order::query()->forceCreate([
            'order_number' => 'ORD_'.Str::upper(Str::random(10)),
            'user_id' => $customer->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'paid',
            'subtotal' => 200,
            'total_amount' => 200,
            'delivery_partner_id' => $partner->id,
            'picked_up_at' => $pickedUp,
            'delivered_at' => $pickedUp->copy()->addMinutes($minutesAfterPickup),
        ]);
    }

    private function makeCustomer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    private function makeSuperAdmin(): User
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function makeAdminWithPermissions(string $roleSlug, array $slugs): User
    {
        $role = Role::updateOrCreate(['slug' => $roleSlug], ['name' => ucwords(str_replace('_', ' ', $roleSlug)), 'is_system' => true]);
        $permissionIds = collect($slugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'module' => explode('.', $slug)[0]],
        )->id);
        $role->permissions()->sync($permissionIds);

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
