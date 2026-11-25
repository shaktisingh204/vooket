<?php

namespace App\Services\Staff;

use App\Models\AuditLog;
use App\Models\StaffPresenceDaily;
use App\Models\StaffProfile;
use App\Models\StaffTask;
use App\Models\StaffTaskUpdate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What each staff member is doing: presence from admin panel heartbeats,
 * and the day's work built automatically from the AuditService trail plus
 * staff task updates.
 */
class StaffActivityService
{
    /**
     * Audit entity => admin panel section, for entities whose section is
     * not simply their pluralised name.
     *
     * @var array<string, string>
     */
    private const ENTITY_SECTIONS = [
        'Order' => 'orders',
        'OrderItem' => 'orders',
        'DispatchLog' => 'orders',
        'VendorPenalty' => 'vendor-penalties',
        'VendorPenaltyRule' => 'vendor-penalties',
        'PartnerPenalty' => 'partner-penalties',
        'PartnerPenaltyReason' => 'partner-penalties',
        'VendorDocument' => 'vendors',
        'Driver' => 'riders',
        'VehicleDocument' => 'riders',
        'DeliveryPartner' => 'delivery-partners',
        'SupportTicket' => 'support-tickets',
        'SupportMessage' => 'support-tickets',
        'SosIncident' => 'sos-incidents',
        'AppSetting' => 'settings',
        'IntegrationSetting' => 'integrations',
        'FeatureFlag' => 'feature-flags',
        'StaffTask' => 'staff-tasks',
        'StaffDepartment' => 'staff',
        'StaffProfile' => 'staff',
        'report' => 'reports',
    ];

    /**
     * Record a heartbeat from the admin panel.
     *
     * The time since the previous heartbeat is credited to the section the
     * staff member was on then, capped at the idle gap so a closed or idle
     * panel never accrues time. The profile row is locked so two tabs
     * beating at once cannot double count.
     */
    public function heartbeat(User $user, string $path): StaffProfile
    {
        $path = $this->normalizePath($path);
        $section = $this->sectionForPath($path);

        // createOrFirst: two tabs sending their first beat together must not
        // trip the unique user_id index.
        if (! StaffProfile::query()->where('user_id', $user->id)->exists()) {
            StaffProfile::query()->createOrFirst(['user_id' => $user->id]);
        }

        return DB::transaction(function () use ($user, $path, $section) {

            /** @var StaffProfile $profile */
            $profile = StaffProfile::query()->where('user_id', $user->id)->lockForUpdate()->firstOrFail();

            $now = CarbonImmutable::now();
            $date = StaffDirectory::localDate($now);
            $idleGap = max(1, (int) config('staff.idle_gap_seconds', 180));

            $previousAt = $profile->last_active_at ? CarbonImmutable::instance($profile->last_active_at) : null;
            $elapsed = $previousAt !== null && $previousAt->lte($now) ? (int) $previousAt->diffInSeconds($now) : null;

            if ($elapsed !== null && $elapsed > 0 && $elapsed <= $idleGap && $profile->current_section) {
                $this->credit($user->id, StaffDirectory::localDate($previousAt), $profile->current_section, $elapsed, null);
            }

            $this->credit($user->id, $date, $section, 0, $now);

            $profile->forceFill([
                'last_active_at' => $now,
                'current_section' => $section,
                'current_path' => $path,
            ])->save();

            return $profile;
        });
    }

    /**
     * Admin panel path, reduced to a clean pathname: no query string,
     * fragment or unexpected characters, at most 255 characters.
     */
    public function normalizePath(string $path): string
    {
        $path = (string) parse_url('/'.ltrim(trim($path), '/'), PHP_URL_PATH);
        $path = preg_replace('#[^A-Za-z0-9/_\-]#', '', $path) ?? '/';
        $path = preg_replace('#/+#', '/', $path) ?? '/';

        return Str::limit($path === '' ? '/' : $path, 255, '');
    }

