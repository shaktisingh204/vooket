<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression: "Login as vendor" on restaurant "Dalma Ghara" opened a different
 * restaurant ("FFC") that the same person had added earlier.
 */
class VendorImpersonationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Role $vendorRole;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $this->vendorRole = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $permission = Permission::create(['name' => 'Vendors View', 'slug' => 'vendors.view', 'module' => 'vendors']);
        $adminRole->permissions()->attach($permission->id);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->roles()->attach($adminRole->id);
    }

    private function vendorUser(string $email): User
    {
        $user = User::factory()->create(['email' => $email, 'is_active' => true, 'user_type' => 'vendor']);
        $user->roles()->attach($this->vendorRole->id);

        return $user;
    }

    private function restaurantVendor(User $owner, string $name): Vendor
    {
        $vendor = Vendor::create([
            'user_id' => $owner->id,
            'business_name' => $name,
            'vendor_type' => 'restaurant',
            'owner_name' => $owner->name,
            'phone' => '9000000000',
            'status' => 'approved',
            'is_active' => true,
        ]);
        $vendor->ensureOutlet();

        return $vendor;
    }

    /**
     * Start a session as the admin and redeem it, returning the vendor token.
     */
    private function impersonate(Vendor $vendor): string
    {
        $adminToken = $this->admin->createToken('admin')->plainTextToken;

        $start = $this->postJson("/api/v1/admin/vendors/{$vendor->id}/impersonate", [], [
            'Authorization' => "Bearer {$adminToken}",
        ]);
        $start->assertOk()->assertJsonPath('data.vendor.id', $vendor->id);

        parse_str((string) parse_url($start->json('data.handoff_url'), PHP_URL_QUERY), $query);
        $this->app['auth']->forgetGuards();

        $exchange = $this->postJson('/api/v1/auth/vendor/impersonate/exchange', ['code' => $query['impersonation_code']]);
        $exchange->assertOk()
            ->assertJsonPath('data.user.vendor.id', $vendor->id)
            ->assertJsonPath('data.impersonation.impersonated_vendor_id', $vendor->id);

        $this->app['auth']->forgetGuards();

        return $exchange->json('data.token');
    }

    public function test_impersonation_opens_the_restaurant_that_was_clicked(): void
    {
        $this->restaurantVendor($this->vendorUser('ffc@example.com'), 'FFC');
        $dalma = $this->restaurantVendor($this->vendorUser('dalma@example.com'), 'Dalma Ghara');

        $token = $this->impersonate($dalma);

        $this->getJson('/api/v1/vendor/me', ['Authorization' => "Bearer {$token}"])
            ->assertOk()
            ->assertJsonPath('data.vendor.id', $dalma->id)
            ->assertJsonPath('data.vendor.business_name', 'Dalma Ghara');

        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/vendor/outlets', ['Authorization' => "Bearer {$token}"])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', Restaurant::where('vendor_id', $dalma->id)->value('id'))
            ->assertJsonPath('data.0.name', 'Dalma Ghara');
    }

    /**
     * The browser bug: a vendor login saved earlier (FFC) must not be what an
     * impersonation tab uses. Both tokens stay valid and each one resolves to
     * its own vendor, so the vendor panel must send the impersonation token.
     */
    public function test_an_earlier_vendor_login_and_an_impersonation_token_resolve_to_their_own_vendors(): void
    {
        $ffcOwner = $this->vendorUser('ffc@example.com');
        $ffc = $this->restaurantVendor($ffcOwner, 'FFC');
        $dalma = $this->restaurantVendor($this->vendorUser('dalma@example.com'), 'Dalma Ghara');

        $earlierFfcLogin = $ffcOwner->createToken('login')->plainTextToken;
        $impersonationToken = $this->impersonate($dalma);

        $this->getJson('/api/v1/vendor/impersonation', ['Authorization' => "Bearer {$impersonationToken}"])
            ->assertOk()
            ->assertJsonPath('data.impersonated_vendor_id', $dalma->id)
            ->assertJsonPath('data.vendor_business_name', 'Dalma Ghara');

        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/vendor/impersonation', ['Authorization' => "Bearer {$earlierFfcLogin}"])
            ->assertOk()
            ->assertJsonPath('data', null);

        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/vendor/me', ['Authorization' => "Bearer {$earlierFfcLogin}"])
            ->assertOk()
            ->assertJsonPath('data.vendor.id', $ffc->id);
    }
}
