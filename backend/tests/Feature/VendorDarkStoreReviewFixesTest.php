<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorChangeRequest;
use App\Models\Zone;
use App\Services\Dispatch\DeliveryPartnerEligibilityService;
use App\Services\Maps\ZoneService;
use App\Services\WeeklyOperatingHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ApprovesVendorChanges;
use Tests\TestCase;

/**
 * Regression tests for the vendor / dark-store review findings.
 */
class VendorDarkStoreReviewFixesTest extends TestCase
{
    use ApprovesVendorChanges, RefreshDatabase;

    // ------------------------------------------------------------ admin gate

    public function test_vendor_and_dark_store_staff_cannot_reach_admin_categories(): void
    {
        $view = Permission::firstOrCreate(['slug' => 'categories.view'], ['name' => 'Categories View', 'module' => 'categories']);
        $update = Permission::firstOrCreate(['slug' => 'categories.update'], ['name' => 'Categories Update', 'module' => 'categories']);
        $category = Category::factory()->create(['name' => 'Fruits']);

        foreach (['vendor', 'dark_store_staff'] as $slug) {
            $role = Role::firstOrCreate(['slug' => $slug], ['name' => Str::headline($slug), 'is_system' => true]);
            $role->permissions()->syncWithoutDetaching([$view->id, $update->id]);

            $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
            $user->roles()->attach($role);
            Sanctum::actingAs($user, ['*']);

            $this->getJson('/api/v1/admin/me')->assertForbidden();
            $this->getJson('/api/v1/admin/categories')->assertForbidden();
            $this->putJson("/api/v1/admin/categories/{$category->id}", ['name' => 'Hijacked'])->assertForbidden();
            $this->postJson('/api/v1/admin/categories/bulk', [])->assertForbidden();
        }

        $this->assertSame('Fruits', $category->fresh()->name);
    }

    // ------------------------------------------------- product outlet scoping

    public function test_vendor_cannot_create_a_product_in_another_vendors_store(): void
    {
        $owner = $this->makeVendor('grocery');
        $victim = $this->makeVendor('grocery');
        $victimStore = Store::where('vendor_id', $victim->id)->firstOrFail();
        $category = Category::factory()->create(['type' => 'grocery']);

        Sanctum::actingAs($owner->user, ['*']);

        $this->postJson('/api/v1/vendor/products', [
            'name' => 'Planted Item',
            'category_id' => $category->id,
            'price' => 10,
            'store_id' => $victimStore->id,
        ])->assertStatus(422)->assertJsonValidationErrors('store_id', 'errors');

        $this->assertDatabaseMissing('products', ['store_id' => $victimStore->id]);

        // Own store (explicit or defaulted) still works.
        $ownStore = Store::where('vendor_id', $owner->id)->firstOrFail();
        $this->postJson('/api/v1/vendor/products', [
            'name' => 'Own Item',
            'category_id' => $category->id,
            'price' => 10,
            'store_id' => $ownStore->id,
        ])->assertCreated()->assertJsonPath('data.store_id', $ownStore->id);
    }

    public function test_vendor_cannot_create_a_product_in_another_vendors_restaurant(): void
    {
        $owner = $this->makeVendor('restaurant');
        $victim = $this->makeVendor('restaurant');
        $victimRestaurant = Restaurant::where('vendor_id', $victim->id)->firstOrFail();
        $category = Category::factory()->create(['type' => 'food']);

        Sanctum::actingAs($owner->user, ['*']);

        $this->postJson('/api/v1/vendor/products', [
            'name' => 'Planted Dish',
            'category_id' => $category->id,
            'price' => 10,
            'restaurant_id' => $victimRestaurant->id,
        ])->assertStatus(422)->assertJsonValidationErrors('restaurant_id', 'errors');

        $this->assertDatabaseMissing('products', ['restaurant_id' => $victimRestaurant->id]);
    }

