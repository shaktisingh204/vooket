<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Category;
use App\Models\FareRule;
use App\Models\FeatureFlag;
use App\Models\LoyaltyRule;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Zone;
use Database\Seeders\ZoneSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformBootstrapCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_loads_production_defaults_without_zones_or_demo_data(): void
    {
        $this->artisan('platform:bootstrap')->assertSuccessful();

        $this->assertTrue(Role::where('slug', 'super_admin')->exists());
        $this->assertTrue(Role::where('slug', 'dark_store_staff')->exists());
        $this->assertTrue(Role::where('slug', 'super_admin')->first()->permissions()->where('slug', 'integrations.update')->exists());

        $this->assertSame('15', AppSetting::where('key', 'food_commission')->value('value'));
        $this->assertTrue(AppSetting::where('key', 'platform_logo')->exists());
        $this->assertTrue(FeatureFlag::where('key', 'rides_enabled')->exists());
        $this->assertSame(3, TaxRule::count());
        $this->assertSame(3, LoyaltyRule::count());

        $this->assertSame(count(ZoneSeeder::defaultVehicleTypes()), VehicleType::count());
        $this->assertSame(VehicleType::count(), FareRule::whereNull('zone_id')->count());
        $this->assertTrue(Category::where('slug', 'rides-car')->where('type', 'rides')->exists());
        $this->assertSame(0, Category::whereNotNull('image')->count(), 'Production categories never get placeholder images.');

        // Placeholder support contacts are blank, not the demo values.
        $this->assertSame('', (string) AppSetting::where('key', 'support_phone')->value('value'));
        $this->assertSame('', (string) AppSetting::where('key', 'support_email')->value('value'));

        $this->assertSame(0, Zone::count());
        // Only the local/testing bootstrap admin, no demo customers or vendors.
        $this->assertSame(0, User::where('user_type', '!=', 'admin')->count());
    }

    public function test_a_rerun_never_regrants_a_permission_an_admin_revoked(): void
    {
        $this->artisan('platform:bootstrap')->assertSuccessful();

        $operations = Role::where('slug', 'operations_admin')->first();
        $delete = Permission::where('slug', 'categories.delete')->first();
        $this->assertTrue($operations->permissions()->whereKey($delete->id)->exists());

        // An admin narrows the role and renames it.
        $operations->permissions()->detach($delete->id);
        $operations->update(['name' => 'Ops (city team)']);

        $this->artisan('platform:bootstrap')->assertSuccessful();

        $operations->refresh();
        $this->assertFalse($operations->permissions()->whereKey($delete->id)->exists(), 'A revoked permission must not be re-granted on deploy.');
        $this->assertSame('Ops (city team)', $operations->name);
        $this->assertTrue($operations->permissions()->where('slug', 'categories.view')->exists());

        // Super admin keeps every permission.
        $this->assertSame(Permission::count(), Role::where('slug', 'super_admin')->first()->permissions()->count());
    }

    public function test_it_is_idempotent_and_never_overwrites_admin_changes(): void
    {
        $this->artisan('platform:bootstrap')->assertSuccessful();

        AppSetting::where('key', 'food_commission')->update(['value' => '22']);
        AppSetting::where('key', 'support_phone')->update(['value' => '+91 11111 22222']);
        FeatureFlag::where('key', 'rides_enabled')->update(['enabled' => false]);
        TaxRule::where('service', 'food')->update(['name' => 'Food GST (custom)', 'rate' => 12]);
        $bike = VehicleType::where('code', 'bike')->first();
        FareRule::where('vehicle_type_id', $bike->id)->update(['base_fare' => 45]);
        Category::where('slug', 'rides-bike')->first()->delete();

        $counts = [
            'settings' => AppSetting::count(),
            'tax' => TaxRule::count(),
            'loyalty' => LoyaltyRule::count(),
            'fares' => FareRule::count(),
            'vehicles' => VehicleType::count(),
            'categories' => Category::withTrashed()->count(),
        ];

        $this->artisan('platform:bootstrap')->assertSuccessful();

        $this->assertSame('22', AppSetting::where('key', 'food_commission')->value('value'));
        $this->assertSame('+91 11111 22222', AppSetting::where('key', 'support_phone')->value('value'));
        $this->assertFalse((bool) FeatureFlag::where('key', 'rides_enabled')->value('enabled'));
        $this->assertSame('12.00', (string) TaxRule::where('service', 'food')->value('rate'));
        $this->assertSame('45.00', (string) FareRule::where('vehicle_type_id', $bike->id)->value('base_fare'));
        $this->assertNull(Category::where('slug', 'rides-bike')->first(), 'A category the admin deleted stays deleted.');

        $this->assertSame($counts, [
            'settings' => AppSetting::count(),
            'tax' => TaxRule::count(),
            'loyalty' => LoyaltyRule::count(),
            'fares' => FareRule::count(),
            'vehicles' => VehicleType::count(),
            'categories' => Category::withTrashed()->count(),
        ]);
    }

    public function test_skip_categories_option(): void
    {
        $this->artisan('platform:bootstrap', ['--skip-categories' => true])->assertSuccessful();

        $this->assertSame(0, Category::count());
        $this->assertTrue(VehicleType::exists());
    }

    public function test_production_run_requires_confirmation(): void
    {
        $this->app['env'] = 'production';
        $settingsBefore = AppSetting::count();

        $this->artisan('platform:bootstrap')
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->assertFailed();

        $this->assertSame($settingsBefore, AppSetting::count());
        $this->assertSame(0, Role::count());
        $this->assertSame(0, VehicleType::count());

        $this->artisan('platform:bootstrap', ['--force' => true])->assertSuccessful();
        $this->assertTrue(AppSetting::where('key', 'food_commission')->exists());
        $this->assertTrue(VehicleType::exists());
    }
}
