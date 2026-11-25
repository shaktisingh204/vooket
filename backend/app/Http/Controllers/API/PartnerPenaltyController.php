<?php

namespace App\Http\Controllers\API;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\PartnerPenalty;
use App\Services\PartnerPenaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in delivery partner's (or rider's) own penalties: the list with
 * reason, amount, status and job, plus totals. Every query is scoped to the
 * caller's own profile; the route groups restrict the role.
 */
class PartnerPenaltyController extends BaseController
{
    public function __construct(private PartnerPenaltyService $penalties) {}

    public function partner(Request $request): JsonResponse
    {
        $partner = DeliveryPartner::where('user_id', $request->user()->id)->first();

        if (! $partner) {
            return $this->error('Delivery partner profile not found', null, 404);
        }

        return $this->listFor($request, PartnerPenalty::PARTY_DELIVERY_PARTNER, 'delivery_partner_id', $partner->id);
    }

    public function driver(Request $request): JsonResponse
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        return $this->listFor($request, PartnerPenalty::PARTY_DRIVER, 'driver_id', $driver->id);
    }

    private function listFor(Request $request, string $partyType, string $column, int $subjectId): JsonResponse
    {
        $base = PartnerPenalty::where('party_type', $partyType)->where($column, $subjectId);

        $page = (clone $base)
            ->when(in_array($request->query('status'), PartnerPenalty::STATUSES, true), fn ($q) => $q->where('status', $request->query('status')))
            ->with(['order:id,order_number', 'ride:id,ride_number'])
            ->orderByDesc('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 20))));

        $rows = collect($page->items())->map(fn (PartnerPenalty $penalty) => [
            'id' => $penalty->id,
            'penalty_number' => $penalty->penalty_number,
            'reason' => $penalty->reason_code,
            'reason_label' => $penalty->reason_label,
            'description' => $penalty->description,
            'amount' => (string) $penalty->amount,
            'status' => $penalty->status,
            'source' => $penalty->source,
            'order_id' => $penalty->order_id,
            'order_number' => $penalty->order?->order_number,
            'ride_id' => $penalty->ride_id,
            'ride_number' => $penalty->ride?->ride_number,
            'waived_reason' => $penalty->waived_reason,
            'waived_at' => $penalty->waived_at?->toIso8601String(),
            'recovered_amount' => $this->penalties->recoveredAmount($penalty)->major(),
            'outstanding_amount' => $this->penalties->outstandingAmount($penalty)->major(),
            'created_at' => $penalty->created_at?->toIso8601String(),
        ])->values();

        $summary = $this->penalties->summarize(clone $base);

        return $this->success([
            'penalties' => $rows,
            'summary' => [
                'applied_count' => $summary['total_count'],
                'applied_amount' => $summary['total_amount'],
                'waived_count' => $summary['waived_count'],
                'waived_amount' => $summary['waived_amount'],
            ],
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
