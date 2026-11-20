<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\StaffDepartment;
use App\Models\StaffTask;
use App\Services\Staff\StaffDirectory;
use App\Services\Staff\StaffPresenter;
use App\Services\Staff\StaffTaskService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Staff task management for managers (module `staff`): view needs
 * `staff.view`, assigning `staff.create`, editing and status changes
 * `staff.update`, comments either of the two, deleting `staff.delete`.
 * EnsureAdminAccess lets any POST through on create OR update, so assigning
 * and status changes check their exact permission here. Staff work on their
 * own tasks through MyStaffWorkController instead.
 */
class StaffTaskController extends BaseController
{
    public function __construct(
        private readonly StaffTaskService $tasks,
        private readonly StaffDirectory $staff,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'status' => ['nullable', Rule::in(StaffTask::STATUSES)],
            'priority' => ['nullable', Rule::in(StaffTask::PRIORITIES)],
            'assigned_to' => 'nullable|integer',
            'department_id' => 'nullable|integer',
            'overdue' => 'nullable|boolean',
            'search' => 'nullable|string|max:100',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $filters = $validator->validated();
        $base = $this->filtered(array_diff_key($filters, ['status' => true]));

        $byStatus = (clone $base)->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');

        $page = (clone $base)
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->with(StaffPresenter::taskRelations())
            ->orderByRaw('case when status = ? then 1 else 0 end', [StaffTask::STATUS_COMPLETED])
            ->orderByRaw('case when due_at is null then 1 else 0 end')
            ->orderBy('due_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 25));

        return $this->success(collect($page->items())->map(fn (StaffTask $t) => StaffPresenter::task($t))->values(), 'Tasks retrieved', 200, [
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'summary' => [
                'by_status' => collect(StaffTask::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($byStatus[$s] ?? 0)])->all(),
                'overdue' => (clone $base)->where('status', '!=', StaffTask::STATUS_COMPLETED)->whereNotNull('due_at')->where('due_at', '<', now())->count(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $task = StaffTask::with(StaffPresenter::taskRelations(true))->find($id);

        if (! $task) {
            return $this->error('Task not found', null, 404);
        }

        return $this->success(StaffPresenter::task($task, true));
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->staff->can($request->user(), 'staff.create')) {
            return $this->error('You do not have permission to assign tasks.', null, 403);
        }

        $validator = Validator::make($request->all(), [
            'title' => 'required|string|min:3|max:200',
            'description' => 'nullable|string|max:5000',
            'department_id' => ['nullable', 'integer', Rule::exists('staff_departments', 'id')->where('is_active', true)],
            'priority' => ['nullable', Rule::in(StaffTask::PRIORITIES)],
            'assigned_to' => 'required|integer',
            'due_at' => 'nullable|date|after:now',
        ]);

        $validator->after(function ($validator) use ($request) {
            if ($request->filled('assigned_to') && ! $this->staff->isAssignable((int) $request->input('assigned_to'))) {
                $validator->errors()->add('assigned_to', 'Tasks can only be assigned to active admin staff.');
            }
        });

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $task = $this->tasks->create($validator->validated(), $request->user());

        return $this->success(StaffPresenter::task($task->load(StaffPresenter::taskRelations(true)), true), 'Task assigned', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $task = StaffTask::find($id);

        if (! $task) {
            return $this->error('Task not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'title' => 'sometimes|required|string|min:3|max:200',
            'description' => 'sometimes|nullable|string|max:5000',
            'department_id' => ['sometimes', 'nullable', 'integer', Rule::exists('staff_departments', 'id')],
            'priority' => ['sometimes', Rule::in(StaffTask::PRIORITIES)],
            'assigned_to' => 'sometimes|integer',
            'due_at' => 'sometimes|nullable|date',
        ]);

        $validator->after(function ($validator) use ($request, $task) {
            if ($request->has('assigned_to') && (int) $request->input('assigned_to') !== (int) $task->assigned_to
                && ! $this->staff->isAssignable((int) $request->input('assigned_to'))) {
                $validator->errors()->add('assigned_to', 'Tasks can only be assigned to active admin staff.');
            }

            if ($request->filled('department_id') && (int) $request->input('department_id') !== (int) $task->department_id
                && ! StaffDepartment::query()->whereKey((int) $request->input('department_id'))->where('is_active', true)->exists()) {
                $validator->errors()->add('department_id', 'That department is inactive.');
            }
        });

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $task = $this->tasks->update($task, $validator->validated(), $request->user());

        return $this->success(StaffPresenter::task($task->load(StaffPresenter::taskRelations(true)), true), 'Task updated');
    }

    public function status(Request $request, int $id): JsonResponse
    {
        if (! $this->staff->can($request->user(), 'staff.update')) {
            return $this->error('You do not have permission to change the status of this task.', null, 403);
        }

        $task = StaffTask::find($id);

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

        try {
            $task = $this->tasks->changeStatus($task, $request->input('status'), $request->user(), $request->input('comment'));
        } catch (\RuntimeException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }

        return $this->success(StaffPresenter::task($task->load(StaffPresenter::taskRelations(true)), true), 'Task status updated');
    }

    public function comment(Request $request, int $id): JsonResponse
    {
        $task = StaffTask::find($id);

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

    public function destroy(Request $request, int $id): JsonResponse
    {
        $task = StaffTask::find($id);

        if (! $task) {
            return $this->error('Task not found', null, 404);
        }

        $this->tasks->delete($task, $request->user());

        return $this->success(null, 'Task deleted');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<StaffTask>
     */
    private function filtered(array $filters): Builder
    {
        return StaffTask::query()
            ->when($filters['priority'] ?? null, fn ($q, $v) => $q->where('priority', $v))
            ->when($filters['assigned_to'] ?? null, fn ($q, $v) => $q->where('assigned_to', $v))
            ->when($filters['department_id'] ?? null, fn ($q, $v) => $q->where('department_id', $v))
            ->when(! empty($filters['overdue']), fn ($q) => $q->where('status', '!=', StaffTask::STATUS_COMPLETED)->whereNotNull('due_at')->where('due_at', '<', now()))
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('title', 'like', "%{$v}%")->orWhere('task_number', 'like', "%{$v}%")))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', StaffDirectory::dayBounds($v)[0]))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', StaffDirectory::dayBounds($v)[1]));
    }
}
