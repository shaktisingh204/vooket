<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\OrderRulesService;
use App\Services\ProductOptionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $vendorOverrides
     * @param  array<string, mixed>  $outletOverrides
     * @return array{0: Vendor, 1: Restaurant|Store, 2: Category}
     */
    private function makeOutlet(string $type = 'food', array $vendorOverrides = [], array $outletOverrides = []): array
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);

        $vendor = Vendor::create(array_merge([
            'user_id' => $vendorUser->id,
            'business_name' => 'Rules Vendor',
            'owner_name' => 'Owner',
            'phone' => '9000000'.random_int(100, 999),
            'vendor_type' => $type === 'grocery' ? 'grocery' : 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ], $vendorOverrides));

        $attributes = array_merge(['vendor_id' => $vendor->id, 'name' => 'Rules Outlet', 'slug' => 'outlet-'.uniqid()], $outletOverrides);
        $outlet = $type === 'grocery' ? Store::create($attributes) : Restaurant::create($attributes);

        return [$vendor, $outlet, Category::factory()->create(['type' => $type])];
    }

    private function makeProduct(Vendor $vendor, Restaurant|Store $outlet, Category $category, float $price = 100): Product
    {
        return Product::create([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $outlet instanceof Restaurant ? $outlet->id : null,
            'store_id' => $outlet instanceof Store ? $outlet->id : null,
            'category_id' => $category->id,
            'name' => 'Item '.uniqid(),
            'slug' => 'item-'.uniqid('', true),
            'sku' => 'SKU_'.uniqid(),
            'price' => $price,
            'type' => $category->type,
            'is_active' => true,
            'is_available' => true,
        ]);
    }

    private function actingAsCustomer(): User
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        Sanctum::actingAs($customer, ['*']);

        return $customer;
    }

    public function test_cart_accepts_items_from_an_open_approved_outlet(): void
    {
        [$vendor, $restaurant, $category] = $this->makeOutlet();
        $product = $this->makeProduct($vendor, $restaurant, $category);
        $this->actingAsCustomer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 2])
            ->assertOk()
            ->assertJsonPath('data.items.0.quantity', 2);
    }

    public function test_cart_rejects_unapproved_vendor_and_listing_hides_it(): void
    {
        [$vendor, $restaurant, $category] = $this->makeOutlet('food', ['status' => 'pending']);
        $product = $this->makeProduct($vendor, $restaurant, $category);
        $this->actingAsCustomer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This store is not accepting orders right now.');

        $this->getJson("/api/v1/food/restaurants/{$restaurant->id}")->assertNotFound();
    }

    public function test_cart_rejects_closed_restaurant(): void
    {
        [$vendor, $restaurant, $category] = $this->makeOutlet('food', [], ['is_open' => false]);
        $product = $this->makeProduct($vendor, $restaurant, $category);
        $this->actingAsCustomer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'outlet_closed');
    }

    public function test_cart_rejects_outside_operating_hours(): void
    {
        config(['delivery_slots.timezone' => 'UTC']);
        Carbon::setTestNow(Carbon::parse('2026-11-18 23:30:00', 'UTC'));

        [$vendor, $restaurant, $category] = $this->makeOutlet('food', [], ['opens_at' => '09:00', 'closes_at' => '22:00']);
        $product = $this->makeProduct($vendor, $restaurant, $category);
        $this->actingAsCustomer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'outside_hours');
    }

    public function test_weekly_hours_closed_day_is_enforced(): void
    {
        config(['delivery_slots.timezone' => 'UTC']);
        $wednesdayNoon = Carbon::parse('2026-11-18 12:00:00', 'UTC');

        [, $store] = $this->makeOutlet('grocery', [], ['opening_hours' => [
            ['day' => 3, 'open' => '09:00', 'close' => '21:00', 'closed' => true],
            ['day' => 4, 'open' => '09:00', 'close' => '21:00', 'closed' => false],
        ]]);

        $rules = app(OrderRulesService::class);

        $this->assertFalse($rules->isWithinOperatingHours($store, $wednesdayNoon));
        $this->assertTrue($rules->isWithinOperatingHours($store, $wednesdayNoon->copy()->addDay()));
    }

    public function test_order_placement_rejects_restaurant_that_closed_after_cart(): void
    {
        [$vendor, $restaurant, $category] = $this->makeOutlet();
        $product = $this->makeProduct($vendor, $restaurant, $category);
        $this->actingAsCustomer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        $restaurant->update(['is_open' => false]);

        $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'cash_on_delivery'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'outlet_closed');
        $this->assertSame(0, Order::count());
    }

    public function test_variant_must_belong_to_the_product_and_is_priced_server_side(): void
    {
        [$vendor, $restaurant, $category] = $this->makeOutlet();
        $product = $this->makeProduct($vendor, $restaurant, $category, 100);
        $other = $this->makeProduct($vendor, $restaurant, $category, 500);
        $ownVariant = ProductVariant::create(['product_id' => $product->id, 'name' => 'Large', 'sku' => 'V1'.uniqid(), 'price' => 150, 'is_active' => true]);
        $foreignVariant = ProductVariant::create(['product_id' => $other->id, 'name' => 'Cheap', 'sku' => 'V2'.uniqid(), 'price' => 1, 'is_active' => true]);
        $this->actingAsCustomer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'product_variant_id' => $foreignVariant->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'variant_mismatch');

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'product_variant_id' => $ownVariant->id, 'quantity' => 2, 'unit_price' => 1])
            ->assertOk()
            ->assertJsonPath('data.subtotal', '300.00');
    }

    public function test_order_rejects_tampered_variant_on_cart_row(): void
    {
        [$vendor, $restaurant, $category] = $this->makeOutlet();
        $product = $this->makeProduct($vendor, $restaurant, $category, 100);
        $other = $this->makeProduct($vendor, $restaurant, $category, 500);
        $foreignVariant = ProductVariant::create(['product_id' => $other->id, 'name' => 'Cheap', 'sku' => 'V3'.uniqid(), 'price' => 1, 'is_active' => true]);
        $customer = $this->actingAsCustomer();

        $cart = Cart::create(['user_id' => $customer->id, 'cart_type' => 'food', 'vendor_id' => $vendor->id, 'subtotal' => 1, 'discount' => 0, 'tax' => 0, 'delivery_fee' => 0, 'total' => 1, 'items_count' => 1]);
        CartItem::create(['cart_id' => $cart->id, 'product_id' => $product->id, 'product_variant_id' => $foreignVariant->id, 'unit_price' => 1, 'quantity' => 1, 'line_total' => 1]);

        $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'cash_on_delivery'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'variant_mismatch');
    }

    public function test_addons_are_validated_against_option_groups_and_priced_server_side(): void
    {
        [$vendor, $restaurant, $category] = $this->makeOutlet();
        $product = $this->makeProduct($vendor, $restaurant, $category, 200);
        $options = app(ProductOptionService::class);
        $options->syncOptionGroups($product, $options->validateAndNormalizeGroups([
            ['name' => 'Extras', 'selection_type' => 'MULTIPLE', 'max_select' => 1, 'options' => [
                ['name' => 'Cheese', 'price' => 40],
                ['name' => 'Olives', 'price' => 25],
            ]],
        ]));
        $group = $product->fresh()->variationOptions()->with('values')->first();
        [$cheese, $olives] = [$group->values[0]->id, $group->values[1]->id];
        $this->actingAsCustomer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1, 'selected_addons' => [['name' => 'Gold', 'price' => 0]]])
            ->assertStatus(400)
            ->assertJsonPath('message', 'One or more selected add-ons are invalid.');

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1, 'selected_addons' => [
            ['group_id' => $group->id, 'option_id' => $cheese],
            ['group_id' => $group->id, 'option_id' => $olives],
        ]])->assertStatus(400);

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1, 'selected_addons' => [
            ['group_id' => $group->id, 'option_id' => $cheese, 'price' => 0],
        ]])->assertOk()->assertJsonPath('data.subtotal', '240.00');

        $this->assertNull(CartItem::first()->selected_addons);
    }

    public function test_stock_is_checked_when_adding_to_cart(): void
    {
        [$vendor, $store, $category] = $this->makeOutlet('grocery');
        $product = $this->makeProduct($vendor, $store, $category);
        Inventory::create(['vendor_id' => $vendor->id, 'product_id' => $product->id, 'quantity' => 3, 'reserved_quantity' => 1, 'track_inventory' => true]);
        $this->actingAsCustomer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 2, 'cart_type' => 'grocery'])->assertOk();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1, 'cart_type' => 'grocery'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'out_of_stock');
    }

    public function test_closed_grocery_store_with_scheduled_delivery_still_accepts_cart_items(): void
    {
        [$vendor, $store, $category] = $this->makeOutlet('grocery', [], ['is_open' => false, 'supports_scheduled_delivery' => true]);
        $product = $this->makeProduct($vendor, $store, $category);
        $this->actingAsCustomer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1, 'cart_type' => 'grocery'])->assertOk();

        $this->postJson('/api/v1/orders', ['order_type' => 'grocery', 'payment_method' => 'cash_on_delivery'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'outlet_closed');
    }

    public function test_reorder_rebuilds_cart_from_available_items(): void
    {
        [$vendor, $restaurant, $category] = $this->makeOutlet();
        $available = $this->makeProduct($vendor, $restaurant, $category, 120);
        $gone = $this->makeProduct($vendor, $restaurant, $category, 80);
        $customer = $this->actingAsCustomer();

        Cart::create(['user_id' => $customer->id, 'cart_type' => 'food', 'vendor_id' => $vendor->id, 'subtotal' => 0, 'discount' => 0, 'tax' => 0, 'delivery_fee' => 0, 'total' => 0, 'items_count' => 0]);

        $order = Order::create([
            'order_number' => 'ORD-RE-1', 'user_id' => $customer->id, 'vendor_id' => $vendor->id, 'restaurant_id' => $restaurant->id,
            'order_type' => 'food', 'status' => 'DELIVERED', 'payment_status' => 'paid', 'payment_method' => 'cash_on_delivery',
            'subtotal' => 280, 'total_amount' => 280,
        ]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $available->id, 'product_name' => $available->name, 'unit_price' => 100, 'price_snapshot' => 100, 'quantity' => 2, 'line_total' => 200, 'status' => 'delivered']);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $gone->id, 'product_name' => $gone->name, 'unit_price' => 80, 'price_snapshot' => 80, 'quantity' => 1, 'line_total' => 80, 'status' => 'delivered']);
        $gone->update(['is_available' => false]);

        $response = $this->postJson("/api/v1/orders/{$order->id}/reorder")->assertOk();

        $response->assertJsonCount(1, 'data.cart.items')
            ->assertJsonPath('data.cart.items.0.product_id', $available->id)
            ->assertJsonPath('data.cart.items.0.unit_price', '120.00')
            ->assertJsonPath('data.unavailable_items.0.product_id', $gone->id);
        $this->assertSame(1, Cart::where('user_id', $customer->id)->where('cart_type', 'food')->count());
        $this->assertSame(1, Order::count());
    }

    public function test_reorder_with_nothing_available_keeps_the_current_cart(): void
    {
        [$vendor, $restaurant, $category] = $this->makeOutlet();
        $gone = $this->makeProduct($vendor, $restaurant, $category, 80);
        [$otherVendor, $otherRestaurant, $otherCategory] = $this->makeOutlet();
        $inCart = $this->makeProduct($otherVendor, $otherRestaurant, $otherCategory, 60);
        $customer = $this->actingAsCustomer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $inCart->id, 'quantity' => 3])->assertOk();

        $order = Order::create([
            'order_number' => 'ORD-RE-3', 'user_id' => $customer->id, 'vendor_id' => $vendor->id, 'restaurant_id' => $restaurant->id,
            'order_type' => 'food', 'status' => 'DELIVERED', 'payment_status' => 'paid', 'payment_method' => 'cash_on_delivery',
            'subtotal' => 80, 'total_amount' => 80,
        ]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $gone->id, 'product_name' => $gone->name, 'unit_price' => 80, 'price_snapshot' => 80, 'quantity' => 1, 'line_total' => 80, 'status' => 'delivered']);
        $gone->update(['is_available' => false]);

        $this->postJson("/api/v1/orders/{$order->id}/reorder")
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'nothing_available')
            ->assertJsonPath('errors.unavailable_items.0.product_id', $gone->id);

        $cart = Cart::where('user_id', $customer->id)->where('cart_type', 'food')->sole();
        $this->assertSame((int) $otherVendor->id, (int) $cart->vendor_id);
        $this->assertSame(3, (int) $cart->items()->sole()->quantity);
    }

    public function test_wallet_checkout_is_rejected_when_the_balance_cannot_cover_the_order(): void
    {
        [$vendor, $store, $category] = $this->makeOutlet('grocery');
        $product = $this->makeProduct($vendor, $store, $category, 300);
        $customer = $this->actingAsCustomer();
        app(WalletService::class)->credit($customer, 'customer', 50, 'CREDIT', null, null, 'Test credit');

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1, 'cart_type' => 'grocery'])->assertOk();
        $this->postJson('/api/v1/orders', ['order_type' => 'grocery', 'payment_method' => 'wallet'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'insufficient_wallet_balance');

        $this->assertSame(0, Order::count());
        $this->assertEquals(50, app(WalletService::class)->getAvailableBalance($customer, 'customer')->major());
        $this->assertSame(1, Cart::where('user_id', $customer->id)->where('cart_type', 'grocery')->sole()->items()->count());
    }

    public function test_wallet_checkout_covered_by_the_balance_is_paid_and_visible_to_the_vendor(): void
    {
        [$vendor, $store, $category] = $this->makeOutlet('grocery');
        $product = $this->makeProduct($vendor, $store, $category, 300);
        $customer = $this->actingAsCustomer();
        app(WalletService::class)->credit($customer, 'customer', 5000, 'CREDIT', null, null, 'Test credit');

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1, 'cart_type' => 'grocery'])->assertOk();
        $this->postJson('/api/v1/orders', ['order_type' => 'grocery', 'payment_method' => 'wallet'])
            ->assertCreated()
            ->assertJsonPath('data.payment_status', 'paid');

        $order = Order::sole();
        $this->assertFalse($order->isAwaitingOnlinePayment());
        $this->assertTrue(Order::visibleToVendor()->whereKey($order->id)->exists());
    }

    public function test_reorder_of_another_customers_order_is_not_found(): void
    {
        [$vendor, $restaurant] = $this->makeOutlet();
        $owner = User::factory()->create(['user_type' => 'customer']);
        $order = Order::create([
            'order_number' => 'ORD-RE-2', 'user_id' => $owner->id, 'vendor_id' => $vendor->id, 'restaurant_id' => $restaurant->id,
            'order_type' => 'food', 'status' => 'DELIVERED', 'payment_status' => 'paid', 'payment_method' => 'cash_on_delivery',
            'subtotal' => 0, 'total_amount' => 0,
        ]);
        $this->actingAsCustomer();

        $this->postJson("/api/v1/orders/{$order->id}/reorder")->assertNotFound();
    }

    public function test_substitution_preference_defaults_and_aliases_are_stored_canonically(): void
    {
        [$vendor, $store, $category] = $this->makeOutlet('grocery');
        $product = $this->makeProduct($vendor, $store, $category);
        $this->actingAsCustomer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1, 'cart_type' => 'grocery'])->assertOk();
        $this->postJson('/api/v1/orders', ['order_type' => 'grocery', 'payment_method' => 'cash_on_delivery', 'substitution_preference' => 'allow'])
            ->assertCreated()
            ->assertJsonPath('data.substitution_preference', 'auto');

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1, 'cart_type' => 'grocery'])->assertOk();
        $this->postJson('/api/v1/orders', ['order_type' => 'grocery', 'payment_method' => 'cash_on_delivery'])
            ->assertCreated()
            ->assertJsonPath('data.substitution_preference', 'contact');

        $this->postJson('/api/v1/orders', ['order_type' => 'grocery', 'substitution_preference' => 'whatever'])->assertStatus(422);
    }
}
