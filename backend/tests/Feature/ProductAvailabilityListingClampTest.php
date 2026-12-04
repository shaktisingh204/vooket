<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAvailabilityWindow;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Catalogue listings must clamp to products whose scheduled availability
 * windows cover the moment of the request (R4-5). A Sunday-only dish is
 * absent on Monday; a date-range product is absent before its window opens;
 * a product with no windows carries on behaving exactly as before.
 *
 * `/api/v1/food/dishes` is not a public endpoint, so the food case asserts
 * on `/api/v1/food/categories`, which is backed by the same dishes query
 * (FoodController::categories()) — the category disappears when its only
 * dish is clamped out of the listing.
 */
class ProductAvailabilityListingClampTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 26.9124;

    private const LNG = 75.7873;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_weekly_window_hides_food_dish_on_a_non_matching_weekday(): void
    {
        // 2026-11-30 is a Monday.
        Carbon::setTestNow(Carbon::parse('2026-11-30 12:00', config('app.timezone')));

        [$restaurant, $category, $product] = $this->foodFixture();

        ProductAvailabilityWindow::factory()->for($product)->sundaysOnly()->create();

        $rail = collect($this->getJson('/api/v1/food/categories?latitude='.self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->json('data'));

        $this->assertFalse($rail->contains(fn ($row) => (int) $row['id'] === $category->id));
    }

    public function test_weekly_window_surfaces_food_dish_on_a_matching_weekday(): void
    {
        // 2026-11-29 is a Sunday.
        Carbon::setTestNow(Carbon::parse('2026-11-29 12:00', config('app.timezone')));

        [$restaurant, $category, $product] = $this->foodFixture();

        ProductAvailabilityWindow::factory()->for($product)->sundaysOnly()->create();

        $rail = collect($this->getJson('/api/v1/food/categories?latitude='.self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->json('data'));

        $this->assertTrue($rail->contains(fn ($row) => (int) $row['id'] === $category->id));
    }

    public function test_date_range_window_hides_grocery_product_before_the_range_opens(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 10:00', config('app.timezone')));

        [$store, $product] = $this->groceryFixture();

        ProductAvailabilityWindow::factory()
            ->for($product)
            ->dateRange('2026-12-10', '2026-12-20')
            ->create();

        $ids = collect(
            $this->getJson('/api/v1/grocery/products?latitude='.self::LAT.'&longitude='.self::LNG)
                ->assertOk()
                ->json('data.data') ?? []
        )->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertNotContains($product->id, $ids);
    }

    /* ------------------------------------------------------------------
     | Fixtures
     * ---------------------------------------------------------------- */

    /**
     * @return array{0: Restaurant, 1: Category, 2: Product}
     */
    private function foodFixture(): array
    {
        $zone = $this->zone();

        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor'])->id,
            'business_name' => 'Spice Villa',
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'zone_id' => $zone->id,
        ]);

        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Spice Villa',
            'slug' => 'spice-villa-'.uniqid(),
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'is_open' => true,
        ]);

        $category = Category::create([
            'name' => 'Thali',
            'slug' => 'thali-'.uniqid(),
            'type' => 'food',
            'is_active' => true,
        ]);

        $product = Product::create([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'category_id' => $category->id,
            'name' => 'Sunday Thali',
            'slug' => 'sunday-thali-'.uniqid(),
            'price' => 299,
            'type' => 'food',
            'tax_rate' => 5,
            'is_active' => true,
            'is_available' => true,
        ]);

        return [$restaurant, $category, $product];
    }

    /**
     * @return array{0: Store, 1: Product}
     */
    private function groceryFixture(): array
    {
        $zone = $this->zone();

        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor'])->id,
            'business_name' => 'Fresh Mart',
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => 'grocery',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'zone_id' => $zone->id,
        ]);

        $store = Store::create([
            'vendor_id' => $vendor->id,
            'name' => 'Fresh Mart',
            'slug' => 'fresh-mart-'.Str::lower(Str::random(6)),
            'store_type' => 'supermarket',
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'is_open' => true,
            'is_featured' => false,
            'order_type' => 'both',
        ]);

        $product = Product::create([
            'vendor_id' => $vendor->id,
            'store_id' => $store->id,
            'name' => 'Festival Hamper',
            'slug' => 'festival-hamper-'.Str::lower(Str::random(6)),
            'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'price' => 499,
            'type' => 'grocery',
            'is_active' => true,
            'is_available' => true,
        ]);

        return [$store, $product];
    }

    private function zone(): Zone
    {
        return Zone::firstOrCreate(
            ['code' => 'AVAIL-CLAMP'],
            [
                'name' => 'Availability Clamp Zone',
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
            ]
        );
    }
}
