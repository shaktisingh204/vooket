<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin → Roles & permissions: a role's display name (designation) and
 * description can be corrected after it was created; its slug never moves.
 */
class AdminRoleRenameTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_renames_a_role_and_keeps_its_slug(): void
    {
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $created = $this->postJson('/api/v1/admin/roles', ['name' => 'Office Cordinatior', 'description' => 'Front office'])
            ->assertCreated()
            ->json('data');
        $this->assertSame('office-cordinatior', $created['slug']);
        $this->assertSame('Front office', $created['description']);

        $this->putJson("/api/v1/admin/roles/{$created['id']}", ['name' => '  Office Coordinator ', 'description' => ''])
            ->assertOk()
            ->assertJsonPath('data.name', 'Office Coordinator')
            ->assertJsonPath('data.slug', 'office-cordinatior')
            ->assertJsonPath('data.description', null);

        $this->assertTrue(AuditLog::where('action', 'role_renamed')->where('entity_id', $created['id'])->exists());

        $this->putJson("/api/v1/admin/roles/{$created['id']}", ['name' => '   '])->assertStatus(422);
        $this->putJson('/api/v1/admin/roles/999999', ['name' => 'Ghost'])->assertNotFound();
    }

    public function test_only_the_super_admin_renames_roles(): void
    {
        $role = Role::create(['name' => 'Support Lead', 'slug' => 'support-lead', 'is_system' => false]);
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'support_admin'], ['name' => 'Support Admin', 'is_system' => true])->id]);

        Sanctum::actingAs($admin, ['*']);
        $this->putJson("/api/v1/admin/roles/{$role->id}", ['name' => 'Hijacked'])->assertForbidden();
        $this->assertSame('Support Lead', $role->fresh()->name);
    }

    private function superAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
    }
}