    public function test_public_menu_hides_products_owned_by_another_vendor(): void
    {
        $owner = $this->makeVendor('restaurant');
        $victim = $this->makeVendor('restaurant');
        $victimRestaurant = Restaurant::where('vendor_id', $victim->id)->firstOrFail();
        $category = Category::factory()->create(['type' => 'food', 'is_active' => true]);

        // A pre-existing mismatched row (created before the validation fix).
        Product::create([
            'vendor_id' => $owner->id,
            'restaurant_id' => $victimRestaurant->id,
            'category_id' => $category->id,
            'type' => 'food',
            'name' => 'Planted Dish',
            'slug' => 'planted-dish-'.Str::lower(Str::random(5)),
            'price' => 10,
            'is_active' => true,
            'is_available' => true,
        ]);
        Product::create([
            'vendor_id' => $victim->id,
            'restaurant_id' => $victimRestaurant->id,
            'category_id' => $category->id,
            'type' => 'food',
            'name' => 'Real Dish',
            'slug' => 'real-dish-'.Str::lower(Str::random(5)),
            'price' => 10,
            'is_active' => true,
            'is_available' => true,
        ]);

        $names = collect($this->getJson("/api/v1/food/restaurants/{$victimRestaurant->id}/menu")
            ->assertOk()
            ->json('data'))
            ->flatMap(fn ($cat) => collect($cat['products'])->pluck('name'))
            ->all();

        $this->assertSame(['Real Dish'], $names);
    }

    // ----------------------------------------------------------- vendor reapply

    public function test_suspended_vendor_cannot_reset_itself_to_pending(): void
    {
        $vendor = $this->makeVendor('restaurant');
        $vendor->update(['status' => 'suspended', 'is_active' => false, 'rejection_reason' => 'Food safety complaint']);
        Sanctum::actingAs($vendor->user, ['*']);

        $this->postJson('/api/v1/auth/vendor/reapply', ['business_name' => 'New Name'])->assertStatus(422);

        $vendor->refresh();
        $this->assertSame('suspended', $vendor->status);
        $this->assertFalse((bool) $vendor->is_active);
        $this->assertSame('Food safety complaint', $vendor->rejection_reason);
    }

    public function test_approved_vendor_cannot_drop_itself_to_pending(): void
    {
        $vendor = $this->makeVendor('grocery');
        Sanctum::actingAs($vendor->user, ['*']);

        $this->postJson('/api/v1/auth/vendor/reapply', [])->assertStatus(422);
        $this->assertSame('approved', $vendor->fresh()->status);
    }

    public function test_reapply_never_lifts_an_admin_ban_on_the_user(): void
    {
        $vendor = $this->makeVendor('restaurant', 'rejected');
        $vendor->user->update(['is_active' => false, 'banned_at' => now()]);
        Sanctum::actingAs($vendor->user, ['*']);

        $this->postJson('/api/v1/auth/vendor/reapply', ['fssai_number' => '12345678901234'])->assertOk();

        $this->assertSame('pending', $vendor->fresh()->status);
        $this->assertFalse((bool) $vendor->user->fresh()->is_active);
        $this->assertNotNull($vendor->user->fresh()->banned_at);
    }

    // --------------------------------------------- multi-service partner zones

    public function test_multi_service_partner_is_eligible_in_a_secondary_vertical_zone(): void
    {
        // Food-only zone far away, grocery-only zone around the dark store.
        $this->makeZone('Food Zone', 13.20, 77.80, food: true, grocery: false);
        $groceryZone = $this->makeZone('Dark Store Zone', 12.9720, 77.5950, food: false, grocery: true);

        $partner = $this->makePartner(['food', 'grocery'], 12.9721, 77.5951);

        // The location ping resolves the zone for the primary (food) vertical.
        $this->assertNull(app(ZoneService::class)->resolve(12.9721, 77.5951, 'food'));
        $partner->update(['current_zone_id' => null]);

        $order = $this->makeGroceryOrder($groceryZone);
        $eligibility = app(DeliveryPartnerEligibilityService::class);

        $this->assertTrue($eligibility->isEligible($partner->fresh(), $order));
        $this->assertTrue($eligibility->eligibleCandidates($order)->contains('id', $partner->id));

        // Standing outside the pickup zone still excludes them.
        $partner->update(['latitude' => 13.50, 'longitude' => 78.20]);
        $this->assertFalse($eligibility->isEligible($partner->fresh(), $order));
        $this->assertFalse($eligibility->eligibleCandidates($order)->contains('id', $partner->id));
    }

    // ----------------------------------------------- legacy window vs weekly

