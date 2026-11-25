<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Permission;
use App\Models\Role;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class RoleController extends BaseController
{
    public function __construct(private AuditService $auditService) {}

    public function index(Request $request)
    {
        $roles = Role::withCount('users')
            ->with('permissions:permissions.id,permissions.slug')
            ->orderBy('id')
            ->get()
            ->map(fn ($role) => $role->is_system ? $role : $role);

        return $this->success($roles);
    }

    public function show(Request $request, int $id)
    {
        $role = Role::with('permissions')->find($id);

        if (! $role) {
            return $this->error('Role not found', null, 404);
        }

        $permissions = Permission::orderBy('module')->get();

        return $this->success([
            'role' => $role,
            'permissions' => $permissions,
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:100',
            'description' => 'sometimes|nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $slug = Str::slug($request->input('name'));

        $role = Role::create([
            'name' => trim((string) $request->input('name')),
            'description' => filled($request->input('description')) ? trim((string) $request->input('description')) : null,
            'slug' => $slug,
            'is_system' => false,
        ]);

        $this->auditService->created($role, $role->only(['name', 'slug', 'is_system']));

        return $this->success($role, 'Role created', 201);
    }

    /**
     * Rename a role (its display name / designation) and edit its
     * description. The slug never changes: access checks and staff
     * accounts refer to it.
     */
    public function update(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:100',
            'description' => 'sometimes|nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $role = Role::find($id);
        if (! $role) {
            return $this->error('Role not found', null, 404);
        }

        $name = trim((string) $request->input('name'));
        if ($name === '') {
            return $this->error('Validation failed', ['name' => ['The role name is required.']], 422);
        }

        $before = $role->only(['name', 'description']);
        $role->name = $name;
        if ($request->has('description')) {
            $description = trim((string) $request->input('description'));
            $role->description = $description === '' ? null : $description;
        }
        $role->save();

        $this->auditService->log(
            'role_renamed',
            Role::class,
            $role->id,
            $before,
            $role->only(['name', 'description']),
            "Role {$role->slug} renamed",
            'info',
        );

        return $this->success($role->fresh('permissions'), 'Role updated');
    }

    public function updatePermissions(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'permissions' => 'required|array',
            'permissions.*' => 'integer|exists:permissions,id',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $role = Role::find($id);
        if (! $role) {
            return $this->error('Role not found', null, 404);
        }

        $before = $role->permissions()->pluck('permissions.slug')->sort()->values()->all();
        $role->permissions()->sync($request->input('permissions'));
        $after = $role->permissions()->pluck('permissions.slug')->sort()->values()->all();

        // Permission sync can escalate privileges, so it is always recorded.
        $this->auditService->log(
            'permissions_updated',
            Role::class,
            $role->id,
            ['permissions' => $before],
            ['permissions' => $after],
            "Role {$role->slug} permissions updated",
            'warning',
            ['added' => array_values(array_diff($after, $before)), 'removed' => array_values(array_diff($before, $after))],
        );

        return $this->success($role->fresh('permissions'), 'Permissions updated');
    }

    public function modules(Request $request)
    {
        $modules = Permission::select('module')
            ->distinct()
            ->orderBy('module')
            ->pluck('module');

        return $this->success($modules);
    }
}
