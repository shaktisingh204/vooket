<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ProductOptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Report #3: the kitchen must see the customer's chosen variant, options and
 * add-ons, with the server-priced line total, on every order screen.
 */
class OrderItemCustomizationsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Vendor, 2: Restaurant}
     */
    private function makeVendor(string $name = 'Spice Villa'): array
    {
        $role = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach($role->id);

        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => $name,
            'owner_name' => 'Owner',
            'phone' => '9000000'.random_int(100, 999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);
        $restaurant = Restaurant::create(['vendor_id' => $vendor->id, 'name' => $name, 'slug' => 'r-'.uniqid()]);

        return [$vendorUser, $vendor, $restaurant];
    }

    private function makeOrderWithItem(Vendor $vendor, array $itemAttributes): Order
    {
        $category = Category::factory()->create(['type' => 'food']);
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'category_id' => $category->id,
            'name' => 'Pizza',
            'slug' => 'pizza-'.uniqid('', true),
            'sku' => 'SKU_'.uniqid(),
            'price' => 200,
            'type' => 'food',
            'is_active' => true,
            'is_available' => true,
        ]);

        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create()->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => 'PENDING',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'total_amount' => 200,
        ]);

        $order->items()->create(array_merge([
            'product_id' => $product->id,
            'product_name' => 'Pizza',
            'quantity' => 1,
            'unit_price' => 200,
            'price_snapshot' => 200,
            'line_total' => 200,
        ], $itemAttributes));

        return $order;
    }

    public function test_checkout_snapshots_variant_and_options_that_the_vendor_sees_with_line_total(): void
    {
        [$vendorUser, $vendor, $restaurant] = $this->makeVendor();
        $category = Category::factory()->create(['type' => 'food']);
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'category_id' => $category->id,
            'name' => 'Farmhouse Pizza',
            'slug' => 'farmhouse-'.uniqid('', true),
            'sku' => 'SKU_'.uniqid(),
            'price' => 200,
            'type' => 'food',
            'is_active' => true,
            'is_available' => true,
        ]);
        $variant = ProductVariant::create(['product_id' => $product->id, 'name' => 'Medium', 'sku' => 'V'.uniqid(), 'price' => 250, 'is_active' => true]);

        $options = app(ProductOptionService::class);
        $options->syncOptionGroups($product, $options->validateAndNormalizeGroups([
            ['name' => 'Extras', 'selection_type' => 'MULTIPLE', 'max_select' => 2, 'options' => [
                ['name' => 'Cheese', 'price' => 40],
                ['name' => 'Olives', 'price' => 25],
            ]],
        ]));
        $group = $product->fresh()->variationOptions()->with('values')->first();
        $cheese = $group->values->firstWhere('name', 'Cheese');

        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        Sanctum::actingAs($customer, ['*']);
        $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'selected_options' => [['group_id' => $group->id, 'option_id' => $cheese->id]],
        ])->assertOk();
        $orderId = $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'cash_on_delivery'])
            ->assertCreated()
            ->json('data.id');

        // The variant is later renamed: the kitchen still sees what was ordered.
        $variant->update(['name' => 'Renamed']);

        Sanctum::actingAs($vendorUser, ['*']);

        $detail = $this->getJson("/api/v1/vendor/orders/{$orderId}")->assertOk();
        $detail->assertJsonPath('data.items.0.variant_name', 'Medium')
            ->assertJsonPath('data.items.0.customizations.0.group_name', 'Extras')
            ->assertJsonPath('data.items.0.customizations.0.option_name', 'Cheese')
            ->assertJsonPath('data.items.0.customizations.0.price', 40)
            ->assertJsonPath('data.items.0.customizations.0.kind', 'option')
            ->assertJsonPath('data.items.0.line_total', '480.00');

        $list = $this->getJson('/api/v1/vendor/orders')->assertOk();
        $row = collect($list->json('data'))->firstWhere('id', $orderId);
        $this->assertSame('Medium', $row['items'][0]['variant_name']);
        $this->assertSame('Cheese', $row['items'][0]['customizations'][0]['option_name']);
        $this->assertSame('480.00', $row['items'][0]['line_total']);
    }

    public function test_legacy_option_shapes_and_free_form_addons_are_normalised(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrderWithItem($vendor, [
            'selected_options' => [
                ['group' => 'Size', 'value' => 'Large', 'price_adjustment' => '50'],
                ['label' => 'Thin crust'],
                'Extra spicy',
                ['name' => 'Spice level', 'value' => 'Hot'],
            ],
            'selected_addons' => [['name' => 'Dip', 'price' => 30]],
        ]);
        $variant = ProductVariant::create(['product_id' => $order->items()->value('product_id'), 'name' => 'Family', 'sku' => 'V'.uniqid(), 'price' => 300, 'is_active' => true]);
        $order->items()->update(['product_variant_id' => $variant->id]);

        Sanctum::actingAs($vendorUser, ['*']);

        $item = $this->getJson("/api/v1/vendor/orders/{$order->id}")->assertOk()->json('data.items.0');

        // No snapshot on an older row: falls back to the eager-loaded variant.
        $this->assertSame('Family', $item['variant_name']);
        $this->assertSame([
            ['group_name' => 'Size', 'option_name' => 'Large', 'price' => 50, 'kind' => 'option'],
            ['group_name' => null, 'option_name' => 'Thin crust', 'price' => 0, 'kind' => 'option'],
            ['group_name' => null, 'option_name' => 'Extra spicy', 'price' => 0, 'kind' => 'option'],
            ['group_name' => 'Spice level', 'option_name' => 'Hot', 'price' => 0, 'kind' => 'option'],
            ['group_name' => null, 'option_name' => 'Dip', 'price' => 30, 'kind' => 'addon'],
        ], $item['customizations']);
    }

    public function test_id_only_or_malformed_selections_never_render_as_customizations(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrderWithItem($vendor, [
            'selected_options' => [
                ['group_id' => 4, 'option_id' => 9],
                ['option_name' => '   ', 'price' => 10],
                ['name' => ['nested' => 'x']],
                42,
                null,
            ],
        ]);

        Sanctum::actingAs($vendorUser, ['*']);

        $this->getJson("/api/v1/vendor/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.customizations', [])
            ->assertJsonPath('data.items.0.variant_name', null);
    }

    public function test_another_vendor_cannot_read_the_order_customizations(): void
    {
        [, $vendor] = $this->makeVendor('Owner Kitchen');
        [$otherVendorUser] = $this->makeVendor('Rival Kitchen');
        $order = $this->makeOrderWithItem($vendor, [
            'selected_options' => [['group_name' => 'Size', 'option_name' => 'Large', 'price' => 50]],
        ]);

        Sanctum::actingAs($otherVendorUser, ['*']);

        $this->getJson("/api/v1/vendor/orders/{$order->id}")->assertNotFound();
        $this->assertNotContains(
            $order->id,
            collect($this->getJson('/api/v1/vendor/orders')->assertOk()->json('data'))->pluck('id')->all()
        );
    }

    public function test_admin_order_detail_and_index_expose_customizations(): void
    {
        Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::where('slug', 'super_admin')->first()->id]);

        [, $vendor] = $this->makeVendor();
        $order = $this->makeOrderWithItem($vendor, [
            'selected_options' => [['group_name' => 'Size', 'option_name' => 'Large', 'price' => 50]],
            'meta' => ['variant_name' => 'Medium'],
        ]);

        Sanctum::actingAs($admin, ['*']);

        $this->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.variant_name', 'Medium')
            ->assertJsonPath('data.items.0.customizations.0.option_name', 'Large');

        $row = collect($this->getJson('/api/v1/admin/orders?service=food')->assertOk()->json('data'))
            ->firstWhere('id', $order->id);
        $this->assertSame('Large', $row['items'][0]['customizations'][0]['option_name']);
        $this->assertSame('Medium', $row['items'][0]['variant_name']);
        $this->assertInstanceOf(OrderItem::class, $order->items()->first());
    }
}
