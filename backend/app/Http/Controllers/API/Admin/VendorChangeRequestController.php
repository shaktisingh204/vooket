<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\VendorChangeRequest;
use App\Services\VendorChangeRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin approval queue for vendor changes (new opening hours, changed payout
 * bank account).
 *
 * Permissions (EnsureAdminAccess, module `vendors`): view to read the queue,
 * approve to approve or reject a request. Every decision is audited with the
 * admin who made it.
 */
class VendorChangeRequestController extends BaseController
{
    public function __construct(private VendorChangeRequestService $changeRequests) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'status' => ['nullable', Rule::in([...VendorChangeRequest::STATUSES, 'all'])],
            'type' => ['nullable', Rule::in(VendorChangeRequest::TYPES)],
            'vendor_id' => 'nullable|integer',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $filters = $validator->validated();
        $status = $filters['status'] ?? VendorChangeRequest::STATUS_PENDING;

        $page = VendorChangeRequest::query()
            ->with(['vendor:id,business_name,vendor_type', 'requester:id,name', 'reviewer:id,name'])
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['vendor_id'] ?? null, fn ($query, $vendorId) => $query->where('vendor_id', $vendorId))
            // Oldest first while waiting (first come, first served), newest first in history.
            ->orderBy('id', $status === VendorChangeRequest::STATUS_PENDING ? 'asc' : 'desc')
            ->paginate((int) ($filters['per_page'] ?? 20));

        $rows = collect($page->items())
            ->map(fn (VendorChangeRequest $changeRequest) => $this->changeRequests->presentForAdmin($changeRequest))
            ->values();

        return $this->success($rows, 'Change requests retrieved', 200, [
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'pending_count' => VendorChangeRequest::query()->pending()->count(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $changeRequest = $this->find($id);

        if (! $changeRequest) {
            return $this->error('Change request not found', null, 404);
        }

        return $this->success($this->changeRequests->presentForAdmin($changeRequest));
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $changeRequest = $this->find($id);

        if (! $changeRequest) {
            return $this->error('Change request not found', null, 404);
        }

        try {
            $approved = $this->changeRequests->approve($changeRequest, $request->user());
        } catch (\RuntimeException $e) {
            return $this->error($this->safeMessage($e), null, 409);
        }

        return $this->success(
            $this->changeRequests->presentForAdmin($this->find($approved->id)),
            'Change approved and applied'
        );
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $changeRequest = $this->find($id);

        if (! $changeRequest) {
            return $this->error('Change request not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|min:3|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $rejected = $this->changeRequests->reject($changeRequest, $request->user(), trim($validator->validated()['reason']));
        } catch (\RuntimeException $e) {
            return $this->error($this->safeMessage($e), null, 409);
        }

        return $this->success(
            $this->changeRequests->presentForAdmin($this->find($rejected->id)),
            'Change rejected'
        );
    }

    private function find(int $id): ?VendorChangeRequest
    {
        return VendorChangeRequest::with(['vendor:id,business_name,vendor_type', 'requester:id,name', 'reviewer:id,name'])->find($id);
    }
}
