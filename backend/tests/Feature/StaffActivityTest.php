<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StaffDepartment;
use App\Models\StaffPresenceDaily;
use App\Models\StaffProfile;
use App\Models\StaffTask;
use App\Models\StaffTaskUpdate;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Staff activity tracking: departments, staff profiles, task assignment and
 * status lifecycle with automatic timing, own-task scoping, presence
 * heartbeat, daily activity, and the daily / performance reports with CSV
 * export, including their authorization.
 */
class StaffActivityTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Kolkata';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-19 10:00', self::TZ));
    }

    // -----------------------------------------------------------------
    // Tasks
    // -----------------------------------------------------------------

    public function test_manager_assigns_a_task_which_is_recorded_audited_and_notified(): void
    {
        $manager = $this->superAdmin();
        $staff = $this->staffMember();
        $department = StaffDepartment::where('slug', 'support')->sole();

        Sanctum::actingAs($manager, ['*']);

        $response = $this->postJson('/api/v1/admin/staff-tasks', [
            'title' => 'Clear the refund backlog',
            'description' => 'All refunds older than 2 days',
            'department_id' => $department->id,
            'priority' => 'high',
            'assigned_to' => $staff->id,
            'due_at' => now()->addHours(8)->toIso8601String(),
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.assignee.id', $staff->id)
            ->assertJsonPath('data.department.name', 'Support')
            ->assertJsonPath('data.updates.0.type', 'created');

        $task = StaffTask::findOrFail($response->json('data.id'));
        $this->assertSame($manager->id, $task->assigned_by);
        $this->assertNull($task->started_at);
        $this->assertStringStartsWith('TSK-', $task->task_number);
        $this->assertTrue(AuditLog::where('action', 'staff_task.created')->where('entity_id', $task->id)->where('user_id', $manager->id)->exists());
        $this->assertTrue(Notification::where('user_id', $staff->id)->where('data->event', 'staff.task_assigned')->exists());
    }

    public function test_tasks_can_only_be_assigned_to_active_admin_staff_in_an_active_department(): void
    {
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $customer = User::factory()->create(['user_type' => 'customer']);
        $customer->roles()->sync([Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer', 'is_system' => true])->id]);
        $vendor = User::factory()->create(['user_type' => 'vendor']);
        $vendor->roles()->sync([Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor', 'is_system' => true])->id]);
        $inactive = $this->staffMember();
        $inactive->update(['is_active' => false]);

        foreach ([$customer, $vendor, $inactive] as $user) {
            $this->postJson('/api/v1/admin/staff-tasks', ['title' => 'Do a thing', 'assigned_to' => $user->id])
                ->assertStatus(422)
                ->assertJsonValidationErrors('assigned_to', 'errors');
        }

        $closed = StaffDepartment::factory()->create(['is_active' => false]);

        $this->postJson('/api/v1/admin/staff-tasks', ['title' => 'Do a thing', 'assigned_to' => $this->staffMember()->id, 'department_id' => $closed->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('department_id', 'errors');

        $this->postJson('/api/v1/admin/staff-tasks', ['title' => 'Do a thing', 'assigned_to' => $this->staffMember()->id, 'due_at' => now()->subHour()->toIso8601String()])
            ->assertStatus(422)
            ->assertJsonValidationErrors('due_at', 'errors');

        $this->assertSame(0, StaffTask::count());
    }

    public function test_status_changes_record_start_completion_and_time_spent_automatically(): void
    {
        $staff = $this->staffMember();
        $task = $this->task($staff, ['due_at' => now()->addHours(2)]);

        Sanctum::actingAs($staff, ['*']);

        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/status", ['status' => 'in_progress'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.started_at', now()->toIso8601String());

        $this->travel(30)->minutes();
        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/status", ['status' => 'on_hold', 'comment' => 'Waiting for finance'])->assertOk();
        $this->assertSame(1800, $task->fresh()->time_spent_seconds);

        // Time on hold is not work time.
        $this->travel(45)->minutes();
        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/status", ['status' => 'in_progress'])->assertOk();
        $this->travel(10)->minutes();

        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/status", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.completed_on_time', true)
            ->assertJsonPath('data.time_spent_seconds', 2400);

        $task->refresh();
        $this->assertSame('2026-11-19 04:30:00', $task->started_at->utc()->toDateTimeString());
        $this->assertSame(now()->toDateTimeString(), $task->completed_at->toDateTimeString());
        $this->assertNull($task->last_started_at);

        $this->assertSame(
            [['pending', 'in_progress'], ['in_progress', 'on_hold'], ['on_hold', 'in_progress'], ['in_progress', 'completed']],
            StaffTaskUpdate::where('staff_task_id', $task->id)->where('type', 'status_changed')->orderBy('id')->get()->map(fn ($u) => [$u->from_status, $u->to_status])->all(),
        );
        $this->assertSame('Waiting for finance', StaffTaskUpdate::where('to_status', 'on_hold')->sole()->comment);
        $this->assertSame(4, AuditLog::where('action', 'staff_task.status_changed')->where('entity_id', $task->id)->where('user_id', $staff->id)->count());
    }

    public function test_completing_after_the_due_date_is_recorded_as_late(): void
    {
        $staff = $this->staffMember();
        $task = $this->task($staff, ['due_at' => now()->addHour()]);

        Sanctum::actingAs($staff, ['*']);
        $this->travel(2)->hours();

        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/status", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.completed_on_time', false);

        // Completed straight from pending: the start time is the completion time.
        $this->assertNotNull($task->fresh()->started_at);
    }

    public function test_setting_the_same_status_or_an_unknown_one_is_rejected(): void
    {
        $staff = $this->staffMember();
        $task = $this->task($staff);

        Sanctum::actingAs($staff, ['*']);

        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/status", ['status' => 'pending'])->assertStatus(422);
        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/status", ['status' => 'cancelled'])->assertStatus(422);
        $this->assertSame(0, StaffTaskUpdate::where('type', 'status_changed')->count());
    }

    public function test_staff_only_see_and_update_their_own_tasks(): void
    {
        $staff = $this->staffMember();
        $colleague = $this->staffMember();
        $mine = $this->task($staff);
        $theirs = $this->task($colleague);

        Sanctum::actingAs($staff, ['*']);

        $this->getJson('/api/v1/admin/me/tasks')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->id)
            ->assertJsonPath('meta.summary.by_status.pending', 1);

        $this->getJson("/api/v1/admin/me/tasks/{$theirs->id}")->assertNotFound();
        $this->postJson("/api/v1/admin/me/tasks/{$theirs->id}/status", ['status' => 'completed'])->assertNotFound();
        $this->postJson("/api/v1/admin/me/tasks/{$theirs->id}/comments", ['comment' => 'mine now'])->assertNotFound();
        $this->assertSame('pending', $theirs->fresh()->status);

        // Without staff.* permissions the manager endpoints stay closed.
        $this->getJson('/api/v1/admin/staff-tasks')->assertForbidden();
        $this->postJson("/api/v1/admin/staff-tasks/{$theirs->id}/status", ['status' => 'completed'])->assertForbidden();
        $this->postJson('/api/v1/admin/staff-tasks', ['title' => 'Self assigned', 'assigned_to' => $staff->id])->assertForbidden();
        $this->getJson('/api/v1/admin/staff')->assertForbidden();
        $this->getJson("/api/v1/admin/staff/{$colleague->id}/activity")->assertForbidden();
        $this->getJson('/api/v1/admin/staff-reports/performance')->assertForbidden();
    }

    public function test_only_a_manager_can_reopen_a_completed_task(): void
    {
        $staff = $this->staffMember();
        $task = $this->task($staff);

        Sanctum::actingAs($staff, ['*']);
        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/status", ['status' => 'completed'])->assertOk();
        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/status", ['status' => 'in_progress'])->assertForbidden();
        $this->assertSame('completed', $task->fresh()->status);

        Sanctum::actingAs($this->limitedAdmin(['staff.view', 'staff.update']), ['*']);
        $this->postJson("/api/v1/admin/staff-tasks/{$task->id}/status", ['status' => 'in_progress', 'comment' => 'Missed two refunds'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.completed_at', null)
            ->assertJsonPath('data.updates.0.comment', 'Missed two refunds');
    }

    public function test_assigning_needs_create_and_changing_status_needs_update_on_the_manager_endpoints(): void
    {
        $staff = $this->staffMember();
        $task = $this->task($staff);

        // An assigner (staff.create) cannot move someone else's task.
        Sanctum::actingAs($this->limitedAdmin(['staff.view', 'staff.create']), ['*']);
        $this->postJson("/api/v1/admin/staff-tasks/{$task->id}/status", ['status' => 'completed'])->assertForbidden();
        $this->assertSame('pending', $task->fresh()->status);
        $this->assertNull($task->fresh()->completed_at);

        // An editor (staff.update) cannot assign new work.
        Sanctum::actingAs($this->limitedAdmin(['staff.view', 'staff.update']), ['*']);
        $this->postJson('/api/v1/admin/staff-tasks', ['title' => 'Sneaky task', 'assigned_to' => $staff->id])->assertForbidden();
        $this->assertSame(1, StaffTask::count());

        $this->postJson("/api/v1/admin/staff-tasks/{$task->id}/status", ['status' => 'in_progress'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');
    }

    public function test_comments_and_edits_are_kept_on_the_task_timeline(): void
    {
        $manager = $this->limitedAdmin(['staff.view', 'staff.create', 'staff.update', 'staff.delete']);
        $staff = $this->staffMember();
        $other = $this->staffMember();
        $task = $this->task($staff);

        Sanctum::actingAs($staff, ['*']);
        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/comments", ['comment' => 'Started reviewing'])->assertCreated();
        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/comments", ['comment' => ''])->assertStatus(422);

        Sanctum::actingAs($manager, ['*']);
        $this->putJson("/api/v1/admin/staff-tasks/{$task->id}", ['priority' => 'urgent', 'assigned_to' => $other->id])
            ->assertOk()
            ->assertJsonPath('data.assignee.id', $other->id)
            ->assertJsonPath('data.updates.0.type', 'reassigned');

        $this->getJson("/api/v1/admin/staff-tasks/{$task->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.updates')
            ->assertJsonPath('data.updates.1.comment', 'Started reviewing');

        $this->assertTrue(AuditLog::where('action', 'staff_task.reassigned')->where('entity_id', $task->id)->exists());
        $this->assertTrue(Notification::where('user_id', $other->id)->where('data->event', 'staff.task_assigned')->exists());

        $this->deleteJson("/api/v1/admin/staff-tasks/{$task->id}")->assertOk();
        $this->assertSoftDeleted($task);
        $this->assertTrue(StaffTaskUpdate::where('staff_task_id', $task->id)->where('type', 'deleted')->exists());
    }

    public function test_manager_task_list_filters_and_summarises(): void
    {
        $staff = $this->staffMember();
        $this->task($staff, ['due_at' => now()->subHour()]);
        $this->task($staff, ['status' => 'completed', 'completed_at' => now()]);
        $this->task($this->staffMember());

        Sanctum::actingAs($this->limitedAdmin(['staff.view']), ['*']);

        $this->getJson("/api/v1/admin/staff-tasks?assigned_to={$staff->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.summary.by_status.pending', 1)
            ->assertJsonPath('meta.summary.by_status.completed', 1)
            ->assertJsonPath('meta.summary.overdue', 1);

        $this->getJson('/api/v1/admin/staff-tasks?overdue=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_overdue', true);
        $this->getJson('/api/v1/admin/staff-tasks?status=archived')->assertStatus(422);

        // View-only managers cannot assign.
        $this->postJson('/api/v1/admin/staff-tasks', ['title' => 'Nope', 'assigned_to' => $staff->id])->assertForbidden();
    }

    // -----------------------------------------------------------------
    // Presence and activity
    // -----------------------------------------------------------------

    public function test_heartbeats_track_current_section_and_credit_time_to_the_previous_one(): void
    {
        $staff = $this->staffMember();
        Sanctum::actingAs($staff, ['*']);

        $this->postJson('/api/v1/admin/me/heartbeat', ['path' => '/orders?status=pending#top'])
            ->assertOk()
            ->assertJsonPath('data.current_section', 'orders');

        $this->travel(60)->seconds();
        $this->postJson('/api/v1/admin/me/heartbeat', ['path' => '/orders/55'])->assertOk();
        $this->travel(45)->seconds();
        $this->postJson('/api/v1/admin/me/heartbeat', ['path' => '/refunds'])->assertOk();

        // A long gap (panel closed) is not counted.
        $this->travel(2)->hours();
        $this->postJson('/api/v1/admin/me/heartbeat', ['path' => '/refunds'])->assertOk();

        $this->assertSame(105, StaffPresenceDaily::where('user_id', $staff->id)->where('section', 'orders')->sole()->active_seconds);
        $this->assertSame(0, StaffPresenceDaily::where('user_id', $staff->id)->where('section', 'refunds')->sole()->active_seconds);

        $profile = StaffProfile::where('user_id', $staff->id)->sole();
        $this->assertSame('refunds', $profile->current_section);
        $this->assertSame('/refunds', $profile->current_path);

        $this->postJson('/api/v1/admin/me/heartbeat', ['path' => '/<script>alert(1)</script>'])->assertOk();
        $this->assertSame('scriptalert1', StaffProfile::where('user_id', $staff->id)->value('current_section'));
        $this->postJson('/api/v1/admin/me/heartbeat', [])->assertStatus(422);

        Sanctum::actingAs($this->superAdmin(), ['*']);
        $this->getJson('/api/v1/admin/staff?presence=online')
            ->assertOk()
            ->assertJsonFragment(['id' => $staff->id, 'is_online' => true]);

        $this->travel(10)->minutes();
        $this->getJson("/api/v1/admin/staff/{$staff->id}")->assertOk()->assertJsonPath('data.is_online', false);
    }

    public function test_non_admin_users_cannot_reach_the_staff_endpoints(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $customer->roles()->sync([Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer', 'is_system' => true])->id]);

        Sanctum::actingAs($customer, ['*']);

        $this->postJson('/api/v1/admin/me/heartbeat', ['path' => '/orders'])->assertForbidden();
        $this->getJson('/api/v1/admin/me/tasks')->assertForbidden();
        $this->assertSame(0, StaffProfile::count());
    }

    public function test_daily_activity_shows_actions_by_section_task_work_and_active_time(): void
    {
        $staff = $this->staffMember();
        $task = $this->task($staff);

        Sanctum::actingAs($staff, ['*']);
        $this->postJson('/api/v1/admin/me/heartbeat', ['path' => '/orders'])->assertOk();
        app(AuditService::class)->log('order.cancelled', 'App\\Models\\Order', 77, description: 'Order cancelled by admin', actor: $staff);
        $this->travel(60)->seconds();
        $this->postJson('/api/v1/admin/me/heartbeat', ['path' => '/orders'])->assertOk();
        $this->postJson("/api/v1/admin/me/tasks/{$task->id}/status", ['status' => 'completed'])->assertOk();

        // Yesterday's work stays on yesterday.
        (new AuditLog(['user_id' => $staff->id, 'action' => 'old.action', 'entity_type' => 'App\\Models\\Order']))->forceFill(['created_at' => now()->subDay()])->save();

        Sanctum::actingAs($this->limitedAdmin(['staff.view']), ['*']);

        $response = $this->getJson("/api/v1/admin/staff/{$staff->id}/activity?date=2026-11-19")
            ->assertOk()
            ->assertJsonPath('data.summary.actions', 2)
            ->assertJsonPath('data.summary.tasks_completed', 1)
            ->assertJsonPath('data.summary.task_updates', 1)
            ->assertJsonPath('data.summary.active_seconds', 60)
            ->assertJsonPath('data.completed_tasks.0.id', $task->id);

        $sections = collect($response->json('data.sections'))->keyBy('section');
        $this->assertSame(1, $sections['orders']['actions']);
        $this->assertSame(60, $sections['orders']['active_seconds']);
        $this->assertSame(1, $sections['staff-tasks']['actions']);
        $this->assertContains('order.cancelled', array_column($response->json('data.actions'), 'action'));
        $this->assertNotContains('old.action', array_column($response->json('data.actions'), 'action'));

        $this->getJson("/api/v1/admin/staff/{$staff->id}/activity?date=19-11-2026")->assertStatus(422);

        $customer = User::factory()->create();
        $this->getJson("/api/v1/admin/staff/{$customer->id}/activity")->assertNotFound();

        // Staff see their own day too.
        Sanctum::actingAs($staff, ['*']);
        $this->getJson('/api/v1/admin/me/activity')->assertOk()->assertJsonPath('data.summary.tasks_completed', 1);
    }

    // -----------------------------------------------------------------
    // Profiles and departments
    // -----------------------------------------------------------------

    public function test_staff_profile_assigns_department_and_responsibilities(): void
    {
        $staff = $this->staffMember();
        $other = $this->staffMember();
        $finance = StaffDepartment::where('slug', 'finance')->sole();

        Sanctum::actingAs($this->limitedAdmin(['staff.view']), ['*']);
        $this->putJson("/api/v1/admin/staff/{$staff->id}/profile", ['department_id' => $finance->id])->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['staff.view', 'staff.update']), ['*']);

        $this->putJson("/api/v1/admin/staff/{$staff->id}/profile", [
            'department_id' => $finance->id,
            'designation' => 'Payout executive',
            'responsibilities' => ['Weekly payouts', ' Refund approvals ', 'Weekly payouts'],
        ])->assertOk()
            ->assertJsonPath('data.department.name', 'Finance')
            ->assertJsonPath('data.responsibilities', ['Weekly payouts', 'Refund approvals']);

        // The Staff ID is changed by a super admin only.
        $this->putJson("/api/v1/admin/staff/{$staff->id}/profile", ['employee_code' => 'FIN-007'])->assertForbidden();

        Sanctum::actingAs($this->superAdmin(), ['*']);
        $this->putJson("/api/v1/admin/staff/{$staff->id}/profile", ['employee_code' => 'FIN-007'])
            ->assertOk()
            ->assertJsonPath('data.staff_code', 'FIN-007');

        Sanctum::actingAs($this->limitedAdmin(['staff.view', 'staff.update']), ['*']);

        $this->assertTrue(AuditLog::where('action', 'staff.profile_updated')->exists());

        $this->putJson("/api/v1/admin/staff/{$other->id}/profile", ['employee_code' => 'FIN-007'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('employee_code', 'errors');

        $this->getJson("/api/v1/admin/staff?department_id={$finance->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $staff->id);

        $customer = User::factory()->create();
        $this->putJson("/api/v1/admin/staff/{$customer->id}/profile", ['designation' => 'Hacker'])->assertNotFound();
        $this->assertNull(StaffProfile::where('user_id', $customer->id)->first());
    }

    public function test_departments_are_configurable_but_in_use_ones_cannot_be_deleted(): void
    {
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $this->getJson('/api/v1/admin/staff-departments')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.name', 'Operations');

        $id = $this->postJson('/api/v1/admin/staff-departments', ['name' => 'Fleet'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/staff-departments', ['name' => 'fleet'])->assertStatus(422);
        $this->putJson("/api/v1/admin/staff-departments/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);

        $support = StaffDepartment::where('slug', 'support')->sole();
        $this->task($this->staffMember(), ['department_id' => $support->id]);

        $this->deleteJson("/api/v1/admin/staff-departments/{$support->id}")->assertStatus(422);
        $this->deleteJson("/api/v1/admin/staff-departments/{$id}")->assertOk();
        $this->assertNull(StaffDepartment::find($id));
        $this->assertTrue(AuditLog::where('action', 'staff_department.deleted')->exists());
    }

    // -----------------------------------------------------------------
    // Reports
    // -----------------------------------------------------------------

    public function test_performance_report_measures_assigned_completed_on_time_and_completion_time(): void
    {
        $staff = $this->staffMember(['name' => 'Asha Rao']);
        $idle = $this->staffMember(['name' => 'Bala K']);

        // Assigned yesterday, done in 2 hours, on time.
        $this->task($staff, ['created_at' => now()->subDay(), 'due_at' => now()->subDay()->addHours(4), 'status' => 'completed', 'started_at' => now()->subDay(), 'completed_at' => now()->subDay()->addHours(2), 'completed_on_time' => true, 'time_spent_seconds' => 3600]);
        // Assigned yesterday, done 4 hours later, late.
        $this->task($staff, ['created_at' => now()->subDay(), 'due_at' => now()->subDay()->addHour(), 'status' => 'completed', 'started_at' => now()->subDay(), 'completed_at' => now()->subDay()->addHours(4), 'completed_on_time' => false, 'time_spent_seconds' => 7200]);
        // Still open and overdue.
        $this->task($staff, ['created_at' => now()->subDay(), 'due_at' => now()->subHour()]);
        // Outside the range.
        $this->task($staff, ['created_at' => now()->subDays(30), 'status' => 'completed', 'completed_at' => now()->subDays(29)]);

        Sanctum::actingAs($this->limitedAdmin(['staff.view']), ['*']);

        $response = $this->getJson('/api/v1/admin/staff-reports/performance?from=2026-11-18&to=2026-11-19')->assertOk();
        $rows = collect($response->json('data.rows'))->keyBy('user_id');

        $this->assertSame(3, $rows[$staff->id]['tasks_assigned']);
        $this->assertSame(2, $rows[$staff->id]['tasks_completed']);
        $this->assertSame(66.7, $rows[$staff->id]['completion_rate']);
        $this->assertSame(50, (int) $rows[$staff->id]['on_time_rate']);
        $this->assertSame(3 * 3600, $rows[$staff->id]['avg_completion_seconds']);
        $this->assertSame(5400, $rows[$staff->id]['avg_work_seconds']);
        $this->assertSame(1, $rows[$staff->id]['tasks_overdue']);
        $this->assertSame(0, $rows[$idle->id]['tasks_assigned']);
        $this->assertNull($rows[$idle->id]['completion_rate']);

        $daily = collect($this->getJson("/api/v1/admin/staff-reports/daily?from=2026-11-18&to=2026-11-19&user_id={$staff->id}")->assertOk()->json('data.rows'));
        $yesterday = $daily->firstWhere('date', '2026-11-18');
        $this->assertSame(3, $yesterday['tasks_assigned']);
        $this->assertSame(2, $yesterday['tasks_completed']);
        $this->assertSame(1, $yesterday['tasks_completed_on_time']);

        $this->getJson('/api/v1/admin/staff-reports/daily?from=2026-01-01&to=2026-11-19')->assertStatus(422);
        $this->getJson('/api/v1/admin/staff-reports/daily?from=2026-11-19&to=2026-11-18')->assertStatus(422);
    }

    public function test_csv_export_needs_the_export_permission_and_neutralises_formulas(): void
    {
        $staff = $this->staffMember(['name' => '=HYPERLINK("http://evil")']);
        $this->task($staff, ['status' => 'completed', 'completed_at' => now(), 'completed_on_time' => true]);

        Sanctum::actingAs($this->limitedAdmin(['staff.view']), ['*']);
        $this->get('/api/v1/admin/staff-reports/export?type=performance')->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['staff.view', 'staff.export']), ['*']);
        $this->get('/api/v1/admin/staff-reports/export?type=unknown')->assertStatus(422);

        $csv = $this->get('/api/v1/admin/staff-reports/export?type=performance&from=2026-11-19&to=2026-11-19')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->streamedContent();

        $this->assertStringContainsString('Tasks completed', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertTrue(AuditLog::where('action', 'staff_reports.exported')->exists());

        $daily = $this->get('/api/v1/admin/staff-reports/export?type=daily&from=2026-11-19&to=2026-11-19')->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-11-19', $daily);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    private function superAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
    }

    /**
     * An admin-panel staff member with a role unrelated to staff management.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function staffMember(array $attributes = []): User
    {
        return $this->limitedAdmin(['orders.view'], $attributes);
    }

    /**
     * @param  list<string>  $slugs
     * @param  array<string, mixed>  $attributes
     */
    private function limitedAdmin(array $slugs, array $attributes = []): User
    {
        $role = Role::create(['slug' => 'ops_'.Str::lower(Str::random(6)), 'name' => 'Ops '.Str::random(6), 'is_system' => false]);
        $role->permissions()->sync(collect($slugs)->map(
            fn (string $slug) => Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => explode('.', $slug)[0]])->id
        ));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true] + $attributes);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function task(User $assignee, array $attributes = []): StaffTask
    {
        $task = StaffTask::factory()->create(['assigned_to' => $assignee->id] + $attributes);

        if (isset($attributes['created_at'])) {
            $task->forceFill(['created_at' => $attributes['created_at']])->saveQuietly();
        }

        return $task;
    }
}
