<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\AuditLog;
use App\Models\Payout;
use App\Services\SettlementService;
use App\Services\WithdrawalService;
use App\Support\BankDetails;
use App\Support\Money;
use App\Support\PayoutCategory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PayoutController extends BaseController
{
    private const STATUSES = ['PENDING', 'PROCESSING', 'SUCCESS', 'FAILED'];

    public function __construct(
        private WithdrawalService $withdrawalService,
        private SettlementService $settlementService,
    ) {}

    public function index(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'category' => ['sometimes', 'nullable', Rule::in(PayoutCategory::ALL)],
            'status' => ['sometimes', 'nullable', Rule::in(self::STATUSES)],
            'search' => 'sometimes|nullable|string|max:100',
            'per_page' => 'sometimes|nullable|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $query = Payout::query()
            ->with([
                'vendor.user',
                'vendor.zone:id,name',
                'vendor.restaurants:id,vendor_id,name',
                'vendor.stores:id,vendor_id,name',
                'driver.user',
                'driver.vehicleType:id,name',
                'driver.currentZone:id,name',
                'deliveryPartner.user',
                'deliveryPartner.currentZone:id,name',
            ])
            ->withCount('linkedSettlements');

        if ($request->filled('category')) {
            PayoutCategory::apply($query, (string) $request->query('category'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('party_type')) {
            $query->where('party_type', $request->input('party_type'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('payout_number', 'like', "%{$search}%")
                    ->orWhere('utr', 'like', '%'.(BankDetails::normalizeUtr($search) ?? $search).'%')
                    ->orWhere(fn ($w) => $w->whereHas('vendor', fn ($v) => $v->where('business_name', 'like', "%{$search}%"))
                        ->orWhereHas('vendor.user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                        ->orWhereHas('driver.user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                        ->orWhereHas('deliveryPartner.user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")));
            });
        }

        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', $request->input('vendor_id'));
        }

        if ($request->filled('driver_id')) {
            $query->where('driver_id', $request->input('driver_id'));
        }

        $page = $query->latest()->paginate(min(100, max(1, $request->integer('per_page', 20))));

        $partnerIds = collect($page->items())->pluck('delivery_partner_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $groceryStats = PayoutCategory::scheduledGroceryStats($partnerIds);

        $page->through(fn (Payout $payout) => $payout->toArray() + [
            'category' => PayoutCategory::of($payout, $groceryStats),
            'category_details' => $this->categoryDetails($payout, $groceryStats),
        ]);

        return $this->success($page, '', 200, [
            'category_counts' => $this->categoryCounts($request),
        ]);
    }

    /**
     * Payout count per category under the current status filter, so the
     * category selector can show what is waiting in each.
     *
     * @return array<string, int>
     */
    private function categoryCounts(Request $request): array
    {
        $counts = [];

        foreach (PayoutCategory::ALL as $category) {
            $query = PayoutCategory::apply(Payout::query(), $category);

            if ($request->filled('status')) {
                $query->where('status', $request->input('status'));
            }

            $counts[$category] = $query->count();
        }

        return $counts;
    }

    /**
     * Category-specific facts shown beside a payout: the vendor's outlets and
     * zone, or the partner/rider's vehicle, zone and delivery record.
     *
     * @param  array<int, array{scheduled_orders_delivered: int, batches_completed: int, last_scheduled_delivery_at: string|null}>  $groceryStats
     * @return array<string, mixed>|null
     */
    private function categoryDetails(Payout $payout, array $groceryStats): ?array
    {
        if ($payout->party_type === 'vendor') {
            $vendor = $payout->vendor;

            if (! $vendor) {
                return null;
            }

            return [
                'business_name' => $vendor->business_name,
                'vendor_type' => $vendor->vendor_type,
                'owner_name' => $vendor->owner_name,
                'phone' => $vendor->phone ?? $vendor->user?->phone,
                'zone' => $vendor->zone?->name,
                'outlets' => $vendor->restaurants->pluck('name')->merge($vendor->stores->pluck('name'))->filter()->values()->all(),
            ];
        }

        if ($payout->party_type === 'driver') {
            $driver = $payout->driver;

            if (! $driver) {
                return null;
            }

            return [
                'name' => $driver->user?->name,
                'phone' => $driver->user?->phone,
                'vehicle_type' => $driver->vehicleType?->name,
                'vehicle_number' => $driver->vehicle_number,
                'vehicle_model' => $driver->vehicle_model,
                'zone' => $driver->currentZone?->name,
                'total_trips' => (int) ($driver->total_trips ?? 0),
            ];
        }

        if ($payout->party_type === 'delivery_partner') {
            $partner = $payout->deliveryPartner;

            if (! $partner) {
                return null;
            }

            $stats = $groceryStats[(int) $partner->id] ?? null;

            return [
                'name' => $partner->user?->name,
                'phone' => $partner->user?->phone,
                'vehicle_type' => $partner->vehicle_type,
                'vehicle_number' => $partner->vehicle_number,
                'zone' => $partner->currentZone?->name,
                'service_types' => $partner->serviceTypes(),
                'total_deliveries' => (int) ($partner->total_deliveries ?? 0),
                'scheduled_orders_delivered' => $stats['scheduled_orders_delivered'] ?? 0,
                'batches_completed' => $stats['batches_completed'] ?? 0,
                'last_scheduled_delivery_at' => $stats['last_scheduled_delivery_at'] ?? null,
            ];
        }

        return null;
    }

    public function show(Payout $payout)
    {
        $payout->load([
            'vendor.user',
            'driver.user',
            'deliveryPartner.user',
            'settlements',
            'linkedSettlements' => fn ($query) => $query->orderBy('period_start')->orderBy('settlements.id'),
            'paidBy:id,name,email',
        ]);

        $data = $payout->toArray();

        // What this payout pays: the settlements it closed once paid, or the
        // open settlements it would close (oldest first) while still pending.
        $data['settlement_allocations'] = $payout->linkedSettlements->map(fn ($settlement) => [
            'id' => $settlement->id,
            'settlement_number' => $settlement->settlement_number,
            'period_start' => $settlement->period_start?->toDateString(),
            'period_end' => $settlement->period_end?->toDateString(),
            'net_payable' => (string) $settlement->net_payable,
            'amount_paid' => (string) $settlement->amount_paid,
            'applied' => Money::fromMajor((string) $settlement->pivot->amount)->major(),
            'status' => $settlement->status,
        ])->values();
        $data['settlement_preview'] = $this->settlementService->previewVendorAllocation($payout);
        $data['bank_details_issue'] = match (true) {
            $payout->mode !== 'bank_transfer' || $payout->status === 'SUCCESS' => null,
            ! $payout->bank_account_number && ! $payout->bank_ifsc => 'No bank details were captured on this payout. Confirm the recipient\'s account before transferring.',
            default => BankDetails::problem($payout->bank_account_number, $payout->bank_ifsc),
        };

        // Who moved the payout through each status, newest first.
        $data['status_history'] = AuditLog::where('entity_type', Payout::class)
            ->where('entity_id', $payout->id)
            ->where('action', 'like', 'payout.%')
            ->with('user:id,name,email')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'from' => $log->old_values['status'] ?? null,
                'to' => $log->new_values['status'] ?? null,
                'utr' => $log->new_values['utr'] ?? null,
                'reason' => $log->new_values['failure_reason'] ?? null,
                'remark' => $log->new_values['admin_remark'] ?? null,
                'actor' => $log->user ? ['id' => $log->user->id, 'name' => $log->user->name, 'email' => $log->user->email] : null,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values();

        return $this->success($data);
    }

    public function processing(Payout $payout, Request $request)
    {
        try {
            $payout = $this->withdrawalService->markPayoutProcessing($payout, $request->user());

            return $this->success($payout, 'Payout moved to processing');
        } catch (\Throwable $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }
    }

    public function paid(Payout $payout, Request $request)
    {
        if (is_string($request->input('utr'))) {
            $request->merge(['utr' => BankDetails::normalizeUtr($request->input('utr'))]);
        }

        $validator = Validator::make($request->all(), [
            // Optional so payouts marked paid without a note stay valid. A
            // blank note is stored as null.
            'admin_remark' => 'sometimes|nullable|string|max:1000',
            // The bank reference of the manual transfer. Required to mark a
            // payout paid; a replay on an already-paid payout may omit it.
            'utr' => [
                $payout->status === 'SUCCESS' ? 'nullable' : 'required',
                'string',
                'regex:'.BankDetails::UTR_PATTERN,
                'unique:payouts,utr,'.$payout->id,
            ],
        ], [
            'utr.required' => 'Enter the bank reference (UTR) of the transfer.',
            'utr.regex' => 'Enter a valid UTR: 10 to 30 letters and digits.',
            'utr.unique' => 'This UTR is already recorded on another payout.',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $remark = $request->input('admin_remark');

        if (is_string($remark)) {
            $remark = trim($remark);
            $remark = $remark === '' ? null : $remark;
        }

        try {
            $payout = $this->withdrawalService->markPayoutSuccess(
                $payout,
                $remark,
                $request->user(),
                $request->input('utr'),
            );

            return $this->success($payout, 'Payout marked as paid');
        } catch (UniqueConstraintViolationException) {
            // Two admins recorded the same UTR at once: the unique index is the
            // backstop, reported against the field like the validator would.
            return $this->error('Validation failed', ['utr' => ['This UTR is already recorded on another payout.']], 422);
        } catch (\Throwable $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }
    }

    public function failed(Payout $payout, Request $request)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'sometimes|nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $payout = $this->withdrawalService->markPayoutFailed($payout, $request->input('reason'), $request->user());

            return $this->success($payout, 'Payout marked as failed');
        } catch (\Throwable $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }
    }
}
