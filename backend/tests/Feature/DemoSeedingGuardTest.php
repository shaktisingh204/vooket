<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\JaipurFleetSeeder;
use Database\Seeders\JaipurFlowSeeder;
use Database\Seeders\JaipurVendorSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\VendorCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DemoSeedingGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_testing_environment_seeds_the_demo_admin(): void
    {
        $this->app->make(RolePermissionSeeder::class)->run();

        $admin = User::where('email', 'admin@superapp.com')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->hasRole('super_admin'));
    }

    public function test_production_never_creates_the_known_password_admin(): void
    {
        $this->app['env'] = 'production';

        $this->app->make(RolePermissionSeeder::class)->run();

        $this->assertDatabaseMissing('users', ['email' => 'admin@superapp.com']);
        $this->assertDatabaseHas('roles', ['slug' => 'super_admin']);
        $this->assertSame(0, User::count());
    }

    public function test_production_bootstraps_admin_only_from_explicit_strong_credentials(): void
    {
        $this->app['env'] = 'production';
        config([
            'app.bootstrap_admin.email' => 'ops-owner@example.com',
            'app.bootstrap_admin.password' => 'a-long-unique-passphrase',
        ]);

        $this->app->make(RolePermissionSeeder::class)->run();

        $admin = User::where('email', 'ops-owner@example.com')->firstOrFail();
        $this->assertTrue($admin->hasRole('super_admin'));
        $this->assertTrue(Hash::check('a-long-unique-passphrase', $admin->password));
        $this->assertFalse(Hash::check('password', $admin->password));
        $this->assertDatabaseMissing('users', ['email' => 'admin@superapp.com']);
    }

    public function test_production_never_promotes_a_pre_existing_account_with_the_bootstrap_email(): void
    {
        $this->app['env'] = 'production';
        config([
            'app.bootstrap_admin.email' => 'ops-owner@example.com',
            'app.bootstrap_admin.password' => 'a-long-unique-passphrase',
        ]);

        $squatter = User::factory()->create([
            'email' => 'ops-owner@example.com',
            'user_type' => 'customer',
            'password' => Hash::make('attacker-chosen-password'),
        ]);

        $this->app->make(RolePermissionSeeder::class)->run();

        $squatter->refresh();
        $this->assertFalse($squatter->hasRole('super_admin'));
        $this->assertSame('customer', $squatter->user_type);
        $this->assertTrue(Hash::check('attacker-chosen-password', $squatter->password));
        $this->assertSame(1, User::where('email', 'ops-owner@example.com')->count());
    }

    public function test_production_bootstrap_is_idempotent_for_an_existing_super_admin(): void
    {
        $this->app['env'] = 'production';
        config([
            'app.bootstrap_admin.email' => 'ops-owner@example.com',
            'app.bootstrap_admin.password' => 'a-long-unique-passphrase',
        ]);

        $this->app->make(RolePermissionSeeder::class)->run();
        $this->app->make(RolePermissionSeeder::class)->run();

        $admin = User::where('email', 'ops-owner@example.com')->sole();
        $this->assertTrue($admin->hasRole('super_admin'));
        $this->assertSame(1, $admin->roles()->count());
    }

    public function test_production_rejects_weak_bootstrap_admin_password(): void
    {
        $this->app['env'] = 'production';
        config([
            'app.bootstrap_admin.email' => 'ops-owner@example.com',
            'app.bootstrap_admin.password' => 'password',
        ]);

        $this->app->make(RolePermissionSeeder::class)->run();

        $this->assertSame(0, User::count());
    }

    public function test_demo_seeders_are_no_ops_outside_local_and_testing(): void
    {
        foreach (['production', 'staging'] as $environment) {
            $this->app['env'] = $environment;

            foreach ([DemoDataSeeder::class, JaipurFlowSeeder::class, JaipurVendorSeeder::class, JaipurFleetSeeder::class, VendorCategorySeeder::class] as $seeder) {
                $this->app->make($seeder)->run();
            }
        }

        $this->assertSame(0, User::count());
        $this->assertDatabaseMissing('users', ['email' => 'customer@superapp.com']);
    }
}
