<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\DeliverySlot;
use App\Models\FeatureFlag;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\SavedPlace;
use App\Models\Store;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * §7.1 AI: cart suggestions (frequently bought together), offer/coupon
 * suggestions, personalised ride suggestions and ride-driven delivery timing.
 */
class AiSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Kolkata';

    /** Home and office coordinates used across the ride tests. */
    private const HOME = [12.9716, 77.5946];

    private const OFFICE = [12.9352, 77.6245];

    private User $customer;

    private Vendor $foodVendor;

    private Restaurant $restaurant;

    private Vendor $groceryVendor;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ai.timezone' => self::TZ]);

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
            'supports_scheduled_delivery' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /* Cart suggestions */
    /* ------------------------------------------------------------------ */

    public function test_cart_suggestions_rank_items_frequently_bought_with_the_cart(): void
    {
        $biryani = $this->food('Chicken Biryani');
        $raita = $this->food('Boondi Raita');
        $coke = $this->food('Coke 300ml');
        $this->food('Paneer Tikka');
        $soldOut = $this->food('Gulab Jamun', ['is_available' => false]);

        $otherRestaurant = Restaurant::create(['vendor_id' => $this->foodVendor->id, 'name' => 'Elsewhere', 'slug' => 'elsewhere-'.Str::random(5), 'is_open' => true]);
        $elsewhere = $this->food('Elsewhere Lassi', ['restaurant_id' => $otherRestaurant->id]);

        $others = User::factory()->count(3)->create();
        foreach ($others as $i => $other) {
            $this->orderOf($other, [$biryani, $raita, $soldOut, $elsewhere]);
            if ($i < 1) {
                $this->orderOf($other, [$biryani, $coke]);
            }
        }

        $this->cartWith('food', [$biryani]);

        $res = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/cart-suggestions?cart_type=food')
            ->assertOk()
            ->assertJsonPath('data.source', 'frequently_bought_together');

        $ids = collect($res->json('data.items'))->pluck('id')->all();
        $this->assertSame($raita->id, $ids[0], 'The strongest co-purchase ranks first');
        $this->assertSame('Often ordered with Chicken Biryani', $res->json('data.items.0.recommendation_reason'));
        $this->assertContains($coke->id, $ids);
        $this->assertNotContains($biryani->id, $ids, 'Items already in the cart are never suggested');
        $this->assertNotContains($soldOut->id, $ids, 'Unavailable items are never suggested');
        $this->assertNotContains($elsewhere->id, $ids, 'A food cart only gets items from its own restaurant');
    }

    public function test_cart_suggestions_top_up_from_the_store_when_there_is_no_history(): void
    {
        $milk = $this->grocery('Toned Milk 1L');
        $bread = $this->grocery('Brown Bread');

        $this->cartWith('grocery', [$milk]);

        $res = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/cart-suggestions?cart_type=grocery')
            ->assertOk()
            ->assertJsonPath('data.source', 'popular');

        $this->assertSame([$bread->id], collect($res->json('data.items'))->pluck('id')->all());
    }

    public function test_cart_suggestions_never_offer_another_vendors_items_when_products_have_no_outlet(): void
    {
        $atta = $this->grocery('Whole Wheat Atta', ['store_id' => null]);
        $ghee = $this->grocery('Cow Ghee', ['store_id' => null]);
        $rival = $this->makeVendor('grocery');
        $rivalOil = $this->grocery('Rival Mustard Oil', ['vendor_id' => $rival->id, 'store_id' => null]);

        foreach (User::factory()->count(2)->create() as $other) {
            $this->orderOf($other, [$atta, $ghee, $rivalOil]);
        }

        $this->cartWith('grocery', [$atta]);

        $ids = collect($this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/cart-suggestions?cart_type=grocery')
            ->assertOk()
            ->json('data.items'))->pluck('id')->all();

        $this->assertContains($ghee->id, $ids);
        $this->assertNotContains($rivalOil->id, $ids, 'A single-vendor cart cannot take another vendor\'s items');
    }

    public function test_cart_suggestions_only_read_the_callers_own_cart(): void
    {
        $biryani = $this->food('Chicken Biryani');
        $this->food('Boondi Raita');
        $this->cartWith('food', [$biryani]);

        $intruder = User::factory()->create(['user_type' => 'customer']);

        $this->actingAs($intruder, 'sanctum')
            ->getJson('/api/v1/ai/cart-suggestions?cart_type=food')
            ->assertOk()
            ->assertJsonPath('data.source', 'empty')
            ->assertJsonCount(0, 'data.items');
    }

    public function test_cart_suggestions_validate_input_require_auth_and_respect_the_flag(): void
    {
        $this->getJson('/api/v1/ai/cart-suggestions?cart_type=food')->assertUnauthorized();

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/cart-suggestions')
            ->assertStatus(422);
        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/cart-suggestions?cart_type=rides')
            ->assertStatus(422);

        $biryani = $this->food('Chicken Biryani');
        $this->food('Boondi Raita');
        $this->cartWith('food', [$biryani]);
        FeatureFlag::create(['key' => 'ai_recommendations_enabled', 'name' => 'AI', 'enabled' => false]);

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/cart-suggestions?cart_type=food')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
    }

    /* ------------------------------------------------------------------ */
    /* Offer suggestions */
    /* ------------------------------------------------------------------ */

    public function test_offer_suggestions_price_the_cart_and_nudge_towards_close_offers(): void
    {
        $biryani = $this->food('Chicken Biryani', ['price' => 300]);
        $this->cartWith('food', [$biryani]);

        $this->coupon('FLAT50', ['value' => 50, 'min_order_amount' => 200, 'service' => 'food']);
        $this->coupon('FEAST100', ['value' => 100, 'min_order_amount' => 400, 'service' => 'food']);
        $this->coupon('FARAWAY', ['value' => 300, 'min_order_amount' => 2000, 'service' => 'food']);
        $this->coupon('GROCERY20', ['value' => 20, 'service' => 'grocery']);
        $this->coupon('PAUSED', ['value' => 80, 'status' => 'paused']);

        $res = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/offers?cart_type=food')
            ->assertOk();

        $offers = collect($res->json('data.offers'))->keyBy('code');
        $this->assertSame(['FLAT50', 'FEAST100'], $offers->keys()->all(), 'Eligible offers rank before nudges; out-of-reach, other-service and paused coupons are dropped');
        $this->assertTrue($offers['FLAT50']['eligible_now']);
        $this->assertSame('Save ₹50 on this order with FLAT50', $offers['FLAT50']['message']);
        $this->assertFalse($offers['FEAST100']['eligible_now']);
        $this->assertSame('100.00', $offers['FEAST100']['amount_to_unlock']);
        $this->assertSame('Add ₹100 more to save ₹100 with FEAST100', $offers['FEAST100']['message']);
    }

    public function test_offer_suggestions_leave_items_excluded_from_coupons_out_of_the_saving(): void
    {
        $biryani = $this->food('Veg Biryani', ['price' => 200]);
        $thali = $this->food('Special Thali', ['price' => 300, 'meta' => ['coupon_eligible' => false]]);
        $this->cartWith('food', [$biryani, $thali]);

        $this->coupon('TENOFF', ['type' => 'percentage', 'value' => 10, 'service' => 'food']);

        $offers = collect($this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/offers?cart_type=food')
            ->assertOk()
            ->json('data.offers'))->keyBy('code');

        // 10% of the eligible ₹200, not of the ₹500 cart.
        $this->assertSame('20.00', $offers['TENOFF']['estimated_saving']);
    }

    public function test_offer_suggestions_skip_every_coupon_when_no_cart_item_is_eligible(): void
    {
        $thali = $this->food('Special Thali', ['price' => 300, 'meta' => ['coupon_eligible' => false]]);
        $this->cartWith('food', [$thali]);
        $this->coupon('FLAT50', ['value' => 50, 'service' => 'food']);

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/offers?cart_type=food')
            ->assertOk()
            ->assertJsonPath('data.offers', []);
    }

    public function test_offer_suggestions_skip_coupons_the_customer_cannot_redeem(): void
    {
        $this->orderOf($this->customer, [$this->food('Masala Dosa')]);

        $this->coupon('WELCOME', ['value' => 75, 'first_order_only' => true]);
        $used = $this->coupon('ONCE', ['value' => 40, 'per_user_limit' => 1]);
        CouponUsage::create(['coupon_id' => $used->id, 'user_id' => $this->customer->id, 'order_id' => Order::first()->id, 'discount_amount' => 40, 'status' => 'used']);
        $this->coupon('OPEN30', ['value' => 30]);

        $codes = collect($this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/offers?service=food')
            ->assertOk()
            ->json('data.offers'))->pluck('code')->all();

        $this->assertSame(['OPEN30'], $codes);

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/offers?service=laundry')
            ->assertStatus(422);
    }

    /* ------------------------------------------------------------------ */
    /* Ride suggestions */
    /* ------------------------------------------------------------------ */

    public function test_ride_suggestions_rank_the_usual_trip_for_this_time_and_name_saved_places(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-16 09:10', self::TZ)); // a Monday morning
        SavedPlace::create(['user_id' => $this->customer->id, 'label' => 'Office', 'address' => 'MG Road', 'latitude' => self::OFFICE[0], 'longitude' => self::OFFICE[1]]);

        foreach ([1, 2, 3, 4] as $daysAgo) {
            $this->ride($this->customer, self::HOME, self::OFFICE, $this->localAt($daysAgo, 9, 5));
        }
        $this->ride($this->customer, self::HOME, [12.9500, 77.5000], $this->localAt(5, 20, 0), 'Mall Road, Bengaluru');
        $this->ride($this->customer, self::HOME, [12.9100, 77.6800], $this->localAt(6, 9, 0), 'Lost Street', Ride::STATUS_CANCELLED);
        $this->ride(User::factory()->create(), self::HOME, [13.0500, 77.7000], $this->localAt(1, 9, 0), 'Someone Else Lane');

        $res = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/ride-suggestions?latitude='.self::HOME[0].'&longitude='.self::HOME[1])
            ->assertOk();

        $suggestions = $res->json('data.suggestions');
        $this->assertSame('Office', $suggestions[0]['label']);
        $this->assertSame('usual_time', $suggestions[0]['type']);
        $this->assertSame(4, $suggestions[0]['ride_count']);
        $this->assertSame('You usually ride here around 9 AM', $suggestions[0]['reason']);
        $this->assertEqualsWithDelta(self::OFFICE[0], $suggestions[0]['latitude'], 0.0001);

        $addresses = collect($suggestions)->pluck('address')->all();
        $this->assertContains('Mall Road, Bengaluru', $addresses);
        $this->assertNotContains('Lost Street', $addresses, 'Cancelled rides are not learnt from');
        $this->assertNotContains('Someone Else Lane', $addresses, 'Only the customer\'s own rides are used');
    }

    public function test_ride_suggestions_offer_the_way_back_and_never_the_current_spot(): void
    {
        $this->getJson('/api/v1/ai/ride-suggestions')->assertUnauthorized();

        Carbon::setTestNow(Carbon::parse('2026-11-16 18:00', self::TZ));
        $this->ride($this->customer, self::HOME, self::OFFICE, now()->subHours(8), 'Office Park');
        $this->ride($this->customer, self::HOME, self::OFFICE, $this->localAt(1, 10, 0), 'Office Park');

        $suggestions = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/ride-suggestions?latitude='.self::OFFICE[0].'&longitude='.self::OFFICE[1])
            ->assertOk()
            ->json('data.suggestions');

        $this->assertSame([], collect($suggestions)->where('address', 'Office Park')->all(), 'The place the customer is standing at is not suggested');

        // A ride that ended recently near the customer offers the trip back.
        $this->ride($this->customer, self::HOME, self::OFFICE, now()->subHour(), 'Office Park', Ride::STATUS_COMPLETED, 'Home Lane');
        $suggestions = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/ride-suggestions?latitude='.self::OFFICE[0].'&longitude='.self::OFFICE[1])
            ->assertOk()
            ->json('data.suggestions');

        $this->assertSame('return_trip', $suggestions[0]['type']);
        $this->assertSame('Home Lane', $suggestions[0]['address']);

        $this->actingAs($this->customer, 'sanctum')->getJson('/api/v1/ai/ride-suggestions?latitude=91&longitude=0')->assertStatus(422);
    }

    /* ------------------------------------------------------------------ */
    /* Cross-vertical: ride habits -> delivery timing */
    /* ------------------------------------------------------------------ */

    public function test_delivery_timing_follows_ride_habits_and_picks_a_matching_slot(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-16 13:00', self::TZ));
        $this->home();
        foreach ([1, 2, 3] as $daysAgo) {
            $this->ride($this->customer, self::HOME, self::OFFICE, $this->localAt($daysAgo, 9, 0));
            $this->ride($this->customer, self::OFFICE, self::HOME, $this->localAt($daysAgo, 18, 30), 'Home', Ride::STATUS_COMPLETED, 'Office', $this->localAt($daysAgo, 19, 5));
        }

        $tomorrow = Carbon::now(self::TZ)->addDay()->format('Y-m-d');
        $this->slot($tomorrow, '10:00:00', '12:00:00');
        $evening = $this->slot($tomorrow, '19:00:00', '21:00:00');

        $timing = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/delivery-timing?store_id='.$this->store->id)
            ->assertOk()
            ->json('data.timing');

        $this->assertSame(19, $timing['returns_home_hour']);
        $this->assertSame(9, $timing['leaves_home_hour']);
        $this->assertTrue($timing['away_now']);
        $this->assertSame('19:00', $timing['preferred_window']['start']);
        $this->assertSame($evening->id, $timing['recommended_slot']['id']);
        $this->assertStringContainsString('back home around 7 PM', $timing['message']);

        // The same habits surface as a proactive card on the home screen.
        $types = collect($this->actingAs($this->customer, 'sanctum')->getJson('/api/v1/ai/suggestions')->assertOk()->json('data'))->pluck('type');
        $this->assertContains('delivery_timing', $types);
    }

    public function test_delivery_timing_is_null_without_a_ride_habit_and_rejects_unknown_stores(): void
    {
        $this->home();
        $this->ride($this->customer, self::OFFICE, self::HOME, now()->subDay());

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/delivery-timing')
            ->assertOk()
            ->assertJsonPath('data.timing', null);

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/delivery-timing?store_id=999999')
            ->assertStatus(422);
    }

    public function test_food_recommendations_frame_meals_around_getting_home(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-16 18:15', self::TZ));
        $this->home();
        foreach ([1, 2] as $daysAgo) {
            $this->ride($this->customer, self::OFFICE, self::HOME, $this->localAt($daysAgo, 18, 30), 'Home', Ride::STATUS_COMPLETED, 'Office', $this->localAt($daysAgo, 19, 0));
        }
        $this->food('Paneer Butter Masala');

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk()
            ->assertJsonPath('data.items.0.recommendation_reason', 'Arrives as you get home');
    }

    public function test_proactive_suggestions_include_ride_and_offer_cards(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-16 18:00', self::TZ));
        foreach ([1, 2, 3] as $daysAgo) {
            $this->ride($this->customer, self::OFFICE, [12.9500, 77.5000], $this->localAt($daysAgo, 18, 10), 'Gym, Indiranagar');
        }
        $this->coupon('TRYME', ['value' => 60, 'service' => 'grocery']);

        $cards = collect($this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/suggestions?latitude='.self::OFFICE[0].'&longitude='.self::OFFICE[1])
            ->assertOk()
            ->json('data'))->keyBy('type');

        $this->assertSame('book_ride', $cards['ride_suggestion']['action']['type']);
        $this->assertSame('Gym, Indiranagar', $cards['ride_suggestion']['action']['destination']['address']);
        $this->assertSame('TRYME', $cards['offer']['code']);
        $this->assertSame('grocery', $cards['offer']['action']['vertical']);
    }

    /* ------------------------------------------------------------------ */
    /* Fixtures */
    /* ------------------------------------------------------------------ */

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

    private function food(string $name, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $this->foodVendor->id,
            'restaurant_id' => $this->restaurant->id,
            'type' => 'food',
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(5),
            'price' => 150,
            'is_active' => true,
            'is_available' => true,
        ], $overrides));
    }

    private function grocery(string $name, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $this->groceryVendor->id,
            'store_id' => $this->store->id,
            'type' => 'grocery',
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(5),
            'price' => 60,
            'is_active' => true,
            'is_available' => true,
        ], $overrides));
    }

    /**
     * @param  list<Product>  $products
     */
    private function orderOf(User $user, array $products): Order
    {
        $first = $products[0];
        $subtotal = collect($products)->sum('price');
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'vendor_id' => $first->vendor_id,
            'restaurant_id' => $first->restaurant_id,
            'store_id' => $first->store_id,
            'order_type' => $first->type,
            'status' => 'DELIVERED',
            'payment_status' => 'PAID',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => $subtotal,
            'total_amount' => $subtotal,
        ]);

        foreach ($products as $product) {
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'unit_price' => $product->price,
                'price_snapshot' => $product->price,
                'quantity' => 1,
                'line_total' => $product->price,
            ]);
        }

        return $order;
    }

    /**
     * @param  list<Product>  $products
     */
    private function cartWith(string $type, array $products): Cart
    {
        $subtotal = collect($products)->sum('price');
        $cart = Cart::create([
            'user_id' => $this->customer->id,
            'cart_type' => $type,
            'vendor_id' => $products[0]->vendor_id,
            'subtotal' => $subtotal,
            'total' => $subtotal,
            'items_count' => count($products),
        ]);

        foreach ($products as $product) {
            CartItem::create([
                'cart_id' => $cart->id,
                'product_id' => $product->id,
                'unit_price' => $product->price,
                'quantity' => 1,
                'line_total' => $product->price,
            ]);
        }

        return $cart;
    }

    private function coupon(string $code, array $overrides = []): Coupon
    {
        return Coupon::create(array_merge([
            'code' => $code,
            'name' => $code,
            'type' => 'fixed',
            'value' => 50,
            'min_order_amount' => 0,
            'service' => null,
            'per_user_limit' => 5,
            'is_active' => true,
            'status' => 'active',
            'expires_at' => now()->addMonth(),
        ], $overrides));
    }

    /**
     * @param  array{0: float, 1: float}  $from
     * @param  array{0: float, 1: float}  $to
     */
    private function ride(
        User $user,
        array $from,
        array $to,
        Carbon $startedAt,
        string $destination = 'Office',
        string $status = Ride::STATUS_COMPLETED,
        string $pickup = 'Home',
        ?Carbon $completedAt = null,
    ): Ride {
        $vehicleType = VehicleType::first() ?? VehicleType::factory()->create();

        // Timestamps are stored in UTC, like the app does.
        $startedAt = $startedAt->copy()->utc();
        $completedAt = $completedAt?->copy()->utc();

        $ride = Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => $status,
            'pickup_address' => $pickup,
            'pickup_latitude' => $from[0],
            'pickup_longitude' => $from[1],
            'destination_address' => $destination,
            'destination_latitude' => $to[0],
            'destination_longitude' => $to[1],
            'estimated_fare' => 120,
            'duration_min' => 25,
            'trip_started_at' => $startedAt,
            'trip_completed_at' => $completedAt ?? $startedAt->copy()->addMinutes(25),
        ]);
        $ride->forceFill(['created_at' => $startedAt->copy()->subMinutes(5)])->save();

        return $ride;
    }

    /**
     * A local (Asia/Kolkata) wall-clock time some days before the test clock.
     */
    private function localAt(int $daysAgo, int $hour, int $minute): Carbon
    {
        return Carbon::now(self::TZ)->subDays($daysAgo)->setTime($hour, $minute);
    }

    private function home(): Address
    {
        return Address::create([
            'user_id' => $this->customer->id,
            'label' => 'Home',
            'contact_name' => 'Test User',
            'contact_phone' => '9000003007',
            'address_line_1' => '12 MG Road',
            'city' => 'Bengaluru',
            'state' => 'KA',
            'postal_code' => '560001',
            'country' => 'IN',
            'latitude' => self::HOME[0],
            'longitude' => self::HOME[1],
            'is_default' => true,
        ]);
    }

    private function slot(string $date, string $start, string $end): DeliverySlot
    {
        return DeliverySlot::create([
            'vendor_id' => $this->groceryVendor->id,
            'store_id' => $this->store->id,
            'slot_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'slot_timezone' => self::TZ,
            'max_orders' => 10,
            'booked_orders' => 0,
            'lead_time_min' => 0,
            'is_active' => true,
        ]);
    }
}
