<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CustomerAccountEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StaffProfile;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Staff accounts carry name, designation, mobile, Staff ID (VKT-STF-0001),
 * role, email and password, and every admin activity trail shows the actor's
 * name, Staff ID and mobile.
 */
class StaffAccountsTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_creates_a_staff_account_with_an_auto_generated_staff_id(): void
    {
        $role = $this->adminRole(['orders.view']);
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $response = $this->postJson('/api/v1/admin/staff/accounts', [
            'name' => 'Priya Das',
            'designation' => 'Support executive',
            'phone' => '9876543210',
            'email' => 'Priya@Example.com',
            'password' => 'secret-pass-1',
            'role_id' => $role->id,
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Priya Das')
            ->assertJsonPath('data.designation', 'Support executive')
            ->assertJsonPath('data.phone', '9876543210')
            ->assertJsonPath('data.email', 'priya@example.com')
            ->assertJsonPath('data.staff_code', 'VKT-STF-0001')
            ->assertJsonPath('data.roles.0.id', $role->id);

        $user = User::findOrFail($response->json('data.id'));
        $this->assertTrue(Hash::check('secret-pass-1', $user->password));
        $this->assertTrue(AuditLog::where('action', 'staff.created')->where('entity_id', $user->id)->exists());

        $this->postJson('/api/v1/admin/staff/accounts', [
            'name' => 'Rahul Sen',
            'designation' => 'Operations',
            'phone' => '9876500000',
            'email' => 'rahul@example.com',
            'password' => 'secret-pass-2',
            'role_id' => $role->id,
        ])->assertCreated()->assertJsonPath('data.staff_code', 'VKT-STF-0002');
    }

    public function test_staff_account_fields_are_required_and_unique(): void
    {
        $role = $this->adminRole(['orders.view']);
        $vendorRole = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor', 'is_system' => true]);
        User::factory()->create(['phone' => '9000000001', 'email' => 'taken@example.com']);
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $this->postJson('/api/v1/admin/staff/accounts', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'designation', 'phone', 'email', 'password', 'role_id'], 'errors');

        $this->postJson('/api/v1/admin/staff/accounts', [
            'name' => 'Dup',
            'designation' => 'Ops',
            'phone' => '9000000001',
            'email' => 'taken@example.com',
            'password' => 'secret-pass-1',
            'role_id' => $vendorRole->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['phone', 'email', 'role_id'], 'errors');

        StaffProfile::create(['user_id' => User::factory()->create()->id, 'employee_code' => 'VKT-STF-0009']);
        $this->postJson('/api/v1/admin/staff/accounts', [
            'name' => 'Code clash',
            'designation' => 'Ops',
            'phone' => '9000000002',
            'email' => 'new@example.com',
            'password' => 'secret-pass-1',
            'role_id' => $role->id,
            'employee_code' => 'VKT-STF-0009',
        ])->assertStatus(422)->assertJsonValidationErrors(['employee_code'], 'errors');
    }

    public function test_only_a_super_admin_can_create_staff_or_edit_their_account(): void
    {
        $role = $this->adminRole(['orders.view']);
        $staff = $this->staffMember();
        Sanctum::actingAs($this->limitedAdmin(['staff.view', 'staff.create', 'staff.update']), ['*']);

        $this->postJson('/api/v1/admin/staff/accounts', [
            'name' => 'X', 'designation' => 'Y', 'phone' => '9111111111', 'email' => 'x@example.com',
            'password' => 'secret-pass-1', 'role_id' => $role->id,
        ])->assertForbidden();

        $this->putJson("/api/v1/admin/staff/{$staff->id}/account", ['employee_code' => 'VKT-STF-0500'])->assertForbidden();
    }

    public function test_super_admin_edits_staff_id_mobile_role_and_password(): void
    {
        $staff = $this->staffMember(['phone' => '9222222222']);
        $newRole = $this->adminRole(['users.view']);
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $this->putJson("/api/v1/admin/staff/{$staff->id}/account", [
            'employee_code' => 'VKT-STF-0100',
            'phone' => '9333333333',
            'designation' => 'Team lead',
            'role_id' => $newRole->id,
            'password' => 'new-secret-9',
        ])->assertOk()
            ->assertJsonPath('data.staff_code', 'VKT-STF-0100')
            ->assertJsonPath('data.phone', '9333333333')
            ->assertJsonPath('data.designation', 'Team lead')
            ->assertJsonPath('data.roles.0.id', $newRole->id);

        $this->assertTrue(Hash::check('new-secret-9', $staff->fresh()->password));

        $log = AuditLog::where('action', 'staff.account_updated')->sole();
        $this->assertSame('9222222222', $log->old_values['phone']);
        $this->assertSame('changed', $log->new_values['password']);
        $this->assertStringNotContainsString('new-secret-9', json_encode($log->new_values));
    }

    public function test_staff_list_gives_existing_staff_a_staff_id_and_shows_mobile(): void
    {
        $staff = $this->staffMember(['name' => 'Asha', 'phone' => '9444444444']);
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $rows = collect($this->getJson('/api/v1/admin/staff')->assertOk()->json('data'));
        $row = $rows->firstWhere('id', $staff->id);

        $this->assertMatchesRegularExpression('/^VKT-STF-\d{4}$/', $row['staff_code']);
        $this->assertSame('9444444444', $row['phone']);
        $this->assertSame($row['staff_code'], StaffProfile::where('user_id', $staff->id)->value('employee_code'));

        $this->getJson("/api/v1/admin/staff/{$staff->id}")->assertOk()->assertJsonPath('data.staff_code', $row['staff_code']);
    }

    public function test_audit_logs_show_the_actor_name_staff_id_and_mobile(): void
    {
        $staff = $this->staffMember(['name' => 'Kiran', 'phone' => '9555555555']);
        StaffProfile::create(['user_id' => $staff->id, 'employee_code' => 'VKT-STF-0042', 'designation' => 'Ops']);
        app(AuditService::class)->log('coupon.updated', 'App\\Models\\Coupon', 1, [], [], 'Changed coupon', 'info', ['reason' => 'Festival offer'], $staff);

        Sanctum::actingAs($this->superAdmin(), ['*']);

        $this->getJson('/api/v1/admin/audit-logs')
            ->assertOk()
            ->assertJsonPath('data.0.actor.name', 'Kiran')
            ->assertJsonPath('data.0.actor.staff_code', 'VKT-STF-0042')
            ->assertJsonPath('data.0.actor.phone', '9555555555')
            ->assertJsonPath('data.0.reason', 'Festival offer');
    }

    public function test_customer_history_shows_the_admin_staff_id_and_mobile(): void
    {
        $staff = $this->staffMember(['name' => 'Meena', 'phone' => '9666666666']);
        StaffProfile::create(['user_id' => $staff->id, 'employee_code' => 'VKT-STF-0007']);
        $customer = User::factory()->create(['user_type' => 'customer']);

        CustomerAccountEvent::create([
            'user_id' => $customer->id,
            'event' => 'status_changed',
            'actor_type' => CustomerAccountEvent::ACTOR_ADMIN,
            'actor_id' => $staff->id,
            'actor_name' => 'Meena',
            'actor_role' => 'ops',
            'reason' => 'Fraud check',
        ]);

        Sanctum::actingAs($this->superAdmin(), ['*']);

        $this->getJson("/api/v1/admin/users/{$customer->id}/history")
            ->assertOk()
            ->assertJsonPath('data.0.actor_name', 'Meena')
            ->assertJsonPath('data.0.actor_staff_code', 'VKT-STF-0007')
            ->assertJsonPath('data.0.actor_phone', '9666666666')
            ->assertJsonPath('data.0.reason', 'Fraud check');
    }

    private function superAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function staffMember(array $attributes = []): User
    {
        return $this->limitedAdmin(['orders.view'], $attributes);
    }

    /**
     * @param  list<string>  $slugs
     */
    private function adminRole(array $slugs): Role
    {
        $role = Role::create(['slug' => 'ops_'.Str::lower(Str::random(6)), 'name' => 'Ops '.Str::random(6), 'is_system' => false]);
        $role->permissions()->sync(collect($slugs)->map(
            fn (string $slug) => Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => explode('.', $slug)[0]])->id
        ));

        return $role;
    }

    /**
     * @param  list<string>  $slugs
     * @param  array<string, mixed>  $attributes
     */
    private function limitedAdmin(array $slugs, array $attributes = []): User
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true] + $attributes);
        $admin->roles()->sync([$this->adminRole($slugs)->id]);

        return $admin;
    }
}
