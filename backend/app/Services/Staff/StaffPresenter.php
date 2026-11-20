<?php

namespace App\Services\Staff;

use App\Models\StaffDepartment;
use App\Models\StaffProfile;
use App\Models\StaffTask;
use App\Models\StaffTaskUpdate;
use App\Models\User;

/**
 * API shapes for staff, departments and tasks, shared by the admin and the
 * "my work" endpoints.
 */
class StaffPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function staff(User $user, ?StaffProfile $profile): array
    {
        $section = $profile?->current_section;

        return [
            'id' => $user->id,
            'staff_code' => $profile?->employee_code ?: 'STF-'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT),
            'employee_code' => $profile?->employee_code,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar' => $user->avatar,
            'is_active' => (bool) $user->is_active,
            'roles' => $user->relationLoaded('roles')
                ? $user->roles->map(fn ($role) => ['id' => $role->id, 'name' => $role->name, 'slug' => $role->slug])->values()->all()
                : [],
            'department' => $profile?->department ? self::department($profile->department) : null,
            'designation' => $profile?->designation,
            'responsibilities' => array_values((array) ($profile?->responsibilities ?? [])),
            'last_active_at' => $profile?->last_active_at?->toIso8601String(),
            'is_online' => $profile?->isOnline() ?? false,
            'current_section' => $section,
            'current_section_label' => $section ? StaffActivityService::sectionLabel($section) : null,
            'current_path' => $profile?->current_path,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int, name: string, slug: string, description: string|null, is_active: bool, sort_order: int}
     */
    public static function department(StaffDepartment $department): array
    {
        return [
            'id' => $department->id,
            'name' => $department->name,
            'slug' => $department->slug,
            'description' => $department->description,
            'is_active' => (bool) $department->is_active,
            'sort_order' => (int) $department->sort_order,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function task(StaffTask $task, bool $withUpdates = false): array
    {
        $payload = [
            'id' => $task->id,
            'task_number' => $task->task_number,
            'title' => $task->title,
            'description' => $task->description,
            'priority' => $task->priority,
            'status' => $task->status,
            'status_label' => StaffTask::STATUS_LABELS[$task->status] ?? $task->status,
            'department' => $task->department ? ['id' => $task->department->id, 'name' => $task->department->name] : null,
            'department_id' => $task->department_id,
            'assigned_to' => $task->assigned_to,
            'assignee' => $task->assignee ? ['id' => $task->assignee->id, 'name' => $task->assignee->name, 'email' => $task->assignee->email] : null,
            'assigned_by' => $task->assigned_by,
            'assigner' => $task->assigner ? ['id' => $task->assigner->id, 'name' => $task->assigner->name] : null,
            'due_at' => $task->due_at?->toIso8601String(),
            'started_at' => $task->started_at?->toIso8601String(),
            'completed_at' => $task->completed_at?->toIso8601String(),
            'completed_on_time' => $task->completed_on_time,
            'is_overdue' => $task->isOverdue(),
            'time_spent_seconds' => $task->workedSeconds(),
            'created_at' => $task->created_at?->toIso8601String(),
            'updated_at' => $task->updated_at?->toIso8601String(),
        ];

        if ($withUpdates) {
            $payload['updates'] = $task->updates
                ->sortByDesc('id')
                ->map(fn (StaffTaskUpdate $update) => [
                    'id' => $update->id,
                    'type' => $update->type,
                    'from_status' => $update->from_status,
                    'to_status' => $update->to_status,
                    'comment' => $update->comment,
                    'meta' => $update->meta,
                    'user' => $update->user ? ['id' => $update->user->id, 'name' => $update->user->name] : null,
                    'created_at' => $update->created_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        return $payload;
    }

    /**
     * Eager loads for task payloads.
     *
     * @return list<string>
     */
    public static function taskRelations(bool $withUpdates = false): array
    {
        return array_merge(
            ['department:id,name', 'assignee:id,name,email', 'assigner:id,name'],
            $withUpdates ? ['updates.user:id,name'] : [],
        );
    }
}
