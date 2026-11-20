<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\EmailChangeVerificationNotification;
use App\Services\Mail\MailConfigurationService;
use App\Services\OrderService;
use App\Services\Pricing\PlatformMarkupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Customer-facing consistency of prices, coupons and the profile email change:
 *
 *  - per-item coupon eligibility: a vendor can exclude an item from coupons,
 *    the menu says so, and the cart and the order leave it out of the
 *    discount;
 *  - a marked-up food item's struck "original price" is marked up with it,
 *    so the customer never pays more than the price shown struck through;
 *  - an email change whose code cannot be sent leaves the email unchanged
 *    and still saves the rest of the profile.
 */
class CustomerPricingConsistencyTest extends TestCase
{
    use RefreshDatabase;

    /* ---------------- coupon eligibility ---------------- */

    public function test_excluded_items_are_left_out_of_the_coupon_discount_on_the_cart_and_the_order(): void
    {
        [$vendor] = $this->restaurantVendor();
        $customer = $this->customer();
        $eligible = $this->product($vendor, 200);
        $excluded = $this->product($vendor, 100, ['meta' => ['coupon_eligible' => false, 'is_spicy' => true]]);
        $coupon = $this->coupon(['value' => '10']);

        $this->cartWith($customer, $vendor, [[$eligible, 1], [$excluded, 1]]);

        Sanctum::actingAs($customer, ['*']);
        $this->postJson('/api/v1/cart/coupon', ['code' => $coupon->code, 'cart_type' => 'food'])->assertOk();

        $cart = Cart::where('user_id', $customer->id)->firstOrFail();
        // 10% of the eligible ₹200 only, not of the ₹300 subtotal.
        $this->assertSame('20.00', (string) $cart->discount);
        $this->assertSame($coupon->code, $cart->coupon_code);

        $order = app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
        ]);

        $this->assertSame('20.00', (string) $order->coupon_discount);
        $this->assertSame('20.00', (string) $order->discount_amount);
    }

    public function test_a_cart_made_only_of_excluded_items_cannot_take_a_coupon(): void
    {
        [$vendor] = $this->restaurantVendor();
        $customer = $this->customer();
        $excluded = $this->product($vendor, 300, ['meta' => ['coupon_eligible' => false]]);
        $coupon = $this->coupon(['type' => 'fixed', 'value' => '50']);

        $cart = $this->cartWith($customer, $vendor, [[$excluded, 1]]);

        Sanctum::actingAs($customer, ['*']);
        $this->postJson('/api/v1/cart/coupon', ['code' => $coupon->code, 'cart_type' => 'food'])
            ->assertStatus(400)
            ->assertJsonPath('message', 'The items in your cart are not eligible for coupons');

        // A coupon already on the cart (an older client) is refused at order time too.
        $cart->update(['coupon_code' => $coupon->code]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The items in your cart are not eligible for coupons');

        app(OrderService::class)->createOrder($customer, [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
        ]);
    }

    public function test_items_are_coupon_eligible_unless_explicitly_excluded(): void
    {
        [$vendor] = $this->restaurantVendor();

        $this->assertTrue($this->product($vendor, 100)->isCouponEligible());
        $this->assertTrue($this->product($vendor, 100, ['meta' => ['coupon_eligible' => true]])->isCouponEligible());
        $this->assertTrue($this->product($vendor, 100, ['meta' => ['coupon_eligible' => null]])->isCouponEligible());
        $this->assertFalse($this->product($vendor, 100, ['meta' => ['coupon_eligible' => false]])->isCouponEligible());
        $this->assertFalse($this->product($vendor, 100, ['meta' => ['coupon_eligible' => '0']])->isCouponEligible());
    }

    public function test_a_vendor_can_exclude_an_item_from_coupons_and_the_menu_reports_it(): void
    {
        [$vendor, $restaurant] = $this->restaurantVendor();
        $product = $this->product($vendor, 250, ['meta' => ['is_spicy' => true]]);
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson("/api/v1/vendor/products/{$product->id}", ['coupon_eligible' => false])->assertOk();

        $product->refresh();
        $this->assertFalse($product->isCouponEligible());
        // Other meta keys survive.
        $this->assertTrue($product->meta['is_spicy']);

        $menu = $this->menuProducts($restaurant);
        $this->assertFalse($menu[$product->id]['coupon_eligible']);

        $this->putJson("/api/v1/vendor/products/{$product->id}", ['coupon_eligible' => true])->assertOk();
        $this->assertTrue($product->fresh()->isCouponEligible());

        // Not a boolean: rejected, nothing written.
        $this->putJson("/api/v1/vendor/products/{$product->id}", ['coupon_eligible' => 'sometimes'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('coupon_eligible');
        $this->assertTrue($product->fresh()->isCouponEligible());
    }

    public function test_a_new_item_can_be_created_excluded_from_coupons(): void
    {
        [$vendor, $restaurant] = $this->restaurantVendor();
        $category = Category::create(['name' => 'Mains', 'slug' => 'mains-'.Str::lower(Str::random(5)), 'type' => 'food', 'is_active' => true]);
        Sanctum::actingAs($vendor->user, ['*']);

        $id = $this->postJson('/api/v1/vendor/products', [
            'name' => 'Thali',
            'category_id' => $category->id,
            'vendor_price' => 150,
            'restaurant_id' => $restaurant->id,
            'coupon_eligible' => false,
        ])->assertCreated()->json('data.id');

        $this->assertFalse(Product::findOrFail($id)->isCouponEligible());
    }

    /* ---------------- marked-up original price ---------------- */

    public function test_a_marked_up_food_items_original_price_is_marked_up_for_customers_only(): void
    {
        [$vendor] = $this->restaurantVendor();
        // Vendor price 100 with an original price of 110, sold at 120 (20%).
        $food = $this->product($vendor, 120, [
            'vendor_price' => 100,
            'markup_rate' => '20.00',
            'compare_at_price' => 110,
        ]);

        $customerJson = $food->fresh()->toArray();
        $this->assertSame('120.00', $customerJson['price']);
        $this->assertSame('132.00', $customerJson['compare_at_price']);
        $this->assertGreaterThan((float) $customerJson['price'], (float) $customerJson['compare_at_price']);
        $this->assertArrayNotHasKey('vendor_price', $customerJson);

        // The vendor/admin view keeps the value as entered so forms round-trip.
        $vendorJson = PlatformMarkupService::exposeVendorPricing($food->fresh())->toArray();
        $this->assertSame('110.00', $vendorJson['compare_at_price']);
        $this->assertSame('100.00', $vendorJson['vendor_price']);

        // The value the PHP code reads is unchanged too (vendor scale).
        $this->assertSame('110.00', (string) $food->fresh()->compare_at_price);

        // Client rounding: 99 x 1.2 = 118.80 -> 119.
        $food->update(['compare_at_price' => 99]);
        $this->assertSame('119.00', $food->fresh()->customerCompareAtPrice());
    }

    public function test_grocery_mrp_and_unmarked_items_are_shown_as_entered(): void
    {
        [$vendor] = $this->restaurantVendor();

        $grocery = $this->product($vendor, 95, [
            'type' => 'grocery',
            'vendor_price' => 80,
            'markup_rate' => '20.00',
            'compare_at_price' => 95,
        ]);
        $this->assertSame('95.00', $grocery->fresh()->toArray()['compare_at_price']);

        $legacy = $this->product($vendor, 100, ['compare_at_price' => 130]);
        $this->assertSame('130.00', $legacy->fresh()->toArray()['compare_at_price']);

        $none = $this->product($vendor, 100);
        $this->assertNull($none->fresh()->toArray()['compare_at_price']);
    }

    public function test_the_menu_strike_through_follows_the_customer_scale(): void
    {
        [$vendor, $restaurant] = $this->restaurantVendor();
        $deal = $this->product($vendor, 120, ['vendor_price' => 100, 'markup_rate' => '20.00', 'compare_at_price' => 125]);
        // Original price below the vendor price after markup would be a lie: hidden.
        $noDeal = $this->product($vendor, 120, ['vendor_price' => 100, 'markup_rate' => '20.00', 'compare_at_price' => 100]);

        $menu = $this->menuProducts($restaurant);

        $this->assertEquals(150, $menu[$deal->id]['original_price']); // 125 x 1.2
        $this->assertSame(20, $menu[$deal->id]['discount_percent']);
        $this->assertNull($menu[$noDeal->id]['original_price']);
        $this->assertSame(0, $menu[$noDeal->id]['discount_percent']);
    }

    /* ---------------- profile email change ---------------- */

    public function test_an_email_change_whose_code_cannot_be_sent_keeps_the_old_email_and_saves_the_rest(): void
    {
        $user = User::factory()->create(['user_type' => 'customer', 'is_active' => true, 'email' => 'old@example.com', 'name' => 'Old Name']);
        Sanctum::actingAs($user, ['*']);

        $this->mock(ChannelManager::class, function ($mock) {
            $mock->shouldReceive('send')->andThrow(new RuntimeException('Mail provider not configured'));
        });

        $this->putJson('/api/v1/profile', ['name' => 'New Name', 'email' => 'new@example.com'])
            ->assertOk()
            ->assertJsonPath('data.email_verification_required', false)
            ->assertJsonPath('data.email_delivery_failed', true)
            ->assertJsonPath('data.pending_email', null);

        $user->refresh();
        $this->assertSame('New Name', $user->name);
        $this->assertSame('old@example.com', $user->email);
        $this->assertNull($user->pending_email);
        $this->assertNull($user->pending_email_code);
    }

    public function test_production_without_an_email_provider_does_not_leave_a_code_nobody_receives(): void
    {
        Notification::fake();
        $this->app['env'] = 'production';
        config(['mail.default' => 'log']);
        $user = User::factory()->create(['user_type' => 'customer', 'is_active' => true, 'email' => 'old3@example.com']);
        Sanctum::actingAs($user, ['*']);

        $this->putJson('/api/v1/profile', ['email' => 'new3@example.com'])
            ->assertOk()
            ->assertJsonPath('data.email_verification_required', false)
            ->assertJsonPath('data.email_delivery_failed', true);

        Notification::assertNothingSent();
        $this->assertNull($user->fresh()->pending_email);
        $this->assertSame('old3@example.com', $user->fresh()->email);
    }

    public function test_the_email_change_code_travels_on_the_admin_configured_smtp(): void
    {
        Notification::fake();
        $this->app['env'] = 'production';
        config(['mail.default' => 'log']);

        $usedSmtp = false;
        $this->mock(MailConfigurationService::class, function ($mock) use (&$usedSmtp) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('withSmtpMailer')->once()->andReturnUsing(function (callable $send) use (&$usedSmtp) {
                $usedSmtp = true;

                return $send();
            });
        });

        $user = User::factory()->create(['user_type' => 'customer', 'is_active' => true, 'email' => 'old4@example.com']);
        Sanctum::actingAs($user, ['*']);

        $this->putJson('/api/v1/profile', ['email' => 'new4@example.com'])
            ->assertOk()
            ->assertJsonPath('data.email_verification_required', true)
            ->assertJsonPath('data.email_delivery_failed', false);

        $this->assertTrue($usedSmtp);
        Notification::assertSentOnDemand(EmailChangeVerificationNotification::class);
        $this->assertSame('new4@example.com', $user->fresh()->pending_email);
    }

    public function test_an_email_change_whose_code_is_sent_stays_pending(): void
    {
        Notification::fake();
        $user = User::factory()->create(['user_type' => 'customer', 'is_active' => true, 'email' => 'old2@example.com']);
        Sanctum::actingAs($user, ['*']);

        $this->putJson('/api/v1/profile', ['email' => 'new2@example.com'])
            ->assertOk()
            ->assertJsonPath('data.email_verification_required', true)
            ->assertJsonPath('data.email_delivery_failed', false)
            ->assertJsonPath('data.pending_email', 'new2@example.com');

        $this->assertSame('old2@example.com', $user->fresh()->email);
    }

    /* ---------------- fixtures ---------------- */

    /**
     * @return array{0: Vendor, 1: Restaurant}
     */
    private function restaurantVendor(): array
    {
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $owner->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $vendor = Vendor::create([
            'user_id' => $owner->id,
            'business_name' => 'Coupon Kitchen',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);
        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Coupon Kitchen',
            'slug' => 'coupon-kitchen-'.Str::lower(Str::random(6)),
            'is_active' => true,
        ]);

        return [$vendor, $restaurant];
    }

    private function product(Vendor $vendor, float $price, array $extra = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $vendor->restaurants()->value('id'),
            'category_id' => $this->menuCategory()->id,
            'name' => 'Dish '.Str::random(5),
            'slug' => 'dish-'.Str::lower(Str::random(8)),
            'price' => $price,
            'type' => 'food',
            'tax_rate' => 0,
            'is_active' => true,
            'is_available' => true,
        ], $extra));
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function menuProducts(Restaurant $restaurant): Collection
    {
        return collect($this->getJson("/api/v1/food/restaurants/{$restaurant->id}/menu")->assertOk()->json('data'))
            ->flatMap(fn ($section) => $section['products'])
            ->keyBy('id');
    }

    private function menuCategory(): Category
    {
        return Category::firstOrCreate(
            ['slug' => 'pricing-mains'],
            ['name' => 'Mains', 'type' => 'food', 'is_active' => true]
        );
    }

    private function customer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    private function coupon(array $attributes = []): Coupon
    {
        return Coupon::create(array_merge([
            'code' => strtoupper('C'.Str::random(8)),
            'name' => 'Test coupon',
            'type' => 'percentage',
            'value' => '10',
            'max_discount' => null,
            'min_order_amount' => '0',
            'service' => 'food',
            'is_active' => true,
            'status' => 'active',
        ], $attributes));
    }

    /**
     * @param  list<array{0: Product, 1: int}>  $lines
     */
    private function cartWith(User $customer, Vendor $vendor, array $lines): Cart
    {
        $cart = Cart::create([
            'user_id' => $customer->id,
            'cart_type' => 'food',
            'vendor_id' => $vendor->id,
            'subtotal' => 0,
            'discount' => 0,
            'tax' => 0,
            'delivery_fee' => 0,
            'total' => 0,
            'items_count' => 0,
        ]);

        $subtotal = 0;
        foreach ($lines as [$product, $quantity]) {
            CartItem::create([
                'cart_id' => $cart->id,
                'product_id' => $product->id,
                'unit_price' => $product->price,
                'quantity' => $quantity,
                'line_total' => round((float) $product->price * $quantity, 2),
            ]);
            $subtotal += (float) $product->price * $quantity;
        }

        $cart->update(['subtotal' => $subtotal, 'total' => $subtotal]);

        return $cart;
    }
}
