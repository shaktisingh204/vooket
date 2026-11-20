<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\StaffDepartment;
use App\Models\StaffProfile;
use App\Models\StaffTask;
use App\Services\AuditService;
use App\Services\Staff\StaffPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Staff departments / sections (module `staff`). A department that staff or
 * tasks still point at cannot be deleted; deactivate it instead.
 */
class StaffDepartmentController extends BaseController
{
    public function __construct(private readonly AuditService $audit) {}

    public function index(): JsonResponse
    {
        $staffCounts = StaffProfile::query()->whereNotNull('department_id')->selectRaw('department_id, count(*) as total')->groupBy('department_id')->pluck('total', 'department_id');
        $openTasks = StaffTask::query()->whereNotNull('department_id')->where('status', '!=', StaffTask::STATUS_COMPLETED)->selectRaw('department_id, count(*) as total')->groupBy('department_id')->pluck('total', 'department_id');

        return $this->success(StaffDepartment::query()->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (StaffDepartment $d) => StaffPresenter::department($d) + [
                'staff_count' => (int) ($staffCounts[$d->id] ?? 0),
                'open_tasks' => (int) ($openTasks[$d->id] ?? 0),
            ])->values());
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->rules());

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $slug = Str::slug($data['name']);

        if ($slug === '' || StaffDepartment::query()->where('slug', $slug)->exists()) {
            return $this->error('Validation failed', ['name' => ['A department with this name already exists.']], 422);
        }

        $department = StaffDepartment::create([
            'name' => trim($data['name']),
            'slug' => $slug,
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => $data['sort_order'] ?? ((int) StaffDepartment::query()->max('sort_order') + 1),
        ]);

        $this->audit->log(
            action: 'staff_department.created',
            entityType: StaffDepartment::class,
            entityId: $department->id,
            newValues: StaffPresenter::department($department),
            description: "Staff department {$department->name} created",
        );

        return $this->success(StaffPresenter::department($department), 'Department created', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $department = StaffDepartment::find($id);

        if (! $department) {
            return $this->error('Department not found', null, 404);
        }

        $validator = Validator::make($request->all(), $this->rules($department->id, partial: true));

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $before = StaffPresenter::department($department);

        if (array_key_exists('name', $data)) {
            $slug = Str::slug($data['name']);

            if ($slug === '' || StaffDepartment::query()->where('slug', $slug)->whereKeyNot($department->id)->exists()) {
                return $this->error('Validation failed', ['name' => ['A department with this name already exists.']], 422);
            }

            $department->name = trim($data['name']);
            $department->slug = $slug;
        }

        foreach (['description', 'is_active', 'sort_order'] as $field) {
            if (array_key_exists($field, $data)) {
                $department->{$field} = $data[$field];
            }
        }

        if ($department->isDirty()) {
            $department->save();

            $this->audit->log(
                action: 'staff_department.updated',
                entityType: StaffDepartment::class,
                entityId: $department->id,
                oldValues: $before,
                newValues: StaffPresenter::department($department),
                description: "Staff department {$department->name} updated",
            );
        }

        return $this->success(StaffPresenter::department($department), 'Department updated');
    }

    public function destroy(int $id): JsonResponse
    {
        $department = StaffDepartment::find($id);

        if (! $department) {
            return $this->error('Department not found', null, 404);
        }

        if (StaffProfile::query()->where('department_id', $department->id)->exists()
            || StaffTask::withTrashed()->where('department_id', $department->id)->exists()) {
            return $this->error('This department still has staff or tasks. Deactivate it instead.', null, 422);
        }

        $department->delete();

        $this->audit->log(
            action: 'staff_department.deleted',
            entityType: StaffDepartment::class,
            entityId: $id,
            oldValues: StaffPresenter::department($department),
            description: "Staff department {$department->name} deleted",
            level: 'warning',
        );

        return $this->success(null, 'Department deleted');
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?int $ignoreId = null, bool $partial = false): array
    {
        return [
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'min:2', 'max:80', Rule::unique('staff_departments', 'name')->ignore($ignoreId)],
            'description' => 'nullable|string|max:500',
            'is_active' => 'sometimes|boolean',
            'sort_order' => 'sometimes|integer|min:0|max:10000',
        ];
    }
}
