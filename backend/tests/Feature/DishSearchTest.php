<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\User;
use App\Models\VariationOption;
use App\Models\VariationOptionValue;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Food dish search: `GET /discovery/search` answers with matching dishes (and
 * their restaurant), drawn only from open restaurants of approved vendors that
 * can deliver to the customer's resolved Food zone.
 */
class DishSearchTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER_LAT = 26.9124;

    private const CUSTOMER_LNG = 75.7873;

    private const FAR_LAT = 12.9716;

    private const FAR_LNG = 77.5946;

    private Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->zone = $this->zone();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function zone(array $overrides = []): Zone
    {
        return Zone::create(array_merge([
            'name' => 'Dish Zone',
            'code' => 'DISH-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            'center_latitude' => self::CUSTOMER_LAT,
            'center_longitude' => self::CUSTOMER_LNG,
            'radius_km' => 20,
            'is_active' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $vendorOverrides
     */
    private function restaurant(
        string $name,
        ?Zone $zone = null,
        float $latitude = self::CUSTOMER_LAT,
        float $longitude = self::CUSTOMER_LNG,
        bool $isOpen = true,
        array $vendorOverrides = [],
    ): Restaurant {
        $vendor = Vendor::create(array_merge([
            'user_id' => User::factory()->create(['user_type' => 'vendor'])->id,
            'business_name' => $name.' Vendor',
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'zone_id' => ($zone ?? $this->zone)->id,
        ], $vendorOverrides));

        return Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'cuisine_type' => 'North Indian',
            'latitude' => $latitude,
            'longitude' => $longitude,
            'is_open' => $isOpen,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function dish(Restaurant $restaurant, string $name, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $restaurant->vendor_id,
            'restaurant_id' => $restaurant->id,
            'type' => 'food',
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'price' => 220,
            'cost_price' => 90,
            'is_active' => true,
            'is_available' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function search(string $query, array $params = [], ?float $latitude = self::CUSTOMER_LAT, ?float $longitude = self::CUSTOMER_LNG): array
    {
        $params = array_merge(['query' => $query, 'type' => 'food'], $params);

        if ($latitude !== null && $longitude !== null) {
            $params['latitude'] = $latitude;
            $params['longitude'] = $longitude;
        }

        $response = $this->getJson('/api/v1/discovery/search?'.http_build_query($params))->assertOk();

        return [
            'data' => $response->json('data'),
            'dish_ids' => collect($response->json('data.dishes'))->pluck('id')->all(),
            'serviceability' => $response->json('meta.serviceability'),
        ];
    }

    public function test_food_search_returns_matching_dishes_with_their_restaurant(): void
    {
        $restaurant = $this->restaurant('Spice Villa');
        $paneer = $this->dish($restaurant, 'Paneer Butter Masala');
        $this->dish($restaurant, 'Chocolate Shake');

        $group = VariationOption::create(['product_id' => $paneer->id, 'name' => 'Portion', 'type' => 'single', 'is_required' => true, 'is_active' => true]);
        VariationOptionValue::create(['variation_option_id' => $group->id, 'name' => 'Full', 'price_adjustment' => 80, 'is_available' => true]);

        $result = $this->search('paneer');

        $this->assertSame([$paneer->id], $result['dish_ids']);

        $dish = $result['data']['dishes'][0];
        $this->assertSame('Paneer Butter Masala', $dish['name']);
        $this->assertSame($restaurant->id, $dish['restaurant']['id']);
        $this->assertSame('Spice Villa', $dish['restaurant']['name']);
        $this->assertArrayHasKey('is_open_now', $dish['restaurant']);
        $this->assertArrayHasKey('delivery_eta', $dish['restaurant']);
        $this->assertSame('Full', $dish['variation_options'][0]['values'][0]['name']);

        // Internal fields never leave the API.
        $this->assertArrayNotHasKey('cost_price', $dish);
        $this->assertArrayNotHasKey('vendor', $dish['restaurant']);
    }

    public function test_dish_search_uses_smart_search_typos_and_synonyms(): void
    {
        $restaurant = $this->restaurant('Spice Villa');
        $biryani = $this->dish($restaurant, 'Chicken Biryani');
        $curd = $this->dish($restaurant, 'Curd Rice');

        $this->assertContains($biryani->id, $this->search('biriyani')['dish_ids']);
        $this->assertContains($curd->id, $this->search('dahi')['dish_ids']);
    }

    public function test_dishes_outside_the_customer_food_zone_are_hidden(): void
    {
        $inside = $this->dish($this->restaurant('Inside Kitchen', null, 26.9050, 75.7800), 'Paneer Tikka');

        // Beyond the zone's food search radius.
        $tooFar = $this->dish($this->restaurant('Far Kitchen', null, self::CUSTOMER_LAT, self::CUSTOMER_LNG + 0.5), 'Paneer Tikka Far');

        // Nearby, but the outlet belongs to another zone (no cross-zone delivery).
        $otherZone = $this->zone(['name' => 'Other Zone', 'priority' => 5]);
        $neighbour = $this->dish($this->restaurant('Neighbour Kitchen', $otherZone), 'Paneer Tikka Neighbour');

        $result = $this->search('paneer');

        $this->assertSame([$inside->id], $result['dish_ids']);
        $this->assertNotContains($tooFar->id, $result['dish_ids']);
        $this->assertNotContains($neighbour->id, $result['dish_ids']);
        $this->assertTrue($result['serviceability']['is_serviceable']);
    }

    public function test_cross_zone_delivery_includes_dishes_from_other_zones(): void
    {
        $this->zone->update(['allow_cross_zone_food_delivery' => true]);
        $otherZone = $this->zone(['name' => 'Adjacent Zone', 'priority' => 5]);
        $crossZone = $this->dish($this->restaurant('Adjacent Kitchen', $otherZone, 26.9300, 75.8000), 'Paneer Roll');

        $this->assertContains($crossZone->id, $this->search('paneer')['dish_ids']);
    }

    public function test_no_dishes_without_a_location_or_outside_every_zone(): void
    {
        $this->dish($this->restaurant('Spice Villa'), 'Paneer Tikka');

        $noLocation = $this->search('paneer', [], null, null);
        $this->assertSame([], $noLocation['dish_ids']);
        $this->assertFalse($noLocation['serviceability']['is_serviceable']);

        $outside = $this->search('paneer', [], self::FAR_LAT, self::FAR_LNG);
        $this->assertSame([], $outside['dish_ids']);
        $this->assertFalse($outside['serviceability']['is_serviceable']);
    }

    public function test_hides_inactive_unavailable_closed_unapproved_and_foreign_dishes(): void
    {
        $restaurant = $this->restaurant('Spice Villa');
        $visible = $this->dish($restaurant, 'Paneer Tikka');

        $inactive = $this->dish($restaurant, 'Paneer Draft', ['is_active' => false]);
        $soldOut = $this->dish($restaurant, 'Paneer Soldout', ['manual_available' => false]);
        $closed = $this->dish($this->restaurant('Closed Kitchen', isOpen: false), 'Paneer Closed');
        $pending = $this->dish($this->restaurant('Pending Kitchen', vendorOverrides: ['status' => 'pending']), 'Paneer Pending');
        $deactivated = $this->dish($this->restaurant('Disabled Kitchen', vendorOverrides: ['is_active' => false]), 'Paneer Disabled');

        // A row from another vendor pointing at this restaurant is not its dish.
        $foreignVendor = $this->restaurant('Foreign Kitchen')->vendor_id;
        $foreign = $this->dish($restaurant, 'Paneer Foreign', ['vendor_id' => $foreignVendor]);

        // A grocery item with the same name is never a dish.
        $groceryVendor = Vendor::create([
            'user_id' => User::factory()->create()->id,
            'business_name' => 'Fresh Mart Co',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'grocery',
            'status' => 'approved',
            'is_active' => true,
            'zone_id' => $this->zone->id,
        ]);
        $store = Store::create(['vendor_id' => $groceryVendor->id, 'name' => 'Fresh Mart', 'slug' => 'fresh-mart-'.Str::random(5), 'is_open' => true]);
        $grocery = Product::create([
            'vendor_id' => $groceryVendor->id,
            'store_id' => $store->id,
            'type' => 'grocery',
            'name' => 'Paneer 200g',
            'slug' => 'paneer-200g-'.Str::random(5),
            'price' => 90,
            'is_active' => true,
            'is_available' => true,
        ]);

        $ids = $this->search('paneer')['dish_ids'];

        $this->assertSame([$visible->id], $ids);
        foreach ([$inactive, $soldOut, $closed, $pending, $deactivated, $foreign, $grocery] as $hidden) {
            $this->assertNotContains($hidden->id, $ids, $hidden->name.' must not be a dish result');
        }
    }

    public function test_out_of_zone_matches_do_not_crowd_out_serviceable_dishes(): void
    {
        // More matching dishes out of zone than the ranked page holds.
        $farZone = $this->zone([
            'name' => 'Far Zone',
            'center_latitude' => self::FAR_LAT,
            'center_longitude' => self::FAR_LNG,
        ]);
        $farRestaurant = $this->restaurant('Far Paneer House', $farZone, self::FAR_LAT, self::FAR_LNG);
        foreach (range(1, 40) as $i) {
            $this->dish($farRestaurant, 'Paneer Special '.$i);
        }

        $local = $this->dish($this->restaurant('Local Kitchen'), 'Paneer Special Local');

        $this->assertSame([$local->id], $this->search('paneer special')['dish_ids']);
    }

    public function test_grocery_scope_returns_no_dishes(): void
    {
        $this->dish($this->restaurant('Spice Villa'), 'Paneer Tikka');

        $this->assertSame([], $this->search('paneer', ['type' => 'grocery'])['dish_ids']);
    }

    public function test_global_search_returns_dishes_and_zone_filters_food_products(): void
    {
        $inside = $this->dish($this->restaurant('Inside Kitchen'), 'Paneer Tikka');
        $otherZone = $this->zone(['name' => 'Other Zone', 'priority' => 5]);
        $outside = $this->dish($this->restaurant('Neighbour Kitchen', $otherZone), 'Paneer Neighbour');

        $result = $this->search('paneer', ['type' => 'all']);

        $this->assertSame([$inside->id], $result['dish_ids']);

        $productIds = collect($result['data']['products'])->pluck('id')->all();
        $this->assertNotContains($outside->id, $productIds, 'an out-of-zone food item must not leak through products');
    }

    public function test_search_rejects_empty_and_oversized_queries(): void
    {
        $this->getJson('/api/v1/discovery/search?type=food&query=')->assertStatus(422);
        $this->getJson('/api/v1/discovery/search?type=food&query=%20%20')->assertStatus(422);
        $this->getJson('/api/v1/discovery/search?type=food&query='.str_repeat('a', 101))->assertStatus(422);
        $this->getJson('/api/v1/discovery/search?type=food&query=paneer&latitude=999&longitude=0')->assertStatus(422);
    }
}
