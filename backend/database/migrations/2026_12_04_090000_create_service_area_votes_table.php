<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Bring Vooket to my area" votes.
 *
 * A customer whose location is outside every service zone can vote once per
 * area. The area is the reverse-geocoded pincode/locality when the maps
 * integration resolves one, else a rounded lat/lng grid cell (`area_key`).
 * `voter_key` is `u:<user id>` for a signed-in customer and `d:<device hash>`
 * for a guest; the unique (area_key, voter_key) index is the database-level
 * one-vote-per-voter-per-area guarantee.
 *
 * Also adds the `area_requests.*` admin permissions (the "Area requests"
 * panel) to an already-seeded permission catalogue.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $actions = ['view', 'export'];

    public function up(): void
    {
        if (! Schema::hasTable('service_area_votes')) {
            Schema::create('service_area_votes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                // HMAC of the client's device id (never the raw id).
                $table->string('device_hash', 64)->nullable();
                // HMAC of the voter's IP, used only to cap guest votes per network.
                $table->string('ip_hash', 64)->nullable();
                $table->string('voter_key', 80);
                $table->string('area_key', 80);
                $table->string('area_label', 160)->nullable();
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->string('pincode', 12)->nullable();
                $table->string('locality', 120)->nullable();
                $table->string('district', 120)->nullable();
                $table->string('state', 120)->nullable();
                $table->string('service', 16)->default('all');
                $table->timestamp('created_at')->nullable();

                $table->unique(['area_key', 'voter_key'], 'service_area_votes_area_voter_unique');
                $table->index(['area_key', 'device_hash'], 'service_area_votes_area_device_index');
                $table->index(['area_key', 'ip_hash', 'created_at'], 'service_area_votes_area_ip_index');
                $table->index(['state', 'district'], 'service_area_votes_state_district_index');
                $table->index('created_at', 'service_area_votes_created_at_index');
            });
        }

        $this->seedPermissions();
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')->where('module', 'area_requests')->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        Schema::dropIfExists('service_area_votes');
    }

    /**
     * Adds area_requests.view/export to an environment whose permission
     * catalogue is already seeded (RolePermissionSeeder lists the module for
     * fresh installs). The super admin gets both; any role that can already
     * view service zones gets `view`, since deciding where to open next is
     * zone work.
     */
    private function seedPermissions(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        $now = now();

        foreach ($this->actions as $action) {
            DB::table('permissions')->insertOrIgnore([
                'name' => 'Area_requests '.ucfirst($action),
                'slug' => "area_requests.{$action}",
                'module' => 'area_requests',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $superAdmin = DB::table('roles')->where('slug', 'super_admin')->value('id');

        if ($superAdmin !== null) {
            foreach (DB::table('permissions')->where('module', 'area_requests')->pluck('id') as $permissionId) {
                DB::table('role_permission')->insertOrIgnore(['role_id' => $superAdmin, 'permission_id' => $permissionId]);
            }
        }

        $zonesView = DB::table('permissions')->where('slug', 'zones.view')->value('id');
        $areaView = DB::table('permissions')->where('slug', 'area_requests.view')->value('id');

        if ($zonesView === null || $areaView === null) {
            return;
        }

        foreach (DB::table('role_permission')->where('permission_id', $zonesView)->pluck('role_id') as $roleId) {
            DB::table('role_permission')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $areaView]);
        }
    }
};
