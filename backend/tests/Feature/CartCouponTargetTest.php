<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CartCouponTargetTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = User::create(['name' => 'Customer', 'phone' => '9100000777', 'user_type' => 'customer', 'is_active' => true]);
        Sanctum::actingAs($this->customer);
    }

    private function cartWithItem(string $type): Cart
    {
        $merchant = User::create(['name' => 'Merchant '.$type, 'phone' => $type === 'food' ? '9000000201' : '9000000202', 'user_type' => 'vendor', 'is_active' => true]);
        $vendor = Vendor::create([
            'user_id' => $merchant->id,
            'business_name' => ucfirst($type).' Vendor',
            'vendor_type' => $type === 'food' ? 'restaurant' : 'grocery',
            'owner_name' => $merchant->name,
            'phone' => $merchant->phone,
            'status' => 'approved',
        ]);
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'name' => ucfirst($type).' item',
            'slug' => $type.'-item',
            'sku' => $type.'-sku',
            'price' => 200,
            'type' => $type,
            'is_active' => true,
            'is_available' => true,
        ]);
        $cart = Cart::create([
            'user_id' => $this->customer->id,
            'cart_type' => $type,
            'vendor_id' => $vendor->id,
            'subtotal' => 200,
            'total' => 200,
            'items_count' => 1,
        ]);
        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'unit_price' => 200,
            'quantity' => 1,
            'line_total' => 200,
        ]);

        return $cart;
    }

    private function coupon(string $code, string $service): Coupon
    {
        return Coupon::create([
            'code' => $code,
            'name' => $code,
            'type' => 'fixed',
            'value' => '20',
            'min_order_amount' => '0',
            'service' => $service,
            'per_user_limit' => 5,
            'is_active' => true,
            'status' => 'active',
        ]);
    }

    public function test_a_grocery_coupon_lands_on_the_grocery_cart_when_both_carts_exist(): void
    {
        $food = $this->cartWithItem('food');
        $grocery = $this->cartWithItem('grocery');
        $this->coupon('GROC20', 'grocery');

        $this->postJson('/api/v1/cart/coupon', ['code' => 'GROC20', 'cart_type' => 'grocery'])
            ->assertOk()
            ->assertJsonPath('data.cart_type', 'grocery');

        $this->assertSame('GROC20', $grocery->fresh()->coupon_code);
        $this->assertNull($food->fresh()->coupon_code);
    }

    public function test_removing_a_coupon_only_clears_the_named_cart(): void
    {
        $food = $this->cartWithItem('food');
        $grocery = $this->cartWithItem('grocery');
        $this->coupon('FOOD20', 'food');
        $this->coupon('GROC20', 'grocery');

        $this->postJson('/api/v1/cart/coupon', ['code' => 'FOOD20', 'cart_type' => 'food'])->assertOk();
        $this->postJson('/api/v1/cart/coupon', ['code' => 'GROC20', 'cart_type' => 'grocery'])->assertOk();

        $this->deleteJson('/api/v1/cart/coupon', ['cart_type' => 'grocery'])->assertOk();

        $this->assertSame('FOOD20', $food->fresh()->coupon_code);
        $this->assertNull($grocery->fresh()->coupon_code);
    }

    public function test_a_coupon_for_the_other_service_is_rejected_on_the_named_cart(): void
    {
        $this->cartWithItem('food');
        $grocery = $this->cartWithItem('grocery');
        $this->coupon('FOOD20', 'food');

        $this->postJson('/api/v1/cart/coupon', ['code' => 'FOOD20', 'cart_type' => 'grocery'])
            ->assertStatus(400)
            ->assertJsonPath('message', 'This coupon is not valid for this service');

        $this->assertNull($grocery->fresh()->coupon_code);
    }

    public function test_an_untargeted_call_is_refused_when_both_carts_hold_items(): void
    {
        $food = $this->cartWithItem('food');
        $grocery = $this->cartWithItem('grocery');
        $this->coupon('FOOD20', 'food');

        $this->postJson('/api/v1/cart/coupon', ['code' => 'FOOD20'])->assertStatus(422);
        $this->deleteJson('/api/v1/cart/coupon')->assertStatus(422);

        $this->assertNull($food->fresh()->coupon_code);
        $this->assertNull($grocery->fresh()->coupon_code);
    }

    public function test_an_untargeted_call_still_works_with_a_single_cart(): void
    {
        $grocery = $this->cartWithItem('grocery');
        $this->coupon('GROC20', 'grocery');

        $this->postJson('/api/v1/cart/coupon', ['code' => 'GROC20'])->assertOk();

        $this->assertSame('GROC20', $grocery->fresh()->coupon_code);
    }

    public function test_the_coupon_list_for_a_cart_shows_only_coupons_valid_for_its_service(): void
    {
        $this->coupon('FOOD20', 'food');
        $this->coupon('GROC20', 'grocery');
        $this->coupon('ALL20', 'all');

        $codes = array_column($this->getJson('/api/v1/coupons?service=grocery')->assertOk()->json('data'), 'code');

        $this->assertEqualsCanonicalizing(['GROC20', 'ALL20'], $codes);
    }

    public function test_an_invalid_cart_type_is_rejected(): void
    {
        $this->cartWithItem('food');

        $this->postJson('/api/v1/cart/coupon', ['code' => 'X', 'cart_type' => 'rides'])->assertStatus(422);
    }
}
