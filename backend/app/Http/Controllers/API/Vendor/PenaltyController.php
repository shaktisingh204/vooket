<?php

namespace App\Http\Controllers\API\Vendor;

use App\Http\Controllers\API\BaseController;
use App\Models\VendorPenalty;
use App\Models\VendorPenaltyRule;
use App\Services\VendorPenaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The store owner's penalties: the list, this month's summary and the policy
 * the admin has set, so the vendor knows what is charged and why.
 *
 * Owner only: ResolveVendorContext blocks dark-store staff from
 * `vendor/penalties` (money), and every query is scoped to the caller's own
 * vendor.
 */
class PenaltyController extends BaseController
{
    public function __construct(private VendorPenaltyService $penalties) {}

    public function index(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $month = Carbon::now()->startOfMonth();

        if (is_string($request->query('month')) && preg_match('/^\d{4}-\d{2}$/', $request->query('month')) === 1) {
            $month = Carbon::createFromFormat('Y-m-d', $request->query('month').'-01')->startOfMonth();
        }

        $base = VendorPenalty::where('vendor_id', $vendor->id);

        $page = (clone $base)
            ->when(in_array($request->query('status'), VendorPenalty::STATUSES, true), fn ($q) => $q->where('status', $request->query('status')))
            ->with('order:id,order_number')
            ->orderByDesc('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 20))));

        $rows = collect($page->items())->map(fn (VendorPenalty $penalty) => [
            'id' => $penalty->id,
            'penalty_number' => $penalty->penalty_number,
            'order_id' => $penalty->order_id,
            'order_number' => $penalty->order?->order_number,
            'reason' => $penalty->reason,
            'reason_label' => VendorPenaltyRule::REASON_LABELS[$penalty->reason] ?? $penalty->reason,
            'description' => $penalty->description,
            'amount' => (string) $penalty->amount,
            'is_grace' => $penalty->is_grace,
            'status' => $penalty->status,
            'source' => $penalty->source,
            'waived_reason' => $penalty->waived_reason,
            'waived_at' => $penalty->waived_at?->toIso8601String(),
            'settlement_id' => $penalty->settlement_id,
            'recovered_amount' => $this->penalties->recoveredAmount($penalty)->major(),
            'outstanding_amount' => $this->penalties->outstandingAmount($penalty)->major(),
            'created_at' => $penalty->created_at?->toIso8601String(),
        ])->values();

        $summary = $this->penalties->summarize(
            (clone $base)->whereBetween('created_at', [$month, $month->copy()->endOfMonth()])
        );

        $rules = $this->penalties->rulesForVendor();

        return $this->success([
            'penalties' => $rows,
            'summary' => [
                'month' => $month->format('Y-m'),
                'count' => $summary['total_count'],
            ] + $summary,
            'rules' => $rules,
            'policy' => array_column($rules, 'text'),
        ], 'Penalties retrieved', 200, [
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
