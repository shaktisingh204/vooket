<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Customer catalogue reads used by the app's deep links and filters:
 * single grocery product / food item detail and the server-side cuisine
 * filter on the restaurant listing.
 */
class CustomerCatalogDetailTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 26.9124;

    private const LNG = 75.7873;

    /** A point outside every test zone (Bangalore). */
    private const FAR_LAT = 12.9716;

    private const FAR_LNG = 77.5946;

    private ?Zone $zone = null;

    private function zone(): Zone
    {
        return $this->zone ??= Zone::create([
            'name' => 'Catalog Detail Zone',
            'code' => 'CAT-DETAIL',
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

    private function vendor(string $type, string $status = 'approved'): Vendor
    {
        return Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor'])->id,
            'business_name' => 'Vendor '.Str::random(5),
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => $type,
            'status' => $status,
            'is_active' => true,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'zone_id' => $this->zone()->id,
        ]);
    }

    private function store(?Vendor $vendor = null): Store
    {
        $vendor ??= $this->vendor('grocery');

        return Store::create([
            'vendor_id' => $vendor->id,
            'name' => 'Corner Mart',
            'slug' => 'corner-mart-'.Str::lower(Str::random(6)),
            'store_type' => 'supermarket',
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'is_open' => true,
            'order_type' => 'both',
        ]);
    }

    private function restaurant(?string $cuisine = null, ?Vendor $vendor = null): Restaurant
    {
        $vendor ??= $this->vendor('restaurant');

        return Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Restaurant '.Str::random(5),
            'slug' => 'restaurant-'.Str::lower(Str::random(6)),
            'cuisine_type' => $cuisine,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'is_open' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function groceryProduct(Store $store, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $store->vendor_id,
            'store_id' => $store->id,
            'name' => 'Basmati Rice 1kg',
            'slug' => 'rice-'.Str::lower(Str::random(6)),
            'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'price' => 120,
            'type' => 'grocery',
            'is_active' => true,
            'is_available' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function foodProduct(Restaurant $restaurant, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $restaurant->vendor_id,
            'restaurant_id' => $restaurant->id,
            'name' => 'Paneer Tikka',
            'slug' => 'paneer-'.Str::lower(Str::random(6)),
            'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'price' => 249,
            'type' => 'food',
            'is_active' => true,
            'is_available' => true,
        ], $overrides));
    }

    private function here(): string
    {
        return '?latitude='.self::LAT.'&longitude='.self::LNG;
    }

    /* ------------------------------------------------------------------
     | Grocery product detail
     * ---------------------------------------------------------------- */

    public function test_grocery_product_detail_returns_product_with_store_and_stock(): void
    {
        $store = $this->store();
        $product = $this->groceryProduct($store);
        Inventory::create([
            'vendor_id' => $store->vendor_id,
            'product_id' => $product->id,
            'quantity' => 9,
            'reserved_quantity' => 2,
            'low_stock_threshold' => 5,
            'track_inventory' => true,
        ]);

        $response = $this->getJson("/api/v1/grocery/products/{$product->id}".$this->here())->assertOk();

        $response->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.store.id', $store->id)
            ->assertJsonPath('data.store.name', 'Corner Mart')
            ->assertJsonPath('data.available_quantity', 7)
            ->assertJsonPath('data.low_stock_threshold', 5)
            ->assertJsonPath('data.in_stock', true)
            ->assertJsonPath('meta.serviceability.is_serviceable', true)
            ->assertJsonMissingPath('data.inventory')
            ->assertJsonMissingPath('data.store.vendor');
    }

    public function test_sold_out_grocery_product_is_returned_as_out_of_stock(): void
    {
        $store = $this->store();
        $product = $this->groceryProduct($store, ['in_stock' => false]);

        $this->getJson("/api/v1/grocery/products/{$product->id}".$this->here())
            ->assertOk()
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.in_stock', false);
    }

    public function test_grocery_product_detail_hides_inactive_unapproved_and_food_products(): void
    {
        $store = $this->store();
        $inactive = $this->groceryProduct($store, ['is_active' => false]);

        $pendingStore = $this->store($this->vendor('grocery', 'pending'));
        $pending = $this->groceryProduct($pendingStore);

        $dish = $this->foodProduct($this->restaurant());

        foreach ([$inactive, $pending, $dish] as $product) {
            $this->getJson("/api/v1/grocery/products/{$product->id}".$this->here())->assertNotFound();
        }

        $this->getJson('/api/v1/grocery/products/999999'.$this->here())->assertNotFound();
    }

    public function test_grocery_product_listed_in_another_vendors_store_is_not_exposed(): void
    {
        $store = $this->store();
        // A row whose store_id points at a store its vendor does not own.
        $foreign = $this->groceryProduct($store, ['vendor_id' => $this->vendor('grocery')->id]);

        $this->getJson("/api/v1/grocery/products/{$foreign->id}".$this->here())->assertNotFound();
    }

    public function test_grocery_product_outside_the_delivery_area_comes_back_empty(): void
    {
        $product = $this->groceryProduct($this->store());

        $this->getJson("/api/v1/grocery/products/{$product->id}?latitude=".self::FAR_LAT.'&longitude='.self::FAR_LNG)
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('meta.serviceability.is_serviceable', false);
    }

    /* ------------------------------------------------------------------
     | Food item detail
     * ---------------------------------------------------------------- */

    public function test_food_product_detail_returns_the_item_and_its_restaurant(): void
    {
        $restaurant = $this->restaurant('North Indian');
        $dish = $this->foodProduct($restaurant);

        $this->getJson("/api/v1/food/products/{$dish->id}".$this->here())
            ->assertOk()
            ->assertJsonPath('data.id', $dish->id)
            ->assertJsonPath('data.restaurant.id', $restaurant->id)
            ->assertJsonPath('data.is_available', true)
            ->assertJsonPath('meta.serviceability.is_serviceable', true)
            ->assertJsonMissingPath('data.restaurant.vendor');
    }

    public function test_unavailable_food_item_is_returned_with_its_availability(): void
    {
        $dish = $this->foodProduct($this->restaurant(), ['is_available' => false]);

        $this->getJson("/api/v1/food/products/{$dish->id}".$this->here())
            ->assertOk()
            ->assertJsonPath('data.is_available', false);
    }

    public function test_food_product_detail_hides_inactive_unapproved_and_grocery_products(): void
    {
        $inactive = $this->foodProduct($this->restaurant(), ['is_active' => false]);
        $pending = $this->foodProduct($this->restaurant(null, $this->vendor('restaurant', 'pending')));
        $groceryItem = $this->groceryProduct($this->store());

        foreach ([$inactive, $pending, $groceryItem] as $product) {
            $this->getJson("/api/v1/food/products/{$product->id}".$this->here())->assertNotFound();
        }
    }

    public function test_food_item_outside_the_delivery_area_comes_back_empty(): void
    {
        $dish = $this->foodProduct($this->restaurant());

        $this->getJson("/api/v1/food/products/{$dish->id}?latitude=".self::FAR_LAT.'&longitude='.self::FAR_LNG)
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('meta.serviceability.is_serviceable', false);
    }

    /* ------------------------------------------------------------------
     | Cuisine filter
     * ---------------------------------------------------------------- */

    public function test_restaurants_are_filtered_by_a_single_cuisine_entry(): void
    {
        $mughlai = $this->restaurant('North Indian, Mughlai');
        $chinese = $this->restaurant('Chinese');
        $southIndian = $this->restaurant('South Indian');
        $this->restaurant(null);

        $ids = fn (string $cuisine) => collect(
            $this->getJson('/api/v1/food/restaurants'.$this->here().'&cuisine='.urlencode($cuisine))
                ->assertOk()
                ->json('data.data')
        )->pluck('id')->sort()->values()->all();

        $this->assertSame([$mughlai->id], $ids('Mughlai'));
        $this->assertSame([$mughlai->id], $ids('north indian'));
        $this->assertSame([$chinese->id], $ids('Chinese'));

        // A partial word never matches a longer cuisine name.
        $this->assertSame([], $ids('Indian'));

        // "all" keeps the full listing.
        $this->assertCount(4, $ids('all'));
        $this->assertNotContains($southIndian->id, $ids('Mughlai'));
    }

    public function test_cuisine_filter_treats_like_wildcards_literally(): void
    {
        $this->restaurant('Chinese');

        $this->getJson('/api/v1/food/restaurants'.$this->here().'&cuisine='.urlencode('%'))
            ->assertOk()
            ->assertJsonCount(0, 'data.data');

        $this->getJson('/api/v1/food/restaurants'.$this->here().'&cuisine=_______')
            ->assertOk()
            ->assertJsonCount(0, 'data.data');
    }

    public function test_cuisines_endpoint_lists_each_cuisine_once(): void
    {
        $this->restaurant('North Indian, Mughlai');
        $this->restaurant('north indian');
        $this->restaurant('Chinese');
        $this->restaurant('Thai', $this->vendor('restaurant', 'pending'));

        $this->getJson('/api/v1/food/cuisines')
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'message' => '',
                'data' => ['Chinese', 'Mughlai', 'North Indian'],
                'meta' => [],
            ]);
    }

    public function test_cuisines_are_limited_to_the_delivery_area_when_a_location_is_sent(): void
    {
        $this->restaurant('Chinese');

        $this->getJson('/api/v1/food/cuisines'.$this->here())
            ->assertOk()
            ->assertJsonPath('data', ['Chinese']);

        $this->getJson('/api/v1/food/cuisines?latitude='.self::FAR_LAT.'&longitude='.self::FAR_LNG)
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.serviceability.is_serviceable', false);
    }
}
