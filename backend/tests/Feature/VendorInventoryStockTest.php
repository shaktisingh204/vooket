<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Inventory;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\DeliveryService;
use App\Services\InventoryService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VendorInventoryStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_vendor_product_form_keeps_reservations_so_the_sale_can_complete(): void
    {
        [$vendor, $product] = $this->makeVendorProduct(stock: 10);
        $order = $this->placeOrder($vendor, $product, quantity: 3);

        Sanctum::actingAs($vendor->user, ['*']);
        $this->putJson("/api/v1/vendor/products/{$product->id}", [
            'name' => 'Renamed item',
            'track_inventory' => true,
            'quantity' => 8,
            'low_stock_threshold' => 2,
        ])->assertOk()
            ->assertJsonPath('data.inventory.quantity', 8)
            ->assertJsonPath('data.inventory.reserved_quantity', 3)
            ->assertJsonPath('data.inventory.available_quantity', 5);

        $inventory = $this->inventoryFor($product);
        $this->assertSame(3, $inventory->reserved_quantity);
        $this->assertDatabaseHas('inventory_transactions', [
            'inventory_id' => $inventory->id,
            'type' => 'adjustment',
            'quantity_change' => -2,
            'quantity_after' => 8,
            'created_by' => $vendor->user_id,
        ]);

        app(InventoryService::class)->completeSale($order);

        $inventory->refresh();
        $this->assertSame(5, $inventory->quantity);
        $this->assertSame(0, $inventory->reserved_quantity);
        $this->assertSame('sold', InventoryReservation::where('order_id', $order->id)->value('state'));
    }

    public function test_vendor_cannot_set_stock_below_reserved_quantity(): void
    {
        [$vendor, $product] = $this->makeVendorProduct(stock: 10);
        $this->placeOrder($vendor, $product, quantity: 4);

        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson("/api/v1/vendor/products/{$product->id}", [
            'name' => 'Should not apply',
            'track_inventory' => true,
            'quantity' => 2,
        ])->assertStatus(422)->assertJsonValidationErrors('quantity');

        $this->putJson("/api/v1/vendor/products/{$product->id}/inventory", ['quantity' => 3])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quantity');

        $inventory = $this->inventoryFor($product);
        $this->assertSame(10, $inventory->quantity);
        $this->assertSame(4, $inventory->reserved_quantity);
        $this->assertNotSame('Should not apply', $product->fresh()->name);
        // Only the fixture's initial stock-in adjustment exists.
        $this->assertSame(1, $inventory->inventoryTransactions()->where('type', 'adjustment')->count());
    }

    public function test_selling_out_marks_product_unavailable_and_restock_brings_it_back(): void
    {
        [$vendor, $product] = $this->makeVendorProduct(stock: 3);
        $order = $this->placeOrder($vendor, $product, quantity: 3);

        $product->refresh();
        $this->assertFalse($product->in_stock);
        $this->assertFalse($product->is_available);
        $this->assertTrue($product->manual_available);

        app(DeliveryService::class)->cancelOrder($order, $order->user, 'Changed my mind');

        $product->refresh();
        $this->assertTrue($product->in_stock);
        $this->assertTrue($product->is_available);

        $this->placeOrder($vendor, $product, quantity: 3);
        $this->assertFalse($product->fresh()->is_available);

        Sanctum::actingAs($vendor->user, ['*']);
        $this->putJson("/api/v1/vendor/products/{$product->id}/inventory", ['quantity' => 10])
            ->assertOk()
            ->assertJsonPath('data.available_quantity', 7);

        $product->refresh();
        $this->assertTrue($product->in_stock);
        $this->assertTrue($product->is_available);
    }

    public function test_restock_does_not_override_manual_unavailable_toggle(): void
    {
        [$vendor, $product] = $this->makeVendorProduct(stock: 0);
        Sanctum::actingAs($vendor->user, ['*']);

        // Sold out: vendor also switches the item off by hand.
        $this->postJson("/api/v1/vendor/products/{$product->id}/toggle-availability")->assertOk();
        $product->refresh();
        $this->assertFalse($product->manual_available);
        $this->assertFalse($product->is_available);

        $this->putJson("/api/v1/vendor/products/{$product->id}/inventory", ['quantity' => 20])->assertOk();

        $product->refresh();
        $this->assertTrue($product->in_stock);
        $this->assertFalse($product->is_available, 'Restocking must not re-enable a manually disabled product.');

        // A full-form save that echoes the stale effective flag keeps the manual choice.
        $this->putJson("/api/v1/vendor/products/{$product->id}", ['is_available' => false])->assertOk();
        $this->assertFalse($product->fresh()->is_available);

        $this->postJson("/api/v1/vendor/products/{$product->id}/toggle-availability")
            ->assertOk()
            ->assertJsonPath('data.is_available', true);
    }

    public function test_manual_toggle_on_while_sold_out_stays_unavailable_until_restock(): void
    {
        [$vendor, $product] = $this->makeVendorProduct(stock: 0);
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson("/api/v1/vendor/products/{$product->id}", ['is_available' => true])
            ->assertOk()
            ->assertJsonPath('data.is_available', false)
            ->assertJsonPath('data.manual_available', true)
            ->assertJsonPath('data.in_stock', false);

        $this->putJson("/api/v1/vendor/products/{$product->id}/inventory", ['quantity' => 1])->assertOk();
        $this->assertTrue($product->fresh()->is_available);
    }

    public function test_turning_tracking_off_keeps_reservations_and_restores_availability(): void
    {
        [$vendor, $product] = $this->makeVendorProduct(stock: 2);
        $order = $this->placeOrder($vendor, $product, quantity: 2);
        $this->assertFalse($product->fresh()->is_available);

        Sanctum::actingAs($vendor->user, ['*']);
        $this->putJson("/api/v1/vendor/products/{$product->id}", ['track_inventory' => false])->assertOk();

        $inventory = $this->inventoryFor($product);
        $this->assertFalse($inventory->track_inventory);
        $this->assertSame(2, $inventory->reserved_quantity);
        $this->assertTrue($product->fresh()->is_available);

        app(InventoryService::class)->completeSale($order);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
    }

    public function test_variant_stock_flag_follows_its_own_inventory(): void
    {
        [$vendor, $product] = $this->makeVendorProduct(stock: 5);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Large',
            'price' => 150,
            'is_active' => true,
        ]);

        $service = app(InventoryService::class);
        $service->setStock($product, 0, null, true, null, $variant->id);

        $this->assertFalse($variant->fresh()->in_stock);
        $this->assertTrue($product->fresh()->is_available, 'A sold-out variant must not hide the whole product.');

        $service->setStock($product, 4, null, true, null, $variant->id);
        $this->assertTrue($variant->fresh()->in_stock);
    }

    public function test_admin_availability_toggle_flips_the_manual_switch(): void
    {
        [, $product] = $this->makeVendorProduct(stock: 0);
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']));
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/v1/admin/products/{$product->id}/toggle", ['field' => 'is_available'])->assertOk();

        $product->refresh();
        $this->assertFalse($product->manual_available);
        $this->assertFalse($product->is_available);
    }

    /**
     * @return array{0: Vendor, 1: Product}
     */
    private function makeVendorProduct(int $stock): array
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Stock Kitchen',
            'owner_name' => 'Stock Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);

        $sku = Str::lower(Str::random(8));
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'name' => 'Stock Item '.$sku,
            'slug' => 'stock-item-'.$sku,
            'sku' => $sku,
            'price' => 100,
            'type' => 'food',
            'tax_rate' => 5,
            'is_active' => true,
            'is_available' => true,
        ]);

        app(InventoryService::class)->setStock($product, $stock, 0);

        return [$vendor, $product->fresh()];
    }

    private function placeOrder(Vendor $vendor, Product $product, int $quantity): Order
    {
        $user = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $cart = Cart::create([
            'user_id' => $user->id,
            'cart_type' => 'food',
            'vendor_id' => $vendor->id,
            'subtotal' => 0,
            'discount' => 0,
            'tax' => 0,
            'delivery_fee' => 20,
            'total' => 0,
            'items_count' => 0,
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'unit_price' => 100,
            'quantity' => $quantity,
            'line_total' => 100 * $quantity,
        ]);

        return app(OrderService::class)->createOrder($user, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
        ]);
    }

    private function inventoryFor(Product $product): Inventory
    {
        return Inventory::where('product_id', $product->id)->whereNull('product_variant_id')->firstOrFail();
    }
}
