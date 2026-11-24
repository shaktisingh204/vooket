<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AiRecommendationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * §7.1 cross-vertical: the customer's grocery purchase cycle shapes food
 * suggestions. Staples due for a restock boost ready-made / quick meals;
 * a recent big grocery shop damps cook-at-home dishes.
 */
class AiGroceryCycleFoodSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private Vendor $foodVendor;

    private Restaurant $restaurant;

    private Vendor $groceryVendor;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        // 13:00 IST: lunch, so the time-of-day rail keeps the lunch dishes
        // these grocery-cycle signals rank.
        Carbon::setTestNow(Carbon::parse('2026-11-18 13:00', 'Asia/Kolkata'));

        $this->customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $this->foodVendor = $this->makeVendor('restaurant');
        $this->restaurant = Restaurant::create([
            'vendor_id' => $this->foodVendor->id,
            'name' => 'Spice Villa',
            'slug' => 'spice-villa-'.Str::random(5),
            'is_open' => true,
        ]);
        $this->groceryVendor = $this->makeVendor('grocery');
        $this->store = Store::create([
            'vendor_id' => $this->groceryVendor->id,
            'name' => 'Fresh Mart',
            'slug' => 'fresh-mart-'.Str::random(5),
            'is_open' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function makeVendor(string $type): Vendor
    {
        return Vendor::create([
            'user_id' => User::factory()->create()->id,
            'business_name' => ucfirst($type).' Co '.Str::random(4),
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => $type,
            'status' => 'approved',
            'is_active' => true,
        ]);
    }

    private function product(string $type, string $name): Product
    {
        return Product::create([
            'vendor_id' => $type === 'food' ? $this->foodVendor->id : $this->groceryVendor->id,
            'restaurant_id' => $type === 'food' ? $this->restaurant->id : null,
            'store_id' => $type === 'grocery' ? $this->store->id : null,
            'type' => $type,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(5),
            'price' => 150,
            'is_active' => true,
            'is_available' => true,
        ]);
    }

    private function buy(Product $product, int $daysAgo, int $quantity = 1): void
    {
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $this->customer->id,
            'vendor_id' => $product->vendor_id,
            'restaurant_id' => $product->restaurant_id,
            'store_id' => $product->store_id,
            'order_type' => $product->type,
            'status' => 'DELIVERED',
            'payment_status' => 'PAID',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => $product->price * $quantity,
            'total_amount' => $product->price * $quantity,
        ]);
        $order->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => $product->price,
            'price_snapshot' => $product->price,
            'quantity' => $quantity,
            'line_total' => $product->price * $quantity,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function foodPicks(): array
    {
        return $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk()
            ->json('data');
    }

    public function test_staples_due_for_restock_boost_ready_made_meals_built_on_them(): void
    {
        $dal = $this->product('grocery', 'Toor Dal 1kg');
        foreach ([40, 30, 20] as $days) {
            $this->buy($dal, $days);
        }
        $dalBowl = $this->product('food', 'Dal Khichdi Bowl');
        $this->product('food', 'Margherita Pizza');
        $this->product('food', 'Chocolate Brownie');

        $data = $this->foodPicks();

        $this->assertSame('running_low', $data['grocery_cycle']);
        $this->assertSame('Running low on groceries? Quick meals for now', $data['reason']);
        $this->assertSame($dalBowl->id, $data['items'][0]['id']);
        $this->assertSame('Low on dal at home? Get it ready-made', $data['items'][0]['recommendation_reason']);
    }

    public function test_a_recent_big_grocery_shop_damps_cook_at_home_dishes(): void
    {
        $thali = $this->product('food', 'Dal Thali');
        $pizza = $this->product('food', 'Paneer Biryani');
        foreach ([30, 25, 20] as $days) {
            $this->buy($thali, $days);
        }
        foreach ([28, 22] as $days) {
            $this->buy($pizza, $days);
        }

        $before = $this->foodPicks();
        $this->assertSame('neutral', $before['grocery_cycle']);
        $this->assertSame($thali->id, $before['items'][0]['id']);

        $this->buy($this->product('grocery', 'Aashirvaad Atta 5kg'), 2, 12);

        $after = $this->foodPicks();
        $this->assertSame('stocked_up', $after['grocery_cycle']);
        $this->assertSame($pizza->id, $after['items'][0]['id']);
        $this->assertSame($thali->id, $after['items'][1]['id']);
    }

    public function test_a_normal_sized_weekly_shop_is_not_treated_as_stocking_up(): void
    {
        $atta = $this->product('grocery', 'Aashirvaad Atta 5kg');
        foreach ([35, 28, 21, 14] as $days) {
            $this->buy($atta, $days, 12);
        }
        $this->buy($atta, 3, 12);

        $signal = app(AiRecommendationService::class)->groceryCycleSignal($this->customer);

        $this->assertNotSame('stocked_up', $signal['state']);
        $this->assertSame(12, $signal['recent_units']);
    }
}
