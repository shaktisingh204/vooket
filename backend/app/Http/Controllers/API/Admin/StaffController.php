<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\StaffDepartment;
use App\Models\StaffProfile;
use App\Models\StaffTask;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Staff\StaffActivityService;
use App\Services\Staff\StaffDirectory;
use App\Services\Staff\StaffPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin staff overview and detail (module `staff`).
 *
 * Staff are the users holding an admin-panel role. Viewing needs
 * `staff.view`; editing a staff member's department, staff ID, designation
 * and responsibilities needs `staff.update` (EnsureAdminAccess).
 */
class StaffController extends BaseController
{
    public function __construct(
        private readonly StaffDirectory $staff,
        private readonly StaffActivityService $activity,
        private readonly AuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'search' => 'nullable|string|max:100',
            'department_id' => 'nullable|integer',
            'presence' => ['nullable', Rule::in(['online', 'offline'])],
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $filters = $validator->validated();
        $onlineSince = now()->subSeconds((int) config('staff.online_window_seconds', 180));

        $page = $this->staff->query()
            ->with('roles:id,name,slug')
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            }))
            ->when($filters['department_id'] ?? null, fn ($q, $id) => $q->whereIn('id', StaffProfile::query()->where('department_id', $id)->select('user_id')))
            ->when(($filters['presence'] ?? null) === 'online', fn ($q) => $q->whereIn('id', StaffProfile::query()->where('last_active_at', '>=', $onlineSince)->select('user_id')))
            ->when(($filters['presence'] ?? null) === 'offline', fn ($q) => $q->whereNotIn('id', StaffProfile::query()->where('last_active_at', '>=', $onlineSince)->select('user_id')))
            ->orderBy('name')
            ->paginate((int) ($filters['per_page'] ?? 50));

        $users = collect($page->items());
        $ids = $users->pluck('id')->all();
        $profiles = StaffProfile::query()->with('department')->whereIn('user_id', $ids)->get()->keyBy('user_id');
        $today = $this->todayCounts($ids);

        $rows = $users->map(fn (User $user) => StaffPresenter::staff($user, $profiles->get($user->id)) + [
            'today' => $today[$user->id] ?? ['actions' => 0, 'tasks_completed' => 0, 'active_seconds' => 0],
            'open_tasks' => $today['open'][$user->id] ?? 0,
            'overdue_tasks' => $today['overdue'][$user->id] ?? 0,
        ])->values();

        $totalStaff = $this->staff->query()->count();
        $online = StaffProfile::query()->where('last_active_at', '>=', $onlineSince)->whereIn('user_id', $this->staff->query()->select('id'))->count();

        return $this->success($rows, 'Staff retrieved', 200, [
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'summary' => [
                'total_staff' => $totalStaff,
                'online' => $online,
                'open_tasks' => StaffTask::query()->where('status', '!=', StaffTask::STATUS_COMPLETED)->count(),
                'overdue_tasks' => StaffTask::query()->where('status', '!=', StaffTask::STATUS_COMPLETED)->whereNotNull('due_at')->where('due_at', '<', now())->count(),
                'completed_today' => StaffTask::query()->whereBetween('completed_at', StaffDirectory::dayBounds(StaffDirectory::today()))->count(),
            ],
        ]);
    }

    /**
     * Staff and departments for task assignment pickers.
     */
    public function options(): JsonResponse
    {
        $profiles = StaffProfile::query()->get(['user_id', 'department_id', 'employee_code'])->keyBy('user_id');

        return $this->success([
            'staff' => $this->staff->query()
                ->where('is_active', true)
                ->whereNull('banned_at')
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->map(fn (User $user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'department_id' => $profiles->get($user->id)?->department_id,
                ])
                ->values(),
            'departments' => StaffDepartment::query()->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn (StaffDepartment $d) => StaffPresenter::department($d))->values(),
            'statuses' => collect(StaffTask::STATUS_LABELS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'priorities' => StaffTask::PRIORITIES,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $user = $this->findStaff($id);

        if (! $user) {
            return $this->error('Staff member not found', null, 404);
        }

        $profile = StaffProfile::query()->with('department')->where('user_id', $user->id)->first();

        $byStatus = StaffTask::query()->where('assigned_to', $user->id)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $recent = StaffTask::query()->with(StaffPresenter::taskRelations())
            ->where('assigned_to', $user->id)
            ->orderByRaw('case when status = ? then 1 else 0 end', [StaffTask::STATUS_COMPLETED])
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return $this->success(StaffPresenter::staff($user, $profile) + [
            'task_counts' => collect(StaffTask::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($byStatus[$s] ?? 0)])->all(),
            'overdue_tasks' => StaffTask::query()->where('assigned_to', $user->id)->where('status', '!=', StaffTask::STATUS_COMPLETED)->whereNotNull('due_at')->where('due_at', '<', now())->count(),
            'tasks' => $recent->map(fn (StaffTask $task) => StaffPresenter::task($task))->values(),
        ]);
    }

    public function updateProfile(Request $request, int $id): JsonResponse
    {
        $user = $this->findStaff($id);

        if (! $user) {
            return $this->error('Staff member not found', null, 404);
        }

        $profile = $this->staff->profileFor($user);

        $validator = Validator::make($request->all(), [
            'department_id' => ['nullable', 'integer', Rule::exists('staff_departments', 'id')],
            'employee_code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-\/]+$/', Rule::unique('staff_profiles', 'employee_code')->ignore($profile->id)],
            'designation' => 'nullable|string|max:120',
            'responsibilities' => 'nullable|array|max:20',
            'responsibilities.*' => 'string|min:1|max:200',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $before = $profile->only(['department_id', 'employee_code', 'designation', 'responsibilities']);

        foreach (['department_id', 'employee_code', 'designation'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                $profile->{$field} = $value === '' ? null : $value;
            }
        }

        if (array_key_exists('responsibilities', $data)) {
            $profile->responsibilities = collect($data['responsibilities'] ?? [])
                ->map(fn ($item) => trim((string) $item))
                ->filter()
                ->unique()
                ->values()
                ->all();
        }

        if ($profile->isDirty()) {
            $profile->save();

            $this->audit->log(
                action: 'staff.profile_updated',
                entityType: StaffProfile::class,
                entityId: $profile->id,
                oldValues: $before,
                newValues: $profile->only(['department_id', 'employee_code', 'designation', 'responsibilities']),
                description: "Staff details updated for {$user->name}",
                meta: ['user_id' => $user->id],
            );
        }

        return $this->success(StaffPresenter::staff($user->load('roles:id,name,slug'), $profile->load('department')), 'Staff details updated');
    }

    /**
     * One staff member's work on one day (defaults to today).
     */
    public function activity(Request $request, int $id): JsonResponse
    {
        $user = $this->findStaff($id);

        if (! $user) {
            return $this->error('Staff member not found', null, 404);
        }

        $validator = Validator::make($request->query(), ['date' => 'nullable|date_format:Y-m-d|before_or_equal:'.now()->addDay()->toDateString()]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        return $this->success($this->activity->daily($user, $validator->validated()['date'] ?? StaffDirectory::today()));
    }

    private function findStaff(int $id): ?User
    {
        return $this->staff->query()->with('roles:id,name,slug')->whereKey($id)->first();
    }

    /**
     * Today's actions, completions and active time, plus open / overdue task
     * counts, for the listed staff.
     *
     * @param  list<int>  $ids
     * @return array<int|string, mixed>
     */
    private function todayCounts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $bounds = StaffDirectory::dayBounds(StaffDirectory::today());
        $out = ['open' => [], 'overdue' => []];

        foreach ($ids as $id) {
            $out[$id] = ['actions' => 0, 'tasks_completed' => 0, 'active_seconds' => 0];
        }

        DB::table('audit_logs')->whereIn('user_id', $ids)->whereBetween('created_at', $bounds)
            ->select('user_id', DB::raw('count(*) as total'))->groupBy('user_id')->get()
            ->each(function (object $row) use (&$out): void {
                $out[$row->user_id]['actions'] = (int) $row->total;
            });

        StaffTask::query()->whereIn('assigned_to', $ids)->whereBetween('completed_at', $bounds)
            ->select('assigned_to', DB::raw('count(*) as total'))->groupBy('assigned_to')->get()
            ->each(function ($row) use (&$out): void {
                $out[$row->assigned_to]['tasks_completed'] = (int) $row->getAttribute('total');
            });

        DB::table('staff_presence_daily')->whereIn('user_id', $ids)->whereDate('activity_date', StaffDirectory::today())
            ->select('user_id', DB::raw('sum(active_seconds) as total'))->groupBy('user_id')->get()
            ->each(function (object $row) use (&$out): void {
                $out[$row->user_id]['active_seconds'] = (int) $row->total;
            });

        StaffTask::query()->whereIn('assigned_to', $ids)->where('status', '!=', StaffTask::STATUS_COMPLETED)
            ->selectRaw('assigned_to, count(*) as total, sum(case when due_at is not null and due_at < ? then 1 else 0 end) as overdue', [now()->utc()->toDateTimeString()])
            ->groupBy('assigned_to')->get()
            ->each(function ($row) use (&$out): void {
                $out['open'][$row->assigned_to] = (int) $row->getAttribute('total');
                $out['overdue'][$row->assigned_to] = (int) $row->getAttribute('overdue');
            });

        return $out;
    }
}
