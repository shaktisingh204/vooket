<?php

namespace App\Services\Staff;

use App\Models\StaffProfile;
use App\Models\StaffTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Staff daily work and performance / productivity reports.
 *
 * Days are working days in the staff timezone. Figures come from:
 * - staff_tasks (assigned, completed, on time, completion / work time),
 * - audit_logs (actions performed, written by AuditService),
 * - staff_task_updates (task updates made),
 * - staff_presence_daily (active time in the admin panel).
 */
class StaffReportService
{
    public const EXPORT_TYPES = ['daily', 'performance'];

    public function __construct(private readonly StaffDirectory $staff) {}

    /**
     * One row per staff member per day with any work in the range.
     *
     * @param  array{from: string, to: string, user_id?: int|null, department_id?: int|null}  $filters
     * @return list<array<string, mixed>>
     */
    public function daily(array $filters): array
    {
        $people = $this->people($filters);

        if ($people->isEmpty()) {
            return [];
        }

        $ids = $people->keys()->all();
        [$start, $end] = StaffDirectory::rangeBounds($filters['from'], $filters['to']);
        $rows = [];

        $bump = function (int $userId, string $date, string $metric, int $by = 1) use (&$rows): void {
            $key = $date.'|'.$userId;
            $rows[$key] ??= [
                'date' => $date,
                'user_id' => $userId,
                'tasks_assigned' => 0,
                'tasks_completed' => 0,
                'tasks_completed_on_time' => 0,
                'task_updates' => 0,
                'actions' => 0,
                'active_seconds' => 0,
                'first_seen_at' => null,
                'last_seen_at' => null,
            ];
            $rows[$key][$metric] += $by;
        };

        StaffTask::query()->whereIn('assigned_to', $ids)->whereBetween('created_at', [$start, $end])
            ->select(['id', 'assigned_to', 'created_at'])
            ->lazyById(1000)
            ->each(fn (StaffTask $task) => $bump((int) $task->assigned_to, StaffDirectory::localDate($task->created_at), 'tasks_assigned'));

        StaffTask::query()->whereIn('assigned_to', $ids)->whereBetween('completed_at', [$start, $end])
            ->select(['id', 'assigned_to', 'completed_at', 'completed_on_time'])
            ->lazyById(1000)
            ->each(function (StaffTask $task) use ($bump): void {
                $date = StaffDirectory::localDate($task->completed_at);
                $bump((int) $task->assigned_to, $date, 'tasks_completed');

                if ($task->completed_on_time === true) {
                    $bump((int) $task->assigned_to, $date, 'tasks_completed_on_time');
                }
            });

        DB::table('staff_task_updates')->whereIn('user_id', $ids)->whereBetween('created_at', [$start, $end])
            ->select(['id', 'user_id', 'created_at'])
            ->lazyById(2000)
            ->each(fn (object $row) => $bump((int) $row->user_id, StaffDirectory::localDate(CarbonImmutable::parse($row->created_at, 'UTC')), 'task_updates'));

        DB::table('audit_logs')->whereIn('user_id', $ids)->whereBetween('created_at', [$start, $end])
            ->select(['id', 'user_id', 'created_at'])
            ->lazyById(2000)
            ->each(fn (object $row) => $bump((int) $row->user_id, StaffDirectory::localDate(CarbonImmutable::parse($row->created_at, 'UTC')), 'actions'));

        DB::table('staff_presence_daily')->whereIn('user_id', $ids)
            ->whereDate('activity_date', '>=', $filters['from'])
            ->whereDate('activity_date', '<=', $filters['to'])
            ->orderBy('id')
            ->get(['user_id', 'activity_date', 'active_seconds', 'first_seen_at', 'last_seen_at'])
            ->each(function (object $row) use ($bump, &$rows): void {
                $date = substr((string) $row->activity_date, 0, 10);
                $bump((int) $row->user_id, $date, 'active_seconds', (int) $row->active_seconds);
                $key = $date.'|'.$row->user_id;

                foreach (['first_seen_at' => 'min', 'last_seen_at' => 'max'] as $field => $pick) {
                    if ($row->{$field} === null) {
                        continue;
                    }

                    $value = CarbonImmutable::parse($row->{$field}, 'UTC');
                    $current = $rows[$key][$field];
                    $rows[$key][$field] = $current === null ? $value : ($pick === 'min' ? $current->min($value) : $current->max($value));
                }
            });

        $result = array_map(function (array $row) use ($people) {
            $person = $people[$row['user_id']];

            return [
                'date' => $row['date'],
                ...$this->identity($person),
                'tasks_assigned' => $row['tasks_assigned'],
                'tasks_completed' => $row['tasks_completed'],
                'tasks_completed_on_time' => $row['tasks_completed_on_time'],
                'task_updates' => $row['task_updates'],
                'actions' => $row['actions'],
                'active_seconds' => $row['active_seconds'],
                'first_seen_at' => $row['first_seen_at']?->toIso8601String(),
                'last_seen_at' => $row['last_seen_at']?->toIso8601String(),
            ];
        }, array_values($rows));

        usort($result, fn (array $a, array $b) => [$b['date'], $a['name']] <=> [$a['date'], $b['name']]);

        return $result;
    }

