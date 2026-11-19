<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Category;
use App\Models\Country;
use App\Models\FareRule;
use App\Models\FeatureFlag;
use App\Models\LoyaltyRule;
use App\Models\Permission;
use App\Models\ReferralRule;
use App\Models\Role;
use App\Models\TaxRule;
use App\Models\VehicleType;
use Closure;
use Database\Seeders\CategorySeeder;
use Database\Seeders\ConfigurationSeeder;
use Database\Seeders\ZoneSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Loads the platform defaults a fresh production install needs, safely:
 *
 *  - every step only CREATES what is missing and never overwrites a value an
 *    admin already changed, so it can be re-run on every deploy;
 *  - no demo data: no zones, vendors, users, orders or placeholder images,
 *    and placeholder support contacts are left blank for the admin to fill.
 *
 * Roles, permissions and the bootstrap super admin come from
 * RolePermissionSeeder, which the `platform:bootstrap` command runs first
 * (it is idempotent and already the documented production seeder).
 */
class PlatformBootstrapService
{
    /** Demo values in ConfigurationSeeder that must never reach customers. */
    private const BLANKED_PLACEHOLDER_SETTINGS = ['support_phone', 'support_email'];

    /** @var array<string, array{created: int, existing: int}> */
    private array $summary = [];

    /**
     * Run every step and return created/existing counts per section.
     *
     * @return array<string, array{created: int, existing: int}>
     */
    public function run(bool $withCategories = true): array
    {
        $this->summary = [];

        DB::transaction(fn () => $this->settings());
        DB::transaction(fn () => $this->featureFlags());
        DB::transaction(fn () => $this->rules());
        DB::transaction(fn () => $this->country());
        DB::transaction(fn () => $this->vehicleTypesAndFares());

        if ($withCategories) {
            DB::transaction(fn () => $this->categories());
        }

        return $this->summary;
    }

    /**
     * Run the role/permission seeder without undoing admin role edits.
     *
     * RolePermissionSeeder upserts role names and re-attaches its default
     * grants (categories.* for several roles). Run on every deploy, that
     * would silently re-grant a permission an admin deliberately revoked.
     * On a re-run (roles already exist) this restores every existing role's
     * name and detaches any grant of a permission that already existed
     * before the run. Brand-new permissions shipped with a release keep their
     * default grants, and super_admin always holds every permission.
     *
     * @param  Closure(): void  $seed  Runs RolePermissionSeeder.
     * @return array{created: int, existing: int}
     */
    public function rolesAndPermissions(Closure $seed): array
    {
        $roles = Role::with('permissions:id')->get()->keyBy('id');
        $existingPermissionIds = Permission::query()->pluck('id')->all();

        $seed();

        if ($roles->isNotEmpty()) {
            DB::transaction(function () use ($roles, $existingPermissionIds) {
                foreach (Role::whereIn('id', $roles->keys())->where('slug', '!=', 'super_admin')->get() as $role) {
                    $before = $roles[$role->id];

                    if ($role->name !== $before->name) {
                        $role->update(['name' => $before->name]);
                    }

                    $regranted = $role->permissions()->pluck('permissions.id')
                        ->diff($before->permissions->pluck('id'))
                        ->intersect($existingPermissionIds)
                        ->values()
                        ->all();

                    if ($regranted !== []) {
                        $role->permissions()->detach($regranted);
                    }
                }
            });
        }

        $total = Role::count();

        return ['created' => $total - $roles->count(), 'existing' => $roles->count()];
    }

    private function settings(): void
    {
        $settings = array_merge(
            ConfigurationSeeder::defaultSettings(),
            ConfigurationSeeder::scheduledGrocerySettings(),
        );

        foreach ($settings as $setting) {
            if (in_array($setting['key'], self::BLANKED_PLACEHOLDER_SETTINGS, true)) {
                $setting['value'] = '';
            }

            $this->track('settings', AppSetting::firstOrCreate(['key' => $setting['key']], $setting));
        }

        foreach (ConfigurationSeeder::preservedSettings() as $key => $setting) {
            $this->track('settings', AppSetting::firstOrCreate(['key' => $key], $setting));
        }
    }

