<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Permission;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\Role;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_user_detail_includes_history_and_summary(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $this->getJson("/api/v1/admin/users/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id)
            ->assertJsonPath('data.summary.orders_count', 0)
            ->assertJsonPath('data.summary.rides_count', 0)
            ->assertJsonStructure(['data' => ['recent_orders', 'recent_rides', 'summary' => ['total_spent', 'wallet_balance']]]);
    }

    public function test_ban_without_a_reason_succeeds_and_is_audited(): void
    {
        $admin = $this->makeSuperAdmin();
        Sanctum::actingAs($admin, ['*']);
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $this->putJson("/api/v1/admin/users/{$customer->id}/status", ['action' => 'ban'])
            ->assertOk();

        $customer->refresh();
        $this->assertFalse($customer->is_active);
        $this->assertNotNull($customer->banned_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user_banned',
            'entity_id' => $customer->id,
            'user_id' => $admin->id,
        ]);
    }

    public function test_admin_cannot_ban_themselves(): void
    {
        $admin = $this->makeSuperAdmin();
        Sanctum::actingAs($admin, ['*']);

        $this->putJson("/api/v1/admin/users/{$admin->id}/status", ['action' => 'ban'])
            ->assertStatus(422);

        $this->assertTrue($admin->fresh()->is_active);
    }

    public function test_granular_admin_role_is_limited_to_its_permissions(): void
    {
        $support = $this->makeAdminWithPermissions('support_admin', ['users.view']);
        Sanctum::actingAs($support, ['*']);
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $this->getJson('/api/v1/admin/users')->assertOk();
        $this->getJson("/api/v1/admin/users/{$customer->id}")->assertOk();
        $this->putJson("/api/v1/admin/users/{$customer->id}/status", ['action' => 'ban'])->assertForbidden();
        $this->getJson('/api/v1/admin/vendors')->assertForbidden();
        $this->getJson('/api/v1/admin/roles')->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$customer->id}/roles", ['role' => Role::where('slug', 'support_admin')->value('id')])
            ->assertForbidden();

        $this->getJson('/api/v1/admin/me')
            ->assertOk()
            ->assertJsonPath('data.is_super_admin', false)
            ->assertJsonPath('data.permissions', ['users.view']);
    }

    public function test_granular_admin_with_update_permission_can_ban(): void
    {
        $ops = $this->makeAdminWithPermissions('operations_admin', ['users.view', 'users.update']);
        Sanctum::actingAs($ops, ['*']);
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $this->putJson("/api/v1/admin/users/{$customer->id}/status", ['action' => 'ban', 'ban_reason' => 'Fraud'])
            ->assertOk();
    }

    public function test_percent_encoded_path_segments_cannot_bypass_super_admin_and_action_checks(): void
    {
        $superAdminRoleId = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id;
        $ops = $this->makeAdminWithPermissions('operations_admin', ['users.view', 'users.update']);
        Sanctum::actingAs($ops, ['*']);

        $this->postJson("/api/v1/admin/users/{$ops->id}/%72oles", ['role' => $superAdminRoleId])->assertForbidden();
        $this->deleteJson("/api/v1/admin/users/{$ops->id}/%72oles/{$superAdminRoleId}")->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$ops->id}/%77allet", [
            'wallet_type' => 'customer', 'amount' => 500, 'type' => 'credit',
        ])->assertForbidden();
        $this->getJson('/api/v1/admin/%72oles')->assertForbidden();

        $this->assertFalse($ops->fresh()->hasRole('super_admin'));
    }

    public function test_vendor_side_roles_cannot_reach_the_admin_panel(): void
    {
        foreach (['vendor', 'vendor_manager', 'dark_store_staff'] as $slug) {
            $user = $this->makeAdminWithPermissions($slug, ['categories.view', 'categories.update']);
            $user->update(['user_type' => 'vendor']);
            Sanctum::actingAs($user, ['*']);

            $this->getJson('/api/v1/admin/me')->assertForbidden();
            $this->getJson('/api/v1/admin/categories')->assertForbidden();
            $this->postJson('/api/v1/admin/categories/bulk', [])->assertForbidden();
        }
    }

    public function test_custom_admin_role_permissions_still_open_the_admin_panel(): void
    {
        $role = Role::create(['name' => 'Catalog Editor', 'slug' => 'catalog-editor', 'is_system' => false]);
        $role->permissions()->sync([Permission::firstOrCreate(['slug' => 'categories.view'], ['name' => 'Categories View', 'module' => 'categories'])->id]);
        $vendorRole = Role::updateOrCreate(['slug' => 'vendor'], ['name' => 'Vendor', 'is_system' => true]);
        $vendorRole->permissions()->sync([Permission::firstOrCreate(['slug' => 'categories.update'], ['name' => 'Categories Update', 'module' => 'categories'])->id]);
        $editor = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $editor->roles()->sync([$role->id, $vendorRole->id]);
        Sanctum::actingAs($editor, ['*']);

        $this->getJson('/api/v1/admin/categories')->assertOk();
        $this->getJson('/api/v1/admin/me')->assertOk()->assertJsonPath('data.permissions', ['categories.view']);
    }

    public function test_user_and_driver_details_count_completed_rides(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $driver = Driver::factory()->create();
        $this->makeRide($customer, $driver, Ride::STATUS_COMPLETED, 150);
        $this->makeRide($customer, $driver, Ride::STATUS_COMPLETED, 250);
        $this->makeRide($customer, $driver, Ride::STATUS_CANCELLED, 999);

        $this->getJson("/api/v1/admin/users/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.summary.completed_rides', 2)
            ->assertJsonPath('data.summary.ride_spend', 400);

        $this->getJson("/api/v1/admin/drivers/{$driver->id}")
            ->assertOk()
            ->assertJsonPath('data.earnings_summary.completed_rides', 2)
            ->assertJsonPath('data.earnings_summary.cancelled_rides', 1);
    }

    public function test_users_without_admin_permissions_are_rejected(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $customer->roles()->attach(Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer']));
        Sanctum::actingAs($customer, ['*']);

        $this->getJson('/api/v1/admin/me')->assertForbidden();
        $this->getJson('/api/v1/admin/users')->assertForbidden();
    }

    public function test_super_admin_me_lists_every_permission(): void
    {
        Permission::create(['name' => 'Users View', 'slug' => 'users.view', 'module' => 'users']);
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->getJson('/api/v1/admin/me')
            ->assertOk()
            ->assertJsonPath('data.is_super_admin', true)
            ->assertJsonPath('data.permissions', ['users.view']);
    }

    public function test_driver_can_be_verified_without_sending_a_status(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $driver = Driver::factory()->unverified()->create(['status' => 'approved']);

        $this->putJson("/api/v1/admin/drivers/{$driver->id}", ['is_verified' => true])
            ->assertOk();

        $driver->refresh();
        $this->assertTrue($driver->is_verified);
        $this->assertNotNull($driver->verified_at);
        $this->assertSame('approved', $driver->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'partner_verified', 'entity_id' => $driver->id]);
    }

    public function test_driver_availability_never_overwrites_approval_status(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $driver = Driver::factory()->offline()->create(['status' => 'approved']);

        $this->putJson("/api/v1/admin/drivers/{$driver->id}", ['status' => 'online'])->assertOk();
        $this->assertSame('approved', $driver->fresh()->status);
        $this->assertTrue($driver->fresh()->is_online);

        $this->putJson("/api/v1/admin/drivers/{$driver->id}", ['is_online' => false])->assertOk();
        $this->assertSame('approved', $driver->fresh()->status);
        $this->assertFalse($driver->fresh()->is_online);
    }

    public function test_suspending_a_driver_takes_them_offline_and_is_audited(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $driver = Driver::factory()->online()->create(['status' => 'approved']);

        $this->putJson("/api/v1/admin/drivers/{$driver->id}", ['status' => 'suspended', 'rejection_reason' => 'Complaints'])
            ->assertOk();

        $this->assertSame('suspended', $driver->fresh()->status);
        $this->assertFalse($driver->fresh()->is_online);
        $this->assertDatabaseHas('audit_logs', ['action' => 'partner_suspended', 'entity_id' => $driver->id]);
    }

    public function test_driver_update_without_any_field_is_rejected(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $driver = Driver::factory()->create();

        $this->putJson("/api/v1/admin/drivers/{$driver->id}", [])->assertStatus(422);
    }

    public function test_driver_and_partner_details_include_earnings_summary(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $driver = Driver::factory()->create();
        $partner = $this->makePartner();

        $this->getJson("/api/v1/admin/drivers/{$driver->id}")
            ->assertOk()
            ->assertJsonPath('data.earnings_summary.total_earnings', 0)
            ->assertJsonStructure(['data' => ['recent_rides', 'earnings_summary' => ['pending_earnings', 'completed_rides']]]);

        $this->getJson("/api/v1/admin/delivery-partners/{$partner->id}")
            ->assertOk()
            ->assertJsonPath('data.earnings_summary.total_orders', 0)
            ->assertJsonStructure(['data' => ['recent_deliveries', 'earnings_summary' => ['total_earnings', 'delivered_orders']]]);
    }

    public function test_delivery_partner_availability_keeps_approval_status(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $partner = $this->makePartner();

        $this->putJson("/api/v1/admin/delivery-partners/{$partner->id}", ['status' => 'online'])->assertOk();

        $this->assertSame('approved', $partner->fresh()->status);
        $this->assertTrue((bool) $partner->fresh()->is_online);
    }

    public function test_admin_can_create_a_restaurant_with_a_new_vendor_and_edit_it(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $response = $this->postJson('/api/v1/admin/restaurants', [
            'name' => 'Spice Route',
            'cuisine_type' => 'North Indian',
            'address' => 'MI Road, Jaipur',
            'vendor' => [
                'business_name' => 'Spice Route Pvt Ltd',
                'owner_name' => 'Asha Rao',
                'email' => 'asha@example.com',
                'phone' => '9811112222',
                'password' => 'secret-password',
                'commission_rate' => 12,
            ],
        ])->assertCreated();

        $restaurantId = $response->json('data.id');
        $vendor = Vendor::where('email', 'asha@example.com')->firstOrFail();
        $this->assertSame('restaurant', $vendor->vendor_type);
        $this->assertSame('approved', $vendor->status);
        $this->assertSame($vendor->id, Restaurant::find($restaurantId)->vendor_id);

        $this->putJson("/api/v1/admin/restaurants/{$restaurantId}", ['name' => 'Spice Route Express', 'is_open' => true])
            ->assertOk()
            ->assertJsonPath('data.name', 'Spice Route Express');
    }

    public function test_store_cannot_be_attached_to_a_restaurant_vendor(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $user = User::factory()->create(['user_type' => 'vendor']);
        $vendor = Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Food Only',
            'owner_name' => 'Owner',
            'phone' => '9822223333',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/admin/stores', ['name' => 'Wrong Store', 'vendor_id' => $vendor->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['vendor_id'], 'errors');

        $this->postJson('/api/v1/admin/stores', ['name' => 'No vendor'])
            ->assertStatus(422);
    }

    public function test_tax_rules_crud_and_validation(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $id = $this->postJson('/api/v1/admin/tax-rules', ['name' => 'GST food', 'service' => 'food', 'rate' => 5])
            ->assertCreated()
            ->json('data.id');

        $this->putJson("/api/v1/admin/tax-rules/{$id}", ['rate' => 18])->assertOk();
        $this->assertEquals(18, (float) TaxRule::find($id)->rate);

        $this->postJson('/api/v1/admin/tax-rules', ['name' => 'Bad', 'service' => 'space', 'rate' => -1])
            ->assertStatus(422);

        $this->deleteJson("/api/v1/admin/tax-rules/{$id}")->assertOk();
        $this->assertDatabaseMissing('tax_rules', ['id' => $id]);
    }

    public function test_vendor_commission_update_is_audited(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $user = User::factory()->create(['user_type' => 'vendor']);
        $vendor = Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Commission Vendor',
            'owner_name' => 'Owner',
            'phone' => '9833334444',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);

        $this->putJson("/api/v1/admin/vendors/{$vendor->id}/commission", ['commission_rate' => 9.5])->assertOk();

        $this->assertSame(1, AuditLog::where('action', 'vendor_commission_updated')->where('entity_id', $vendor->id)->count());
    }

    private function makeSuperAdmin(): User
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function makeAdminWithPermissions(string $roleSlug, array $slugs): User
    {
        $role = Role::updateOrCreate(['slug' => $roleSlug], ['name' => ucwords(str_replace('_', ' ', $roleSlug)), 'is_system' => true]);
        $permissionIds = collect($slugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'module' => explode('.', $slug)[0]],
        )->id);
        $role->permissions()->sync($permissionIds);

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    private function makeRide(User $customer, Driver $driver, string $status, float $fare): Ride
    {
        return Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $driver->vehicle_type_id,
            'status' => $status,
            'pickup_address' => 'Airport Road',
            'pickup_latitude' => 28.5562,
            'pickup_longitude' => 77.1000,
            'destination_address' => 'Connaught Place',
            'destination_latitude' => 28.6315,
            'destination_longitude' => 77.2167,
            'estimated_fare' => $fare,
            'final_fare' => $fare,
            'payment_method' => 'cash',
            'payment_status' => Ride::PAYMENT_STATUS_PAID,
        ]);
    }

    private function makePartner(): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => false,
        ]);
    }
}
