<?php

namespace Tests\Feature;

use App\Models\FavouriteRestaurant;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Recommended for you" on the Food home: a ranked grid of up to nine
 * serviceable restaurants, personalised for a signed-in customer and topped
 * up with popular / time-of-day / near kitchens for everyone.
 */
class FoodRestaurantSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 21.4942;

    private const LNG = 86.9317;

    private Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        // 13:00 in Kolkata: lunch, inside the default 09:00–22:00 hours.
        Carbon::setTestNow(Carbon::parse('2026-11-25 13:00:00', 'Asia/Kolkata'));

        $this->zone = Zone::create([
            'name' => 'Suggestion Zone',
            'code' => 'SUG-'.Str::upper(Str::random(6)),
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

    public function test_guests_get_up_to_nine_serviceable_restaurants_ranked_by_popularity_and_meal(): void
    {
        $plain = collect(range(1, 8))->map(fn (int $i) => $this->restaurant("Kitchen {$i}"));
        $popular = $this->restaurant('Popular Kitchen');
        $lunch = $this->restaurant('Lunch Kitchen');
        $outOfZone = $this->restaurant('Far Kitchen', zone: false);

        $someone = User::factory()->create(['user_type' => 'customer']);
        foreach (range(1, 6) as $i) {
            $this->order($someone, $popular);
        }
        $this->order($someone, $outOfZone);
        foreach (range(1, 3) as $i) {
            $this->dish($lunch, ['lunch']);
        }

        $rows = $this->recommended();

        $this->assertCount(9, $rows);
        $this->assertNotContains($outOfZone->id, array_column($rows, 'id'));
        $this->assertSame($popular->id, $rows[0]['id']);
        $this->assertSame('Popular near you', $rows[0]['suggestion_reason']);
        $this->assertSame($lunch->id, $rows[1]['id']);
        $this->assertSame('Great for lunch', $rows[1]['suggestion_reason']);
        $this->assertContains($rows[2]['id'], $plain->pluck('id')->all());
        // The card fields the grid renders travel with every suggestion.
        $this->assertArrayHasKey('free_delivery_above', $rows[0]);
        $this->assertArrayHasKey('delivery_eta', $rows[0]);
        $this->assertArrayHasKey('rating', $rows[0]);
    }

    public function test_signed_in_customer_sees_history_favourites_and_cuisine_affinity_first(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $popular = $this->restaurant('Popular Kitchen');
        $ordered = $this->restaurant('Odia Rasoi', 'Odia, Thali');
        $favourite = $this->restaurant('Tandoor House', 'North Indian');
        $sameCuisine = $this->restaurant('Biryani Point', 'Biryani, Mughlai');
        $otherCuisine = $this->restaurant('Wok Express', 'Chinese');
        $cancelledOnly = $this->restaurant('Cancelled Kitchen', 'Continental');

        // The cuisine the customer keeps ordering lives in another zone.
        $pastBiryani = $this->restaurant('Old Biryani House', 'Biryani', zone: false);

        $someone = User::factory()->create(['user_type' => 'customer']);
        foreach (range(1, 6) as $i) {
            $this->order($someone, $popular);
        }

        $this->order($customer, $ordered);
        $this->order($customer, $ordered, daysAgo: 40);
        $this->order($customer, $pastBiryani, daysAgo: 60);
        $this->order($customer, $pastBiryani, daysAgo: 50);
        $this->order($customer, $cancelledOnly, status: 'CANCELLED');
        FavouriteRestaurant::create(['user_id' => $customer->id, 'restaurant_id' => $favourite->id]);

        $token = $customer->createToken('customer-app')->plainTextToken;

        // A real Bearer token on the public route (not actingAs), so the
        // personalised ranking is proven to see the signed-in customer.
        $rows = collect($this->withToken($token)->getJson($this->homeUrl())->assertOk()->json('data.food.recommended'));
        $ids = $rows->pluck('id')->all();

        $this->assertSame([$ordered->id, $favourite->id, $sameCuisine->id], array_slice($ids, 0, 3));
        $this->assertSame("You've ordered here 2 times", $rows[0]['suggestion_reason']);
        $this->assertSame('ordered', $rows[0]['suggestion_type']);
        $this->assertSame('In your favourites', $rows[1]['suggestion_reason']);
        $this->assertSame('Because you like Biryani', $rows[2]['suggestion_reason']);
        $this->assertSame('cuisine', $rows[2]['suggestion_type']);

        // Popular and the rest still top the grid up; a cancelled order is
        // not history.
        $this->assertContains($popular->id, $ids);
        $this->assertContains($otherCuisine->id, $ids);
        $cancelledRow = $rows->firstWhere('id', $cancelledOnly->id);
        $this->assertNotSame('ordered', $cancelledRow['suggestion_type'] ?? null);

        // The same request as a guest is the unpersonalised ranking.
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $guestIds = collect($this->recommended())->pluck('id')->all();
        $this->assertSame($popular->id, $guestIds[0]);
    }

    public function test_kitchens_closed_right_now_never_outrank_open_ones(): void
    {
        $closed = $this->restaurant('Night Kitchen');
        $closed->forceFill(['opens_at' => '02:00:00', 'closes_at' => '03:00:00'])->save();
        $open = $this->restaurant('Day Kitchen');

        $someone = User::factory()->create(['user_type' => 'customer']);
        foreach (range(1, 8) as $i) {
            $this->order($someone, $closed);
        }

        $ids = array_column($this->recommended(), 'id');

        $this->assertSame([$open->id, $closed->id], $ids);
    }

    public function test_suggestion_queries_do_not_grow_with_the_number_of_restaurants(): void
    {
        foreach (range(1, 3) as $i) {
            $this->restaurant("Kitchen {$i}");
        }
        $small = $this->countQueries(fn () => $this->recommended());

        foreach (range(4, 15) as $i) {
            $this->dish($this->restaurant("Kitchen {$i}"), ['lunch']);
        }
        $large = $this->countQueries(fn () => $this->recommended());

        $this->assertLessThanOrEqual($small, $large);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recommended(): array
    {
        return $this->getJson($this->homeUrl())->assertOk()->json('data.food.recommended');
    }

    private function homeUrl(): string
    {
        return '/api/v1/discovery/home?latitude='.self::LAT.'&longitude='.self::LNG;
    }

    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function restaurant(string $name, ?string $cuisine = null, bool $zone = true): Restaurant
    {
        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor'])->id,
            'business_name' => $name.' Vendor',
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'zone_id' => $zone ? $this->zone->id : null,
        ]);

        return Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'cuisine_type' => $cuisine,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'is_open' => true,
            'free_delivery_above' => 499,
        ]);
    }

    /**
     * @param  list<string>  $meals
     */
    private function dish(Restaurant $restaurant, array $meals): Product
    {
        return Product::create([
            'vendor_id' => $restaurant->vendor_id,
            'restaurant_id' => $restaurant->id,
            'type' => 'food',
            'name' => 'House Special '.Str::random(4),
            'slug' => 'house-special-'.Str::lower(Str::random(8)),
            'price' => 150,
            'is_active' => true,
            'is_available' => true,
            'meal_times' => $meals,
        ]);
    }

    private function order(User $user, Restaurant $restaurant, int $daysAgo = 1, string $status = 'DELIVERED'): Order
    {
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'vendor_id' => $restaurant->vendor_id,
            'restaurant_id' => $restaurant->id,
            'order_type' => 'food',
            'status' => $status,
            'payment_status' => 'PAID',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 300,
            'total_amount' => 300,
        ]);
        $order->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        return $order;
    }
}
