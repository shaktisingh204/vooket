<?php

namespace Tests\Feature;

use App\Exceptions\DeliveryConfigurationException;
use App\Models\Address;
use App\Models\AppSetting;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Models\ZoneDeliveryConfig;
use App\Services\Delivery\FoodServiceabilityService;
use App\Services\OrderService;
use App\Services\Pricing\DeliveryDistanceRuleService;
use App\Services\Pricing\DeliveryFeeService;
use App\Services\Pricing\PlatformMarkupService;
use App\Services\Pricing\ZoneDeliveryConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Delivery distance rules: maximum delivery distance, extra per-km charge
 * beyond the base distance, and the cash on delivery radius. Global defaults
 * live in app settings; a zone's delivery configuration can override them.
 */
class DeliveryDistanceRulesTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 20.5000;

    private const LNG = 85.8000;

    /** Kilometres per degree of latitude used by the haversine helper. */
    private const KM_PER_DEGREE = 111.195;

    private Zone $zone;

    /** @var array<string, float|null> */
    private array $seededDefaults = [];

    protected function setUp(): void
    {
        parent::setUp();

        // What a fresh install seeds; then turn the limits on (10 km max,
        // 5 km COD) as an admin would, for the rule tests below.
        $this->seededDefaults = app(DeliveryDistanceRuleService::class)->globalDefaults();
        $this->setSetting(DeliveryDistanceRuleService::MAX_DISTANCE_KEY, '10');
        $this->setSetting(DeliveryDistanceRuleService::COD_MAX_DISTANCE_KEY, '5');

        $this->zone = Zone::create([
            'name' => 'Distance Zone',
            'code' => 'ZONE-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => false,
            'priority' => 10,
            'center_latitude' => self::LAT,
            'center_longitude' => self::LNG,
            'radius_km' => 30,
            'polygon' => [
                ['lat' => self::LAT - 0.2, 'lng' => self::LNG - 0.2],
                ['lat' => self::LAT - 0.2, 'lng' => self::LNG + 0.2],
                ['lat' => self::LAT + 0.2, 'lng' => self::LNG + 0.2],
                ['lat' => self::LAT + 0.2, 'lng' => self::LNG - 0.2],
            ],
            'is_active' => true,
        ]);

        app(ZoneDeliveryConfigService::class)->upsert($this->zone, 'food', 'standard', [
            'delivery_fee_per_km' => 2,
            'delivery_fee_paid_by_admin_per_km' => 1,
            'free_delivery_above' => null,
            'free_delivery_km' => 0,
            'delivery_gst_percent' => 0,
            'partner_free_distance_earning' => 10,
            'packaging_charge' => 0,
            'handling_fee' => 0,
        ]);
    }

    public function test_global_defaults_are_seeded_as_requested(): void
    {
        $defaults = $this->seededDefaults;

        // The maximum distance and COD radius are off until an admin sets
        // them, so no live zone loses outlets or cash on delivery on deploy.
        $this->assertNull($defaults['max_delivery_distance_km']);
        $this->assertSame(7.0, $defaults['extra_distance_after_km']);
        $this->assertSame(0.0, $defaults['extra_distance_fee_per_km']);
        $this->assertNull($defaults['cod_max_distance_km']);
    }

    public function test_with_the_seeded_defaults_a_far_outlet_still_delivers_and_takes_cash(): void
    {
        $this->setSetting(DeliveryDistanceRuleService::MAX_DISTANCE_KEY, null);
        $this->setSetting(DeliveryDistanceRuleService::COD_MAX_DISTANCE_KEY, null);

        [$vendor, $product] = $this->makeVendor();
        $customer = $this->makeCustomer();
        $address = $this->makeAddressAtKm($customer, 18);
        $this->makeCart($customer, $vendor, $product);

        Sanctum::actingAs($customer);
        $quote = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart.pricing_quote');
        $this->assertTrue($quote['deliverable']);
        $this->assertTrue($quote['cod_available']);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ]);
        $this->assertSame('cash_on_delivery', $order->payment_method);
    }

    public function test_the_follow_up_migration_clears_only_the_untouched_old_seeded_limits(): void
    {
        $seededAt = now()->subDay();
        AppSetting::query()->where('key', DeliveryDistanceRuleService::MAX_DISTANCE_KEY)
            ->update(['value' => '10', 'created_at' => $seededAt, 'updated_at' => $seededAt]);
        // An admin chose 5 km on purpose later: kept.
        AppSetting::query()->where('key', DeliveryDistanceRuleService::COD_MAX_DISTANCE_KEY)
            ->update(['value' => '5', 'created_at' => $seededAt, 'updated_at' => now()]);

        (require database_path('migrations/2026_11_28_090300_clear_seeded_delivery_distance_limits.php'))->up();

        $defaults = app(DeliveryDistanceRuleService::class)->globalDefaults();
        $this->assertNull($defaults['max_delivery_distance_km']);
        $this->assertSame(5.0, $defaults['cod_max_distance_km']);
    }

    public function test_an_outlet_beyond_the_maximum_distance_cannot_take_the_order(): void
    {
        [$vendor, $product] = $this->makeVendor();
        $customer = $this->makeCustomer();
        $address = $this->makeAddressAtKm($customer, 12);
        $this->makeCart($customer, $vendor, $product);

        Sanctum::actingAs($customer);
        $quote = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart.pricing_quote');

        $this->assertFalse($quote['deliverable']);
        $this->assertStringContainsString('within 10 km', $quote['undeliverable_message']);

        try {
            app(OrderService::class)->createOrder($customer, [
                'order_type' => 'food',
                'payment_method' => 'online',
                'address_id' => $address->id,
            ]);
            $this->fail('An order beyond the maximum delivery distance must be refused.');
        } catch (DeliveryConfigurationException $e) {
            $this->assertStringContainsString('We deliver within 10 km', $e->getMessage());
        }

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_zone_override_raises_the_maximum_distance(): void
    {
        $this->overrideZone(['max_delivery_distance_km' => 15]);

        [$vendor, $product] = $this->makeVendor();
        $customer = $this->makeCustomer();
        $address = $this->makeAddressAtKm($customer, 12);
        $this->makeCart($customer, $vendor, $product);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'online',
            'address_id' => $address->id,
        ]);

        $this->assertEqualsWithDelta(15.0, $order->fresh()->meta['delivery_pricing']['distance_rules']['max_delivery_distance_km'], 0.001);
    }

    public function test_extra_per_km_charge_applies_beyond_the_base_distance_as_its_own_bill_line(): void
    {
        $this->setSetting(DeliveryDistanceRuleService::EXTRA_FEE_KEY, '10');
        $this->setSetting(DeliveryDistanceRuleService::COD_MAX_DISTANCE_KEY, '');
        app(ZoneDeliveryConfigService::class)->upsert($this->zone, 'food', 'standard', ['delivery_gst_percent' => 18]);

        [$vendor, $product] = $this->makeVendor();
        $customer = $this->makeCustomer();
        $address = $this->makeAddressAtKm($customer, 9);
        $this->makeCart($customer, $vendor, $product);

        $distance = app(DeliveryFeeService::class)->distanceKm(self::LAT, self::LNG, (float) $address->latitude, (float) $address->longitude);
        $expectedExtra = PlatformMarkupService::roundCustomerAmount(($distance - 7) * 10);
        $this->assertGreaterThan(0, $expectedExtra);

        Sanctum::actingAs($customer);
        $cart = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart');

        $deliveryFee = (float) $cart['delivery_fee'];
        $expectedGst = PlatformMarkupService::roundCustomerAmount(($deliveryFee + $expectedExtra) * 18 / 100);

        $this->assertEqualsWithDelta($expectedExtra, (float) $cart['extra_distance_fee'], 0.001);
        $this->assertEqualsWithDelta($expectedExtra, (float) $cart['pricing_quote']['extra_distance_fee'], 0.001);
        $this->assertEqualsWithDelta($expectedGst, (float) $cart['delivery_gst_amount'], 0.001);
        $this->assertEqualsWithDelta(400 + $deliveryFee + $expectedExtra + $expectedGst, (float) $cart['total'], 0.001);
        $this->assertTrue($cart['pricing_quote']['deliverable']);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->fresh();

        $this->assertEqualsWithDelta($expectedExtra, (float) $order->extra_distance_fee, 0.001);
        $this->assertEqualsWithDelta($expectedGst, (float) $order->delivery_gst_amount, 0.001);
        $this->assertEqualsWithDelta(400 + $deliveryFee + $expectedExtra + $expectedGst, (float) $order->total_amount, 0.001);
        $this->assertEqualsWithDelta($expectedExtra, $order->meta['delivery_pricing']['extra_distance_fee'], 0.001);
    }

    public function test_no_extra_charge_within_the_base_distance(): void
    {
        $this->setSetting(DeliveryDistanceRuleService::EXTRA_FEE_KEY, '10');

        [$vendor, $product] = $this->makeVendor();
        $customer = $this->makeCustomer();
        $address = $this->makeAddressAtKm($customer, 3);
        $this->makeCart($customer, $vendor, $product);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->fresh();

        $this->assertSame(0.0, (float) $order->extra_distance_fee);
    }

    public function test_a_zone_override_changes_the_base_distance_and_rate(): void
    {
        $this->overrideZone(['extra_distance_after_km' => 2, 'extra_distance_fee_per_km' => 20]);

        [$vendor, $product] = $this->makeVendor();
        $customer = $this->makeCustomer();
        $address = $this->makeAddressAtKm($customer, 4);
        $this->makeCart($customer, $vendor, $product);

        $distance = app(DeliveryFeeService::class)->distanceKm(self::LAT, self::LNG, (float) $address->latitude, (float) $address->longitude);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->fresh();

        $this->assertEqualsWithDelta(PlatformMarkupService::roundCustomerAmount(($distance - 2) * 20), (float) $order->extra_distance_fee, 0.001);
    }

    public function test_cash_on_delivery_is_refused_beyond_the_cod_radius_but_online_is_accepted(): void
    {
        [$vendor, $product] = $this->makeVendor();
        $customer = $this->makeCustomer();
        $address = $this->makeAddressAtKm($customer, 6);
        $this->makeCart($customer, $vendor, $product);

        Sanctum::actingAs($customer);
        $quote = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart.pricing_quote');
        $this->assertFalse($quote['cod_available']);
        $this->assertStringContainsString('only within 5 km', $quote['cod_unavailable_message']);

        $this->postJson('/api/v1/orders', [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Cash on delivery is available only within 5 km. Please pay online for this order.');

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'online',
            'address_id' => $address->id,
        ]);

        $this->assertSame('online', $order->payment_method);
    }

    public function test_cash_on_delivery_is_allowed_inside_the_radius_and_a_zone_can_widen_it(): void
    {
        $this->overrideZone(['cod_max_distance_km' => 8]);

        [$vendor, $product] = $this->makeVendor();
        $customer = $this->makeCustomer();
        $address = $this->makeAddressAtKm($customer, 6);
        $this->makeCart($customer, $vendor, $product);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ]);

        $this->assertSame('cash_on_delivery', $order->payment_method);
    }

    public function test_listing_radius_is_capped_by_the_maximum_delivery_distance(): void
    {
        $resolved = app(FoodServiceabilityService::class)->resolve(self::LAT, self::LNG);
        $this->assertSame(10.0, $resolved['search_radius_km']);

        $this->overrideZone(['max_delivery_distance_km' => 4]);
        $resolved = app(FoodServiceabilityService::class)->resolve(self::LAT, self::LNG);
        $this->assertSame(4.0, $resolved['search_radius_km']);
    }

    public function test_admin_can_save_and_clear_zone_distance_overrides(): void
    {
        $this->actingAsSuperAdmin();

        $this->putJson("/api/v1/admin/zones/{$this->zone->id}/delivery-configs", [
            'module' => 'food',
            'delivery_mode' => 'standard',
            'max_delivery_distance_km' => 12,
            'extra_distance_after_km' => 6,
            'extra_distance_fee_per_km' => 8,
            'cod_max_distance_km' => 4,
        ])->assertOk()
            ->assertJsonPath('data.values.max_delivery_distance_km', 12)
            ->assertJsonPath('data.values.cod_max_distance_km', 4);

        $show = $this->getJson("/api/v1/admin/zones/{$this->zone->id}/delivery-configs")->assertOk();
        $show->assertJsonPath('data.configs.food.values.extra_distance_fee_per_km', 8)
            ->assertJsonPath('data.distance_defaults.max_delivery_distance_km', 10);

        $this->putJson("/api/v1/admin/zones/{$this->zone->id}/delivery-configs", [
            'module' => 'food',
            'delivery_mode' => 'standard',
            'max_delivery_distance_km' => null,
        ])->assertOk()->assertJsonPath('data.values.max_delivery_distance_km', null);

        $rules = app(DeliveryDistanceRuleService::class)->resolve($this->zone, 'food', 'standard');
        $this->assertSame(10.0, $rules['max_delivery_distance_km']);
        $this->assertSame('global', $rules['sources']['max_delivery_distance_km']);
        $this->assertSame(4.0, $rules['cod_max_distance_km']);
        $this->assertSame('zone', $rules['sources']['cod_max_distance_km']);
    }

    /**
     * Each rule has three states per zone: follow the global default, a zone
     * value (overrides global), or switched OFF for the zone even though the
     * global rule is on.
     */
    public function test_admin_can_switch_a_distance_rule_off_for_one_zone_while_it_stays_on_globally(): void
    {
        $this->setSetting(DeliveryDistanceRuleService::EXTRA_FEE_KEY, '10');
        $this->actingAsSuperAdmin();

        $this->putJson("/api/v1/admin/zones/{$this->zone->id}/delivery-configs", [
            'module' => 'food',
            'delivery_mode' => 'standard',
            'max_delivery_distance_km' => 12,
            'cod_max_distance_km' => 3,
            'distance_rules_off' => ['max_delivery_distance', 'cod_radius', 'extra_distance_charge'],
        ])->assertOk()
            ->assertJsonPath('data.values.distance_rules_off', ['max_delivery_distance', 'extra_distance_charge', 'cod_radius'])
            // A rule switched off keeps no stale value behind it.
            ->assertJsonPath('data.values.max_delivery_distance_km', null)
            ->assertJsonPath('data.values.cod_max_distance_km', null);

        $this->getJson("/api/v1/admin/zones/{$this->zone->id}/delivery-configs")
            ->assertOk()
            ->assertJsonPath('data.configs.food.values.distance_rules_off', ['max_delivery_distance', 'extra_distance_charge', 'cod_radius']);

        $rules = app(DeliveryDistanceRuleService::class)->resolve($this->zone, 'food', 'standard');
        $this->assertNull($rules['max_delivery_distance_km']);
        $this->assertNull($rules['cod_max_distance_km']);
        $this->assertNull($rules['extra_distance_fee_per_km']);
        $this->assertSame('zone', $rules['sources']['max_delivery_distance_km']);

        // 12 km is beyond the global 10 km max and 5 km COD radius, and past
        // the 7 km base distance, yet the zone delivers, takes cash and adds
        // no extra distance charge.
        [$vendor, $product] = $this->makeVendor();
        $customer = $this->makeCustomer();
        $address = $this->makeAddressAtKm($customer, 12);
        $this->makeCart($customer, $vendor, $product);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->fresh();
        $this->assertSame(0.0, (float) $order->extra_distance_fee);

        // Switching the rules back on for the zone follows the global
        // defaults again.
        $this->putJson("/api/v1/admin/zones/{$this->zone->id}/delivery-configs", [
            'module' => 'food',
            'delivery_mode' => 'standard',
            'distance_rules_off' => [],
        ])->assertOk()->assertJsonPath('data.values.distance_rules_off', []);

        $rules = app(DeliveryDistanceRuleService::class)->resolve($this->zone, 'food', 'standard');
        $this->assertSame(10.0, $rules['max_delivery_distance_km']);
        $this->assertSame(5.0, $rules['cod_max_distance_km']);
        $this->assertSame(10.0, $rules['extra_distance_fee_per_km']);
        $this->assertSame('global', $rules['sources']['max_delivery_distance_km']);

        $this->putJson("/api/v1/admin/zones/{$this->zone->id}/delivery-configs", [
            'module' => 'food',
            'delivery_mode' => 'standard',
            'distance_rules_off' => ['sometimes'],
        ])->assertStatus(422)->assertJsonValidationErrors(['distance_rules_off.0'], 'errors');
    }

    public function test_a_blank_global_value_turns_the_rule_off_everywhere_it_is_inherited(): void
    {
        $this->setSetting(DeliveryDistanceRuleService::MAX_DISTANCE_KEY, '');
        $this->setSetting(DeliveryDistanceRuleService::COD_MAX_DISTANCE_KEY, '');
        $this->setSetting(DeliveryDistanceRuleService::EXTRA_AFTER_KEY, '');
        $this->setSetting(DeliveryDistanceRuleService::EXTRA_FEE_KEY, '');

        $service = app(DeliveryDistanceRuleService::class);
        $rules = $service->resolve($this->zone, 'food', 'standard');
        $this->assertTrue($service->isDeliverable($rules, 150));
        $this->assertTrue($service->codAllowed($rules, 150));
        $this->assertSame(0.0, $service->extraDistanceFee($rules, 150));

        // A zone value still turns a rule on for that zone only.
        $this->overrideZone(['max_delivery_distance_km' => 8]);
        $this->assertFalse($service->isDeliverable($service->resolve($this->zone, 'food', 'standard'), 9));
    }

    public function test_admin_distance_overrides_are_validated(): void
    {
        $this->actingAsSuperAdmin();

        $this->putJson("/api/v1/admin/zones/{$this->zone->id}/delivery-configs", [
            'module' => 'food',
            'delivery_mode' => 'standard',
            'max_delivery_distance_km' => -1,
            'extra_distance_fee_per_km' => 'abc',
        ])->assertStatus(422)->assertJsonValidationErrors(['max_delivery_distance_km', 'extra_distance_fee_per_km'], 'errors');
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function overrideZone(array $values): void
    {
        app(ZoneDeliveryConfigService::class)->upsert($this->zone, ZoneDeliveryConfig::MODULE_FOOD, ZoneDeliveryConfig::MODE_STANDARD, $values);
    }

    private function actingAsSuperAdmin(): User
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function makeCustomer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    private function makeAddressAtKm(User $user, float $km): Address
    {
        return Address::create([
            'user_id' => $user->id,
            'label' => 'Home',
            'contact_name' => 'Customer',
            'contact_phone' => '9'.random_int(100000000, 999999999),
            'address_line_1' => '12, Main Road',
            'city' => 'Bhubaneswar',
            'state' => 'Odisha',
            'postal_code' => '751001',
            'country' => 'IN',
            'latitude' => round(self::LAT + $km / self::KM_PER_DEGREE, 6),
            'longitude' => self::LNG,
            'type' => 'home',
            'is_default' => true,
        ]);
    }

    /**
     * @return array{0: Vendor, 1: Product}
     */
    private function makeVendor(): array
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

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
            'zone_id' => $this->zone->id,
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

        return [$vendor, $product];
    }

    private function makeCart(User $user, Vendor $vendor, Product $product): Cart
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

    private function setSetting(string $key, ?string $value): void
    {
        AppSetting::query()->where('key', $key)->update(['value' => $value]);
    }
}