    /**
     * Performance and productivity per staff member over the range.
     *
     * - tasks_assigned: tasks given to them in the range;
     * - tasks_completed: tasks they completed in the range (whenever given);
     * - completion_rate: share of the tasks assigned in the range that are
     *   completed now;
     * - on_time_rate: share of completed tasks with a due date that were
     *   completed by it;
     * - avg_completion_seconds: assignment to completion; avg_work_seconds:
     *   time actually spent in progress.
     *
     * @param  array{from: string, to: string, user_id?: int|null, department_id?: int|null}  $filters
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function performance(array $filters): array
    {
        $people = $this->people($filters);
        [$start, $end] = StaffDirectory::rangeBounds($filters['from'], $filters['to']);
        $ids = $people->keys()->all();

        $stats = [];
        foreach ($ids as $id) {
            $stats[$id] = [
                'assigned' => 0, 'assigned_completed' => 0, 'completed' => 0, 'on_time' => 0, 'with_due' => 0,
                'completion_seconds' => 0, 'work_seconds' => 0, 'open' => 0, 'overdue' => 0, 'actions' => 0,
                'task_updates' => 0, 'active_seconds' => 0, 'active_days' => [],
            ];
        }

        if ($ids !== []) {
            StaffTask::query()->whereIn('assigned_to', $ids)->whereBetween('created_at', [$start, $end])
                ->select(['id', 'assigned_to', 'status'])
                ->lazyById(1000)
                ->each(function (StaffTask $task) use (&$stats): void {
                    $stats[$task->assigned_to]['assigned']++;

                    if ($task->status === StaffTask::STATUS_COMPLETED) {
                        $stats[$task->assigned_to]['assigned_completed']++;
                    }
                });

            StaffTask::query()->whereIn('assigned_to', $ids)->whereBetween('completed_at', [$start, $end])
                ->select(['id', 'assigned_to', 'created_at', 'completed_at', 'due_at', 'completed_on_time', 'time_spent_seconds'])
                ->lazyById(1000)
                ->each(function (StaffTask $task) use (&$stats): void {
                    $s = &$stats[$task->assigned_to];
                    $s['completed']++;
                    $s['completion_seconds'] += max(0, (int) $task->created_at->diffInSeconds($task->completed_at));
                    $s['work_seconds'] += (int) $task->time_spent_seconds;

                    if ($task->due_at !== null) {
                        $s['with_due']++;
                        $s['on_time'] += $task->completed_on_time === true ? 1 : 0;
                    }
                });

            StaffTask::query()->whereIn('assigned_to', $ids)->where('status', '!=', StaffTask::STATUS_COMPLETED)
                ->selectRaw('assigned_to, count(*) as total, sum(case when due_at is not null and due_at < ? then 1 else 0 end) as overdue', [now()->utc()->toDateTimeString()])
                ->groupBy('assigned_to')
                ->get()
                ->each(function ($row) use (&$stats): void {
                    $stats[$row->assigned_to]['open'] = (int) $row->getAttribute('total');
                    $stats[$row->assigned_to]['overdue'] = (int) $row->getAttribute('overdue');
                });

            DB::table('audit_logs')->whereIn('user_id', $ids)->whereBetween('created_at', [$start, $end])
                ->select('user_id', DB::raw('count(*) as total'))->groupBy('user_id')->get()
                ->each(function (object $row) use (&$stats): void {
                    $stats[$row->user_id]['actions'] = (int) $row->total;
                });

            DB::table('staff_task_updates')->whereIn('user_id', $ids)->whereBetween('created_at', [$start, $end])
                ->select('user_id', DB::raw('count(*) as total'))->groupBy('user_id')->get()
                ->each(function (object $row) use (&$stats): void {
                    $stats[$row->user_id]['task_updates'] = (int) $row->total;
                });

            DB::table('staff_presence_daily')->whereIn('user_id', $ids)
                ->whereDate('activity_date', '>=', $filters['from'])
                ->whereDate('activity_date', '<=', $filters['to'])
                ->get(['user_id', 'activity_date', 'active_seconds'])
                ->each(function (object $row) use (&$stats): void {
                    $stats[$row->user_id]['active_seconds'] += (int) $row->active_seconds;
                    $stats[$row->user_id]['active_days'][substr((string) $row->activity_date, 0, 10)] = true;
                });
        }

        $rows = [];

        foreach ($people as $id => $person) {
            $s = $stats[$id];

            $rows[] = [
                ...$this->identity($person),
                'tasks_assigned' => $s['assigned'],
                'tasks_completed' => $s['completed'],
                'tasks_open' => $s['open'],
                'tasks_overdue' => $s['overdue'],
                'completion_rate' => $s['assigned'] > 0 ? round($s['assigned_completed'] * 100 / $s['assigned'], 1) : null,
                'on_time_rate' => $s['with_due'] > 0 ? round($s['on_time'] * 100 / $s['with_due'], 1) : null,
                'avg_completion_seconds' => $s['completed'] > 0 ? intdiv($s['completion_seconds'], $s['completed']) : null,
                'avg_work_seconds' => $s['completed'] > 0 ? intdiv($s['work_seconds'], $s['completed']) : null,
                'actions' => $s['actions'],
                'task_updates' => $s['task_updates'],
                'active_seconds' => $s['active_seconds'],
                'active_days' => count($s['active_days']),
            ];
        }

        usort($rows, fn (array $a, array $b) => [$b['tasks_completed'], $b['actions'], $a['name']] <=> [$a['tasks_completed'], $a['actions'], $b['name']]);

        $assigned = array_sum(array_column($stats, 'assigned'));
        $assignedCompleted = array_sum(array_column($stats, 'assigned_completed'));
        $withDue = array_sum(array_column($stats, 'with_due'));
        $completed = array_sum(array_column($stats, 'completed'));

        return [
            'rows' => $rows,
            'totals' => [
                'staff' => count($rows),
                'tasks_assigned' => $assigned,
                'tasks_completed' => $completed,
                'tasks_open' => array_sum(array_column($stats, 'open')),
                'tasks_overdue' => array_sum(array_column($stats, 'overdue')),
                'completion_rate' => $assigned > 0 ? round($assignedCompleted * 100 / $assigned, 1) : null,
                'on_time_rate' => $withDue > 0 ? round(array_sum(array_column($stats, 'on_time')) * 100 / $withDue, 1) : null,
                'avg_completion_seconds' => $completed > 0 ? intdiv(array_sum(array_column($stats, 'completion_seconds')), $completed) : null,
                'actions' => array_sum(array_column($stats, 'actions')),
                'active_seconds' => array_sum(array_column($stats, 'active_seconds')),
            ],
        ];
    }

    /**
     * CSV rows (header first) for an export type.
     *
     * @param  array{from: string, to: string, user_id?: int|null, department_id?: int|null}  $filters
     * @return list<list<string|int|float|null>>
     */
    public function exportRows(array $filters, string $type): array
    {
        if ($type === 'performance') {
            $out = [['Staff ID', 'Name', 'Mobile', 'Email', 'Department', 'Tasks assigned', 'Tasks completed', 'Open tasks', 'Overdue tasks', 'Completion rate %', 'On-time rate %', 'Avg completion (hours)', 'Avg work time (hours)', 'Actions', 'Task updates', 'Active time (hours)', 'Active days']];

            foreach ($this->performance($filters)['rows'] as $row) {
                $out[] = [
                    $row['staff_code'], $row['name'], $row['phone'], $row['email'], $row['department'],
                    $row['tasks_assigned'], $row['tasks_completed'], $row['tasks_open'], $row['tasks_overdue'],
                    $row['completion_rate'], $row['on_time_rate'],
                    self::hours($row['avg_completion_seconds']), self::hours($row['avg_work_seconds']),
                    $row['actions'], $row['task_updates'], self::hours($row['active_seconds']), $row['active_days'],
                ];
            }

            return $out;
        }

        $out = [['Date', 'Staff ID', 'Name', 'Mobile', 'Email', 'Department', 'Tasks assigned', 'Tasks completed', 'Completed on time', 'Task updates', 'Actions', 'Active time (hours)', 'First seen', 'Last seen']];
        $tz = StaffDirectory::timezone();

        foreach ($this->daily($filters) as $row) {
            $out[] = [
                $row['date'], $row['staff_code'], $row['name'], $row['phone'], $row['email'], $row['department'],
                $row['tasks_assigned'], $row['tasks_completed'], $row['tasks_completed_on_time'],
                $row['task_updates'], $row['actions'], self::hours($row['active_seconds']),
                $row['first_seen_at'] ? CarbonImmutable::parse($row['first_seen_at'])->setTimezone($tz)->format('H:i') : null,
                $row['last_seen_at'] ? CarbonImmutable::parse($row['last_seen_at'])->setTimezone($tz)->format('H:i') : null,
            ];
        }

        return $out;
    }

