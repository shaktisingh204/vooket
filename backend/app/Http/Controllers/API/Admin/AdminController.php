<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Http\Middleware\EnsureAdminAccess;
use App\Models\Permission;
use Illuminate\Http\Request;

class AdminController extends BaseController
{
    /**
     * The signed-in admin, with the flattened permission slugs the admin
     * panel uses to hide navigation the admin cannot reach.
     */
    public function me(Request $request)
    {
        $user = $request->user()->load(['roles.permissions:permissions.id,permissions.slug', 'wallet']);
        $isSuperAdmin = $user->hasRole(EnsureAdminAccess::SUPER_ADMIN_ROLE);

        $permissions = $isSuperAdmin
            ? Permission::query()->pluck('slug')
            : $user->roles
                ->filter(fn ($role) => EnsureAdminAccess::isAdminRole($role->slug, (bool) $role->is_system))
                ->flatMap(fn ($role) => $role->permissions->pluck('slug'))
                ->unique()
                ->values();

        $user->roles->each(fn ($role) => $role->unsetRelation('permissions'));

        $payload = $user->toArray();
        $payload['is_super_admin'] = $isSuperAdmin;
        $payload['permissions'] = $permissions->values()->all();

        return $this->success($payload);
    }
}
