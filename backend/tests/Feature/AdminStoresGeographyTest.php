<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\District;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminStoresGeographyTest extends TestCase
{
    use RefreshDatabase;

    private District $baleswar;

    private District $bhadrak;

    private Zone $soro;

    private Zone $bhadrakZone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->baleswar = District::factory()->create(['name' => 'Baleswar']);
        $this->bhadrak = District::factory()->create(['name' => 'Bhadrak', 'state_id' => $this->baleswar->state_id]);
        $this->soro = Zone::create(['name' => 'Soro', 'code' => 'SORO', 'district_id' => $this->baleswar->id]);
        $this->bhadrakZone = Zone::create(['name' => 'Bhadrak Town', 'code' => 'BDK', 'district_id' => $this->bhadrak->id]);
    }

    private function actingAsAdmin(): void
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $role->permissions()->attach(
            Permission::create(['name' => 'Categories View', 'slug' => 'categories.view', 'module' => 'categories'])->id
        );

        $admin = User::factory()->create();
        $admin->roles()->attach($role->id);
        Sanctum::actingAs($admin, ['*']);
    }

    private function vendor(string $type, ?Zone $zone = null, string $name = 'Vendor'): Vendor
    {
        return Vendor::create([
            'user_id' => User::factory()->create()->id,
            'business_name' => $name,
            'vendor_type' => $type,
            'owner_name' => 'Owner',
            'phone' => '9000000000',
            'status' => 'approved',
            'zone_id' => $zone?->id,
        ]);
    }

    public function test_restaurant_list_filters_by_state_district_and_zone(): void
    {
        $this->actingAsAdmin();
        $dalma = $this->vendor('restaurant', $this->soro, 'Dalma Ghara')->ensureOutlet();
        $ffc = $this->vendor('restaurant', $this->bhadrakZone, 'FFC')->ensureOutlet();

        $this->getJson('/api/v1/admin/restaurants?district_id='.$this->baleswar->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $dalma->id)
            ->assertJsonPath('data.0.zone.name', 'Soro')
            ->assertJsonPath('data.0.district.name', 'Baleswar')
            ->assertJsonPath('data.0.vendor_id', $dalma->vendor_id);

        $this->getJson('/api/v1/admin/restaurants?zone_id='.$this->bhadrakZone->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ffc->id);

        $this->getJson('/api/v1/admin/restaurants?state_id='.$this->baleswar->state_id)
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_grocery_list_hides_dark_stores_and_dark_list_shows_only_them(): void
    {
        $this->actingAsAdmin();
        $vendor = $this->vendor('grocery', $this->soro);
        $regular = $vendor->stores()->create(['name' => 'Corner Shop', 'slug' => 'corner', 'store_type' => 'local']);
        $dark = $vendor->stores()->create(['name' => 'Hub', 'slug' => 'hub', 'store_type' => 'supermarket', 'is_dark_store' => true]);

        $this->getJson('/api/v1/admin/stores?dark=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $regular->id);
        $this->getJson('/api/v1/admin/stores?dark=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $dark->id);
    }

    public function test_admin_creates_a_grocery_store_in_a_zone(): void
    {
        $this->actingAsAdmin();
        $operator = $this->vendor('grocery');

        $response = $this->postJson('/api/v1/admin/stores', [
            'vendor_id' => $operator->id,
            'name' => 'Soro Fresh',
            'store_type' => 'supermarket',
            'zone_id' => $this->soro->id,
            'district_id' => $this->baleswar->id,
            'state_id' => $this->baleswar->state_id,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.is_open', false)
            ->assertJsonPath('data.zone.name', 'Soro')
            ->assertJsonPath('data.district.name', 'Baleswar');

        $this->assertDatabaseHas('stores', [
            'name' => 'Soro Fresh',
            'zone_id' => $this->soro->id,
            'district_id' => $this->baleswar->id,
            'state_id' => $this->baleswar->state_id,
        ]);
    }

    public function test_the_outlet_form_cannot_create_a_dark_store(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/admin/stores', [
            'vendor_id' => $this->vendor('grocery')->id,
            'name' => 'Sneaky Hub',
            'store_type' => Store::TYPE_DARK_STORE,
            'zone_id' => $this->soro->id,
        ])->assertStatus(422)->assertJsonValidationErrors('store_type', 'errors');
    }

    public function test_outlet_location_must_be_consistent(): void
    {
        $this->actingAsAdmin();
        $vendor = $this->vendor('restaurant');

        $this->postJson('/api/v1/admin/restaurants', [
            'vendor_id' => $vendor->id,
            'name' => 'Wrong Place',
            'district_id' => $this->baleswar->id,
            'zone_id' => $this->bhadrakZone->id,
        ])->assertStatus(422)->assertJsonValidationErrors('zone_id', 'errors');

        $this->postJson('/api/v1/admin/restaurants', [
            'vendor_id' => $this->vendor('grocery')->id,
            'name' => 'Not A Restaurant Vendor',
            'zone_id' => $this->soro->id,
        ])->assertStatus(422)->assertJsonValidationErrors('vendor_id', 'errors');
    }

    public function test_admin_moves_a_restaurant_to_another_zone(): void
    {
        $this->actingAsAdmin();
        $restaurant = $this->vendor('restaurant', $this->soro)->ensureOutlet();

        $this->putJson("/api/v1/admin/restaurants/{$restaurant->id}", ['zone_id' => $this->bhadrakZone->id, 'cuisine_type' => 'Odia'])
            ->assertOk()
            ->assertJsonPath('data.zone.name', 'Bhadrak Town')
            ->assertJsonPath('data.district.name', 'Bhadrak')
            ->assertJsonPath('data.cuisine_type', 'Odia');
    }

    public function test_products_and_categories_filter_by_outlet_district(): void
    {
        $this->actingAsAdmin();
        $soroOutlet = $this->vendor('restaurant', $this->soro)->ensureOutlet();
        $bhadrakOutlet = $this->vendor('restaurant', $this->bhadrakZone)->ensureOutlet();
        $sweets = Category::factory()->create(['name' => 'Sweets']);
        $snacks = Category::factory()->create(['name' => 'Snacks']);

        $inSoro = Product::create(['vendor_id' => $soroOutlet->vendor_id, 'restaurant_id' => $soroOutlet->id, 'category_id' => $sweets->id, 'name' => 'Rasagola', 'slug' => 'rasagola', 'type' => 'food', 'price' => 20]);
        Product::create(['vendor_id' => $bhadrakOutlet->vendor_id, 'restaurant_id' => $bhadrakOutlet->id, 'category_id' => $snacks->id, 'name' => 'Pakoda', 'slug' => 'pakoda', 'type' => 'food', 'price' => 30]);

        $this->getJson('/api/v1/admin/products?district_id='.$this->baleswar->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inSoro->id);

        $this->getJson('/api/v1/admin/categories?district_id='.$this->baleswar->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sweets->id);
    }

    public function test_categories_filter_by_store(): void
    {
        $this->actingAsAdmin();
        $first = $this->vendor('restaurant', $this->soro)->ensureOutlet();
        $second = $this->vendor('restaurant', $this->soro, 'Other')->ensureOutlet();
        $sweets = Category::factory()->create(['name' => 'Sweets']);
        $snacks = Category::factory()->create(['name' => 'Snacks']);
        $linked = Category::factory()->create(['name' => 'Thali']);
        $first->categories()->attach($linked->id);

        Product::create(['vendor_id' => $first->vendor_id, 'restaurant_id' => $first->id, 'category_id' => $sweets->id, 'name' => 'Rasagola', 'slug' => 'rasagola', 'type' => 'food', 'price' => 20]);
        Product::create(['vendor_id' => $second->vendor_id, 'restaurant_id' => $second->id, 'category_id' => $sweets->id, 'name' => 'Chhena Poda', 'slug' => 'chhena-poda', 'type' => 'food', 'price' => 40]);
        Product::create(['vendor_id' => $second->vendor_id, 'restaurant_id' => $second->id, 'category_id' => $snacks->id, 'name' => 'Pakoda', 'slug' => 'pakoda', 'type' => 'food', 'price' => 30]);

        $rows = collect($this->getJson('/api/v1/admin/categories?vendor_id='.$first->vendor_id)->assertOk()->json('data'));

        $this->assertEqualsCanonicalizing(['Sweets', 'Thali'], $rows->pluck('name')->all());
        $this->assertSame(1, $rows->firstWhere('name', 'Sweets')['products_count']);
    }

    public function test_admin_vendor_list_filters_by_district(): void
    {
        $this->actingAsAdmin();
        $dalma = $this->vendor('restaurant', $this->soro, 'Dalma Ghara');
        $this->vendor('restaurant', $this->bhadrakZone, 'FFC');

        $this->getJson('/api/v1/admin/vendors?district_id='.$this->baleswar->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $dalma->id)
            ->assertJsonPath('data.0.zone.name', 'Soro');
    }

    public function test_vendor_registers_with_state_district_and_zone(): void
    {
        Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);

        $this->postJson('/api/v1/auth/vendor/register', [
            'vendor_type' => 'grocery',
            'business_name' => 'Soro Mart',
            'owner_name' => 'Asha',
            'email' => 'soro@example.com',
            'phone' => '9811111111',
            'password' => 'secret123',
            'state_id' => $this->baleswar->state_id,
            'district_id' => $this->baleswar->id,
            'zone_id' => $this->soro->id,
        ])->assertCreated();

        $this->assertDatabaseHas('vendors', [
            'business_name' => 'Soro Mart',
            'zone_id' => $this->soro->id,
            'district_id' => $this->baleswar->id,
            'state_id' => $this->baleswar->state_id,
        ]);
    }

    public function test_vendor_registration_rejects_a_zone_outside_the_district(): void
    {
        Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);

        $this->postJson('/api/v1/auth/vendor/register', [
            'vendor_type' => 'grocery',
            'business_name' => 'Soro Mart',
            'owner_name' => 'Asha',
            'email' => 'soro@example.com',
            'phone' => '9811111111',
            'password' => 'secret123',
            'district_id' => $this->baleswar->id,
            'zone_id' => $this->bhadrakZone->id,
        ])->assertStatus(422)->assertJsonValidationErrors('zone_id', 'errors');

        $this->assertDatabaseCount('vendors', 0);
    }

    public function test_vendors_cannot_register_as_a_dark_store(): void
    {
        Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);

        $this->postJson('/api/v1/auth/vendor/register', [
            'vendor_type' => Store::TYPE_DARK_STORE,
            'business_name' => 'Sneaky Hub',
            'owner_name' => 'Asha',
            'email' => 'hub@example.com',
            'phone' => '9811111112',
            'password' => 'secret123',
        ])->assertStatus(422)->assertJsonValidationErrors('vendor_type', 'errors');
    }

    public function test_vendor_changes_zone_from_profile_and_outlet_follows(): void
    {
        // Still onboarding (not yet live), so the vendor may re-pick its zone.
        $vendor = $this->vendor('grocery', $this->soro);
        $vendor->update(['status' => 'pending']);
        $vendor->user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor'])->id);
        $store = $vendor->ensureOutlet();
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/profile', [
            'state_id' => $this->bhadrak->state_id,
            'district_id' => $this->bhadrak->id,
            'zone_id' => $this->bhadrakZone->id,
            'latitude' => 21.05,
            'longitude' => 86.5,
        ])->assertOk()->assertJsonPath('data.zone_id', $this->bhadrakZone->id);

        $this->assertDatabaseHas('stores', ['id' => $store->id, 'zone_id' => $this->bhadrakZone->id, 'district_id' => $this->bhadrak->id]);
        $this->assertFalse((bool) $store->fresh()->is_dark_store);
    }

    public function test_an_approved_vendor_cannot_move_itself_to_another_zone(): void
    {
        $vendor = $this->vendor('grocery', $this->soro);
        $vendor->user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor'])->id);
        $store = $vendor->ensureOutlet();
        Sanctum::actingAs($vendor->user, ['*']);

        // e.g. Soro is paused; the live store tries to hop to Bhadrak.
        $this->putJson('/api/v1/vendor/profile', [
            'state_id' => $this->bhadrak->state_id,
            'district_id' => $this->bhadrak->id,
            'zone_id' => $this->bhadrakZone->id,
            'business_name' => 'Renamed Mart',
        ])->assertOk()->assertJsonPath('data.zone_id', $this->soro->id);

        $this->assertDatabaseHas('vendors', ['id' => $vendor->id, 'zone_id' => $this->soro->id, 'district_id' => $this->baleswar->id, 'business_name' => 'Renamed Mart']);
        $this->assertDatabaseHas('stores', ['id' => $store->id, 'zone_id' => $this->soro->id]);
    }

    public function test_a_vendor_cannot_pick_an_inactive_zone_or_one_without_its_service(): void
    {
        Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $this->bhadrakZone->update(['is_active' => false]);

        $register = fn (array $overrides) => $this->postJson('/api/v1/auth/vendor/register', array_merge([
            'vendor_type' => 'grocery',
            'business_name' => 'Bhadrak Mart',
            'owner_name' => 'Asha',
            'email' => 'bdk@example.com',
            'phone' => '9811111113',
            'password' => 'secret123',
            'district_id' => $this->bhadrak->id,
            'zone_id' => $this->bhadrakZone->id,
        ], $overrides));

        $register([])->assertStatus(422)->assertJsonValidationErrors('zone_id', 'errors');

        $this->soro->update(['grocery_enabled' => false]);
        $register(['district_id' => $this->baleswar->id, 'zone_id' => $this->soro->id])
            ->assertStatus(422)->assertJsonValidationErrors('zone_id', 'errors');

        $pending = $this->vendor('grocery', null);
        $pending->update(['status' => 'pending']);
        $pending->user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor'])->id);
        Sanctum::actingAs($pending->user, ['*']);
        $this->putJson('/api/v1/vendor/profile', ['zone_id' => $this->bhadrakZone->id])
            ->assertStatus(422)->assertJsonValidationErrors('zone_id', 'errors');

        $this->assertNull($pending->fresh()->zone_id);
        $this->assertDatabaseMissing('vendors', ['business_name' => 'Bhadrak Mart']);
    }
}
