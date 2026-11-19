<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Services\Delivery\CartDeliveryEtaService;
use App\Services\Delivery\GroceryStoreEtaService;
use App\Services\RestaurantOperatingHoursService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeliveryEtaQuoteTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = ['latitude' => 12.9716, 'longitude' => 77.5946];

    private const CUSTOMER = ['latitude' => 12.9900, 'longitude' => 77.6100];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['integrations.mode' => 'mock']);
        config(['integrations.provider.maps' => 'google']);
        config(['integrations.credentials.maps.server_key' => null]);
        config(['delivery_eta.allow_approx_routes' => true]);
        config(['delivery_eta.grocery_packing_minutes' => 8]);
    }

    private function groceryZone(): Zone
    {
        return Zone::create([
            'name' => 'ETA Quote Zone',
            'code' => 'ETA-QUOTE',
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            'center_latitude' => 12.9800,
            'center_longitude' => 77.6000,
            'radius_km' => 20,
            'is_active' => true,
        ]);
    }

    private function vendor(string $type, ?Zone $zone = null): Vendor
    {
        return Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor', 'is_active' => true])->id,
            'business_name' => ucfirst($type).' Outlet',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => $type === 'food' ? 'restaurant' : 'grocery',
            'status' => 'approved',
            'is_active' => true,
            'zone_id' => $zone?->id,
        ] + self::STORE);
    }

    private function store(bool $isOpen = true, ?Zone $zone = null): Store
    {
        return Store::create([
            'vendor_id' => $this->vendor('grocery', $zone)->id,
            'name' => 'Fresh Mart',
            'slug' => 'fresh-mart-'.Str::lower(Str::random(6)),
            'store_type' => 'supermarket',
            'is_open' => $isOpen,
            'order_type' => 'both',
        ] + self::STORE);
    }

    private function cartFor(User $customer, string $type, array $productLink, int $vendorId, ?Address $address): Cart
    {
        $product = Product::create([
            'vendor_id' => $vendorId,
            'name' => 'Item',
            'slug' => 'item-'.Str::lower(Str::random(6)),
            'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'price' => 150,
            'type' => $type,
            'is_active' => true,
            'is_available' => true,
        ] + $productLink);

        $cart = Cart::create([
            'user_id' => $customer->id,
            'cart_type' => $type,
            'vendor_id' => $vendorId,
            'address_id' => $address?->id,
            'subtotal' => 150,
            'total' => 150,
            'items_count' => 1,
        ]);

        CartItem::create(['cart_id' => $cart->id, 'product_id' => $product->id, 'unit_price' => 150, 'quantity' => 1, 'line_total' => 150]);

        return $cart;
    }

    private function address(User $user): Address
    {
        return Address::create([
            'user_id' => $user->id,
            'label' => 'Home',
            'address_line_1' => '12 MG Road',
            'city' => 'Bengaluru',
            'is_default' => true,
        ] + self::CUSTOMER);
    }

    public function test_grocery_store_listing_carries_the_server_eta_for_the_location(): void
    {
        $this->store(zone: $this->groceryZone());

        $eta = $this->getJson('/api/v1/grocery/stores?'.http_build_query(self::CUSTOMER))
            ->assertOk()
            ->json('data.data.0.delivery_eta');

        $this->assertSame('estimated', $eta['status']);
        $this->assertGreaterThan(0, $eta['travel_distance_km']);
        $this->assertSame(8, $eta['preparation_minutes']);
        // max(packing 8, fallback pickup 12) + travel + buffer 5.
        $this->assertSame((int) round(12 + $eta['travel_minutes'] + 5), $eta['min_minutes']);
    }

    public function test_a_store_estimate_without_a_location_never_invents_a_time(): void
    {
        $eta = app(GroceryStoreEtaService::class)->estimate($this->store(), null);

        $this->assertSame('unavailable', $eta['status']);
        $this->assertSame('customer_location_missing', $eta['reason']);
        $this->assertNull($eta['min_minutes']);
    }

    public function test_grocery_cart_returns_the_server_distance_and_eta_to_its_address(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $store = $this->store();
        $this->cartFor($customer, 'grocery', ['store_id' => $store->id], $store->vendor_id, $this->address($customer));
        Sanctum::actingAs($customer);

        $eta = $this->getJson('/api/v1/cart?type=grocery')->assertOk()->json('data.cart.delivery_eta');

        $this->assertSame('estimated', $eta['status']);
        $this->assertGreaterThan(0, $eta['travel_distance_km']);
        $this->assertNotNull($eta['max_minutes']);
    }

    public function test_food_cart_uses_the_restaurant_estimate(): void
    {
        // The restaurant has no saved hours, so the default 09:00-22:00 window
        // applies; pin the clock inside it so the test does not fail at night.
        $this->travelTo(now(app(RestaurantOperatingHoursService::class)->timezone())->setTime(13, 0));

        $customer = User::factory()->create(['user_type' => 'customer']);
        $vendor = $this->vendor('food');
        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Spice Villa',
            'slug' => 'spice-villa-'.Str::lower(Str::random(6)),
            'is_open' => true,
            'avg_prep_time_min' => 20,
        ] + self::STORE);
        $this->cartFor($customer, 'food', ['restaurant_id' => $restaurant->id], $vendor->id, $this->address($customer));
        Sanctum::actingAs($customer);

        $eta = $this->getJson('/api/v1/cart?type=food')->assertOk()->json('data.cart.delivery_eta');

        $this->assertSame('estimated', $eta['status']);
        $this->assertSame(20, $eta['preparation_minutes']);
    }

    public function test_a_closed_store_reports_closed_instead_of_a_time(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $store = $this->store(isOpen: false);
        $cart = $this->cartFor($customer, 'grocery', ['store_id' => $store->id], $store->vendor_id, $this->address($customer));

        $eta = app(CartDeliveryEtaService::class)->forCart($cart);

        $this->assertSame('closed', $eta['status']);
        $this->assertNull($eta['min_minutes']);
    }

    public function test_another_customers_address_is_never_used_as_the_destination(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $stranger = User::factory()->create(['user_type' => 'customer']);
        $store = $this->store();
        $cart = $this->cartFor($customer, 'grocery', ['store_id' => $store->id], $store->vendor_id, $this->address($stranger));

        $eta = app(CartDeliveryEtaService::class)->forCart($cart);

        $this->assertSame('unavailable', $eta['status']);
        $this->assertSame('customer_location_missing', $eta['reason']);
    }
}
