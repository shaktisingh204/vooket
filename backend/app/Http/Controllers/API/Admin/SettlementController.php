<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\FinancialStatusLog;
use App\Models\Settlement;
use App\Services\AuditService;
use App\Services\SettlementService;
use App\Support\Money;
use App\Support\SettlementCycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin settlement register: every vendor, driver and delivery-partner
 * settlement, paid or not, with its items and the payouts that paid it, and
 * the settlement cycle (daily or weekly) used to generate them.
 *
 * Reads need `settlements.view`; changing the cycle needs `settlements.update`
 * (EnsureAdminAccess maps the `settlements` path segment to that module).
 */
class SettlementController extends BaseController
{
    /** Statuses of a settlement that still has money owed on it. */
    public const UNPAID_STATUSES = ['processing', 'PROCESSING', 'pending', 'PENDING', 'approved', 'APPROVED'];

    public const PARTY_TYPES = ['vendor', 'driver', 'delivery_partner'];

    public const STATUS_FILTERS = ['unpaid', 'processing', 'paid', 'reversed'];

    public function __construct(
        private SettlementService $settlementService,
        private AuditService $auditService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'status' => ['sometimes', 'nullable', 'string', Rule::in(self::STATUS_FILTERS)],
            'party_type' => ['sometimes', 'nullable', 'string', Rule::in(self::PARTY_TYPES)],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'vendor_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'driver_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'delivery_partner_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $filtered = $this->filtered($request);

        $settlements = (clone $filtered)
            ->with(['vendor:id,business_name,phone', 'driver.user:id,name,phone', 'deliveryPartner.user:id,name,phone'])
            ->withCount(['settlementItems', 'payouts'])
            ->orderByRaw('CASE WHEN status IN ('.implode(',', array_fill(0, count(self::UNPAID_STATUSES), '?')).') THEN 0 ELSE 1 END', self::UNPAID_STATUSES)
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100));

        return $this->success(
            collect($settlements->items())->map(fn (Settlement $settlement) => $this->row($settlement))->values(),
            'Settlements retrieved',
            200,
            [
                'pagination' => [
                    'current_page' => $settlements->currentPage(),
                    'last_page' => $settlements->lastPage(),
                    'per_page' => $settlements->perPage(),
                    'total' => $settlements->total(),
                ],
                'summary' => $this->summary($request),
                'cycle' => SettlementCycle::describe(),
            ],
        );
    }

    public function show(string $id): JsonResponse
    {
        // The route only matches digits; an id beyond the integer range is
        // simply not found rather than a type error.
        if (strlen($id) > 18) {
            return $this->error('Settlement not found', null, 404);
        }

        $settlement = Settlement::with([
            'vendor:id,business_name,phone',
            'driver.user:id,name,phone',
            'deliveryPartner.user:id,name,phone',
            'settlementItems' => fn ($query) => $query->orderBy('id'),
            'payouts' => fn ($query) => $query->orderBy('payouts.processed_at')->orderBy('payouts.id'),
        ])->find((int) $id);

        if (! $settlement) {
            return $this->error('Settlement not found', null, 404);
        }

        $data = $this->row($settlement);
        $data['breakdown'] = $settlement->breakdown;
        $data['notes'] = $settlement->notes;
        $data['total_incentives'] = (string) $settlement->total_incentives;
        $data['total_bonuses'] = (string) $settlement->total_bonuses;
        $data['items'] = $settlement->settlementItems->map(fn ($item) => [
            'id' => $item->id,
            'source_type' => $item->source_type,
            'source_id' => $item->source_id,
            'amount' => (string) $item->amount,
            'direction' => $item->direction,
            'description' => $item->description,
            'meta' => $item->meta,
            'created_at' => $item->created_at?->toIso8601String(),
        ])->values();
        $data['payouts'] = $settlement->payouts->map(fn ($payout) => [
            'id' => $payout->id,
            'payout_number' => $payout->payout_number,
            'amount' => (string) $payout->amount,
            'applied' => Money::fromMajor((string) $payout->pivot->amount)->major(),
            'status' => $payout->status,
            'utr' => $payout->utr,
            'processed_at' => $payout->processed_at?->toIso8601String(),
        ])->values();
        $data['status_history'] = FinancialStatusLog::where('subject_type', $settlement->getMorphClass())
            ->where('subject_id', $settlement->id)
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->map(fn (FinancialStatusLog $log) => [
                'id' => $log->id,
                'from' => $log->from_status,
                'to' => $log->to_status,
                'reason' => $log->reason,
                'actor_id' => $log->actor_id,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values();

        return $this->success($data, 'Settlement retrieved');
    }

    public function cycle(): JsonResponse
    {
        return $this->success(SettlementCycle::describe() + [
            'week_days' => array_keys(SettlementCycle::WEEK_DAYS),
        ], 'Settlement cycle retrieved');
    }

    public function updateCycle(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'cycle' => ['required', 'string', Rule::in(SettlementCycle::CYCLES)],
            'week_day' => ['nullable', 'string', 'required_if:cycle,'.SettlementCycle::WEEKLY, Rule::in(array_keys(SettlementCycle::WEEK_DAYS))],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $before = SettlementCycle::describe();
        SettlementCycle::update($request->string('cycle')->toString(), $request->filled('week_day') ? $request->string('week_day')->toString() : null);
        $after = SettlementCycle::describe();

        $this->auditService->log(
            action: 'settlement_cycle.updated',
            entityType: 'SettlementCycle',
            oldValues: ['cycle' => $before['cycle'], 'week_day' => $before['week_day']],
            newValues: ['cycle' => $after['cycle'], 'week_day' => $after['week_day']],
            description: 'Settlement cycle set to '.$after['cycle'].($after['cycle'] === SettlementCycle::WEEKLY ? ' ('.$after['week_day'].')' : ''),
            actor: $request->user(),
        );

        return $this->success($after + ['week_days' => array_keys(SettlementCycle::WEEK_DAYS)], 'Settlement cycle updated');
    }

    /**
     * @return Builder<Settlement>
     */
    private function filtered(Request $request, bool $withStatus = true): Builder
    {
        $query = Settlement::query();

        if ($withStatus && ($status = $request->query('status'))) {
            match ($status) {
                'unpaid', 'processing' => $query->whereIn('status', self::UNPAID_STATUSES),
                'paid' => $query->whereIn('status', ['paid', 'PAID']),
                'reversed' => $query->whereIn('status', ['reversed', 'REVERSED']),
                default => null,
            };
        }

        if ($partyType = $request->query('party_type')) {
            $query->where('party_type', $partyType);
        }

        foreach (['vendor_id', 'driver_id', 'delivery_partner_id'] as $column) {
            if ($request->filled($column)) {
                $query->where($column, $request->integer($column));
            }
        }

        // Settlements whose period overlaps the requested range.
        if ($from = $request->query('from')) {
            $query->whereDate('period_end', '>=', $from);
        }

        if ($to = $request->query('to')) {
            $query->whereDate('period_start', '<=', $to);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $like = '%'.addcslashes($search, '%_\\').'%';

            $query->where(fn (Builder $q) => $q->where('settlement_number', 'like', $like)
                ->orWhereHas('vendor', fn (Builder $v) => $v->where('business_name', 'like', $like)->orWhere('phone', 'like', $like))
                ->orWhereHas('driver.user', fn (Builder $u) => $u->where('name', 'like', $like)->orWhere('phone', 'like', $like))
                ->orWhereHas('deliveryPartner.user', fn (Builder $u) => $u->where('name', 'like', $like)->orWhere('phone', 'like', $like)));
        }

        return $query;
    }

    /**
     * Unpaid totals for the current party, period and search filters (the
     * status filter is ignored so the figures always show what is owed), plus
     * the driver and partner earnings not on a settlement yet.
     *
     * @return array<string, mixed>
     */
    private function summary(Request $request): array
    {
        $unpaid = $this->filtered($request, withStatus: false)
            ->whereIn('status', self::UNPAID_STATUSES)
            ->groupBy('party_type')
            ->get([
                'party_type',
                DB::raw('COUNT(*) as settlements_count'),
                DB::raw('SUM(CASE WHEN net_payable > amount_paid THEN net_payable - amount_paid ELSE 0 END) as outstanding'),
            ])
            ->keyBy('party_type');

        $byParty = [];
        $total = Money::zero();
        $count = 0;

        foreach (self::PARTY_TYPES as $partyType) {
            $row = $unpaid->get($partyType);
            $outstanding = Money::fromMajor((string) ($row->outstanding ?? '0'));
            $byParty[$partyType] = [
                'count' => (int) ($row->settlements_count ?? 0),
                'outstanding' => $outstanding->major(),
            ];
            $total = $total->add($outstanding);
            $count += (int) ($row->settlements_count ?? 0);
        }

        $partyFilter = $request->query('party_type');

        return [
            'unpaid_count' => $count,
            'unpaid_outstanding' => $total->major(),
            'unpaid_by_party' => $byParty,
            'not_yet_settled' => [
                'driver' => $partyFilter === null || $partyFilter === 'driver'
                    ? $this->settlementService->unsettledEarnings('driver')
                    : null,
                'delivery_partner' => $partyFilter === null || $partyFilter === 'delivery_partner'
                    ? $this->settlementService->unsettledEarnings('delivery_partner')
                    : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Settlement $settlement): array
    {
        $outstanding = Money::fromMajor((string) $settlement->net_payable)->sub(Money::fromMajor((string) $settlement->amount_paid));

        return [
            'id' => $settlement->id,
            'settlement_number' => $settlement->settlement_number,
            'party_type' => $settlement->party_type,
            'party' => $this->party($settlement),
            'status' => strtolower((string) $settlement->status),
            'is_unpaid' => in_array($settlement->status, self::UNPAID_STATUSES, true),
            'period_type' => $settlement->period_type,
            'period_start' => $settlement->period_start?->toDateString(),
            'period_end' => $settlement->period_end?->toDateString(),
            'gross_earnings' => (string) $settlement->gross_earnings,
            'total_commission' => (string) $settlement->total_commission,
            'total_adjustments' => (string) $settlement->total_adjustments,
            'total_refunds' => (string) $settlement->total_refunds,
            'net_payable' => (string) $settlement->net_payable,
            'amount_paid' => (string) $settlement->amount_paid,
            'outstanding' => $outstanding->isNegative() ? '0.00' : $outstanding->major(),
            'items_count' => $settlement->settlement_items_count ?? $settlement->settlementItems->count(),
            'payouts_count' => $settlement->payouts_count ?? $settlement->payouts->count(),
            'paid_at' => $settlement->paid_at?->toIso8601String(),
            'created_at' => $settlement->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int|null, name: string|null, phone: string|null}
     */
    private function party(Settlement $settlement): array
    {
        return match ($settlement->party_type) {
            'vendor' => [
                'id' => $settlement->vendor_id,
                'name' => $settlement->vendor?->business_name,
                'phone' => $settlement->vendor?->phone,
            ],
            'driver' => [
                'id' => $settlement->driver_id,
                'name' => $settlement->driver?->user?->name,
                'phone' => $settlement->driver?->user?->phone,
            ],
            'delivery_partner' => [
                'id' => $settlement->delivery_partner_id,
                'name' => $settlement->deliveryPartner?->user?->name,
                'phone' => $settlement->deliveryPartner?->user?->phone,
            ],
            default => ['id' => null, 'name' => null, 'phone' => null],
        };
    }
}
