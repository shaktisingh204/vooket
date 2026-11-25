<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Round-4 restaurant page: the "Offers" sheet endpoint, the FSSAI licence
 * line (outlet column synced from the vendor's KYC number, editable by the
 * vendor and admin) and the listing card's signature-dish chip.
 */
class RestaurantPageOffersFssaiTest extends TestCase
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

        $this->travelTo(Carbon::parse('2026-11-19 20:00', self::TZ));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_offers_endpoint_lists_restaurant_and_platform_coupons_with_terms(): void
    {
        $restaurant = $this->makeRestaurant();
        $other = $this->makeRestaurant();

        $this->coupon(['code' => 'GET50', 'type' => 'percentage', 'value' => 50, 'max_discount' => 100, 'min_order_amount' => 100,
            'description' => 'You will get 50% flat discount', 'vendor_id' => $restaurant->vendor_id,
            'expires_at' => '2028-12-28 12:00:00']);
        $this->coupon(['code' => 'GET20', 'value' => 20, 'min_order_amount' => 100, 'service' => 'all']);
        $this->coupon(['code' => 'NOTHERE', 'value' => 300, 'vendor_id' => $other->vendor_id]);
        $this->coupon(['code' => 'EXPIRED', 'value' => 300, 'expires_at' => now()->subDay()]);
        $this->coupon(['code' => 'RIDES', 'value' => 300, 'service' => 'rides']);

        $response = $this->getJson("/api/v1/food/restaurants/{$restaurant->id}/offers")
            ->assertOk()
            ->assertJsonPath('data.restaurant_id', $restaurant->id)
            ->assertJsonPath('data.count', 2);

        $offers = $response->json('data.offers');
        $this->assertSame(['GET50', 'GET20'], array_column($offers, 'code'));
        $this->assertSame('50% OFF up to ₹100', $offers[0]['headline']);
        $this->assertSame('You will get 50% flat discount', $offers[0]['subtitle']);
        $this->assertSame('On orders above ₹100 · valid till 28 Dec 2028', $offers[0]['terms']);
        $this->assertSame('28 Dec 2028', $offers[0]['valid_till_label']);
        $this->assertTrue($offers[0]['is_restaurant_offer']);
        $this->assertSame('Flat ₹20 OFF', $offers[1]['headline']);
        $this->assertSame('On orders above ₹100', $offers[1]['terms']);
        $this->assertNull($offers[1]['valid_till_label']);
        $this->assertFalse($offers[1]['is_restaurant_offer']);

        // The detail payload's offer count matches the sheet.
        $this->getJson("/api/v1/food/restaurants/{$restaurant->id}")
            ->assertOk()
            ->assertJsonPath('data.offers_count', 2)
            ->assertJsonPath('data.offers.0.terms', 'On orders above ₹100 · valid till 28 Dec 2028');
    }

    public function test_offers_endpoint_is_404_for_an_unknown_or_unapproved_restaurant(): void
    {
        $this->getJson('/api/v1/food/restaurants/999999/offers')->assertNotFound();

        $pending = $this->makeRestaurant();
        $pending->vendor->update(['status' => 'pending']);
        $this->getJson("/api/v1/food/restaurants/{$pending->id}/offers")->assertNotFound();
    }

    public function test_listing_signature_dish_is_the_most_ordered_live_dish(): void
    {
        $restaurant = $this->makeRestaurant();
        $noodles = $this->makeDish($restaurant, ['name' => 'Chicken noodles', 'price' => 240]);
        $this->makeDish($restaurant, ['name' => 'Featured soup', 'price' => 120, 'is_featured' => true]);
        $customer = User::factory()->create(['user_type' => 'customer']);
        $this->deliveredOrder($restaurant, $customer, $noodles, 3);

        $row = $this->listingRow($restaurant);
        $this->assertSame([
            'product_id' => $noodles->id,
            'name' => 'Chicken noodles',
            'price' => 240,
            'label' => 'Chicken noodles · ₹240',
        ], array_merge($row['signature_dish'], ['price' => (int) $row['signature_dish']['price']]));

        // A sold-out dish is never advertised; the next pick is the featured one.
        $noodles->update(['is_available' => false]);
        Carbon::setTestNow(now()->addHour());
        $this->assertSame('Featured soup · ₹120', $this->listingRow($restaurant)['signature_dish']['label']);
    }

    public function test_signature_dish_falls_back_to_bestseller_flag_then_featured_and_is_null_otherwise(): void
    {
        $flagged = $this->makeRestaurant();
        $this->makeDish($flagged, ['name' => 'Plain dal', 'price' => 90]);
        $this->makeDish($flagged, ['name' => 'Featured roll', 'price' => 110, 'is_featured' => true]);
        $this->makeDish($flagged, ['name' => 'House biryani', 'price' => 249.5, 'meta' => ['is_bestseller' => true]]);

        $plain = $this->makeRestaurant();
        $this->makeDish($plain, ['name' => 'Just a dish', 'price' => 80]);

        $rows = collect($this->getJson('/api/v1/food/restaurants?latitude='.self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->json('data.data'))->keyBy('id');

        // Whole rupees with the client rule (50 paise rounds down).
        $this->assertSame('House biryani · ₹249', $rows[$flagged->id]['signature_dish']['label']);
        $this->assertNull($rows[$plain->id]['signature_dish']);
    }

    public function test_signature_dishes_are_loaded_with_a_constant_number_of_queries(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/food/restaurants?latitude='.self::LAT.'&longitude='.self::LNG)->assertOk();
            $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "products"'))->count();
            DB::disableQueryLog();

            return $queries;
        };

        $first = $this->makeRestaurant();
        $this->makeDish($first, ['is_featured' => true]);
        $single = $count();

        foreach (range(1, 3) as $i) {
            $this->makeDish($this->makeRestaurant(), ['is_featured' => true]);
        }

        $this->assertSame($single, $count());
    }

    public function test_detail_exposes_the_outlet_fssai_licence(): void
    {
        $restaurant = $this->makeRestaurant(['fssai_license_number' => '22025010002429']);

        $this->getJson("/api/v1/food/restaurants/{$restaurant->id}")
            ->assertOk()
            ->assertJsonPath('data.fssai_license_number', '22025010002429')
            // The vendor's KYC fields never leak through the restaurant.
            ->assertJsonMissingPath('data.vendor.fssai_number');
    }

    public function test_vendor_profile_fssai_number_is_validated_and_synced_to_the_restaurant(): void
    {
        $vendor = $this->makeVendorWithOutlet();
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/profile', ['fssai_number' => '12345'])
            ->assertStatus(422)
            ->assertJsonPath('errors.fssai_number.0', 'The FSSAI licence number must be exactly 14 digits.');

        $this->putJson('/api/v1/vendor/profile', ['fssai_number' => '2202 5010 0024 29'])->assertOk();

        $this->assertSame('22025010002429', $vendor->fresh()->fssai_number);
        $restaurant = Restaurant::where('vendor_id', $vendor->id)->firstOrFail();
        $this->assertSame('22025010002429', $restaurant->fssai_license_number);

        // An unchanged legacy value (not 14 digits) does not block other edits.
        DB::table('vendors')->where('id', $vendor->id)->update(['fssai_number' => 'FSSAI-OLD']);
        Sanctum::actingAs($vendor->fresh()->user, ['*']);
        $this->putJson('/api/v1/vendor/profile', ['fssai_number' => 'FSSAI-OLD', 'owner_name' => 'New Owner'])->assertOk();
        $this->assertSame('22025010002429', $restaurant->fresh()->fssai_license_number);
    }

    public function test_kyc_change_keeps_an_outlet_licence_set_by_an_admin(): void
    {
        $vendor = $this->makeVendorWithOutlet(['fssai_number' => '11111111111111']);
        $main = Restaurant::where('vendor_id', $vendor->id)->firstOrFail();
        $this->assertSame('11111111111111', $main->fssai_license_number);

        $branch = $vendor->restaurants()->create(['name' => 'Branch', 'slug' => 'branch-'.Str::random(4), 'fssai_license_number' => '33333333333333']);

        $vendor->update(['fssai_number' => '22222222222222']);

        $this->assertSame('22222222222222', $main->fresh()->fssai_license_number);
        $this->assertSame('33333333333333', $branch->fresh()->fssai_license_number);
    }

    public function test_admin_outlet_form_validates_and_saves_the_fssai_licence(): void
    {
        $vendor = $this->makeVendorWithOutlet(['fssai_number' => '11111111111111']);
        $restaurant = Restaurant::where('vendor_id', $vendor->id)->firstOrFail();
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->putJson("/api/v1/admin/restaurants/{$restaurant->id}", ['fssai_license_number' => '1234567890123A'])
            ->assertStatus(422)
            ->assertJsonPath('errors.fssai_license_number.0', 'The FSSAI licence number must be exactly 14 digits.');

        $this->putJson("/api/v1/admin/restaurants/{$restaurant->id}", ['fssai_license_number' => '2202 5010 0024 29'])
            ->assertOk()
            ->assertJsonPath('data.fssai_license_number', '22025010002429');

        $this->putJson("/api/v1/admin/restaurants/{$restaurant->id}", ['fssai_license_number' => null])->assertOk();
        $this->assertNull($restaurant->fresh()->fssai_license_number);

        // A new outlet for the vendor starts with the vendor's KYC licence.
        $created = $this->postJson('/api/v1/admin/restaurants', [
            'vendor_id' => $vendor->id,
            'name' => 'Second Kitchen',
        ])->assertCreated();
        $this->assertSame('11111111111111', $created->json('data.fssai_license_number'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeRestaurant(array $overrides = []): Restaurant
    {
        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor', 'is_active' => true])->id,
            'business_name' => 'Shahi '.Str::random(4),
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
            'name' => 'Shahi Darbar '.Str::random(4),
            'slug' => 'shahi-'.Str::random(6),
            'address' => 'Station Road, Soro, Balasore, Odisha 756045',
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'is_open' => true,
            'opening_hours' => array_map(fn (int $day) => ['day' => $day, 'open' => '09:00', 'close' => '23:00', 'closed' => false], range(0, 6)),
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
            'category_id' => Category::firstOrCreate(['slug' => 'mains'], ['name' => 'Mains', 'type' => 'food', 'is_active' => true])->id,
            'name' => 'Dish '.Str::random(4),
            'slug' => 'dish-'.Str::random(8),
            'sku' => 'SKU_'.Str::random(8),
            'price' => 200,
            'type' => 'food',
            'is_active' => true,
            'is_available' => true,
        ], $overrides));
    }

    private function deliveredOrder(Restaurant $restaurant, User $customer, Product $dish, int $quantity): void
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
            'subtotal' => 240,
            'total_amount' => 240,
            'confirmed_at' => now()->subDay(),
            'ready_at' => now()->subDay()->addMinutes(15),
            'delivered_at' => now()->subDay()->addHour(),
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $dish->id,
            'product_name' => $dish->name,
            'unit_price' => 240,
            'price_snapshot' => 240,
            'quantity' => $quantity,
            'line_total' => 240 * $quantity,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function coupon(array $attributes): Coupon
    {
        return Coupon::create(array_merge([
            'code' => Str::upper(Str::random(8)),
            'name' => 'Offer',
            'type' => 'fixed',
            'value' => 50,
            'min_order_amount' => 0,
            'service' => 'food',
            'is_active' => true,
            'status' => 'active',
        ], $attributes));
    }

    /**
     * @return array<string, mixed>
     */
    private function listingRow(Restaurant $restaurant): array
    {
        $rows = $this->getJson('/api/v1/food/restaurants?latitude='.self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->json('data.data');

        return collect($rows)->firstWhere('id', $restaurant->id);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeVendorWithOutlet(array $attributes = []): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor']);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $vendor = Vendor::create(array_merge([
            'user_id' => $user->id,
            'business_name' => 'Fresh '.Str::random(5),
            'owner_name' => 'Owner',
            'email' => Str::random(6).'@example.com',
            'phone' => '9898989898',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'commission_rate' => 10,
            'is_active' => true,
        ], $attributes));
        $vendor->ensureOutlet();

        return $vendor;
    }

    private function makeSuperAdmin(): User
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