    /**
     * Number of days covered by an inclusive range.
     */
    public static function rangeDays(string $from, string $to): int
    {
        return iterator_count(CarbonPeriod::create($from, $to));
    }

    private static function hours(?int $seconds): ?float
    {
        return $seconds === null ? null : round($seconds / 3600, 2);
    }

    /**
     * Staff in scope, keyed by user id, with their profile and department.
     *
     * @param  array{user_id?: int|null, department_id?: int|null}  $filters
     * @return Collection<int, User>
     */
    private function people(array $filters): Collection
    {
        $profiles = StaffProfile::query()->with('department:id,name')->get()->keyBy('user_id');

        return $this->staff->query()
            ->when($filters['user_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->when($filters['department_id'] ?? null, fn ($q, $id) => $q->whereIn('id', $profiles->where('department_id', (int) $id)->keys()->all() ?: [0]))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'phone'])
            ->each(fn (User $user) => $user->setRelation('staffProfile', $profiles->get($user->id)))
            ->keyBy('id');
    }

    /**
     * @return array{user_id: int, staff_code: string, name: string, email: string|null, phone: string|null, designation: string|null, department: string|null}
     */
    private function identity(User $user): array
    {
        /** @var StaffProfile|null $profile */
        $profile = $user->getRelation('staffProfile');

        return [
            'user_id' => $user->id,
            'staff_code' => $profile?->employee_code ?: 'STF-'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT),
            'name' => (string) $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'designation' => $profile?->designation,
            'department' => $profile?->department?->name,
        ];
    }
}
