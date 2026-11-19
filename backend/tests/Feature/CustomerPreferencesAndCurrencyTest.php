<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Wallet;
use App\Models\Zone;
use App\Services\WalletService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Customer-app completion items:
 *  - §7.1 Veg Mode is honoured server-side by /ai/recommendations and /ai/suggestions.
 *  - §7.3 Food and grocery listings carry a server-computed `distance_km`.
 *  - §11.3 The platform runs in a single currency (INR): PUT /profile (the "PUT /user" of the gap report) rejects any
 *    other code, wallets and their ledger rows are always INR, ride currency is fixed.
 */
class CustomerPreferencesAndCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function vendor(string $type, ?Zone $zone = null, float $lat = 12.9716, float $lng = 77.5946): Vendor
    {
        return Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor', 'is_active' => true])->id,
            'business_name' => ucfirst($type).' Co '.Str::random(4),
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => $type,
            'status' => 'approved',
            'is_active' => true,
            'latitude' => $lat,
            'longitude' => $lng,
            'zone_id' => $zone?->id,
        ]);
    }

    private function zone(): Zone
    {
        return Zone::create([
            'name' => 'Pref Test Zone',
            'code' => 'PREF-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            'center_latitude' => 12.9800,
            'center_longitude' => 77.6000,
            'radius_km' => 20,
            'is_active' => true,
        ]);
    }

    private function restaurantWithDishes(): array
    {
        $vendor = $this->vendor('restaurant');
        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Mixed Kitchen',
            'slug' => 'mixed-kitchen-'.Str::random(5),
            'is_open' => true,
        ]);

        $make = fn (string $name, bool $veg) => Product::create([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'type' => 'food',
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(5),
            'price' => 150,
            'is_veg' => $veg,
            'is_featured' => true,
            'is_active' => true,
            'is_available' => true,
        ]);

        return [
            'veg' => [$make('Paneer Tikka', true), $make('Veg Thali', true)],
            'nonVeg' => [$make('Chicken Biryani', false), $make('Mutton Curry', false)],
        ];
    }

    public function test_veg_mode_limits_ai_recommendations_to_veg_dishes(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $dishes = $this->restaurantWithDishes();
        $nonVegIds = collect($dishes['nonVeg'])->pluck('id')->all();

        $all = $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk()
            ->json('data.items');
        $this->assertNotEmpty(array_intersect($nonVegIds, array_column($all, 'id')), 'without Veg Mode non-veg dishes are eligible');

        $veg = $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food&veg=1')
            ->assertOk()
            ->json('data.items');

        $this->assertNotEmpty($veg);
        foreach ($veg as $item) {
            $this->assertTrue((bool) $item['is_veg'], $item['name'].' is not veg');
        }
    }

    public function test_veg_mode_limits_ai_suggestion_meal_cards_to_veg_dishes(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $this->restaurantWithDishes();

        $cards = $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/ai/suggestions?veg=1')
            ->assertOk()
            ->json('data');

        $itemsShown = collect($cards)->flatMap(fn ($c) => $c['items'] ?? []);
        $this->assertNotEmpty($itemsShown, 'meal-time card should still show veg dishes');
        foreach ($itemsShown as $item) {
            $this->assertTrue((bool) $item['is_veg'], $item['name'].' is not veg');
        }
    }

    public function test_veg_parameter_is_validated(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food&veg=maybe')
            ->assertStatus(422);
    }

    public function test_food_and_grocery_listings_include_server_distance(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 19, 12, 0, 0, 'Asia/Kolkata'));
        $zone = $this->zone();

        Restaurant::create([
            'vendor_id' => $this->vendor('restaurant', $zone)->id,
            'name' => 'Spice Villa',
            'slug' => 'spice-villa-'.Str::random(6),
            'latitude' => 12.9716,
            'longitude' => 77.5946,
            'is_open' => true,
            'avg_prep_time_min' => 20,
            'opens_at' => '00:00',
            'closes_at' => '23:59',
        ]);

        // Closed store: no routed leg, so the server's great-circle value is used.
        Store::create([
            'vendor_id' => $this->vendor('grocery', $zone)->id,
            'name' => 'Fresh Mart',
            'slug' => 'fresh-mart-'.Str::random(6),
            'store_type' => 'supermarket',
            'latitude' => 12.9716,
            'longitude' => 77.5946,
            'is_open' => true,
            'order_type' => 'both',
            'opens_at' => '00:00',
            'closes_at' => '23:59',
        ]);

        $food = $this->getJson('/api/v1/food/restaurants?latitude=12.9800&longitude=77.6000')->assertOk();
        $distance = $food->json('data.data.0.distance_km');
        $this->assertIsNumeric($distance);
        $this->assertGreaterThan(0, $distance);
        $routed = $food->json('data.data.0.delivery_eta.travel_distance_km');
        if ($routed !== null) {
            $this->assertEqualsWithDelta((float) $routed, (float) $distance, 0.01, 'distance_km is the routed leg when one exists');
        }

        $grocery = $this->getJson('/api/v1/grocery/stores?latitude=12.9800&longitude=77.6000')->assertOk();
        $storeDistance = $grocery->json('data.data.0.distance_km');
        $this->assertIsNumeric($storeDistance);
        $this->assertGreaterThan(0, $storeDistance);
        // ~1.1 km between the two points; well under 5 km either way.
        $this->assertLessThan(5, $storeDistance);
    }

    public function test_profile_update_rejects_non_inr_currency(): void
    {
        $user = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', ['currency' => 'USD'])
            ->assertStatus(422);
        $this->assertSame('INR', $user->fresh()->currency ?? 'INR');

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', ['currency' => 'INR'])
            ->assertOk();
    }

    public function test_wallets_and_ledger_are_always_inr(): void
    {
        $user = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        // A profile carrying another code (legacy data) never leaks into the wallet.
        $user->forceFill(['currency' => 'USD'])->save();

        $service = app(WalletService::class);
        $wallet = $service->ensureWallet($user);
        $this->assertSame('INR', $wallet->currency);

        $transaction = $service->credit($user, 'customer', 100, 'CREDIT', description: 'Test top-up');
        $this->assertSame('INR', $transaction->currency);

        // A wallet created before the lock with another code is corrected.
        Wallet::query()->whereKey($wallet->id)->update(['currency' => 'USD']);
        $this->assertSame('INR', $service->ensureWallet($user)->fresh()->currency);
    }

    public function test_ride_currency_is_fixed_to_inr(): void
    {
        $this->assertSame('INR', config('ride.currency'));
    }
}
