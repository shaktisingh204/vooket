<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantOpenSubscription;
use App\Models\Review;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Services\Food\RestaurantInsightsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RestaurantListingInsightsTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Kolkata';

    private const LAT = 21.4942;

    private const LNG = 86.9317;

    private Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        config(['delivery_slots.timezone' => self::TZ]);

        $this->zone = Zone::create([
            'name' => 'Balasore',
            'code' => 'BAL-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            'center_latitude' => self::LAT,
            'center_longitude' => self::LNG,
            'radius_km' => 20,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function at(string $localDateTime): void
    {
        $this->travelTo(Carbon::parse($localDateTime, self::TZ));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeRestaurant(array $overrides = []): Restaurant
    {
        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor', 'is_active' => true])->id,
            'business_name' => 'WarmOven',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'zone_id' => $this->zone->id,
        ]);

        return Restaurant::create(array_merge([
            'vendor_id' => $vendor->id,
            'name' => 'WarmOven Cake & Desserts',
            'slug' => 'warmoven-'.Str::random(6),
            'address' => 'Plot 12, Station Road, Soro, Balasore, Odisha 756045',
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'is_open' => true,
            'is_veg' => true,
            'avg_prep_time_min' => 20,
            'cover_image' => 'https://cdn.example.com/cover.jpg',
            'opening_hours' => array_map(fn (int $day) => ['day' => $day, 'open' => '16:30', 'close' => '23:00', 'closed' => false], range(0, 6)),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeDish(Restaurant $restaurant, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $restaurant->vendor_id,
            'restaurant_id' => $restaurant->id,
            'category_id' => Category::firstOrCreate(['slug' => 'desserts'], ['name' => 'Desserts', 'type' => 'food', 'is_active' => true])->id,
            'name' => 'Dish '.Str::random(4),
            'slug' => 'dish-'.Str::random(8),
            'sku' => 'SKU_'.Str::random(8),
            'price' => 200,
            'type' => 'food',
            'is_active' => true,
            'is_available' => true,
        ], $overrides));
    }

    private function deliveredOrder(Restaurant $restaurant, User $customer, int $prepMinutes = 15, ?Product $dish = null, int $quantity = 1): Order
    {
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $restaurant->vendor_id,
            'restaurant_id' => $restaurant->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'total_amount' => 200,
            'confirmed_at' => now()->subDay(),
            'ready_at' => now()->subDay()->addMinutes($prepMinutes),
            'delivered_at' => now()->subDay()->addHour(),
        ]);

        if ($dish) {
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $dish->id,
                'product_name' => $dish->name,
                'unit_price' => 200,
                'price_snapshot' => 200,
                'quantity' => $quantity,
                'line_total' => 200 * $quantity,
            ]);
        }

        return $order;
    }

    private function review(Restaurant $restaurant, int $rating, string $status): Review
    {
        static $order = 0;

        return Review::create([
            'user_id' => User::factory()->create(['user_type' => 'customer'])->id,
            'reviewable_type' => Restaurant::class,
            'reviewable_id' => $restaurant->id,
            'order_id' => ++$order,
            'rating' => $rating,
            'comment' => 'Review '.$order,
            'status' => $status,
        ]);
    }

    public function test_header_rating_ignores_stored_figures_when_no_review_is_visible(): void
    {
        $this->at('2026-11-19 20:00');
        // A seeded or edited rating with no readable review: the header must
        // not claim "4.7 By 170" while the review list says "No reviews yet".
        $restaurant = $this->makeRestaurant(['rating' => 4.7, 'rating_count' => 170]);
        $this->review($restaurant, 2, 'hidden');
        $this->review($restaurant, 5, 'pending');

        $this->detail($restaurant)
            ->assertJsonPath('data.rating_count', 0)
            ->assertJsonPath('data.rating_count_label', null);
        $this->assertEquals(0, $this->detail($restaurant)->json('data.rating'));

        $this->review($restaurant, 4, 'approved');
        $this->detail($restaurant)
            ->assertJsonPath('data.rating_count', 1)
            ->assertJsonPath('data.rating_count_label', 'By 1');
        $this->assertEquals(4.0, $this->detail($restaurant)->json('data.rating'));
    }

    private function detail(Restaurant $restaurant)
    {
        return $this->getJson("/api/v1/food/restaurants/{$restaurant->id}?latitude=".self::LAT.'&longitude='.self::LNG)->assertOk();
    }

    public function test_closed_restaurant_reports_when_it_opens_next(): void
    {
        $restaurant = $this->makeRestaurant();

        $this->at('2026-11-19 10:00');
        $this->detail($restaurant)
            ->assertJsonPath('data.is_open_now', false)
            ->assertJsonPath('data.delivering', false)
            ->assertJsonPath('data.opens_at_label', 'Opens at 4:30 PM')
            ->assertJsonPath('data.closes_in_minutes', null)
            ->assertJsonPath('data.closing_soon', false);

        $this->at('2026-11-19 23:30');
        $this->detail($restaurant)->assertJsonPath('data.opens_at_label', 'Opens at 4:30 PM, tomorrow');

        // Closed on Friday and Saturday: Thursday night opens next on Sunday.
        $restaurant->update(['opening_hours' => array_map(fn (int $day) => in_array($day, [5, 6], true)
            ? ['day' => $day, 'closed' => true]
            : ['day' => $day, 'open' => '16:30', 'close' => '23:00', 'closed' => false], range(0, 6))]);
        $this->detail($restaurant)->assertJsonPath('data.opens_at_label', 'Opens on Sunday at 4:30 PM');
    }

    public function test_open_restaurant_reports_closing_soon_only_near_closing(): void
    {
        $restaurant = $this->makeRestaurant();

        $this->at('2026-11-19 20:00');
        $this->detail($restaurant)
            ->assertJsonPath('data.is_open_now', true)
            ->assertJsonPath('data.delivering', true)
            ->assertJsonPath('data.opens_at_label', null)
            ->assertJsonPath('data.closes_in_minutes', null)
            ->assertJsonPath('data.closing_soon', false);

        $this->at('2026-11-19 22:10');
        $this->detail($restaurant)
            ->assertJsonPath('data.closes_in_minutes', 50)
            ->assertJsonPath('data.closing_soon', false);

        $this->at('2026-11-19 22:35');
        $this->detail($restaurant)
            ->assertJsonPath('data.closes_in_minutes', 25)
            ->assertJsonPath('data.closing_soon', true);
    }

    public function test_vendor_switched_off_restaurant_is_closed_inside_its_hours(): void
    {
        $restaurant = $this->makeRestaurant(['is_open' => false]);

        $this->at('2026-11-19 20:00');
        $this->detail($restaurant)
            ->assertJsonPath('data.is_open_now', false)
            ->assertJsonPath('data.delivering', false)
            ->assertJsonPath('data.opens_at_label', 'Opens at 4:30 PM, tomorrow');
    }

    public function test_listing_carries_offers_rating_locality_and_photos(): void
    {
        $this->at('2026-11-19 20:00');
        $restaurant = $this->makeRestaurant(['rating' => 4.3, 'rating_count' => 450]);
        $this->review($restaurant, 5, 'approved');
        $this->review($restaurant, 4, 'published');
        $this->review($restaurant, 1, 'hidden');
        $this->makeDish($restaurant, ['name' => 'Chocolate Truffle Sundae', 'image' => 'https://cdn.example.com/sundae.jpg', 'is_featured' => true]);
        $this->makeDish($restaurant, ['name' => 'No photo dish']);
        $other = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor'])->id,
            'business_name' => 'Other', 'owner_name' => 'O', 'phone' => '9811111111',
            'vendor_type' => 'restaurant', 'status' => 'approved', 'is_active' => true,
        ]);

        $coupon = fn (array $attributes) => Coupon::create(array_merge([
            'code' => Str::upper(Str::random(8)),
            'name' => 'Offer',
            'type' => 'fixed',
            'value' => 50,
            'min_order_amount' => 0,
            'service' => 'food',
            'is_active' => true,
            'status' => 'active',
        ], $attributes));

        $coupon(['code' => 'FLAT150', 'value' => 150, 'min_order_amount' => 349, 'vendor_id' => $restaurant->vendor_id]);
        $coupon(['code' => 'PCT30', 'type' => 'percentage', 'value' => 30, 'max_discount' => 75, 'min_order_amount' => 199, 'service' => 'all']);
        $coupon(['code' => 'OTHERVENDOR', 'value' => 300, 'vendor_id' => $other->id]);
        $coupon(['code' => 'EXPIRED', 'value' => 400, 'expires_at' => now()->subDay()]);
        $coupon(['code' => 'GROCERY', 'value' => 400, 'service' => 'grocery']);
        $coupon(['code' => 'PAUSED', 'value' => 400, 'status' => 'paused']);
        // Valid only in the morning, on another weekday, or for one category: not
        // a restaurant offer at 8 PM today.
        $coupon(['code' => 'MORNING', 'value' => 400, 'time_start' => '05:00:00', 'time_end' => '08:00:00']);
        $coupon(['code' => 'OTHERDAY', 'value' => 400, 'day_of_week' => (string) ((now()->dayOfWeek + 1) % 7)]);
        $coupon(['code' => 'CATONLY', 'value' => 400, 'category_ids' => '999']);

        $row = $this->getJson('/api/v1/food/restaurants?latitude='.self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->json('data.data.0');

        $this->assertSame($restaurant->id, $row['id']);
        $this->assertTrue($row['is_open_now']);
        $this->assertTrue($row['delivering']);
        $this->assertTrue($row['is_pure_veg']);
        $this->assertSame('Soro', $row['locality']);
        // Only the reviews customers can read count; the stored 4.3 / 450 never shows.
        $this->assertEquals(4.5, $row['rating']);
        $this->assertSame(2, $row['rating_count']);
        $this->assertSame('By 2', $row['rating_count_label']);
        $this->assertSame('Flat ₹150 OFF above ₹349', $row['best_offer_label']);
        $this->assertSame(2, $row['offers_count']);
        $this->assertSame(['FLAT150', 'PCT30'], array_column($row['offers'], 'code'));
        $this->assertSame('30% OFF up to ₹75 above ₹199', $row['offers'][1]['title']);
        $this->assertSame(['https://cdn.example.com/cover.jpg', 'https://cdn.example.com/sundae.jpg'], $row['photos']);
        $this->assertSame('Chocolate Truffle Sundae', $row['photo_items'][1]['caption']);

        // A featured dish without sales is not labelled a bestseller.
        $sundae = collect($this->detail($restaurant)->json('data.products'))->firstWhere('name', 'Chocolate Truffle Sundae');
        $this->assertFalse($sundae['is_bestseller']);
        $this->assertArrayHasKey('distance_km', $row);
        $this->assertArrayHasKey('eta_min', $row);
        $this->assertArrayHasKey('eta_max', $row);
        $this->assertTrue($row['supports_scheduling']);
        $this->assertSame([], $row['feature_chips']);
        // Slots are only part of the detail payload.
        $this->assertArrayNotHasKey('schedule_slots', $row);
    }

    public function test_feature_chips_and_dish_badges_follow_order_history(): void
    {
        $this->at('2026-11-19 20:00');
        $restaurant = $this->makeRestaurant();
        $sundae = $this->makeDish($restaurant, ['name' => 'Sundae', 'price' => 139.5, 'compare_at_price' => 279, 'meta' => ['is_spicy' => false]]);
        $momos = $this->makeDish($restaurant, ['name' => 'Momos', 'meta' => ['spice_level' => 'hot']]);
        $plain = $this->makeDish($restaurant, ['name' => 'Plain', 'meta' => ['coupon_eligible' => false]]);

        // Five customers, two of whom came back; prep 15 min against a 20 min promise.
        $customers = User::factory()->count(5)->create(['user_type' => 'customer']);
        foreach ($customers as $index => $customer) {
            $this->deliveredOrder($restaurant, $customer, 15, $momos, 4);
            if ($index < 2) {
                $this->deliveredOrder($restaurant, $customer, 15, $momos, 1);
            }
        }
        $this->deliveredOrder($restaurant, $customers[0], 15, $sundae);
        $this->deliveredOrder($restaurant, $customers[0], 15, $sundae);

        $detail = $this->detail($restaurant)
            ->assertJsonPath('data.feature_chips', [RestaurantInsightsService::CHIP_ON_TIME, RestaurantInsightsService::CHIP_FREQUENTLY_REORDERED]);

        $products = collect($detail->json('data.products'))->keyBy('name');
        $this->assertTrue($products['Momos']['is_highly_reordered']);
        $this->assertEquals(0.4, $products['Momos']['reorder_ratio']);
        $this->assertTrue($products['Momos']['is_bestseller']);
        $this->assertTrue($products['Momos']['is_spicy']);
        $this->assertTrue($products['Momos']['coupon_eligible']);
        $this->assertNull($products['Momos']['original_price']);

        // One repeat customer is not enough data for the badge, nor for bestseller.
        $this->assertFalse($products['Sundae']['is_highly_reordered']);
        $this->assertEquals(1.0, $products['Sundae']['reorder_ratio']);
        $this->assertFalse($products['Sundae']['is_bestseller']);
        $this->assertFalse($products['Sundae']['is_spicy']);
        $this->assertEquals(279, $products['Sundae']['original_price']);
        $this->assertSame(50, $products['Sundae']['discount_percent']);
        // Dishes are coupon-eligible unless the vendor excluded them; the
        // flag is the one CouponService honours at checkout.
        $this->assertTrue($products['Sundae']['coupon_eligible']);

        $this->assertFalse($products['Plain']['coupon_eligible']);
        $this->assertSame(0, $products['Plain']['discount_percent']);

        // The menu endpoint carries the same dish fields.
        $menu = collect($this->getJson("/api/v1/food/restaurants/{$restaurant->id}/menu")->assertOk()->json('data'))
            ->flatMap(fn ($section) => $section['products'])
            ->keyBy('name');
        $this->assertTrue($menu['Momos']['is_highly_reordered']);
        $this->assertSame(50, $menu['Sundae']['discount_percent']);
    }

    public function test_dishes_most_customers_reorder_get_the_highly_reordered_label(): void
    {
        $this->at('2026-11-19 20:00');
        $restaurant = $this->makeRestaurant();
        $rasagola = $this->makeDish($restaurant, ['name' => 'Rasagola']);
        $lassi = $this->makeDish($restaurant, ['name' => 'Lassi']);

        // Ten customers, two of whom ordered Rasagola again: below the 25%
        // repeat ratio, but the restaurant's most re-ordered dish.
        $customers = User::factory()->count(10)->create(['user_type' => 'customer']);
        foreach ($customers as $index => $customer) {
            $this->deliveredOrder($restaurant, $customer, 15, $rasagola);
            $this->deliveredOrder($restaurant, $customer, 15, $lassi);
            if ($index < 2) {
                $this->deliveredOrder($restaurant, $customer, 15, $rasagola);
            }
        }

        $products = collect($this->detail($restaurant)->json('data.products'))->keyBy('name');

        $this->assertTrue($products['Rasagola']['is_highly_reordered']);
        $this->assertSame('Highly reordered', $products['Rasagola']['reorder_label']);
        $this->assertSame(2, $products['Rasagola']['repeat_customers']);

        $this->assertFalse($products['Lassi']['is_highly_reordered']);
        $this->assertNull($products['Lassi']['reorder_label']);
        $this->assertSame(0, $products['Lassi']['repeat_customers']);
    }

    public function test_slow_kitchen_with_one_off_customers_gets_no_chips(): void
    {
        $this->at('2026-11-19 20:00');
        $restaurant = $this->makeRestaurant();

        foreach (User::factory()->count(6)->create(['user_type' => 'customer']) as $customer) {
            $this->deliveredOrder($restaurant, $customer, 35);
        }

        $this->detail($restaurant)->assertJsonPath('data.feature_chips', []);
    }

    public function test_detail_carries_schedule_slots_and_notify_subscription(): void
    {
        $this->at('2026-11-19 10:00');
        $restaurant = $this->makeRestaurant();

        $this->detail($restaurant)
            ->assertJsonPath('data.notify_subscribed', false)
            ->assertJsonPath('data.schedule_slots.0.label', 'Today, 5:30 PM');

        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        RestaurantOpenSubscription::create(['user_id' => $customer->id, 'restaurant_id' => $restaurant->id]);
        Sanctum::actingAs($customer, ['*']);

        $this->detail($restaurant)->assertJsonPath('data.notify_subscribed', true);
    }

    public function test_rating_count_label_buckets(): void
    {
        $this->assertNull(RestaurantInsightsService::ratingCountLabel(0));
        $this->assertSame('By 7', RestaurantInsightsService::ratingCountLabel(7));
        $this->assertSame('By 40+', RestaurantInsightsService::ratingCountLabel(47));
        $this->assertSame('By 100+', RestaurantInsightsService::ratingCountLabel(180));
        $this->assertSame('By 6K+', RestaurantInsightsService::ratingCountLabel(6234));
    }
}