    private function featureFlags(): void
    {
        foreach (ConfigurationSeeder::defaultFeatureFlags() as $flag) {
            $this->track('feature_flags', FeatureFlag::firstOrCreate(['key' => $flag['key']], $flag));
        }
    }

    private function rules(): void
    {
        $this->track('referral_rules', ReferralRule::firstOrCreate(
            ['user_type' => 'customer'],
            ConfigurationSeeder::defaultReferralRule()
        ));

        foreach (ConfigurationSeeder::defaultLoyaltyRules() as $rule) {
            $this->track('loyalty_rules', LoyaltyRule::firstOrCreate(
                ['service' => $rule['service'], 'rule_type' => $rule['rule_type']],
                $rule
            ));
        }

        foreach (ConfigurationSeeder::defaultTaxRules() as $rule) {
            // Any existing tax rule for the service counts: an admin may have
            // renamed or re-rated the default one.
            $existing = TaxRule::query()->where('service', $rule['service'])->first();

            $this->track('tax_rules', $existing ?? TaxRule::create($rule));
        }
    }

    private function country(): void
    {
        $this->track('countries', Country::firstOrCreate(
            ['code' => 'IN'],
            ['name' => 'India', 'phone_code' => '+91', 'currency' => 'INR', 'is_active' => true]
        ));
    }

    /**
     * Vehicle types plus one zone-independent fare rule each (zone_id null),
     * so rides can be priced before any zone-specific rule exists. The driver
     * share is left to the column default / global ride commission setting.
     */
    private function vehicleTypesAndFares(): void
    {
        $fares = ZoneSeeder::defaultFareRules();

        foreach (ZoneSeeder::defaultVehicleTypes() as $sortOrder => $type) {
            $vehicleType = VehicleType::firstOrCreate(
                ['code' => $type['code']],
                array_merge($type, ['is_active' => true, 'sort_order' => $sortOrder + 1])
            );
            $this->track('vehicle_types', $vehicleType);

            if (! isset($fares[$type['code']])) {
                continue;
            }

            $existingRule = FareRule::query()->where('vehicle_type_id', $vehicleType->id)->exists();

            if ($existingRule) {
                $this->count('fare_rules', false);

                continue;
            }

            $fare = $fares[$type['code']];
            unset($fare['driver_earn_percentage']);

            FareRule::create(array_merge($fare, [
                'vehicle_type_id' => $vehicleType->id,
                'zone_id' => null,
                'is_active' => true,
            ]));
            $this->count('fare_rules', true);
        }
    }

    private function categories(): void
    {
        $seeder = new CategorySeeder;

        foreach (['food' => $seeder->food(), 'grocery' => $seeder->grocery(), 'rides' => $seeder->rides()] as $type => $roots) {
            foreach ($roots as $root) {
                $this->categoryTree($root, null, $type);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function categoryTree(array $node, ?int $parentId, string $type): void
    {
        // Include soft-deleted rows: a category an admin deleted stays
        // deleted, and re-creating its slug would violate the unique index.
        $category = Category::withTrashed()->where('slug', $node['slug'])->first();

        if ($category) {
            $this->count('categories', false);
        } else {
            $category = Category::create([
                'name' => $node['name'],
                'slug' => $node['slug'],
                'parent_id' => $parentId,
                'type' => $type,
                'description' => $node['description'] ?? null,
                'icon' => $node['icon'] ?? null,
                'image' => null,
                'sort_order' => $node['sort_order'] ?? 0,
                'is_active' => true,
                'meta_title' => $node['meta_title'] ?? ucwords($node['name']).' - Order Online',
                'meta_description' => $node['meta_description'] ?? 'Browse and order from '.$node['name'].' near you.',
            ]);
            $this->count('categories', true);
        }

        foreach ($node['children'] ?? [] as $child) {
            $this->categoryTree($child, $category->id, $type);
        }
    }

    private function track(string $section, Model $model): void
    {
        $this->count($section, $model->wasRecentlyCreated);
    }

    private function count(string $section, bool $created): void
    {
        $this->summary[$section] ??= ['created' => 0, 'existing' => 0];
        $this->summary[$section][$created ? 'created' : 'existing']++;
    }
}
