<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\AuditLog;
use App\Services\Staff\StaffDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only viewer for the audit trail written by AuditService.
 */
class AuditLogController extends BaseController
{
    public function __construct(private readonly StaffDirectory $staff) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 25), 1), 100);
        $search = $request->query('search');

        $paginator = AuditLog::query()
            ->with('user:id,name,email')
            ->when($request->filled('action'), fn ($q) => $q->where('action', 'like', '%'.$request->query('action').'%'))
            ->when($request->filled('level'), fn ($q) => $q->where('level', (string) $request->query('level')))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($search, fn ($q) => $q->where(function ($q) use ($search) {
                $q->where('action', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('entity_type', 'like', "%{$search}%");
            }))
            ->orderByDesc('id')
            ->paginate($perPage);

        // Who did it: name, Staff ID and mobile of every actor on the page.
        $actors = $this->staff->actorIdentities(collect($paginator->items())->pluck('user_id'));

        $rows = collect($paginator->items())->map(fn (AuditLog $log) => [
            'id' => $log->id,
            'action' => $log->action,
            'entity_type' => $log->entity_type ? class_basename($log->entity_type) : null,
            'entity_id' => $log->entity_id,
            'description' => $log->description,
            'level' => $log->level,
            'role' => $log->role,
            'ip_address' => $log->ip_address,
            'old_values' => $log->old_values,
            'new_values' => $log->new_values,
            'created_at' => $log->created_at?->toISOString(),
            'user' => $log->user ? ['id' => $log->user->id, 'name' => $log->user->name, 'email' => $log->user->email] : null,
            'actor' => $log->user_id ? ($actors[$log->user_id] ?? null) : null,
            'reason' => $log->meta['reason'] ?? $log->new_values['reason'] ?? null,
        ])->values();

        return $this->success($rows, 'Audit logs retrieved', 200, [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
