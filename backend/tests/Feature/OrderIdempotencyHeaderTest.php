<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderIdempotencyHeaderTest extends TestCase
{
    use RefreshDatabase;

    public function test_replaying_order_placement_with_same_header_returns_the_original_order(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $this->makeCart($customer);

        Sanctum::actingAs($customer, ['*']);
        $headers = ['Idempotency-Key' => 'place-order-1'];
        $body = ['order_type' => 'food', 'payment_method' => 'cash_on_delivery'];

        $first = $this->postJson('/api/v1/orders', $body, $headers)->assertStatus(201);
        $replay = $this->postJson('/api/v1/orders', $body, $headers)
            ->assertStatus(201)
            ->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json('data.id'), $replay->json('data.id'));
        $this->assertSame(1, Order::count());
        $this->assertSame('place-order-1', Order::first()->idempotency_key);
    }

    public function test_same_header_with_a_different_order_payload_is_rejected(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $this->makeCart($customer);

        Sanctum::actingAs($customer, ['*']);
        $headers = ['Idempotency-Key' => 'place-order-2'];

        $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'cash_on_delivery'], $headers)
            ->assertStatus(201);
        $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'cash_on_delivery', 'customer_note' => 'changed'], $headers)
            ->assertStatus(422);

        $this->assertSame(1, Order::count());
    }

    private function makeCart(User $user): void
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Header Kitchen',
            'owner_name' => 'Header Owner',
            'phone' => '9898989002',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);

        $product = Product::create([
            'vendor_id' => $vendor->id,
            'name' => 'Header Burger',
            'slug' => 'header-burger-'.uniqid('s', true),
            'sku' => 'SKU_'.uniqid(),
            'price' => 100,
            'type' => 'food',
            'tax_rate' => 5,
            'is_active' => true,
            'is_available' => true,
        ]);

        $cart = Cart::create([
            'user_id' => $user->id,
            'cart_type' => 'food',
            'vendor_id' => $vendor->id,
            'subtotal' => 400,
            'discount' => 0,
            'tax' => 0,
            'delivery_fee' => 20,
            'total' => 0,
            'items_count' => 1,
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'unit_price' => $product->price,
            'quantity' => 4,
            'line_total' => 400,
        ]);
    }
}
