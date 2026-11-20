<?php

namespace App\Services\Staff;

use App\Models\StaffTask;
use App\Models\StaffTaskUpdate;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Notifications\NotificationDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Staff task lifecycle.
 *
 * Every change writes a StaffTaskUpdate (the task's own timeline) and an
 * AuditService entry (the platform audit trail the staff activity feed is
 * built from). Work timing is recorded here on status changes and never
 * accepted from clients:
 *
 * - entering in_progress sets started_at (first time only) and opens a run;
 * - leaving in_progress adds the run to time_spent_seconds;
 * - entering completed sets completed_at and whether it beat the due date;
 * - reopening a completed task clears completed_at.
 */
class StaffTaskService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly NotificationDispatcher $notifications,
    ) {}

    /**
     * @param  array{title: string, description?: string|null, department_id?: int|null, priority?: string|null, assigned_to: int, due_at?: string|null}  $data
     */
    public function create(array $data, User $actor): StaffTask
    {
        $task = DB::transaction(function () use ($data, $actor) {
            $task = StaffTask::create([
                'task_number' => $this->nextNumber(),
                'title' => trim($data['title']),
                'description' => isset($data['description']) ? trim((string) $data['description']) ?: null : null,
                'department_id' => $data['department_id'] ?? null,
                'priority' => $data['priority'] ?? 'medium',
                'status' => StaffTask::STATUS_PENDING,
                'assigned_to' => (int) $data['assigned_to'],
                'assigned_by' => $actor->id,
                'due_at' => ! empty($data['due_at']) ? CarbonImmutable::parse($data['due_at'])->utc() : null,
            ]);

            $this->record($task, $actor, StaffTaskUpdate::TYPE_CREATED, toStatus: $task->status, meta: ['assigned_to' => $task->assigned_to]);

            $this->audit->log(
                action: 'staff_task.created',
                entityType: StaffTask::class,
                entityId: $task->id,
                newValues: $this->auditable($task),
                description: "Task {$task->task_number} assigned to user #{$task->assigned_to}",
                actor: $actor,
            );

            return $task;
        });

        $this->notifyAssignee($task);

        return $task;
    }

    /**
     * Edit task details. A changed assignee is recorded as a reassignment
     * and notified.
     *
     * @param  array{title?: string, description?: string|null, department_id?: int|null, priority?: string, assigned_to?: int, due_at?: string|null}  $data
     */
    public function update(StaffTask $task, array $data, User $actor): StaffTask
    {
        $reassigned = false;

        $task = DB::transaction(function () use ($task, $data, $actor, &$reassigned) {
            /** @var StaffTask $locked */
            $locked = StaffTask::query()->lockForUpdate()->findOrFail($task->id);
            $before = $this->auditable($locked);
            $previousAssignee = (int) $locked->assigned_to;

            if (array_key_exists('title', $data)) {
                $locked->title = trim((string) $data['title']);
            }

            if (array_key_exists('description', $data)) {
                $locked->description = trim((string) $data['description']) ?: null;
            }

            foreach (['department_id', 'priority', 'assigned_to'] as $field) {
                if (array_key_exists($field, $data)) {
                    $locked->{$field} = $data[$field];
                }
            }

            if (array_key_exists('due_at', $data)) {
                $locked->due_at = ! empty($data['due_at']) ? CarbonImmutable::parse($data['due_at'])->utc() : null;

                if ($locked->status === StaffTask::STATUS_COMPLETED && $locked->completed_at !== null) {
                    $locked->completed_on_time = $locked->due_at === null ? null : $locked->completed_at->lte($locked->due_at);
                }
            }

            if (! $locked->isDirty()) {
                return $locked;
            }

            $changed = array_keys($locked->getDirty());
            $locked->save();

            $reassigned = (int) $locked->assigned_to !== $previousAssignee;

            $this->record(
                $locked,
                $actor,
                $reassigned ? StaffTaskUpdate::TYPE_REASSIGNED : StaffTaskUpdate::TYPE_UPDATED,
                meta: ['changed' => $changed] + ($reassigned ? ['from_user_id' => $previousAssignee, 'to_user_id' => (int) $locked->assigned_to] : []),
            );

            $this->audit->log(
                action: $reassigned ? 'staff_task.reassigned' : 'staff_task.updated',
                entityType: StaffTask::class,
                entityId: $locked->id,
                oldValues: array_intersect_key($before, array_flip($changed)),
                newValues: array_intersect_key($this->auditable($locked), array_flip($changed)),
                description: $reassigned
                    ? "Task {$locked->task_number} reassigned from user #{$previousAssignee} to user #{$locked->assigned_to}"
                    : "Task {$locked->task_number} updated",
                actor: $actor,
            );

            return $locked;
        });

        if ($reassigned) {
            $this->notifyAssignee($task);
        }

        return $task;
    }

    /**
     * Move a task to another status, recording the timing automatically.
     *
     * @throws \RuntimeException when the status does not change
     */
    public function changeStatus(StaffTask $task, string $status, User $actor, ?string $comment = null): StaffTask
    {
        if (! in_array($status, StaffTask::STATUSES, true)) {
            throw new \RuntimeException('Unknown task status.');
        }

        return DB::transaction(function () use ($task, $status, $actor, $comment) {
            /** @var StaffTask $locked */
            $locked = StaffTask::query()->lockForUpdate()->findOrFail($task->id);
            $from = $locked->status;

            if ($from === $status) {
                throw new \RuntimeException('The task is already '.StaffTask::STATUS_LABELS[$status].'.');
            }

            $now = CarbonImmutable::now();

            if ($from === StaffTask::STATUS_IN_PROGRESS && $locked->last_started_at !== null) {
                $locked->time_spent_seconds = (int) $locked->time_spent_seconds + max(0, (int) $locked->last_started_at->diffInSeconds($now));
                $locked->last_started_at = null;
            }

            if ($from === StaffTask::STATUS_COMPLETED) {
                $locked->completed_at = null;
                $locked->completed_on_time = null;
            }

            if ($status === StaffTask::STATUS_IN_PROGRESS) {
                $locked->started_at ??= $now;
                $locked->last_started_at = $now;
            }

            if ($status === StaffTask::STATUS_COMPLETED) {
                $locked->started_at ??= $now;
                $locked->completed_at = $now;
                $locked->completed_on_time = $locked->due_at === null ? null : $now->lte($locked->due_at);
            }

            $locked->status = $status;
            $locked->save();

            $comment = $comment !== null ? trim($comment) : null;

            $this->record($locked, $actor, StaffTaskUpdate::TYPE_STATUS_CHANGED, $from, $status, $comment ?: null);

            $this->audit->log(
                action: 'staff_task.status_changed',
                entityType: StaffTask::class,
                entityId: $locked->id,
                oldValues: ['status' => $from],
                newValues: ['status' => $status] + array_filter([
                    'started_at' => $locked->started_at?->toIso8601String(),
                    'completed_at' => $locked->completed_at?->toIso8601String(),
                ]),
                description: "Task {$locked->task_number} moved from ".StaffTask::STATUS_LABELS[$from].' to '.StaffTask::STATUS_LABELS[$status],
                actor: $actor,
            );

            return $locked;
        });
    }

    public function comment(StaffTask $task, string $comment, User $actor): StaffTaskUpdate
    {
        return DB::transaction(function () use ($task, $comment, $actor) {
            $update = $this->record($task, $actor, StaffTaskUpdate::TYPE_COMMENT, comment: trim($comment));

            $this->audit->log(
                action: 'staff_task.commented',
                entityType: StaffTask::class,
                entityId: $task->id,
                newValues: ['comment' => Str::limit(trim($comment), 200)],
                description: "Comment on task {$task->task_number}",
                actor: $actor,
            );

            return $update;
        });
    }

    public function delete(StaffTask $task, User $actor): void
    {
        DB::transaction(function () use ($task, $actor) {
            $this->record($task, $actor, StaffTaskUpdate::TYPE_DELETED, fromStatus: $task->status);
            $task->delete();

            $this->audit->log(
                action: 'staff_task.deleted',
                entityType: StaffTask::class,
                entityId: $task->id,
                oldValues: $this->auditable($task),
                description: "Task {$task->task_number} deleted",
                level: 'warning',
                actor: $actor,
            );
        });
    }

    private function record(
        StaffTask $task,
        User $actor,
        string $type,
        ?string $fromStatus = null,
        ?string $toStatus = null,
        ?string $comment = null,
        array $meta = [],
    ): StaffTaskUpdate {
        return StaffTaskUpdate::create([
            'staff_task_id' => $task->id,
            'user_id' => $actor->id,
            'type' => $type,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'comment' => $comment,
            'meta' => $meta ?: null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditable(StaffTask $task): array
    {
        return [
            'title' => $task->title,
            'department_id' => $task->department_id,
            'priority' => $task->priority,
            'status' => $task->status,
            'assigned_to' => $task->assigned_to,
            'due_at' => $task->due_at?->toIso8601String(),
        ];
    }

    private function nextNumber(): string
    {
        do {
            $number = 'TSK-'.now()->format('ymd').'-'.Str::upper(Str::random(5));
        } while (StaffTask::withTrashed()->where('task_number', $number)->exists());

        return $number;
    }

    private function notifyAssignee(StaffTask $task): void
    {
        $this->notifications->notify((int) $task->assigned_to, 'staff.task_assigned', [
            'task_number' => $task->task_number,
            'title' => $task->title,
            'due_suffix' => $task->due_at ? ', due '.$task->due_at->setTimezone(StaffDirectory::timezone())->format('d M, h:i A') : '',
        ], [
            'reference' => ['staff_task', $task->id],
            'data' => ['task_id' => $task->id],
            'push' => false,
        ]);
    }
}
