<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\DeliveryFeeRule;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Services\Delivery\FoodRestaurantEtaService;
use App\Services\Delivery\ZoneWeatherService;
use App\Services\OrderService;
use App\Services\Pricing\ZoneDeliveryConfigService;
use Carbon\Carbon;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Per-zone weather mode: admin control, the public banner state, the
 * backend-enforced "Weather surcharge" bill line and the ETA buffer.
 */
class ZoneWeatherModeTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 12.9716;

    private const LNG = 77.5946;

    private Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ConfigurationSeeder::class);

        $this->zone = Zone::create([
            'name' => 'Weather Zone',
            'code' => 'WX-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => false,
            'priority' => 10,
            'center_latitude' => self::LAT,
            'center_longitude' => self::LNG,
            'radius_km' => 20,
            'is_active' => true,
        ]);

        app(ZoneDeliveryConfigService::class)->upsert($this->zone, 'food', 'standard', [
            'delivery_fee_per_km' => 10,
            'delivery_fee_paid_by_admin_per_km' => 2,
            'free_delivery_above' => null,
            'free_delivery_km' => 0,
            'delivery_gst_percent' => 0,
            'partner_free_distance_earning' => 10,
            'packaging_charge' => 0,
            'handling_fee' => 0,
        ]);
    }

    public function test_admin_sets_weather_mode_buffer_and_zone_surcharge(): void
    {
        DeliveryFeeRule::create(['name' => 'Global food', 'service' => 'food', 'weather_surcharge' => 15, 'is_active' => true]);
        $this->actingAsAdmin();

        $this->getJson("/api/v1/admin/zones/{$this->zone->id}/weather")
            ->assertOk()
            ->assertJsonPath('data.weather_mode', 'normal')
            ->assertJsonPath('data.surcharge.food.source', 'global');

        $this->putJson("/api/v1/admin/zones/{$this->zone->id}/weather", [
            'weather_mode' => 'heavy_rain',
            'weather_eta_buffer_minutes' => 20,
            'food_surcharge' => 25,
        ])
            ->assertOk()
            ->assertJsonPath('data.weather_mode', 'heavy_rain')
            ->assertJsonPath('data.weather_eta_buffer_minutes', 20)
            ->assertJsonPath('data.surcharge.food.source', 'zone');

        $this->assertSame('heavy_rain', $this->zone->fresh()->weather_mode);
        $this->assertEqualsWithDelta(25.0, app(ZoneWeatherService::class)->surcharge('food', $this->zone->fresh()), 0.001);
        // The global rule is never changed from the zone screen.
        $this->assertEqualsWithDelta(15.0, (float) DeliveryFeeRule::whereNull('zone_id')->value('weather_surcharge'), 0.001);
    }

    public function test_admin_weather_update_validates_input(): void
    {
        $this->actingAsAdmin();

        $this->putJson("/api/v1/admin/zones/{$this->zone->id}/weather", [
            'weather_mode' => 'snow',
            'weather_eta_buffer_minutes' => 500,
            'food_surcharge' => -1,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['weather_mode', 'weather_eta_buffer_minutes', 'food_surcharge']);

        $this->assertSame('normal', $this->zone->fresh()->weather_mode);
    }

    public function test_customers_cannot_change_the_weather_mode(): void
    {
        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer', 'is_active' => true]));

        $this->putJson("/api/v1/admin/zones/{$this->zone->id}/weather", ['weather_mode' => 'rain'])
            ->assertForbidden();

        $this->assertSame('normal', $this->zone->fresh()->weather_mode);
    }

    public function test_public_weather_state_shows_a_banner_only_inside_a_weather_zone(): void
    {
        $this->getJson('/api/v1/zone-weather?latitude='.self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->assertJsonPath('data.mode', 'normal')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.message', null);

        $this->zone->update(['weather_mode' => 'rain', 'weather_eta_buffer_minutes' => 10]);

        $this->getJson('/api/v1/zone-weather?latitude='.self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->assertJsonPath('data.mode', 'rain')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.eta_buffer_minutes', 10)
            ->assertJsonPath('data.message', "It's raining in your area — deliveries may take longer.");

        // Far outside every zone: normal, never another zone's weather.
        $this->getJson('/api/v1/zone-weather?latitude=28.6139&longitude=77.2090')
            ->assertOk()
            ->assertJsonPath('data.mode', 'normal');

        $this->getJson('/api/v1/zone-weather')->assertStatus(422);
    }

    public function test_weather_surcharge_is_a_separate_line_on_the_cart_and_order(): void
    {
        DeliveryFeeRule::create(['name' => 'Global food', 'service' => 'food', 'weather_surcharge' => 20, 'is_active' => true]);
        $this->zone->update(['weather_mode' => 'rain']);

        [$customer, $address] = $this->makeCustomerWithAddress();
        $cart = $this->makeFoodCart($customer, $address);

        Sanctum::actingAs($customer, ['*']);
        $this->postJson('/api/v1/cart/delivery-address', ['cart_type' => 'food', 'address_id' => $address->id])->assertOk();

        $cart->refresh();
        $this->assertEqualsWithDelta(20.0, (float) $cart->weather_surcharge, 0.001);
        $this->assertEqualsWithDelta(20.0, (float) $cart->pricing_quote['weather_surcharge'], 0.001);
        $this->assertEqualsWithDelta(
            (float) $cart->subtotal + (float) $cart->delivery_fee + (float) $cart->delivery_gst_amount + 20,
            (float) $cart->total,
            0.01
        );

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->fresh();

        $this->assertEqualsWithDelta(20.0, (float) $order->weather_surcharge, 0.001);
        $this->assertEqualsWithDelta(20.0, (float) $order->meta['delivery_pricing']['weather_surcharge'], 0.001);
        $this->assertSame('rain', $order->meta['delivery_pricing']['weather_mode']);
        $this->assertEqualsWithDelta(
            (float) $order->subtotal + (float) $order->delivery_fee + (float) $order->delivery_gst_amount + 20,
            (float) $order->total_amount,
            0.01
        );
    }

    public function test_normal_mode_and_inactive_rules_add_no_surcharge(): void
    {
        DeliveryFeeRule::create(['name' => 'Global food', 'service' => 'food', 'weather_surcharge' => 20, 'is_active' => true]);

        [$customer, $address] = $this->makeCustomerWithAddress();
        $cart = $this->makeFoodCart($customer, $address);

        Sanctum::actingAs($customer, ['*']);
        $this->postJson('/api/v1/cart/delivery-address', ['cart_type' => 'food', 'address_id' => $address->id])->assertOk();
        $this->assertEqualsWithDelta(0.0, (float) $cart->fresh()->weather_surcharge, 0.001);

        $this->zone->update(['weather_mode' => 'extreme_heat']);
        DeliveryFeeRule::query()->update(['is_active' => false]);

        $this->postJson('/api/v1/cart/delivery-address', ['cart_type' => 'food', 'address_id' => $address->id])->assertOk();
        $this->assertEqualsWithDelta(0.0, (float) $cart->fresh()->weather_surcharge, 0.001);
    }

    public function test_switching_weather_on_after_the_quote_asks_the_customer_to_refresh(): void
    {
        DeliveryFeeRule::create(['name' => 'Global food', 'service' => 'food', 'weather_surcharge' => 20, 'is_active' => true]);

        [$customer, $address] = $this->makeCustomerWithAddress();
        $this->makeFoodCart($customer, $address);

        Sanctum::actingAs($customer, ['*']);
        $this->postJson('/api/v1/cart/delivery-address', ['cart_type' => 'food', 'address_id' => $address->id])->assertOk();

        $this->zone->update(['weather_mode' => 'heavy_rain']);

        $this->postJson('/api/v1/orders', [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->assertStatus(422);
    }

    public function test_weather_mode_adds_its_buffer_to_browsing_etas(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 19, 12, 0, 0, 'Asia/Kolkata'));
        $restaurant = $this->makeRestaurant();
        $destination = ['latitude' => 12.9800, 'longitude' => 77.6000];

        $service = app(FoodRestaurantEtaService::class);
        $service->attach([$restaurant], $destination);
        $normal = $restaurant->getAttribute('delivery_eta');

        $this->zone->update(['weather_mode' => 'rain', 'weather_eta_buffer_minutes' => 15]);
        $service->attach([$restaurant], $destination);
        $rainy = $restaurant->getAttribute('delivery_eta');

        $this->assertSame(FoodRestaurantEtaService::STATUS_ESTIMATED, $normal['status']);
        $this->assertSame($normal['min_minutes'] + 15, $rainy['min_minutes']);
        $this->assertSame($normal['max_minutes'] + 15, $rainy['max_minutes']);
        $this->assertSame(15, $rainy['weather_buffer_minutes']);
    }

    private function actingAsAdmin(): User
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);
        Sanctum::actingAs($admin);

        return $admin;
    }

    /**
     * @return array{0: User, 1: Address}
     */
    private function makeCustomerWithAddress(): array
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $address = Address::create([
            'user_id' => $customer->id,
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

        return [$customer, $address];
    }

    private function makeVendor(): Vendor
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        return Vendor::create([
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
    }

    private function makeFoodCart(User $customer, Address $address): Cart
    {
        $vendor = $this->makeVendor();
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'name' => 'Biryani '.Str::random(6),
            'slug' => 'biryani-'.Str::lower(Str::random(8)),
            'sku' => 'SKU_'.Str::upper(Str::random(8)),
            'price' => 100,
            'type' => 'food',
            'tax_rate' => 0,
            'is_active' => true,
            'is_available' => true,
        ]);

        $cart = Cart::create([
            'user_id' => $customer->id,
            'cart_type' => 'food',
            'vendor_id' => $vendor->id,
            'address_id' => $address->id,
            'subtotal' => 400,
            'discount' => 0,
            'tax' => 0,
            'delivery_fee' => 0,
            'total' => 400,
            'items_count' => 4,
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

    private function makeRestaurant(): Restaurant
    {
        $vendor = $this->makeVendor();

        return Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Rain Kitchen',
            'slug' => 'rain-kitchen-'.Str::random(6),
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'is_open' => true,
            'avg_prep_time_min' => 20,
            'opens_at' => '00:00',
            'closes_at' => '23:59',
        ]);
    }
}
