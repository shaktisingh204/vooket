<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\DeliveryPartner;
use App\Models\DeliveryPartnerEarning;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\DeliveryService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Delivery-partner tip added from the customer's order tracking screen.
 */
class OrderTipTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_adds_a_tip_to_a_live_cash_order_and_the_total_moves_with_it(): void
    {
        $customer = $this->makeCustomer('9100000501');
        $order = $this->placeOrder($customer);
        $total = (float) $order->total_amount;

        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$order->id}/tip", ['amount' => 20])
            ->assertOk()
            ->assertJsonPath('data.tip_amount', '20.00')
            ->assertJsonPath('data.tip_allowed', true);

        $this->assertEqualsWithDelta($total + 20, (float) $order->fresh()->total_amount, 0.001);

        // Changing the tip replaces it rather than stacking.
        $this->postJson("/api/v1/orders/{$order->id}/tip", ['amount' => 30])->assertOk();
        $this->assertEqualsWithDelta($total + 30, (float) $order->fresh()->total_amount, 0.001);
        $this->assertSame('30.00', (string) $order->fresh()->tip_amount);

        // Zero removes it.
        $this->postJson("/api/v1/orders/{$order->id}/tip", ['amount' => 0])->assertOk();
        $this->assertEqualsWithDelta($total, (float) $order->fresh()->total_amount, 0.001);

        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.tip_allowed', true);
    }

    public function test_tip_is_refused_on_prepaid_closed_or_collected_orders(): void
    {
        $customer = $this->makeCustomer('9100000502');
        Sanctum::actingAs($customer);

        $prepaid = $this->placeOrder($customer);
        $prepaid->update(['payment_method' => 'online', 'payment_status' => 'paid']);
        $this->postJson("/api/v1/orders/{$prepaid->id}/tip", ['amount' => 10])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'tip_not_allowed');

        $delivered = $this->placeOrder($customer);
        $delivered->update(['status' => 'DELIVERED']);
        $this->postJson("/api/v1/orders/{$delivered->id}/tip", ['amount' => 10])->assertStatus(422);

        $collected = $this->placeOrder($customer);
        $collected->update(['delivery_payment_collected_at' => now()]);
        $this->postJson("/api/v1/orders/{$collected->id}/tip", ['amount' => 10])->assertStatus(422);

        // Part of a COD bill already paid online ("Pay now" for less than the total).
        $partial = $this->placeOrder($customer);
        $partial->update(['payment_status' => 'partial_paid']);
        $this->postJson("/api/v1/orders/{$partial->id}/tip", ['amount' => 10])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'tip_not_allowed');

        // A "Pay now" checkout is open for the current total: the tip is frozen
        // so that capture cannot over- or under-pay the bill.
        $checkout = $this->placeOrder($customer);
        $payment = Payment::create([
            'payment_number' => 'PAY_'.Str::upper(Str::random(10)),
            'user_id' => $customer->id,
            'payable_type' => Order::class,
            'payable_id' => $checkout->id,
            'amount' => $checkout->total_amount,
            'amount_paise' => (int) round((float) $checkout->total_amount * 100),
            'currency' => 'INR',
            'method' => 'upi',
            'gateway' => 'mock',
            'status' => 'INITIATED',
        ]);
        $this->postJson("/api/v1/orders/{$checkout->id}/tip", ['amount' => 10])
            ->assertStatus(422)
            ->assertJsonPath('message', 'An online payment for this order is in progress, so the tip can no longer be changed.');
        $this->getJson("/api/v1/orders/{$checkout->id}")->assertJsonPath('data.tip_allowed', false);

        // Once that checkout fails the tip can change again.
        $payment->transitionStatus('FAILED', ['failure_reason' => 'cancelled', 'failed_at' => now()]);
        $this->postJson("/api/v1/orders/{$checkout->id}/tip", ['amount' => 10])
            ->assertOk()
            ->assertJsonPath('data.tip_amount', '10.00');

        foreach ([$prepaid, $delivered, $collected, $partial] as $order) {
            $this->assertSame('0.00', (string) $order->fresh()->tip_amount);
        }

        $this->getJson("/api/v1/orders/{$prepaid->id}")->assertJsonPath('data.tip_allowed', false);
    }

    public function test_tip_is_validated_and_scoped_to_the_owner(): void
    {
        $owner = $this->makeCustomer('9100000503');
        $order = $this->placeOrder($owner);

        Sanctum::actingAs($owner);
        $this->postJson("/api/v1/orders/{$order->id}/tip", ['amount' => -5])->assertStatus(422);
        $this->postJson("/api/v1/orders/{$order->id}/tip", ['amount' => 100000])->assertStatus(422);
        $this->postJson("/api/v1/orders/{$order->id}/tip", [])->assertStatus(422);

        Sanctum::actingAs($this->makeCustomer('9100000504'));
        $this->postJson("/api/v1/orders/{$order->id}/tip", ['amount' => 20])->assertNotFound();

        $this->assertSame('0.00', (string) $order->fresh()->tip_amount);
    }

    public function test_a_checkout_tip_above_the_tip_cap_is_refused(): void
    {
        config(['orders.tips.max_amount' => 500]);
        Sanctum::actingAs($this->makeCustomer('9100000506'));

        $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'wallet', 'tip_amount' => 500.01])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tip_amount');

        $this->assertSame(0, Order::count());
    }

    public function test_the_whole_tip_is_added_to_the_partner_earning_on_delivery(): void
    {
        $customer = $this->makeCustomer('9100000505');
        $order = $this->placeOrder($customer);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/tip", ['amount' => 30])->assertOk();

        $order = $order->fresh();
        $order->update(['status' => 'READY']);
        $partner = $this->makePartner();
        $service = app(DeliveryService::class);
        $order = $service->claimOrder($order->fresh(), $partner);
        $service->markPickedUp($order, $partner);
        $service->markOutForDelivery($order, $partner);
        $service->markArrived($order, $partner);
        $order->update([
            'delivery_payment_collected_at' => now(),
            'delivery_payment_collected_via' => 'cash',
            'delivery_payment_settled_at' => now(),
            'delivery_otp_verified_at' => now(),
        ]);
        $service->markDelivered($order, $partner);

        $earning = DeliveryPartnerEarning::where('order_id', $order->id)->firstOrFail();

        // Delivery fee 20 is the base earning; the 30 tip is added in full.
        $this->assertEqualsWithDelta(50.0, (float) $earning->amount, 0.001);
        $this->assertEqualsWithDelta(50.0, (float) $order->fresh()->partner_payout, 0.001);
        $this->assertEqualsWithDelta(30.0, (float) ($earning->meta['earning_breakdown']['customer_tip'] ?? 0), 0.001);
    }

    private function makeCustomer(string $phone): User
    {
        return User::factory()->create([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'user_type' => 'customer',
            'is_active' => true,
        ]);
    }

    private function placeOrder(User $user): Order
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Tip Kitchen',
            'owner_name' => 'Tip Owner',
            'phone' => '98989'.random_int(10000, 99999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);

        $product = Product::create([
            'vendor_id' => $vendor->id,
            'name' => 'Tip Burger '.uniqid('p', true),
            'slug' => 'tip-burger-'.uniqid('s', true),
            'sku' => 'SKU_TIP_'.uniqid(),
            'price' => 100,
            'type' => 'food',
            'tax_rate' => 5,
            'is_active' => true,
            'is_available' => true,
        ]);

        Inventory::create([
            'vendor_id' => $vendor->id,
            'product_id' => $product->id,
            'quantity' => 20,
            'reserved_quantity' => 0,
            'low_stock_threshold' => 5,
            'track_inventory' => true,
        ]);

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
            'unit_price' => $product->price,
            'quantity' => 2,
            'line_total' => 200,
        ]);

        return app(OrderService::class)->createOrder($user, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
        ]);
    }

    private function makePartner(): DeliveryPartner
    {
        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $partnerUser->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $partnerUser->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => false,
            'latitude' => 12.9717,
            'longitude' => 77.5947,
            'last_location_at' => now(),
        ]);
    }
}
