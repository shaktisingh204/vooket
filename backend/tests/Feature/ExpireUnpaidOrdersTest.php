<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Unpaid prepaid orders hold stock and slot capacity while hidden from the
 * vendor; orders:expire-unpaid cancels them and releases what they hold.
 */
class ExpireUnpaidOrdersTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private Inventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        config(['orders.unpaid_timeout_minutes' => 20]);

        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Expiry Grocer',
            'owner_name' => 'Owner',
            'phone' => '9000000'.random_int(100, 999),
            'vendor_type' => 'grocery',
            'status' => 'approved',
            'is_active' => true,
        ]);
        $store = Store::create(['vendor_id' => $vendor->id, 'name' => 'Expiry Store', 'slug' => 'expiry-'.uniqid()]);
        $category = Category::factory()->create(['type' => 'grocery']);

        $this->product = Product::create([
            'vendor_id' => $vendor->id,
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Last Unit',
            'slug' => 'last-unit-'.uniqid(),
            'sku' => 'SKU_'.uniqid(),
            'price' => 100,
            'type' => 'grocery',
            'is_active' => true,
            'is_available' => true,
        ]);
        $this->inventory = Inventory::create([
            'vendor_id' => $vendor->id,
            'product_id' => $this->product->id,
            'quantity' => 1,
            'reserved_quantity' => 0,
            'track_inventory' => true,
        ]);
    }

    private function placeOrder(string $paymentMethod): Order
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        Sanctum::actingAs($customer, ['*']);

        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1, 'cart_type' => 'grocery'])->assertOk();
        $id = $this->postJson('/api/v1/orders', ['order_type' => 'grocery', 'payment_method' => $paymentMethod])
            ->assertCreated()
            ->json('data.id');

        return Order::findOrFail($id);
    }

    public function test_unpaid_online_order_is_cancelled_after_the_timeout_and_releases_the_last_unit(): void
    {
        $order = $this->placeOrder('online');

        // The reservation took the last unit: it is gone from the catalogue.
        $this->assertSame(1, (int) $this->inventory->fresh()->reserved_quantity);
        $this->assertFalse((bool) $this->product->fresh()->is_available);

        $this->travel(10)->minutes();
        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->assertSame('PENDING', $order->fresh()->status);

        $this->travel(15)->minutes();
        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $fresh = $order->fresh();
        $this->assertSame('CANCELLED', $fresh->status);
        $this->assertSame('system', $fresh->cancelled_by_type);
        $this->assertNull($fresh->cancelled_by);
        $this->assertSame(0, (int) $this->inventory->fresh()->reserved_quantity);
        $this->assertTrue((bool) $this->product->fresh()->is_available);
    }

    public function test_an_order_with_a_recent_payment_attempt_is_kept(): void
    {
        $order = $this->placeOrder('online');

        $this->travel(25)->minutes();
        Payment::create([
            'payment_number' => 'PAY_'.Str::upper(Str::random(10)),
            'user_id' => $order->user_id,
            'payable_type' => Order::class,
            'payable_id' => $order->id,
            'amount' => $order->total_amount,
            'amount_paise' => (int) round((float) $order->total_amount * 100),
            'currency' => 'INR',
            'method' => 'card',
            'gateway' => 'mock',
            'status' => 'INITIATED',
        ]);

        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame('PENDING', $order->fresh()->status);
        $this->assertSame(1, (int) $this->inventory->fresh()->reserved_quantity);
    }

    public function test_paid_and_cash_orders_are_never_expired(): void
    {
        $this->inventory->update(['quantity' => 5]);
        $paid = $this->placeOrder('online');
        $paid->update(['payment_status' => 'paid']);
        $cod = $this->placeOrder('cash_on_delivery');

        $this->travel(60)->minutes();
        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame('PENDING', $paid->fresh()->status);
        $this->assertSame('PENDING', $cod->fresh()->status);
    }
}
