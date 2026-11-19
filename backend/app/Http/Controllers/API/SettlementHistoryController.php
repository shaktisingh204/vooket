<?php

namespace App\Http\Controllers\API;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Settlement;
use App\Services\SettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Settlement history for ride drivers and delivery partners.
 *
 * An unpaid (`processing`) settlement is generated when a settlement period
 * closes (`settlements:generate`), and a paid one each time the admin marks
 * one of their payouts paid (SettlementService), itemising the earnings it
 * covered and the bank reference (UTR) of the transfer. Every query is scoped to the caller's
 * own profile, so another party's settlement is a 404.
 */
class SettlementHistoryController extends BaseController
{
    public function __construct(
        private SettlementService $settlementService,
    ) {}

    public function driverIndex(Request $request): JsonResponse
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        return $this->index($request, 'driver', 'driver_id', $driver->id);
    }

    public function driverShow(Request $request, int $id): JsonResponse
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        return $this->show('driver_id', $driver->id, $id);
    }

    public function partnerIndex(Request $request): JsonResponse
    {
        $partner = DeliveryPartner::where('user_id', $request->user()->id)->first();

        if (! $partner) {
            return $this->error('Delivery partner profile not found', null, 404);
        }

        return $this->index($request, 'delivery_partner', 'delivery_partner_id', $partner->id);
    }

    public function partnerShow(Request $request, int $id): JsonResponse
    {
        $partner = DeliveryPartner::where('user_id', $request->user()->id)->first();

        if (! $partner) {
            return $this->error('Delivery partner profile not found', null, 404);
        }

        return $this->show('delivery_partner_id', $partner->id, $id);
    }

    private function index(Request $request, string $partyType, string $column, int $subjectId): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'status' => ['sometimes', 'nullable', 'string', 'max:20'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $query = Settlement::where($column, $subjectId)
            ->withCount('settlementItems')
            ->with(['payout:id,payout_number,amount,status,utr,processed_at']);

        if ($status = $request->query('status')) {
            $query->where('status', (string) $status);
        }

        if ($from = $request->date('from')) {
            $query->whereDate('period_end', '>=', $from);
        }

        if ($to = $request->date('to')) {
            $query->whereDate('period_start', '<=', $to);
        }

        $settlements = $query->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page', 20), 1), 50));

        return $this->success($settlements->items(), 'Settlements retrieved', 200, [
            'summary' => $this->settlementService->summary($partyType, $subjectId),
            'pagination' => [
                'current_page' => $settlements->currentPage(),
                'last_page' => $settlements->lastPage(),
                'per_page' => $settlements->perPage(),
                'total' => $settlements->total(),
            ],
        ]);
    }

    private function show(string $column, int $subjectId, int $settlementId): JsonResponse
    {
        $settlement = Settlement::where($column, $subjectId)
            ->with([
                'settlementItems' => fn ($query) => $query->orderBy('id'),
                'payout:id,payout_number,amount,status,utr,admin_remark,processed_at,created_at',
            ])
            ->withCount('settlementItems')
            ->find($settlementId);

        if (! $settlement) {
            return $this->error('Settlement not found', null, 404);
        }

        return $this->success($settlement, 'Settlement retrieved');
    }
}
