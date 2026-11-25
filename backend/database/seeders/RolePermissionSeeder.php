<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            ['name' => 'Super Admin', 'slug' => 'super_admin', 'is_system' => true],
            ['name' => 'Admin', 'slug' => 'admin', 'is_system' => true],
            ['name' => 'Operations Admin', 'slug' => 'operations_admin', 'is_system' => true],
            ['name' => 'Finance Admin', 'slug' => 'finance_admin', 'is_system' => true],
            ['name' => 'Support Admin', 'slug' => 'support_admin', 'is_system' => true],
            ['name' => 'Marketing Admin', 'slug' => 'marketing_admin', 'is_system' => true],
            ['name' => 'Vendor', 'slug' => 'vendor', 'is_system' => true],
            ['name' => 'Vendor Manager', 'slug' => 'vendor_manager', 'is_system' => true],
            ['name' => 'Delivery Partner', 'slug' => 'delivery_partner', 'is_system' => true],
            ['name' => 'Driver', 'slug' => 'driver', 'is_system' => true],
            ['name' => 'Customer', 'slug' => 'customer', 'is_system' => true],
            ['name' => 'Customer Support', 'slug' => 'customer_support', 'is_system' => true],
            ['name' => 'Dark Store Staff', 'slug' => 'dark_store_staff', 'is_system' => true],
        ];

        foreach ($roles as $role) {
            Role::updateOrCreate(['slug' => $role['slug']], $role);
        }

        // Permissions
        $modules = ['dashboard', 'users', 'vendors', 'restaurants', 'stores', 'products', 'categories', 'vendor_categories', 'orders', 'rides', 'drivers', 'delivery_partners', 'wallet', 'transactions', 'commissions', 'settlements', 'payouts', 'vendor_penalties', 'partner_penalties', 'staff', 'coupons', 'promotions', 'campaigns', 'loyalty', 'referrals', 'reviews', 'support', 'notifications', 'cms', 'banners', 'settings', 'integrations', 'zones', 'area_requests', 'vehicles', 'documents', 'kyc', 'reports', 'analytics', 'audit_logs', 'live_map', 'roles', 'permissions', 'feature_flags', 'incentives', 'pricing', 'surge_pricing', 'taxes', 'delivery_config', 'ride_config', 'payment_config', 'maps_config', 'languages', 'currencies', 'countries', 'cities'];

        $actions = ['view', 'create', 'update', 'delete', 'approve', 'cancel', 'refund', 'adjust', 'export'];

        $permissions = [];
        foreach ($modules as $module) {
            foreach ($actions as $action) {
                $permissions[] = [
                    'name' => ucfirst($module).' '.ucfirst($action),
                    'slug' => "{$module}.{$action}",
                    'module' => $module,
                ];
            }
        }

        $extraPermissions = [
            ['name' => 'Categories Restore', 'slug' => 'categories.restore', 'module' => 'categories'],
            ['name' => 'Categories Reorder', 'slug' => 'categories.reorder', 'module' => 'categories'],
            ['name' => 'Categories Feature', 'slug' => 'categories.feature', 'module' => 'categories'],
            ['name' => 'Vendor Categories Restore', 'slug' => 'vendor_categories.restore', 'module' => 'vendor_categories'],
            ['name' => 'Vendor Categories Reorder', 'slug' => 'vendor_categories.reorder', 'module' => 'vendor_categories'],
        ];

        $permissions = array_merge($permissions, $extraPermissions);

        foreach ($permissions as $perm) {
            Permission::updateOrCreate(['slug' => $perm['slug']], $perm);
        }

        $superAdmin = Role::where('slug', 'super_admin')->first();
        $superAdmin->permissions()->sync(Permission::all()->pluck('id'));

        $operationsAdmin = Role::where('slug', 'operations_admin')->first();
        $marketingAdmin = Role::where('slug', 'marketing_admin')->first();
        $adminRole = Role::where('slug', 'admin')->first();
        $vendorRole = Role::where('slug', 'vendor')->first();
        $vendorManagerRole = Role::where('slug', 'vendor_manager')->first();

        if ($operationsAdmin) {
            $slugPatterns = ['categories.view', 'categories.create', 'categories.update', 'categories.delete', 'categories.restore', 'categories.reorder', 'categories.feature', 'categories.export'];
            $operationsAdmin->permissions()->syncWithoutDetaching(
                Permission::whereIn('slug', $slugPatterns)->pluck('id')
            );
        }

        if ($adminRole) {
            $adminRole->permissions()->syncWithoutDetaching(
                Permission::where('module', 'categories')->pluck('id')
            );
        }

        if ($marketingAdmin) {
            $marketingAdmin->permissions()->syncWithoutDetaching(
                Permission::whereIn('slug', ['categories.view', 'categories.feature'])->pluck('id')
            );
        }

        $vendorCatSlugs = Permission::where('module', 'vendor_categories')->pluck('slug')->toArray();
        if ($vendorRole) {
            $vendorRole->permissions()->syncWithoutDetaching(
                Permission::whereIn('slug', array_merge(['categories.view', 'categories.update'], $vendorCatSlugs))->pluck('id')
            );
        }

        // Dark store staff run the store's catalogue like a vendor would.
        $darkStoreStaffRole = Role::where('slug', 'dark_store_staff')->first();
        if ($darkStoreStaffRole) {
            $darkStoreStaffRole->permissions()->syncWithoutDetaching(
                Permission::whereIn('slug', array_merge(['categories.view', 'categories.update'], $vendorCatSlugs))->pluck('id')
            );
        }

        if ($vendorManagerRole) {
            $vendorManagerRole->permissions()->syncWithoutDetaching(
                Permission::where(function ($q) {
                    $q->where('module', 'vendor_categories')
                        ->orWhereIn('slug', ['categories.view', 'categories.update', 'categories.feature']);
                })->pluck('id')
            );
        }

        $this->seedSuperAdmin($superAdmin);
    }

    /**
     * Local/testing get the well-known demo admin. Every other environment
     * only gets an admin when explicit bootstrap credentials are configured
     * (SEED_ADMIN_EMAIL / SEED_ADMIN_PASSWORD), so no known-password account
     * can ever be created in staging or production.
     */
    private function seedSuperAdmin(Role $superAdmin): void
    {
        if (app()->environment(['local', 'testing'])) {
            $adminUser = User::updateOrCreate(
                ['email' => 'admin@superapp.com'],
                [
                    'name' => 'Super Admin',
                    'phone' => '9999999999',
                    'email' => 'admin@superapp.com',
                    'password' => Hash::make('password'),
                    'user_type' => 'admin',
                    'is_active' => true,
                    'is_verified' => true,
                    'email_verified_at' => now(),
                    'phone_verified_at' => now(),
                    'referral_code' => 'ADMIN01',
                ]
            );

            $adminUser->roles()->sync([$superAdmin->id]);

            return;
        }

        $email = (string) config('app.bootstrap_admin.email', '');
        $password = (string) config('app.bootstrap_admin.password', '');

        if ($email === '' || $password === '') {
            $this->command?->warn('Skipping super admin creation: set SEED_ADMIN_EMAIL and SEED_ADMIN_PASSWORD to bootstrap one outside local/testing.');

            return;
        }

        if (strlen($password) < 12 || strtolower($password) === 'password') {
            $this->command?->error('Skipping super admin creation: SEED_ADMIN_PASSWORD must be at least 12 characters and not a default password.');

            return;
        }

        $existingUser = User::where('email', $email)->first();

        if ($existingUser) {
            // Never promote an account the operator did not create here: the
            // email may have been self-registered through a public signup,
            // and its password was chosen by whoever registered it.
            if ($existingUser->user_type === 'admin' && $existingUser->hasRole('super_admin')) {
                $this->command?->info('Super admin for SEED_ADMIN_EMAIL already exists; leaving it unchanged.');

                return;
            }

            $this->command?->error('Skipping super admin creation: an account with SEED_ADMIN_EMAIL already exists and is not a super admin. Use an unused email address.');

            return;
        }

        $adminUser = User::create([
            'name' => 'Super Admin',
            'email' => $email,
            'phone' => config('app.bootstrap_admin.phone') ?: null,
            'password' => Hash::make($password),
            'user_type' => 'admin',
            'is_active' => true,
            'is_verified' => true,
            'email_verified_at' => now(),
        ]);

        $adminUser->roles()->syncWithoutDetaching([$superAdmin->id]);
    }
}
