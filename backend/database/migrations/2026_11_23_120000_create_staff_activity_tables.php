<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Staff activity tracking (admin panel staff).
 *
 * - staff_departments: configurable departments / sections (seeded with the
 *   defaults from config/staff.php).
 * - staff_profiles: one row per admin-panel staff member: department,
 *   staff ID, designation, responsibilities, and the presence fields the
 *   heartbeat keeps current (last active time, current section).
 * - staff_tasks: tasks assigned to staff. Start / completion times and the
 *   time spent in progress are recorded automatically on status changes.
 * - staff_task_updates: append-only timeline of every task change and
 *   comment.
 * - staff_presence_daily: active time per staff member, day and admin
 *   section, accumulated from heartbeats.
 * - staff.* permissions for the admin panel.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $actions = ['view', 'create', 'update', 'delete', 'approve', 'cancel', 'refund', 'adjust', 'export'];

    public function up(): void
    {
        if (! Schema::hasTable('staff_departments')) {
            Schema::create('staff_departments', function (Blueprint $table) {
                $table->id();
                $table->string('name', 80)->unique();
                $table->string('slug', 80)->unique();
                $table->string('description', 500)->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('staff_profiles')) {
            Schema::create('staff_profiles', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $table->foreignId('department_id')->nullable()->constrained('staff_departments')->nullOnDelete();
                $table->string('employee_code', 40)->nullable()->unique();
                $table->string('designation', 120)->nullable();
                $table->json('responsibilities')->nullable();
                $table->timestamp('last_active_at')->nullable()->index();
                $table->string('current_section', 60)->nullable();
                $table->string('current_path', 255)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('staff_tasks')) {
            Schema::create('staff_tasks', function (Blueprint $table) {
                $table->id();
                $table->string('task_number', 30)->unique();
                $table->string('title', 200);
                $table->text('description')->nullable();
                $table->foreignId('department_id')->nullable()->constrained('staff_departments')->nullOnDelete();
                $table->string('priority', 10)->default('medium');
                $table->string('status', 20)->default('pending');
                $table->foreignId('assigned_to')->constrained('users');
                $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('due_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                // Start of the current in-progress run; cleared when it ends.
                $table->timestamp('last_started_at')->nullable();
                $table->unsignedInteger('time_spent_seconds')->default(0);
                $table->boolean('completed_on_time')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['assigned_to', 'status']);
                $table->index(['status', 'due_at']);
                $table->index('completed_at');
            });
        }

        if (! Schema::hasTable('staff_task_updates')) {
            Schema::create('staff_task_updates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('staff_task_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('type', 30); // created | status_changed | comment | updated | reassigned | deleted
                $table->string('from_status', 20)->nullable();
                $table->string('to_status', 20)->nullable();
                $table->text('comment')->nullable();
                $table->json('meta')->nullable();
                $table->timestamp('created_at')->nullable()->index();

                $table->index(['user_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('staff_presence_daily')) {
            Schema::create('staff_presence_daily', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->date('activity_date');
                $table->string('section', 60);
                $table->unsignedInteger('active_seconds')->default(0);
                $table->unsignedInteger('heartbeats')->default(0);
                $table->timestamp('first_seen_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'activity_date', 'section']);
                $table->index('activity_date');
            });
        }

        $this->seedDepartments();
        $this->seedPermissions();
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')->where('module', 'staff')->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        Schema::dropIfExists('staff_presence_daily');
        Schema::dropIfExists('staff_task_updates');
        Schema::dropIfExists('staff_tasks');
        Schema::dropIfExists('staff_profiles');
        Schema::dropIfExists('staff_departments');
    }

    private function seedDepartments(): void
    {
        $now = now();

        foreach ((array) config('staff.default_departments', []) as $index => $name) {
            DB::table('staff_departments')->insertOrIgnore([
                'name' => $name,
                'slug' => Str::slug($name),
                'is_active' => true,
                'sort_order' => $index,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Adds the staff.* permissions to an environment whose permission
     * catalogue is already seeded (RolePermissionSeeder lists the module for
     * fresh installs), so they can be granted from the roles screen.
     */
    private function seedPermissions(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        $now = now();

        foreach ($this->actions as $action) {
            DB::table('permissions')->insertOrIgnore([
                'name' => 'Staff '.ucfirst($action),
                'slug' => "staff.{$action}",
                'module' => 'staff',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $superAdmin = DB::table('roles')->where('slug', 'super_admin')->value('id');

        if ($superAdmin === null) {
            return;
        }

        foreach (DB::table('permissions')->where('module', 'staff')->pluck('id') as $permissionId) {
            DB::table('role_permission')->insertOrIgnore(['role_id' => $superAdmin, 'permission_id' => $permissionId]);
        }
    }
};
