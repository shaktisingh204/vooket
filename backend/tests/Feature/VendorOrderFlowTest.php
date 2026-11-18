<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Inventory;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\DeliveryService;
use App\Services\InventoryService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Vendor order state integrity: locked transitions with 409 on stale
 * requests, preparation progress after a partner is assigned, the grocery
 * picking -> packed -> ready chain, and vendor cancellation after accept.
 */
class VendorOrderFlowTest extends TestCase
{
    use RefreshDatabase;

    // -----------------------------------------------------------------
    // Locking and stale transitions
    // -----------------------------------------------------------------

    public function test_stale_expected_status_is_rejected_with_409(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrder($vendor, 'ACCEPTED');

        Sanctum::actingAs($vendorUser, ['*']);

        // The vendor's screen still shows PENDING but the order has moved on.
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => 'accepted',
            'expected_status' => 'PENDING',
        ])
            ->assertStatus(409)
            ->assertJsonPath('current_status', 'ACCEPTED')
            ->assertJsonPath('requested_status', 'ACCEPTED');

        $this->assertSame(0, OrderStatusHistory::where('order_id', $order->id)->count());
    }

    public function test_accepting_an_order_the_customer_already_cancelled_returns_409(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrder($vendor, 'PENDING');
        app(DeliveryService::class)->cancelOrder($order, $order->user, 'Changed my mind');

        Sanctum::actingAs($vendorUser, ['*']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'accepted'])
            ->assertStatus(409)
            ->assertJsonPath('current_status', 'CANCELLED');

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This order has already been cancelled by the customer.');

        $this->assertSame('CANCELLED', $order->fresh()->status);
        $this->assertSame('customer', $order->fresh()->cancelled_by_type);
    }

    public function test_illegal_jump_is_rejected_with_409(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrder($vendor, 'READY');

        Sanctum::actingAs($vendorUser, ['*']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'preparing'])
            ->assertStatus(409)
            ->assertJsonPath('current_status', 'READY');

        $this->assertSame('READY', $order->fresh()->status);
    }

    public function test_repeating_the_current_step_is_an_idempotent_noop(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrder($vendor, 'PENDING');

        Sanctum::actingAs($vendorUser, ['*']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'accepted'])->assertOk();
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'accepted'])->assertOk();

        $this->assertSame('ACCEPTED', $order->fresh()->status);
        $this->assertSame(1, OrderStatusHistory::where('order_id', $order->id)->where('new_status', 'ACCEPTED')->count());
    }

    public function test_vendor_cannot_touch_another_vendors_order(): void
    {
        [, $vendor] = $this->makeVendor();
        [$otherUser] = $this->makeVendor('Other Kitchen');
        $order = $this->makeOrder($vendor, 'PENDING');

        Sanctum::actingAs($otherUser, ['*']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'accepted'])->assertNotFound();
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'cancelled', 'reason' => 'x'])->assertNotFound();
        $this->getJson("/api/v1/vendor/orders/{$order->id}")->assertNotFound();

        $this->assertSame('PENDING', $order->fresh()->status);
    }

    // -----------------------------------------------------------------
    // Preparation after a partner has been assigned
    // -----------------------------------------------------------------

    public function test_vendor_progresses_food_preparation_after_partner_assignment(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrder($vendor, 'PARTNER_ASSIGNED', withPartner: true);

        Sanctum::actingAs($vendorUser, ['*']);

        $this->getJson("/api/v1/vendor/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.vendor_actions', ['preparing', 'cancelled'])
            ->assertJsonPath('data.delivery_partner.user.name', 'Ravi Rider');

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'preparing'])
            ->assertOk()
            ->assertJsonPath('data.status', 'PARTNER_ASSIGNED')
            ->assertJsonPath('data.vendor_actions', ['ready', 'cancelled']);

        $fresh = $order->fresh();
        // The partner keeps the order: its status, partner and busy flag are
        // untouched so the partner app and trip still see it.
        $this->assertSame('PARTNER_ASSIGNED', $fresh->status);
        $this->assertNotNull($fresh->delivery_partner_id);
        $this->assertNotNull($fresh->preparing_at);
        $this->assertNull($fresh->ready_at);

        // Only cancellation is left until the partner picks the order up.
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'ready'])
            ->assertOk()
            ->assertJsonPath('data.vendor_actions', ['cancelled']);

        $this->assertNotNull($order->fresh()->ready_at);
        $this->assertSame('PARTNER_ASSIGNED', $order->fresh()->status);

        // Marking it again (or stepping backwards) is stale.
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'ready'])->assertStatus(409);
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'preparing'])->assertStatus(409);

        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'status' => 'READY',
            'new_status' => 'PARTNER_ASSIGNED',
            'changed_by_type' => 'vendor',
        ]);
    }

    public function test_partner_assigned_after_vendor_started_preparing_offers_ready_next(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrder($vendor, 'PARTNER_ASSIGNED', withPartner: true);
        $order->update(['preparing_at' => now()->subMinutes(5)]);

        Sanctum::actingAs($vendorUser, ['*']);

        $this->getJson('/api/v1/vendor/orders')
            ->assertOk()
            ->assertJsonPath('data.0.vendor_actions', ['ready', 'cancelled']);
    }

    public function test_vendor_cannot_move_an_order_the_partner_has_picked_up(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrder($vendor, 'PICKED_UP', withPartner: true);

        Sanctum::actingAs($vendorUser, ['*']);

        $this->getJson("/api/v1/vendor/orders/{$order->id}")->assertJsonPath('data.vendor_actions', []);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'ready'])->assertStatus(409);
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'cancelled', 'reason' => 'Out of stock'])
            ->assertStatus(409)
            ->assertJsonPath('current_status', 'PICKED_UP');

        $this->assertSame('PICKED_UP', $order->fresh()->status);
    }

    // -----------------------------------------------------------------
    // Grocery picking -> packed -> ready
    // -----------------------------------------------------------------

    public function test_grocery_vendor_walks_picking_packed_ready(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Fresh Mart', 'grocery');
        $order = $this->makeOrder($vendor, 'ACCEPTED', orderType: 'grocery');

        Sanctum::actingAs($vendorUser, ['*']);

        $this->getJson("/api/v1/vendor/orders/{$order->id}")->assertJsonPath('data.vendor_actions', ['picking', 'cancelled']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'picking'])
            ->assertOk()
            ->assertJsonPath('data.status', 'PICKING')
            ->assertJsonPath('data.vendor_actions', ['packing', 'cancelled']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'packing'])
            ->assertOk()
            ->assertJsonPath('data.status', 'PACKING')
            ->assertJsonPath('data.vendor_actions', ['packed', 'cancelled']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'packed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'PACKED')
            ->assertJsonPath('data.vendor_actions', ['ready', 'cancelled']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'ready'])
            ->assertOk()
            ->assertJsonPath('data.status', 'READY');

        $fresh = $order->fresh();
        $this->assertNotNull($fresh->picking_at);
        $this->assertNotNull($fresh->packed_at);
        $this->assertNotNull($fresh->ready_at);
    }

    public function test_grocery_partner_assigned_while_picking_continues_with_packed(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Fresh Mart', 'grocery');
        $order = $this->makeOrder($vendor, 'PARTNER_ASSIGNED', withPartner: true, orderType: 'grocery');
        $order->update(['picking_at' => now()->subMinutes(2)]);

        Sanctum::actingAs($vendorUser, ['*']);

        $this->getJson("/api/v1/vendor/orders/{$order->id}")->assertJsonPath('data.vendor_actions', ['packing', 'cancelled']);

        // Going back to picking is stale; packed then ready move forward.
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'picking'])->assertStatus(409);
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'packed'])
            ->assertOk()
            ->assertJsonPath('data.vendor_actions', ['ready', 'cancelled']);
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'ready'])->assertOk();

        $fresh = $order->fresh();
        $this->assertSame('PARTNER_ASSIGNED', $fresh->status);
        $this->assertNotNull($fresh->packed_at);
        $this->assertNotNull($fresh->ready_at);
    }

    // -----------------------------------------------------------------
    // Vendor cancellation after accept
    // -----------------------------------------------------------------

    public function test_cancelling_after_accept_requires_a_reason(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrder($vendor, 'PREPARING');

        Sanctum::actingAs($vendorUser, ['*']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'cancelled', 'reason' => '   '])
            ->assertStatus(422);

        $this->assertSame('PREPARING', $order->fresh()->status);
    }

    public function test_rejecting_a_new_order_needs_no_reason(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrder($vendor, 'PENDING');

        Sanctum::actingAs($vendorUser, ['*']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        $this->assertSame('vendor', $order->fresh()->cancelled_by_type);
        $this->assertSame('Rejected by vendor', $order->fresh()->cancel_reason);
    }

    public function test_vendor_out_of_stock_cancellation_releases_stock_and_refunds_customer(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $product = $this->makeProduct($vendor, 20);
        $order = $this->makeOrder($vendor, 'PENDING');
        $order->update(['payment_method' => 'upi', 'subtotal' => 300, 'total_amount' => 330]);
        $customer = $order->user;

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => 100,
            'price_snapshot' => 100,
            'quantity' => 3,
            'line_total' => 300,
        ]);
        app(InventoryService::class)->reserveForOrder($order->fresh('items'));
        $order = $order->fresh();

        $payment = Payment::create([
            'payment_number' => 'PAY_VND_'.uniqid(),
            'user_id' => $customer->id,
            'payable_type' => Order::class,
            'payable_id' => $order->id,
            'amount' => $order->total_amount,
            'amount_paise' => Money::fromMajor($order->total_amount)->paise(),
            'currency' => 'INR',
            'method' => 'upi',
            'gateway' => 'test',
            'status' => 'SUCCESS',
            'paid_at' => now(),
            'idempotency_key' => 'PG_'.Str::upper(Str::random(8)),
        ]);

        $inventory = Inventory::where('product_id', $product->id)->firstOrFail();
        $this->assertSame(3, (int) $inventory->reserved_quantity);

        Sanctum::actingAs($vendorUser, ['*']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'accepted'])->assertOk();
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'preparing'])->assertOk();

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => 'cancelled',
            'reason' => 'Out of stock: Cancel Burger',
            'expected_status' => 'PREPARING',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.vendor_actions', []);

        $fresh = $order->fresh();
        $this->assertSame('CANCELLED', $fresh->status);
        $this->assertSame('vendor', $fresh->cancelled_by_type);
        $this->assertSame('Out of stock: Cancel Burger', $fresh->cancel_reason);
        $this->assertSame('pending', $fresh->refund_status);

        $this->assertSame(0, (int) $inventory->fresh()->reserved_quantity);
        $this->assertSame('released', InventoryReservation::where('order_id', $order->id)->first()->state);

        $refund = Refund::where('payment_id', $payment->id)->first();
        $this->assertNotNull($refund);
        $this->assertSame('REQUESTED', $refund->status);
        $this->assertSame(Money::fromMajor($order->total_amount)->paise(), Money::fromMajor($refund->amount)->paise());

        // A replayed cancel is stale, never a second refund.
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'cancelled', 'reason' => 'again'])
            ->assertStatus(409);
        $this->assertSame(1, Refund::where('payment_id', $payment->id)->count());
    }

    public function test_vendor_cancels_partner_held_grocery_order_while_picking_out_of_stock(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Fresh Mart', 'grocery');
        $product = $this->makeProduct($vendor, 10);
        $order = $this->makeOrder($vendor, 'ACCEPTED', orderType: 'grocery');
        $order->update(['payment_method' => 'upi', 'subtotal' => 200, 'total_amount' => 230]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => 100,
            'price_snapshot' => 100,
            'quantity' => 2,
            'line_total' => 200,
        ]);
        app(InventoryService::class)->reserveForOrder($order->fresh('items'));

        $payment = Payment::create([
            'payment_number' => 'PAY_VND_'.uniqid(),
            'user_id' => $order->user_id,
            'payable_type' => Order::class,
            'payable_id' => $order->id,
            'amount' => 230,
            'amount_paise' => Money::fromMajor(230)->paise(),
            'currency' => 'INR',
            'method' => 'upi',
            'gateway' => 'test',
            'status' => 'SUCCESS',
            'paid_at' => now(),
            'idempotency_key' => 'PG_'.Str::upper(Str::random(8)),
        ]);

        Sanctum::actingAs($vendorUser, ['*']);
        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'picking'])->assertOk();

        // ASAP grocery dispatch: a partner claims the order mid-picking.
        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $partner = DeliveryPartner::create([
            'user_id' => $partnerUser->id,
            'status' => 'approved',
            'service_type' => 'grocery',
            'is_online' => true,
            'is_busy' => true,
        ]);
        $order->update(['status' => 'PARTNER_ASSIGNED', 'delivery_partner_id' => $partner->id, 'partner_assigned_at' => now()]);

        $this->getJson("/api/v1/vendor/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.vendor_actions', ['packing', 'cancelled']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => 'cancelled',
            'reason' => 'Out of stock: Cancel Burger',
            'expected_status' => 'PARTNER_ASSIGNED',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.vendor_actions', []);

        $fresh = $order->fresh();
        $this->assertSame('vendor', $fresh->cancelled_by_type);
        $this->assertSame('Out of stock: Cancel Burger', $fresh->cancel_reason);
        $this->assertFalse((bool) $partner->fresh()->is_busy);
        $this->assertSame(0, (int) Inventory::where('product_id', $product->id)->value('reserved_quantity'));
        $this->assertSame('REQUESTED', Refund::where('payment_id', $payment->id)->value('status'));
    }

    public function test_vendor_cannot_cancel_partner_held_order_once_picked_up(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $order = $this->makeOrder($vendor, 'PARTNER_ASSIGNED', withPartner: true);
        $order->update(['ready_at' => now()->subMinute(), 'picked_up_at' => now()]);

        Sanctum::actingAs($vendorUser, ['*']);

        $this->getJson("/api/v1/vendor/orders/{$order->id}")->assertJsonPath('data.vendor_actions', []);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", ['status' => 'cancelled', 'reason' => 'Out of stock'])
            ->assertStatus(409);

        $this->assertSame('PARTNER_ASSIGNED', $order->fresh()->status);
    }

    public function test_cancelled_list_is_ordered_by_cancellation_and_carries_who_cancelled(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor();
        $older = $this->makeOrder($vendor, 'PENDING');
        $newer = $this->makeOrder($vendor, 'PENDING');

        // The older order is cancelled last, so it must be listed first.
        app(DeliveryService::class)->cancelOrder($newer, $newer->user, 'Ordered twice');
        $this->travel(2)->minutes();
        app(DeliveryService::class)->cancelOrder($older, $older->user, 'Address wrong');

        Sanctum::actingAs($vendorUser, ['*']);

        $this->getJson('/api/v1/vendor/orders?status=cancelled&per_page=10')
            ->assertOk()
            ->assertJsonPath('data.0.id', $older->id)
            ->assertJsonPath('data.0.cancelled_by_type', 'customer')
            ->assertJsonPath('data.0.cancel_reason', 'Address wrong')
            ->assertJsonPath('data.1.id', $newer->id);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * @return array{0: User, 1: Vendor}
     */
    private function makeVendor(string $name = 'Spice Villa', string $type = 'restaurant'): array
    {
        $role = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach($role->id);

        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => $name,
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => $type,
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);

        return [$vendorUser, $vendor];
    }

    private function makeOrder(Vendor $vendor, string $status, bool $withPartner = false, string $orderType = 'food'): Order
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => $orderType,
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ]);

        if ($withPartner) {
            $partnerUser = User::factory()->create(['name' => 'Ravi Rider', 'user_type' => 'delivery_partner', 'is_active' => true]);
            $partner = DeliveryPartner::create([
                'user_id' => $partnerUser->id,
                'status' => 'approved',
                'service_type' => $orderType,
                'is_online' => true,
                'is_busy' => true,
            ]);
            $order->update(['delivery_partner_id' => $partner->id, 'partner_assigned_at' => now()]);
        }

        return $order;
    }

    private function makeProduct(Vendor $vendor, int $stock): Product
    {
        $sku = uniqid('vnd-sku');

        $product = Product::create([
            'vendor_id' => $vendor->id,
            'name' => 'Cancel Burger',
            'slug' => 'cancel-burger-'.Str::lower($sku),
            'sku' => $sku,
            'price' => 100,
            'type' => 'food',
            'tax_rate' => 5,
            'is_active' => true,
            'is_available' => true,
        ]);

        Inventory::create([
            'vendor_id' => $vendor->id,
            'product_id' => $product->id,
            'quantity' => $stock,
            'reserved_quantity' => 0,
            'low_stock_threshold' => 5,
            'track_inventory' => true,
        ]);

        return $product;
    }
}
