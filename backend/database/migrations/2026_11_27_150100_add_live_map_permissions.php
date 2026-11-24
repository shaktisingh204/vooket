<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the live_map.* permissions (admin "Live map" page) to an environment
 * whose permission catalogue is already seeded, and grants them to the super
 * admin role. RolePermissionSeeder lists the module for fresh installs.
 * Idempotent: insertOrIgnore on the unique slug.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $actions = ['view', 'create', 'update', 'delete', 'approve', 'cancel', 'refund', 'adjust', 'export'];

    public function up(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        $now = now();

        foreach ($this->actions as $action) {
            DB::table('permissions')->insertOrIgnore([
                'name' => 'Live Map '.ucfirst($action),
                'slug' => "live_map.{$action}",
                'module' => 'live_map',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $superAdmin = DB::table('roles')->where('slug', 'super_admin')->value('id');

        if ($superAdmin === null) {
            return;
        }

        foreach (DB::table('permissions')->where('module', 'live_map')->pluck('id') as $permissionId) {
            DB::table('role_permission')->insertOrIgnore(['role_id' => $superAdmin, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')->where('module', 'live_map')->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
    }
};