    /**
     * The admin section a panel path belongs to: its first segment
     * (`/orders/12` => `orders`), `dashboard` for the home screen.
     */
    public function sectionForPath(string $path): string
    {
        $first = Str::lower(explode('/', trim($path, '/'))[0] ?? '');

        if ($first === '') {
            return 'dashboard';
        }

        return preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $first) === 1 ? $first : 'other';
    }

    public function sectionForAudit(?string $entityType): string
    {
        if ($entityType === null || $entityType === '') {
            return 'other';
        }

        $base = class_basename($entityType);

        return self::ENTITY_SECTIONS[$base] ?? Str::kebab(Str::pluralStudly($base));
    }

    public static function sectionLabel(string $section): string
    {
        return $section === 'dashboard' ? 'Dashboard' : Str::headline(str_replace('-', ' ', $section));
    }

    /**
     * Everything one staff member did on one working day.
     *
     * @return array<string, mixed>
     */
    public function daily(User $user, string $date, int $actionLimit = 300): array
    {
        [$start, $end] = StaffDirectory::dayBounds($date);

        $actionsQuery = AuditLog::query()->where('user_id', $user->id)->whereBetween('created_at', [$start, $end]);
        $actionsCount = (clone $actionsQuery)->count();
        $actions = (clone $actionsQuery)->orderByDesc('id')->limit($actionLimit)->get();

        $taskUpdates = StaffTaskUpdate::query()
            ->with('task:id,task_number,title,status,priority,department_id,assigned_to')
            ->where('user_id', $user->id)
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('id')
            ->get();

        $completed = StaffTask::query()
            ->with('department:id,name')
            ->where('assigned_to', $user->id)
            ->whereBetween('completed_at', [$start, $end])
            ->orderBy('completed_at')
            ->get();

        $presence = StaffPresenceDaily::query()
            ->where('user_id', $user->id)
            ->whereDate('activity_date', $date)
            ->get();

        $bySection = [];

        foreach ($presence as $row) {
            $bySection[$row->section] = ['section' => $row->section, 'label' => self::sectionLabel($row->section), 'active_seconds' => (int) $row->active_seconds, 'actions' => 0];
        }

        $sectionCounts = AuditLog::query()
            ->where('user_id', $user->id)
            ->whereBetween('created_at', [$start, $end])
            ->select('entity_type', DB::raw('count(*) as total'))
            ->groupBy('entity_type')
            ->get();

        foreach ($sectionCounts as $row) {
            $section = $this->sectionForAudit($row->entity_type);
            $bySection[$section] ??= ['section' => $section, 'label' => self::sectionLabel($section), 'active_seconds' => 0, 'actions' => 0];
            $bySection[$section]['actions'] += (int) $row->getAttribute('total');
        }

        usort($bySection, fn (array $a, array $b) => [$b['active_seconds'], $b['actions']] <=> [$a['active_seconds'], $a['actions']]);

        $firstSeen = $presence->pluck('first_seen_at')->filter()->min();
        $lastSeen = $presence->pluck('last_seen_at')->filter()->max();
        $firstAction = $actions->last()?->created_at;
        $lastAction = $actions->first()?->created_at;

        return [
            'date' => $date,
            'timezone' => StaffDirectory::timezone(),
            'summary' => [
                'actions' => $actionsCount,
                'task_updates' => $taskUpdates->count(),
                'tasks_completed' => $completed->count(),
                'tasks_completed_on_time' => $completed->where('completed_on_time', true)->count(),
                'active_seconds' => (int) $presence->sum('active_seconds'),
                'task_seconds' => (int) $completed->sum(fn (StaffTask $task) => $task->workedSeconds()),
                'first_seen_at' => $this->earliest($firstSeen, $firstAction)?->toIso8601String(),
                'last_seen_at' => $this->latest($lastSeen, $lastAction)?->toIso8601String(),
            ],
            'sections' => array_values($bySection),
            'actions' => $actions->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'description' => $log->description,
                'entity_type' => $log->entity_type ? class_basename($log->entity_type) : null,
                'entity_id' => $log->entity_id,
                'section' => $section = $this->sectionForAudit($log->entity_type),
                'section_label' => self::sectionLabel($section),
                'level' => $log->level,
                'created_at' => $log->created_at?->toIso8601String(),
            ])->values()->all(),
            'actions_truncated' => $actionsCount > $actions->count(),
            'task_updates' => $taskUpdates->map(fn (StaffTaskUpdate $update) => [
                'id' => $update->id,
                'type' => $update->type,
                'from_status' => $update->from_status,
                'to_status' => $update->to_status,
                'comment' => $update->comment,
                'created_at' => $update->created_at?->toIso8601String(),
                'task' => $update->task ? [
                    'id' => $update->task->id,
                    'task_number' => $update->task->task_number,
                    'title' => $update->task->title,
                    'status' => $update->task->status,
                ] : null,
            ])->values()->all(),
            'completed_tasks' => $completed->map(fn (StaffTask $task) => [
                'id' => $task->id,
                'task_number' => $task->task_number,
                'title' => $task->title,
                'department' => $task->department?->name,
                'started_at' => $task->started_at?->toIso8601String(),
                'completed_at' => $task->completed_at?->toIso8601String(),
                'due_at' => $task->due_at?->toIso8601String(),
                'completed_on_time' => $task->completed_on_time,
                'time_spent_seconds' => $task->workedSeconds(),
            ])->values()->all(),
        ];
    }

    private function credit(int $userId, string $date, string $section, int $seconds, ?CarbonImmutable $seenAt): void
    {
        $row = StaffPresenceDaily::query()
            ->where('user_id', $userId)
            ->whereDate('activity_date', $date)
            ->where('section', $section)
            ->first();

        if ($row === null) {
            StaffPresenceDaily::create([
                'user_id' => $userId,
                'activity_date' => $date,
                'section' => $section,
                'active_seconds' => $seconds,
                'heartbeats' => $seenAt !== null ? 1 : 0,
                'first_seen_at' => $seenAt,
                'last_seen_at' => $seenAt,
            ]);

            return;
        }

        $row->active_seconds = (int) $row->active_seconds + $seconds;

        if ($seenAt !== null) {
            $row->heartbeats = (int) $row->heartbeats + 1;
            $row->first_seen_at ??= $seenAt;
            $row->last_seen_at = $seenAt;
        }

        $row->save();
    }

    private function earliest(mixed ...$moments): ?CarbonImmutable
    {
        $values = array_filter($moments);

        return $values === [] ? null : CarbonImmutable::instance(min(array_map(fn ($m) => CarbonImmutable::instance($m), $values)));
    }

    private function latest(mixed ...$moments): ?CarbonImmutable
    {
        $values = array_filter($moments);

        return $values === [] ? null : CarbonImmutable::instance(max(array_map(fn ($m) => CarbonImmutable::instance($m), $values)));
    }
}