    public function test_profile_window_change_reaches_a_saved_weekly_schedule(): void
    {
        $vendor = $this->makeVendor('restaurant');
        Sanctum::actingAs($vendor->user, ['*']);

        $hours = [];
        for ($day = 0; $day <= 6; $day++) {
            $hours[] = $day === 0
                ? ['day' => 0, 'closed' => true]
                : ['day' => $day, 'open' => $day === 6 ? '10:00' : '09:00', 'close' => '21:00'];
        }
        $this->putJson('/api/v1/vendor/hours', ['hours' => $hours])->assertOk();
        $this->approvePendingVendorChange($vendor);
        $restaurant = Restaurant::where('vendor_id', $vendor->id)->firstOrFail();

        // Re-sending the unchanged window (the form always does) keeps per-day hours.
        $this->putJson('/api/v1/vendor/profile', ['opens_at' => '09:00', 'closes_at' => '21:00'])->assertOk();
        $saved = WeeklyOperatingHours::normalizeList(WeeklyOperatingHours::extract($restaurant->fresh()->opening_hours));
        $this->assertSame('10:00', $saved[6]['open']);
        $this->assertFalse(VendorChangeRequest::where('vendor_id', $vendor->id)->pending()->exists(), 'An unchanged window is not a change request');

        // A real change moves every open day once approved; closed days stay closed.
        $this->putJson('/api/v1/vendor/profile', ['opens_at' => '11:00', 'closes_at' => '23:00'])->assertOk();
        $this->approvePendingVendorChange($vendor);
        $restaurant->refresh();
        $saved = WeeklyOperatingHours::normalizeList(WeeklyOperatingHours::extract($restaurant->opening_hours));

        $this->assertTrue($saved[0]['closed']);
        foreach (range(1, 6) as $day) {
            $this->assertSame('11:00', $saved[$day]['open']);
            $this->assertSame('23:00', $saved[$day]['close']);
        }
        $this->assertSame('11:00', substr((string) $restaurant->opens_at, 0, 5));
    }

    public function test_dark_store_window_change_reaches_a_saved_weekly_schedule(): void
    {
        $vendor = $this->makeVendor('grocery');
        $vendor->update(['is_dark_store' => true]);
        $store = Store::where('vendor_id', $vendor->id)->firstOrFail();
        $store->update([
            'is_dark_store' => true,
            'opening_hours' => WeeklyOperatingHours::normalizeList(array_map(
                fn ($day) => ['day' => $day, 'open' => '06:00', 'close' => '23:00'],
                range(0, 6),
            )),
            'opens_at' => '06:00',
            'closes_at' => '23:00',
        ]);

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->putJson("/api/v1/admin/dark-stores/{$vendor->id}", ['opens_at' => '07:00', 'closes_at' => '22:00'])
            ->assertOk();

        $saved = WeeklyOperatingHours::normalizeList(WeeklyOperatingHours::extract($store->fresh()->opening_hours));
        foreach ($saved as $row) {
            $this->assertSame('07:00', $row['open']);
            $this->assertSame('22:00', $row['close']);
        }
    }

    // ------------------------------------------------------------------ helpers

    private function makeVendor(string $type, string $status = 'approved'): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $vendor = Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Shop '.Str::random(5),
            'owner_name' => 'Owner',
            'email' => Str::random(6).'@example.com',
            'phone' => '9898989898',
            'vendor_type' => $type,
            'status' => $status,
            'commission_rate' => 10,
            'is_active' => true,
        ]);
        $vendor->ensureOutlet();

        return $vendor;
    }

    private function makeSuperAdmin(): User
    {
        $user = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']));

        return $user;
    }

    private function makeZone(string $name, float $lat, float $lng, bool $food, bool $grocery): Zone
    {
        return Zone::create([
            'name' => $name,
            'code' => 'ZONE-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => $food,
            'grocery_enabled' => $grocery,
            'ride_enabled' => false,
            'priority' => 1,
            'center_latitude' => $lat,
            'center_longitude' => $lng,
            'radius_km' => 3,
            'is_active' => true,
        ]);
    }

    /**
     * @param  list<string>  $serviceTypes
     */
    private function makePartner(array $serviceTypes, float $lat, float $lng): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => $serviceTypes[0],
            'service_types' => $serviceTypes,
            'is_online' => true,
            'is_busy' => false,
            'latitude' => $lat,
            'longitude' => $lng,
            'last_location_at' => now(),
        ]);
    }

    private function makeGroceryOrder(Zone $pickupZone): Order
    {
        $vendor = $this->makeVendor('grocery');

        $order = Order::create([
            'order_number' => 'ORD_'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => User::factory()->create(['user_type' => 'customer', 'is_active' => true])->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'grocery',
            'status' => 'READY',
            'timing_type' => 'instant',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 240,
            'delivery_fee' => 25,
            'total_amount' => 265,
        ]);
        $order->forceFill(['pickup_zone_id' => $pickupZone->id])->save();

        return $order->fresh();
    }
}
