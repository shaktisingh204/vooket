<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A business name, logo or cover changed from the vendor app/web (or by an
 * admin) must reach the restaurant/store row customers read.
 */
class VendorBrandingSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_name_logo_and_cover_reach_the_single_restaurant(): void
    {
        $vendor = $this->makeVendor('restaurant');
        // Like the demo seed: the outlet carries its own images.
        $vendor->restaurants()->update(['logo' => '/storage/seed/old-logo.png', 'cover_image' => '/storage/seed/old-cover.png']);

        Sanctum::actingAs($vendor->user, ['*']);
        $this->putJson('/api/v1/vendor/profile', [
            'business_name' => 'Spice Garden',
            'logo' => 'https://cdn.example.com/new-logo.png',
            'cover_image' => 'https://cdn.example.com/new-cover.png',
        ])->assertOk();

        $restaurant = Restaurant::where('vendor_id', $vendor->id)->firstOrFail();
        $this->assertSame('Spice Garden', $restaurant->name);
        $this->assertSame('https://cdn.example.com/new-logo.png', $restaurant->logo);
        $this->assertSame('https://cdn.example.com/new-cover.png', $restaurant->cover_image);

        // The customer-facing restaurant detail shows the new branding.
        $this->getJson("/api/v1/food/restaurants/{$restaurant->id}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Spice Garden')
            ->assertJsonPath('data.logo', 'https://cdn.example.com/new-logo.png');
    }

    public function test_profile_branding_reaches_the_single_store(): void
    {
        $vendor = $this->makeVendor('grocery');
        $vendor->stores()->update(['logo' => '/storage/seed/store.png']);

        Sanctum::actingAs($vendor->user, ['*']);
        $this->putJson('/api/v1/vendor/profile', [
            'business_name' => 'Daily Basket',
            'logo' => 'https://cdn.example.com/basket.png',
        ])->assertOk();

        $store = Store::where('vendor_id', $vendor->id)->firstOrFail();
        $this->assertSame('Daily Basket', $store->name);
        $this->assertSame('https://cdn.example.com/basket.png', $store->logo);
    }

    public function test_unchanged_branding_does_not_overwrite_outlet_values(): void
    {
        $vendor = $this->makeVendor('restaurant');
        $vendor->restaurants()->update(['name' => 'Admin Given Name', 'logo' => '/storage/seed/outlet.png']);

        // vendor-web resends every field, including the current name and an empty logo.
        Sanctum::actingAs($vendor->user, ['*']);
        $this->putJson('/api/v1/vendor/profile', [
            'business_name' => $vendor->business_name,
            'logo' => '',
            'phone' => '9000000001',
        ])->assertOk();

        $restaurant = Restaurant::where('vendor_id', $vendor->id)->firstOrFail();
        $this->assertSame('Admin Given Name', $restaurant->name);
        $this->assertSame('/storage/seed/outlet.png', $restaurant->getRawOriginal('logo'));
    }

    public function test_multi_outlet_vendor_only_updates_outlets_carrying_the_old_value(): void
    {
        $vendor = $this->makeVendor('restaurant');
        $oldName = $vendor->business_name;
        $vendor->restaurants()->create([
            'name' => 'Branch Two', 'slug' => 'branch-two-'.Str::random(4), 'logo' => '/storage/seed/branch.png',
        ]);

        Sanctum::actingAs($vendor->user, ['*']);
        $this->putJson('/api/v1/vendor/profile', [
            'business_name' => 'Renamed Kitchen',
            'logo' => 'https://cdn.example.com/k.png',
        ])->assertOk();

        $names = Restaurant::where('vendor_id', $vendor->id)->orderBy('id')->pluck('name')->all();
        $this->assertSame(['Renamed Kitchen', 'Branch Two'], $names);
        $this->assertNotSame($oldName, $names[0]);
        $branch = Restaurant::where('vendor_id', $vendor->id)->where('name', 'Branch Two')->firstOrFail();
        $this->assertSame('/storage/seed/branch.png', $branch->getRawOriginal('logo'));
    }

    public function test_outlet_cover_falls_back_to_vendor_cover_before_a_logo(): void
    {
        $vendor = $this->makeVendor('restaurant');
        $vendor->update(['cover_image' => 'https://cdn.example.com/vendor-cover.png']);
        $vendor->restaurants()->update(['logo' => 'https://cdn.example.com/outlet-logo.png', 'cover_image' => null]);

        $restaurant = Restaurant::where('vendor_id', $vendor->id)->firstOrFail();
        $this->assertSame('https://cdn.example.com/vendor-cover.png', $restaurant->cover_image);

        $vendor->update(['cover_image' => null]);
        $this->assertSame('https://cdn.example.com/outlet-logo.png', $restaurant->fresh()->cover_image);
    }

    public function test_admin_rename_of_the_only_outlet_updates_the_vendor_business_name(): void
    {
        $vendor = $this->makeVendor('restaurant');
        $restaurant = Restaurant::where('vendor_id', $vendor->id)->firstOrFail();

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $this->putJson("/api/v1/admin/restaurants/{$restaurant->id}", ['name' => 'Admin Renamed'])->assertOk();

        $this->assertSame('Admin Renamed', $vendor->fresh()->business_name);

        // A later vendor-web save resending that name keeps the outlet name.
        Sanctum::actingAs($vendor->user, ['*']);
        $this->putJson('/api/v1/vendor/profile', ['business_name' => 'Admin Renamed'])->assertOk();
        $this->assertSame('Admin Renamed', $restaurant->fresh()->name);
    }

    private function makeVendor(string $type): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor']);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $vendor = Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Fresh '.Str::random(5),
            'owner_name' => 'Owner',
            'email' => Str::random(6).'@example.com',
            'phone' => '9898989898',
            'vendor_type' => $type,
            'status' => 'approved',
            'commission_rate' => 10,
            'is_active' => true,
        ]);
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
