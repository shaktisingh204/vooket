<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * GET /food/categories with the customer's location: only categories served
 * there, each leading to at least one restaurant, with dish-photo fallbacks
 * for categories whose artwork is missing or a seeded placeholder.
 */
class FoodCategoryRailTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 21.4942;

    private const LNG = 86.9317;

    private ?Zone $zone = null;

    public function test_only_categories_served_at_the_location_are_returned_with_restaurant_counts(): void
    {
        $starters = Category::create(['name' => 'Starters', 'slug' => 'starters', 'type' => 'food', 'sort_order' => 1, 'is_active' => true, 'image' => 'https://picsum.photos/seed/cat-starters/400/400']);
        $biryani = Category::create(['name' => 'Biryani', 'slug' => 'biryani', 'type' => 'food', 'sort_order' => 2, 'is_active' => true, 'image' => '/storage/categories/biryani.webp']);
        $dum = Category::create(['name' => 'Dum Biryani', 'slug' => 'dum-biryani', 'type' => 'food', 'sort_order' => 100, 'is_active' => true]);
        $thali = Category::create(['name' => 'Thali', 'slug' => 'thali', 'type' => 'food', 'sort_order' => 3, 'is_active' => true]);
        $veg = Category::create(['name' => 'Veg Thali', 'slug' => 'veg-thali', 'type' => 'food', 'parent_id' => $thali->id, 'is_active' => true]);
        $emptyChild = Category::create(['name' => 'Fish Thali', 'slug' => 'fish-thali', 'type' => 'food', 'parent_id' => $thali->id, 'is_active' => true]);

        $near = $this->restaurant('Near Kitchen', self::LAT, self::LNG);
        $near2 = $this->restaurant('Second Kitchen', self::LAT, self::LNG);
        $far = $this->restaurant('Far Kitchen', 26.9124, 75.7873, $this->otherZone());

        $this->dish($near, $dum, ['image' => '/storage/dishes/dum.webp']);
        $this->dish($near2, $dum);
        $this->dish($near, $veg, ['image' => '/storage/dishes/veg-thali.webp']);
        $this->dish($far, $starters, ['image' => '/storage/dishes/far.webp']);
        // Unavailable / inactive dishes do not make a category "served".
        $this->dish($near, $biryani, ['is_available' => false]);
        $this->dish($near2, $biryani, ['is_active' => false]);

        $rail = collect($this->getJson('/api/v1/food/categories?latitude='.self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->assertJsonPath('meta.serviceability.is_serviceable', true)
            ->json('data'));

        $this->assertSame(['Thali', 'Dum Biryani'], $rail->pluck('name')->all());
        $this->assertSame(2, $rail->firstWhere('name', 'Dum Biryani')['restaurant_count']);
        $this->assertSame(1, $rail->firstWhere('name', 'Thali')['restaurant_count']);

        // A category without artwork shows one of its dishes; empty children are hidden.
        $this->assertStringEndsWith('/storage/dishes/dum.webp', $rail->firstWhere('name', 'Dum Biryani')['image']);
        $this->assertStringEndsWith('/storage/dishes/veg-thali.webp', $rail->firstWhere('name', 'Thali')['image']);
        $this->assertSame([$veg->id], collect($rail->firstWhere('name', 'Thali')['children'])->pluck('id')->all());
        $this->assertNotContains($emptyChild->id, collect($rail->firstWhere('name', 'Thali')['children'])->pluck('id'));

        // Every tile leads to at least one restaurant at that location.
        foreach ($rail as $tile) {
            $listed = $this->getJson("/api/v1/food/restaurants?category={$tile['id']}&latitude=".self::LAT.'&longitude='.self::LNG)->assertOk();
            $this->assertNotEmpty($listed->json('data.data'), $tile['name']);
        }

        // The stored category is never modified by the fallback.
        $this->assertNull($dum->fresh()->getRawOriginal('image'));
        $this->assertSame('https://picsum.photos/seed/cat-starters/400/400', $starters->fresh()->getRawOriginal('image'));
    }

    public function test_an_unserviceable_location_gets_an_empty_rail(): void
    {
        $cat = Category::create(['name' => 'Momos', 'slug' => 'momos', 'type' => 'food', 'is_active' => true]);
        $this->dish($this->restaurant('Momo Hut', self::LAT, self::LNG), $cat);

        $this->getJson('/api/v1/food/categories?latitude=10.0&longitude=10.0')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.serviceability.is_serviceable', false);
    }

    public function test_dishes_of_unapproved_vendors_do_not_surface_a_category(): void
    {
        $cat = Category::create(['name' => 'Bakery', 'slug' => 'bakery', 'type' => 'food', 'is_active' => true]);
        $restaurant = $this->restaurant('Pending Bakery', self::LAT, self::LNG);
        Vendor::whereKey($restaurant->vendor_id)->update(['status' => 'pending']);
        $this->dish($restaurant, $cat);

        $this->getJson('/api/v1/food/categories?latitude='.self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_without_a_location_all_active_categories_are_listed_and_placeholders_fall_back(): void
    {
        $starters = Category::create(['name' => 'Starters', 'slug' => 'starters', 'type' => 'food', 'is_active' => true, 'image' => 'https://picsum.photos/seed/cat-starters/400/400']);
        Category::create(['name' => 'Hidden', 'slug' => 'hidden', 'type' => 'food', 'is_active' => false]);
        $this->dish($this->restaurant('Any Kitchen', self::LAT, self::LNG), $starters, ['image' => '/storage/dishes/paneer-tikka.webp']);

        $rail = collect($this->getJson('/api/v1/food/categories')->assertOk()->json('data'));

        $this->assertSame(['Starters'], $rail->pluck('name')->all());
        $this->assertStringEndsWith('/storage/dishes/paneer-tikka.webp', $rail->first()['image']);
        $this->assertStringNotContainsString('picsum', (string) $rail->first()['image']);
    }

    public function test_an_admin_uploaded_category_image_is_shown_on_the_food_strip(): void
    {
        Storage::fake('public');
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $role->permissions()->sync([Permission::firstOrCreate(['slug' => 'categories.update'], ['name' => 'categories update', 'module' => 'categories'])->id]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);
        Sanctum::actingAs($admin);

        $biryani = Category::create(['name' => 'Biryani', 'slug' => 'biryani', 'type' => 'food', 'sort_order' => 1, 'is_active' => true]);
        $restaurant = $this->restaurant('Biryani Point', self::LAT, self::LNG);
        $this->dish($restaurant, $biryani, ['image' => '/storage/dishes/dish.webp']);

        $uploaded = $this->post('/api/v1/admin/categories/upload-image', [
            'image' => UploadedFile::fake()->image('biryani.png', 400, 400),
        ], ['Accept' => 'application/json'])->assertOk()->json('data.image');

        Storage::disk('public')->assertExists('category-images/'.basename((string) $uploaded));

        $this->putJson("/api/v1/admin/categories/{$biryani->id}", [
            'name' => 'Biryani',
            'type' => 'food',
            'image' => $uploaded,
        ])->assertOk();

        $image = collect($this->getJson('/api/v1/food/categories?latitude='.self::LAT.'&longitude='.self::LNG)->assertOk()->json('data'))
            ->firstWhere('id', $biryani->id)['image'];

        // The uploaded artwork wins over the dish-photo fallback.
        $this->assertStringEndsWith('category-images/'.basename((string) $uploaded), (string) $image);
    }

    private function zone(): Zone
    {
        return $this->zone ??= Zone::create([
            'name' => 'Balasore', 'code' => 'BLS-RAIL', 'type' => 'multi', 'country' => 'IN',
            'food_enabled' => true, 'grocery_enabled' => true, 'ride_enabled' => true, 'priority' => 10,
            'center_latitude' => self::LAT, 'center_longitude' => self::LNG, 'radius_km' => 15, 'is_active' => true,
        ]);
    }

    private function otherZone(): Zone
    {
        return Zone::create([
            'name' => 'Jaipur', 'code' => 'JPR-RAIL', 'type' => 'multi', 'country' => 'IN',
            'food_enabled' => true, 'grocery_enabled' => true, 'ride_enabled' => true, 'priority' => 10,
            'center_latitude' => 26.9124, 'center_longitude' => 75.7873, 'radius_km' => 15, 'is_active' => true,
        ]);
    }

    private function restaurant(string $name, float $lat, float $lng, ?Zone $zone = null): Restaurant
    {
        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor'])->id,
            'business_name' => $name,
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => $lat,
            'longitude' => $lng,
            'zone_id' => ($zone ?? $this->zone())->id,
        ]);

        return Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.uniqid(),
            'latitude' => $lat,
            'longitude' => $lng,
            'is_open' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function dish(Restaurant $restaurant, Category $category, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $restaurant->vendor_id,
            'restaurant_id' => $restaurant->id,
            'category_id' => $category->id,
            'name' => 'Dish '.uniqid(),
            'slug' => 'dish-'.uniqid(),
            'price' => 150,
            'type' => 'food',
            'tax_rate' => 5,
            'is_active' => true,
            'is_available' => true,
        ], $overrides));
    }
}
