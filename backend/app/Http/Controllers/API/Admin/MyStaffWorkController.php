<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\StaffProfile;
use App\Models\StaffTask;
use App\Services\Staff\StaffActivityService;
use App\Services\Staff\StaffDirectory;
use App\Services\Staff\StaffPresenter;
use App\Services\Staff\StaffTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The signed-in staff member's own work (`/admin/me/*`): their tasks, status
 * updates and comments on them, today's activity, and the presence
 * heartbeat. Open to every admin-panel user (EnsureAdminAccess lets any
 * admin with a permission reach `me`), and always scoped to the caller: a
 * task assigned to someone else answers 404.
 *
 * Reopening a completed task is a manager decision (`staff.update`).
 */
class MyStaffWorkController extends BaseController
{
    public function __construct(
        private readonly StaffTaskService $tasks,
        private readonly StaffActivityService $activity,
        private readonly StaffDirectory $staff,
    ) {}

    public function tasks(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'status' => ['nullable', Rule::in(StaffTask::STATUSES)],
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $userId = $request->user()->id;
        $status = $validator->validated()['status'] ?? null;

        $byStatus = StaffTask::query()->where('assigned_to', $userId)
            ->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');

        $page = StaffTask::query()
            ->with(StaffPresenter::taskRelations())
            ->where('assigned_to', $userId)
            ->when($status, fn ($q, $s) => $q->where('status', $s))
            ->orderByRaw('case when status = ? then 1 else 0 end', [StaffTask::STATUS_COMPLETED])
            ->orderByRaw('case when due_at is null then 1 else 0 end')
            ->orderBy('due_at')
            ->orderByDesc('id')
            ->paginate((int) ($validator->validated()['per_page'] ?? 50));

        $profile = StaffProfile::query()->with('department')->where('user_id', $userId)->first();

        return $this->success(collect($page->items())->map(fn (StaffTask $t) => StaffPresenter::task($t))->values(), 'Tasks retrieved', 200, [
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'summary' => [
                'by_status' => collect(StaffTask::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($byStatus[$s] ?? 0)])->all(),
                'overdue' => StaffTask::query()->where('assigned_to', $userId)->where('status', '!=', StaffTask::STATUS_COMPLETED)->whereNotNull('due_at')->where('due_at', '<', now())->count(),
            ],
            'profile' => [
                'department' => $profile?->department?->name,
                'designation' => $profile?->designation,
                'responsibilities' => array_values((array) ($profile?->responsibilities ?? [])),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $task = $this->ownTask($request, $id, true);

        if (! $task) {
            return $this->error('Task not found', null, 404);
        }

        return $this->success(StaffPresenter::task($task, true));
    }

    public function status(Request $request, int $id): JsonResponse
    {
        $task = $this->ownTask($request, $id);

        if (! $task) {
            return $this->error('Task not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => ['required', Rule::in(StaffTask::STATUSES)],
            'comment' => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        if ($task->status === StaffTask::STATUS_COMPLETED && $request->input('status') !== StaffTask::STATUS_COMPLETED
            && ! $this->staff->can($request->user(), 'staff.update')) {
            return $this->error('A completed task can only be reopened by a manager.', null, 403);
        }

        try {
            $task = $this->tasks->changeStatus($task, $request->input('status'), $request->user(), $request->input('comment'));
        } catch (\RuntimeException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }

        return $this->success(StaffPresenter::task($task->load(StaffPresenter::taskRelations(true)), true), 'Task status updated');
    }

    public function comment(Request $request, int $id): JsonResponse
    {
        $task = $this->ownTask($request, $id);

        if (! $task) {
            return $this->error('Task not found', null, 404);
        }

        $validator = Validator::make($request->all(), ['comment' => 'required|string|min:1|max:2000']);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $this->tasks->comment($task, (string) $request->input('comment'), $request->user());

        return $this->success(StaffPresenter::task($task->load(StaffPresenter::taskRelations(true)), true), 'Comment added', 201);
    }

    public function activity(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), ['date' => 'nullable|date_format:Y-m-d|before_or_equal:'.now()->addDay()->toDateString()]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        return $this->success($this->activity->daily($request->user(), $validator->validated()['date'] ?? StaffDirectory::today()));
    }

    /**
     * Presence heartbeat: the panel route the staff member is on.
     */
    public function heartbeat(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['path' => 'required|string|max:500']);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $profile = $this->activity->heartbeat($request->user(), (string) $request->input('path'));

        return $this->success([
            'last_active_at' => $profile->last_active_at?->toIso8601String(),
            'current_section' => $profile->current_section,
            'interval_seconds' => (int) config('staff.heartbeat_interval_seconds', 60),
        ]);
    }

    private function ownTask(Request $request, int $id, bool $withUpdates = false): ?StaffTask
    {
        return StaffTask::query()
            ->with(StaffPresenter::taskRelations($withUpdates))
            ->whereKey($id)
            ->where('assigned_to', $request->user()->id)
            ->first();
    }
}
