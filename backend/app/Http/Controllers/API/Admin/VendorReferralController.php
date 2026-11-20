<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Vendor;
use App\Models\VendorReferral;
use App\Models\VendorReferralRule;
use App\Services\AuditService;
use App\Services\VendorReferralService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Restaurant referral programme (admin).
 *
 * Permissions (EnsureAdminAccess, module `referrals`): view to read the
 * register, the per-referrer summary and the rules; update to edit the rules;
 * create to attach a referral to an existing vendor; approve for the
 * approve / reject / complete review actions (complete credits the wallet).
 * Every change is audited.
 */
class VendorReferralController extends BaseController
{
    public function __construct(
        private VendorReferralService $referrals,
        private AuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), $this->filterRules() + [
            'status' => ['nullable', Rule::in(VendorReferral::STATUSES)],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $filters = $validator->validated();
        $summary = $this->referrals->totals($this->filtered(array_diff_key($filters, ['status' => true])));

        $page = $this->filtered($filters)
            ->with($this->relations())
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return $this->success(
            collect($page->items())->map(fn (VendorReferral $referral) => $this->present($referral))->values(),
            'Referrals retrieved',
            200,
            [
                'pagination' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                ],
                'summary' => $summary,
            ],
        );
    }

    /**
     * One row per referrer with their counts and total commission earned.
     */
    public function referrers(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), $this->filterRules());

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $filters = $validator->validated();
        $completed = VendorReferral::STATUS_COMPLETED;
        $open = [VendorReferral::STATUS_PENDING, VendorReferral::STATUS_APPROVED];

        $page = $this->filtered($filters)
            ->select('referrer_user_id', 'referrer_type')
            ->selectRaw('COUNT(*) as total_referrals')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as completed_referrals', [$completed])
            ->selectRaw('SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as open_referrals', $open)
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as rejected_referrals', [VendorReferral::STATUS_REJECTED])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN incentive_amount ELSE 0 END), 0) as total_earned', [$completed])
            ->selectRaw('COALESCE(SUM(CASE WHEN status IN (?, ?) THEN incentive_amount ELSE 0 END), 0) as pending_incentive', $open)
            ->selectRaw('MAX(created_at) as last_referral_at')
            ->groupBy('referrer_user_id', 'referrer_type')
            ->orderByDesc('total_earned')
            ->orderByDesc('total_referrals')
            ->with(['referrer:id,name,phone,referral_code', 'referrer.vendor:id,user_id,business_name'])
            ->paginate((int) ($filters['per_page'] ?? 20));

        $rows = collect($page->items())->map(fn (VendorReferral $row) => [
            'referrer' => $this->referrerOf($row),
            'total_referrals' => (int) $row->total_referrals,
            'completed_referrals' => (int) $row->completed_referrals,
            'open_referrals' => (int) $row->open_referrals,
            'rejected_referrals' => (int) $row->rejected_referrals,
            'total_earned' => Money::fromMajor($row->total_earned ?? 0)->major(),
            'pending_incentive' => Money::fromMajor($row->pending_incentive ?? 0)->major(),
            'last_referral_at' => $row->last_referral_at ? Carbon::parse($row->last_referral_at)->toIso8601String() : null,
        ])->values();

        return $this->success($rows, 'Referrers retrieved', 200, [
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function rules(): JsonResponse
    {
        return $this->success($this->rulesPayload());
    }

    public function updateRules(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'rules' => 'required|array|min:1|max:3',
            'rules.*.referrer_type' => ['required', 'distinct', Rule::in(VendorReferralRule::TYPES)],
            'rules.*.is_enabled' => 'required|boolean',
            'rules.*.incentive_amount' => 'required|numeric|min:0|max:100000',
            'rules.*.min_delivered_orders' => 'required|integer|min:1|max:10000',
            'rules.*.window_days' => 'required|integer|min:1|max:730',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $fields = ['is_enabled', 'incentive_amount', 'min_delivered_orders', 'window_days'];

        DB::transaction(function () use ($validator, $request, $fields) {
            foreach ($validator->validated()['rules'] as $input) {
                $rule = VendorReferralRule::where('referrer_type', $input['referrer_type'])->lockForUpdate()->first()
                    ?? new VendorReferralRule(['referrer_type' => $input['referrer_type']]);

                $before = $rule->exists ? $rule->only($fields) : [];

                $rule->fill([
                    'is_enabled' => (bool) $input['is_enabled'],
                    'incentive_amount' => Money::fromMajor($input['incentive_amount'])->major(),
                    'min_delivered_orders' => (int) $input['min_delivered_orders'],
                    'window_days' => (int) $input['window_days'],
                    'updated_by' => $request->user()->id,
                ]);

                if ($rule->exists && ! $rule->isDirty($fields)) {
                    continue;
                }

                $rule->save();

                $this->audit->log(
                    action: 'vendor_referral_rule.updated',
                    entityType: VendorReferralRule::class,
                    entityId: $rule->id,
                    oldValues: $before,
                    newValues: $rule->only($fields),
                    description: "Restaurant referral rule [{$rule->referrer_type}] updated",
                );
            }
        });

        return $this->success($this->rulesPayload(), 'Referral rules updated');
    }

    /**
     * Attach a referral to an existing vendor (e.g. the code was given by
     * phone, or the vendor was onboarded before the programme).
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'vendor_id' => 'required|integer|exists:vendors,id',
            'referral_code' => 'required|string|max:20',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $vendor = Vendor::findOrFail((int) $request->input('vendor_id'));

        try {
            $referral = $this->referrals->record($vendor, (string) $request->input('referral_code'), VendorReferral::SOURCE_ADMIN, $request->user());
        } catch (ValidationException $e) {
            return $this->error('Validation failed', $e->errors(), 422);
        }

        return $this->success($this->present($referral->load($this->relations())), 'Referral recorded', 201);
    }

    public function review(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'action' => 'required|in:approve,reject,complete',
            'reason' => 'required_if:action,reject|nullable|string|min:3|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $referral = VendorReferral::find($id);

        if (! $referral) {
            return $this->error('Referral not found', null, 404);
        }

        $admin = $request->user();

        try {
            $referral = match ($request->input('action')) {
                'approve' => $this->referrals->approve($referral, $admin),
                'reject' => $this->referrals->reject($referral, $admin, trim((string) $request->input('reason'))),
                'complete' => $this->referrals->complete($referral, $admin),
            };
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success($this->present($referral->load($this->relations())), 'Referral updated');
    }

    /**
     * @return array<string, mixed>
     */
    private function filterRules(): array
    {
        return [
            'referrer_type' => ['nullable', Rule::in(VendorReferralRule::TYPES)],
            'referrer_user_id' => 'nullable|integer',
            'vendor_id' => 'nullable|integer',
            'search' => 'nullable|string|max:100',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<VendorReferral>
     */
    private function filtered(array $filters): Builder
    {
        return VendorReferral::query()
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($filters['referrer_type'] ?? null, fn (Builder $q, $type) => $q->where('referrer_type', $type))
            ->when($filters['referrer_user_id'] ?? null, fn (Builder $q, $userId) => $q->where('referrer_user_id', $userId))
            ->when($filters['vendor_id'] ?? null, fn (Builder $q, $vendorId) => $q->where('referred_vendor_id', $vendorId))
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when(trim((string) ($filters['search'] ?? '')) !== '', function (Builder $q) use ($filters) {
                $term = '%'.addcslashes(trim((string) $filters['search']), '%_\\').'%';

                $q->where(function (Builder $inner) use ($term) {
                    $inner->where('referral_code', 'like', $term)
                        ->orWhereHas('referredVendor', fn (Builder $v) => $v->where('business_name', 'like', $term))
                        ->orWhereHas('referrer', fn (Builder $u) => $u->where('name', 'like', $term)->orWhere('phone', 'like', $term))
                        ->orWhereHas('referrer.vendor', fn (Builder $v) => $v->where('business_name', 'like', $term));
                });
            });
    }

    /**
     * @return list<string>
     */
    private function relations(): array
    {
        return [
            'referrer:id,name,phone,email,referral_code',
            'referrer.vendor:id,user_id,business_name',
            'referredVendor:id,user_id,business_name,vendor_type,owner_name,status,approved_at',
            'reviewer:id,name',
            'walletTransaction:id,transaction_id',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(VendorReferral $referral): array
    {
        return [
            'id' => $referral->id,
            'status' => $referral->status,
            'source' => $referral->source,
            'referral_code' => $referral->referral_code,
            'referrer' => $this->referrerOf($referral),
            'referred_vendor' => $referral->referredVendor ? [
                'id' => $referral->referredVendor->id,
                'business_name' => $referral->referredVendor->business_name,
                'vendor_type' => $referral->referredVendor->vendor_type,
                'owner_name' => $referral->referredVendor->owner_name,
                'status' => $referral->referredVendor->status,
            ] : null,
            'incentive_amount' => Money::fromMajor($referral->incentive_amount)->major(),
            'qualifying_orders' => $referral->qualifying_orders,
            'required_orders' => $referral->required_orders,
            'window_days' => $referral->window_days,
            'created_at' => $referral->created_at?->toIso8601String(),
            'approved_at' => $referral->approved_at?->toIso8601String(),
            'expires_at' => $referral->expires_at?->toIso8601String(),
            'completed_at' => $referral->completed_at?->toIso8601String(),
            'rejected_at' => $referral->rejected_at?->toIso8601String(),
            'rejection_reason' => $referral->rejection_reason,
            'reviewer' => $referral->reviewer ? ['id' => $referral->reviewer->id, 'name' => $referral->reviewer->name] : null,
            'wallet_transaction' => $referral->walletTransaction
                ? ['id' => $referral->walletTransaction->id, 'transaction_id' => $referral->walletTransaction->transaction_id]
                : null,
        ];
    }

    /**
     * @return array{id: int, name: string|null, display_name: string|null, phone: string|null, referral_code: string|null, type: string, type_label: string}
     */
    private function referrerOf(VendorReferral $referral): array
    {
        $user = $referral->referrer;
        $businessName = $referral->referrer_type === VendorReferralRule::TYPE_VENDOR ? $user?->vendor?->business_name : null;

        return [
            'id' => (int) $referral->referrer_user_id,
            'name' => $user?->name,
            'display_name' => $businessName ?? $user?->name,
            'phone' => $user?->phone,
            'referral_code' => $user?->referral_code ?? $referral->referral_code,
            'type' => $referral->referrer_type,
            'type_label' => VendorReferralRule::TYPE_LABELS[$referral->referrer_type] ?? $referral->referrer_type,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rulesPayload(): array
    {
        return array_map(function (string $type) {
            $rule = VendorReferralRule::forType($type);

            return [
                'referrer_type' => $type,
                'label' => VendorReferralRule::TYPE_LABELS[$type],
                'is_enabled' => (bool) $rule->is_enabled,
                'incentive_amount' => Money::fromMajor($rule->incentive_amount)->major(),
                'min_delivered_orders' => (int) $rule->min_delivered_orders,
                'window_days' => (int) $rule->window_days,
                'updated_at' => $rule->updated_at?->toIso8601String(),
            ];
        }, VendorReferralRule::TYPES);
    }
}
