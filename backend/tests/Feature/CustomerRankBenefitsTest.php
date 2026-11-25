<?php

namespace Tests\Feature;

use App\Exceptions\DeliveryConfigurationException;
use App\Models\Address;
use App\Models\AppSetting;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\CustomerLevelTier;
use App\Models\CustomerMembership;
use App\Models\DeliveryPartnerRankTier;
use App\Models\MembershipPlan;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Services\OrderBillService;
use App\Services\OrderService;
use App\Services\Pricing\PricingOptionsService;
use App\Services\Pricing\ZoneDeliveryConfigService;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Customer rank benefits: a per-rank member discount (with a cap), free
 * delivery above a threshold and priority support, configured in Admin →
 * Ranks, applied as its own "<Rank> member discount" bill line that the cart
 * quote and the placed order price identically.
 */
class CustomerRankBenefitsTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 12.9716;

    private const LNG = 77.5946;

    public function test_default_ladders_carry_suggested_benefits_and_bronze_changes_no_price(): void
    {
        $bronze = CustomerLevelTier::where('slug', 'bronze')->first();
        $silver = CustomerLevelTier::where('slug', 'silver')->first();
        $platinum = CustomerLevelTier::where('slug', 'platinum')->first();

        $this->assertEqualsWithDelta(0.0, (float) $bronze->discount_percent, 0.001);
        $this->assertNull($bronze->free_delivery_min_order);
        $this->assertNotEmpty($bronze->benefits);
        $this->assertEqualsWithDelta(2.0, (float) $silver->discount_percent, 0.001);
        $this->assertEqualsWithDelta(20.0, (float) $silver->max_discount, 0.001);
        $this->assertTrue($platinum->priority_support);
        $this->assertNotNull($platinum->free_delivery_min_order);

        $this->assertNotEmpty(DeliveryPartnerRankTier::where('slug', 'pro')->first()->benefits);
    }

    public function test_admin_saves_customer_rank_benefits_and_the_rank_chart_shows_them(): void
    {
        Sanctum::actingAs($this->makeAdmin(['loyalty.view', 'loyalty.update']), ['*']);

        $this->putJson('/api/v1/admin/ranks/customer', ['tiers' => [
            ['slug' => 'bronze', 'name' => 'Bronze', 'min_completed' => 0, 'min_spend' => 0, 'discount_percent' => 0, 'max_discount' => null, 'free_delivery_min_order' => null, 'priority_support' => false],
            ['slug' => 'silver', 'name' => 'Silver', 'min_completed' => 5, 'min_spend' => 1000, 'discount_percent' => 4, 'max_discount' => 25, 'free_delivery_min_order' => 399, 'priority_support' => true],
        ]])->assertOk();

        $silver = CustomerLevelTier::where('slug', 'silver')->first();
        $this->assertEqualsWithDelta(4.0, (float) $silver->discount_percent, 0.001);
        $this->assertEqualsWithDelta(25.0, (float) $silver->max_discount, 0.001);
        $this->assertEqualsWithDelta(399.0, (float) $silver->free_delivery_min_order, 0.001);
        $this->assertTrue($silver->priority_support);

        // Older clients that send only thresholds keep the saved benefits.
        $this->putJson('/api/v1/admin/ranks/customer', ['tiers' => [
            ['slug' => 'bronze', 'name' => 'Bronze', 'min_completed' => 0, 'min_spend' => 0],
            ['slug' => 'silver', 'name' => 'Silver', 'min_completed' => 5, 'min_spend' => 1000],
        ]])->assertOk();
        $this->assertEqualsWithDelta(4.0, (float) $silver->fresh()->discount_percent, 0.001);

        $this->putJson('/api/v1/admin/ranks/customer', ['tiers' => [
            ['slug' => 'bronze', 'name' => 'Bronze', 'min_completed' => 0, 'min_spend' => 0, 'discount_percent' => 80],
        ]])->assertStatus(422);

        $customer = $this->makeCustomer();
        $customer->forceFill(['customer_level_override' => 'silver'])->save();
        Sanctum::actingAs($customer, ['*']);
        $chart = collect($this->getJson('/api/v1/membership')->assertOk()->json('data.rank_chart'))->keyBy('slug');
        $this->assertEqualsWithDelta(4.0, $chart['silver']['perks']['discount_percent'], 0.001);
        $this->assertEqualsWithDelta(25.0, $chart['silver']['perks']['max_discount'], 0.001);
        $this->assertTrue($chart['silver']['perks']['priority_support']);
        $this->assertTrue($chart['silver']['is_current']);
    }

    public function test_rank_member_discount_is_its_own_capped_line_and_the_order_equals_the_quote(): void
    {
        [, $vendor, $product] = $this->foodSetup();
        CustomerLevelTier::where('slug', 'silver')->update(['discount_percent' => 10, 'max_discount' => 25, 'free_delivery_min_order' => null]);
        $customer = $this->rankedCustomer('silver');
        $address = $this->makeAddress($customer);
        $this->makeFoodCart($customer, $vendor, $product);

        Sanctum::actingAs($customer, ['*']);
        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');

        // 10% of ₹400 = ₹40, capped at ₹25.
        $this->assertEqualsWithDelta(25.0, (float) $cart['rank_discount'], 0.001);
        $this->assertSame('Silver member discount', $cart['pricing_quote']['rank_benefit']['label']);
        $this->assertFalse($cart['pricing_quote']['rank_benefit']['free_delivery']);
        $expected = 400 + (float) $cart['delivery_fee'] + (float) $cart['delivery_gst_amount'] - 25;
        $this->assertEqualsWithDelta($expected, (float) $cart['total'], 0.001);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->fresh();

        $this->assertEqualsWithDelta(25.0, (float) $order->rank_discount, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $order->discount_amount, 0.001);
        $this->assertEqualsWithDelta((float) $cart['total'], (float) $order->total_amount, 0.001);
        $this->assertSame('silver', $order->meta['rank_benefit']['rank']);

        $bill = app(OrderBillService::class)->build($order, ['layout' => 'a4', 'paper' => 80, 'kot' => false]);
        $this->assertContains('Silver member discount', array_column($bill['charges'], 'label'));
        $this->assertEqualsWithDelta((float) $order->total_amount, array_sum(array_column($bill['charges'], 'amount')), 0.001);

        $this->getJson("/api/v1/orders/{$order->id}/invoice")
            ->assertOk()
            ->assertJsonPath('data.rank_discount_label', 'Silver member discount');
    }

    public function test_tip_after_a_rank_discounted_order_moves_only_the_total_and_the_bill_still_adds_up(): void
    {
        [, $vendor, $product] = $this->foodSetup();
        CustomerLevelTier::where('slug', 'silver')->update(['discount_percent' => 10, 'max_discount' => 25, 'free_delivery_min_order' => null]);
        $customer = $this->rankedCustomer('silver');
        $address = $this->makeAddress($customer);
        $this->makeFoodCart($customer, $vendor, $product);

        Sanctum::actingAs($customer, ['*']);
        $quoteTotal = (float) $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart.total');

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->fresh();
        $this->assertEqualsWithDelta($quoteTotal, (float) $order->total_amount, 0.001);

        $this->postJson("/api/v1/orders/{$order->id}/tip", ['amount' => 20])->assertOk();
        $order = $order->fresh();

        $this->assertEqualsWithDelta($quoteTotal + 20, (float) $order->total_amount, 0.001);
        $this->assertEqualsWithDelta(25.0, (float) $order->rank_discount, 0.001);

        $bill = app(OrderBillService::class)->build($order, ['layout' => 'a4', 'paper' => 80, 'kot' => false]);
        $labels = array_column($bill['charges'], 'label');
        $this->assertContains('Silver member discount', $labels);
        $this->assertContains('Delivery tip', $labels);
        $this->assertEqualsWithDelta((float) $order->total_amount, array_sum(array_column($bill['charges'], 'amount')), 0.001);
    }

    /**
     * Gold before/after the coupon x Gold free delivery or not x rank free
     * delivery or not: the rank line follows the Gold base, never takes the
     * items below zero, never double-waives delivery, and the placed order
     * equals the quote line for line.
     */
    public function test_rank_discount_with_gold_and_coupon_keeps_quote_equal_to_order_for_every_option(): void
    {
        [, $vendor, $product] = $this->foodSetup();
        $this->makeCoupon('FLAT20', 20);
        $goldWithDelivery = MembershipPlan::create($this->planAttributes(['free_delivery_min_order' => 49]));
        $goldNoDelivery = MembershipPlan::create($this->planAttributes(['free_delivery_min_order' => null]));

        $runs = 0;
        foreach (PricingOptionsService::GOLD_ORDER_OPTIONS as $goldOrder) {
            foreach ([true, false] as $goldFreeDelivery) {
                foreach ([true, false] as $rankFreeDelivery) {
                    $label = "gold={$goldOrder} gold_fd=".($goldFreeDelivery ? 1 : 0).' rank_fd='.($rankFreeDelivery ? 1 : 0);
                    AppSetting::query()->where('key', PricingOptionsService::GOLD_ORDER_KEY)->update(['value' => $goldOrder]);
                    CustomerLevelTier::where('slug', 'gold')->update([
                        'discount_percent' => 5,
                        'max_discount' => null,
                        'free_delivery_min_order' => $rankFreeDelivery ? 100 : null,
                    ]);

                    $customer = $this->rankedCustomer('gold');
                    $address = $this->makeAddress($customer);
                    $this->grant($customer, $goldFreeDelivery ? $goldWithDelivery : $goldNoDelivery);
                    $this->makeFoodCart($customer, $vendor, $product);

                    Sanctum::actingAs($customer, ['*']);
                    $this->postJson('/api/v1/cart/coupon', ['code' => 'FLAT20', 'cart_type' => 'food'])->assertOk();
                    $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');
                    $rank = $cart['pricing_quote']['rank_benefit'];
                    $gold = $cart['pricing_quote']['gold'];

                    $base = $goldOrder === PricingOptionsService::GOLD_AFTER_COUPON ? 380.0 : 400.0;
                    $this->assertEqualsWithDelta(round($base * 0.05), $rank['items_discount'], 0.001, $label);
                    $this->assertEqualsWithDelta(round($base * 0.10), $gold['items_discount'], 0.001, $label);
                    // Delivery is waived once at most: by Gold first, otherwise by the rank.
                    $this->assertSame($goldFreeDelivery, $gold['free_delivery'], $label);
                    $this->assertSame($rankFreeDelivery && ! $goldFreeDelivery, $rank['free_delivery'], $label);
                    $delivery = (float) $cart['delivery_fee'] + (float) $cart['delivery_gst_amount'];
                    $this->assertEqualsWithDelta(
                        $delivery,
                        $gold['delivery_waiver'] + $rank['delivery_waiver'] + ($goldFreeDelivery || $rankFreeDelivery ? 0 : $delivery),
                        0.001,
                        $label
                    );

                    $sum = 400 + $delivery - 20 - (float) $cart['gold_discount'] - (float) $cart['rank_discount'];
                    $this->assertEqualsWithDelta($sum, (float) $cart['total'], 0.001, $label);
                    $this->assertGreaterThanOrEqual(0.0, 400 - 20 - $gold['items_discount'] - $rank['items_discount'], $label);

                    $order = app(OrderService::class)->createOrder($customer, [
                        'order_type' => 'food',
                        'payment_method' => 'online',
                        'address_id' => $address->id,
                    ])->fresh();

                    foreach (['coupon_discount' => 20.0, 'gold_discount' => (float) $cart['gold_discount'], 'rank_discount' => (float) $cart['rank_discount'], 'total_amount' => (float) $cart['total']] as $field => $expected) {
                        $this->assertEqualsWithDelta($expected, (float) $order->{$field}, 0.001, "{$label}: {$field}");
                    }
                    $bill = app(OrderBillService::class)->build($order, ['layout' => 'a4', 'paper' => 80, 'kot' => false]);
                    $this->assertEqualsWithDelta((float) $order->total_amount, array_sum(array_column($bill['charges'], 'amount')), 0.001, $label);
                    $runs++;
                }
            }
        }

        $this->assertSame(8, $runs);
    }

    public function test_rank_discount_never_takes_items_below_zero(): void
    {
        [, $vendor, $product] = $this->foodSetup();
        $this->makeCoupon('FLAT390', 390);
        CustomerLevelTier::where('slug', 'silver')->update(['discount_percent' => 10, 'max_discount' => null]);
        $customer = $this->rankedCustomer('silver');
        $this->makeAddress($customer);
        $this->makeFoodCart($customer, $vendor, $product);

        Sanctum::actingAs($customer, ['*']);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'FLAT390', 'cart_type' => 'food'])->assertOk();
        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');

        // ₹10 of items left after the coupon: 10% of ₹400 = ₹40 stops at ₹10.
        $this->assertEqualsWithDelta(10.0, (float) $cart['rank_discount'], 0.001);
    }

    public function test_a_rank_discount_lost_after_the_quote_asks_to_refresh(): void
    {
        [, $vendor, $product] = $this->foodSetup();
        CustomerLevelTier::where('slug', 'silver')->update(['discount_percent' => 5]);
        $customer = $this->rankedCustomer('silver');
        $address = $this->makeAddress($customer);
        $this->makeFoodCart($customer, $vendor, $product);

        Sanctum::actingAs($customer, ['*']);
        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');
        $this->assertEqualsWithDelta(20.0, (float) $cart['rank_discount'], 0.001);

        CustomerLevelTier::where('slug', 'silver')->update(['discount_percent' => 0]);

        $this->expectException(DeliveryConfigurationException::class);
        app(OrderService::class)->createOrder($customer, ['order_type' => 'food', 'payment_method' => 'cash_on_delivery', 'address_id' => $address->id]);
    }

    public function test_priority_support_rank_opens_tickets_at_high_priority(): void
    {
        CustomerLevelTier::where('slug', 'platinum')->update(['priority_support' => true]);
        CustomerLevelTier::where('slug', 'bronze')->update(['priority_support' => false]);

        $vip = $this->rankedCustomer('platinum');
        Sanctum::actingAs($vip, ['*']);
        $this->postJson('/api/v1/support-tickets', ['ticket_type' => 'general', 'description' => 'Need help with my account'])->assertSuccessful();
        $this->assertSame('high', SupportTicket::where('user_id', $vip->id)->first()->priority);

        $regular = $this->makeCustomer();
        Sanctum::actingAs($regular, ['*']);
        $this->postJson('/api/v1/support-tickets', ['ticket_type' => 'general', 'description' => 'Need help with my account'])->assertSuccessful();
        $this->assertSame('medium', SupportTicket::where('user_id', $regular->id)->first()->priority);
    }

    private function rankedCustomer(string $slug): User
    {
        $customer = $this->makeCustomer();
        $customer->forceFill(['customer_level_override' => $slug])->save();

        return $customer;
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
            'per_user_limit' => 50,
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
        $zone = Zone::create([
            'name' => 'Zone A',
            'code' => 'ZONE-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => false,
            'priority' => 10,
            'center_latitude' => self::LAT,
            'center_longitude' => self::LNG,
            'radius_km' => 3,
            'polygon' => [
                ['lat' => self::LAT - 0.03, 'lng' => self::LNG - 0.03],
                ['lat' => self::LAT - 0.03, 'lng' => self::LNG + 0.03],
                ['lat' => self::LAT + 0.03, 'lng' => self::LNG + 0.03],
                ['lat' => self::LAT + 0.03, 'lng' => self::LNG - 0.03],
            ],
            'is_active' => true,
        ]);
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

    private function makeCustomer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    /**
     * @param  list<string>  $slugs
     */
    private function makeAdmin(array $slugs): User
    {
        $role = Role::updateOrCreate(['slug' => 'marketing_admin'], ['name' => 'Marketing Admin', 'is_system' => true]);
        $role->permissions()->sync(collect($slugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'module' => explode('.', $slug)[0]],
        )->id));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
