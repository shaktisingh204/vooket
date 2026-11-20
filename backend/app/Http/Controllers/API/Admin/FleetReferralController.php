<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\FleetReferral;
use App\Models\FleetReferralRule;
use App\Services\AuditService;
use App\Services\FleetReferralService;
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
 * Partner / rider referral programme (admin), under /admin/referrals/fleet.
 *
 * Permissions (EnsureAdminAccess, module `referrals`): view to read the
 * register, per-referrer commission totals and rules; update to edit the
 * rules; create to link a referral to an existing partner; approve for the
 * approve / reject / complete review actions (complete credits the wallet).
 * Every change is audited.
 */
class FleetReferralController extends BaseController
{
    public function __construct(
        private FleetReferralService $referrals,
        private AuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), $this->filterRules() + [
            'status' => ['nullable', Rule::in(FleetReferral::STATUSES)],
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
            collect($page->items())->map(fn (FleetReferral $referral) => $this->present($referral))->values(),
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
        $completed = FleetReferral::STATUS_COMPLETED;
        $open = [FleetReferral::STATUS_PENDING, FleetReferral::STATUS_APPROVED];

        $page = $this->filtered($filters)
            ->select('referrer_user_id', 'referrer_type')
            ->selectRaw('COUNT(*) as total_referrals')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as completed_referrals', [$completed])
            ->selectRaw('SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as open_referrals', $open)
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN incentive_amount ELSE 0 END), 0) as total_earned', [$completed])
            ->selectRaw('COALESCE(SUM(CASE WHEN status IN (?, ?) THEN incentive_amount ELSE 0 END), 0) as pending_incentive', $open)
            ->groupBy('referrer_user_id', 'referrer_type')
            ->orderByDesc('total_earned')
            ->orderByDesc('total_referrals')
            ->with('referrer:id,name,phone,referral_code')
            ->paginate((int) ($filters['per_page'] ?? 20));

        $rows = collect($page->items())->map(fn (FleetReferral $row) => [
            'referrer' => $this->referrerOf($row),
            'total_referrals' => (int) $row->total_referrals,
            'completed_referrals' => (int) $row->completed_referrals,
            'open_referrals' => (int) $row->open_referrals,
            'total_earned' => Money::fromMajor($row->total_earned ?? 0)->major(),
            'pending_incentive' => Money::fromMajor($row->pending_incentive ?? 0)->major(),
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
            'rules' => 'required|array|min:1|max:2',
            'rules.*.referred_type' => ['required', 'distinct', Rule::in(FleetReferralRule::TYPES)],
            'rules.*.is_enabled' => 'required|boolean',
            'rules.*.incentive_amount' => 'required|numeric|min:0|max:100000',
            'rules.*.min_completed_jobs' => 'required|integer|min:1|max:10000',
            'rules.*.window_days' => 'required|integer|min:1|max:730',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $fields = ['is_enabled', 'incentive_amount', 'min_completed_jobs', 'window_days'];

        DB::transaction(function () use ($validator, $request, $fields) {
            foreach ($validator->validated()['rules'] as $input) {
                $rule = FleetReferralRule::where('referred_type', $input['referred_type'])->lockForUpdate()->first()
                    ?? new FleetReferralRule(['referred_type' => $input['referred_type']]);

                $before = $rule->exists ? $rule->only($fields) : [];

                $rule->fill([
                    'is_enabled' => (bool) $input['is_enabled'],
                    'incentive_amount' => Money::fromMajor($input['incentive_amount'])->major(),
                    'min_completed_jobs' => (int) $input['min_completed_jobs'],
                    'window_days' => (int) $input['window_days'],
                    'updated_by' => $request->user()->id,
                ]);

                if ($rule->exists && ! $rule->isDirty($fields)) {
                    continue;
                }

                $rule->save();

                $this->audit->log(
                    action: 'fleet_referral_rule.updated',
                    entityType: FleetReferralRule::class,
                    entityId: $rule->id,
                    oldValues: $before,
                    newValues: $rule->only($fields),
                    description: "Partner referral rule [{$rule->referred_type}] updated",
                );
            }
        });

        return $this->success($this->rulesPayload(), 'Referral rules updated');
    }

    /**
     * Link a referral to an existing partner / rider (code given by phone,
     * or the partner joined before the programme).
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'referred_type' => ['required', Rule::in(FleetReferralRule::TYPES)],
            'profile_id' => 'required|integer',
            'referral_code' => 'required|string|max:20',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $profile = $request->input('referred_type') === FleetReferralRule::TYPE_DRIVER
            ? Driver::find((int) $request->input('profile_id'))
            : DeliveryPartner::find((int) $request->input('profile_id'));

        if (! $profile) {
            return $this->error('Validation failed', ['profile_id' => ['Partner not found.']], 422);
        }

        try {
            $referral = $this->referrals->record($profile, (string) $request->input('referral_code'), FleetReferral::SOURCE_ADMIN, $request->user());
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

        $referral = FleetReferral::find($id);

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
            'referred_type' => ['nullable', Rule::in(FleetReferralRule::TYPES)],
            'referrer_type' => ['nullable', Rule::in(FleetReferralRule::TYPES)],
            'referrer_user_id' => 'nullable|integer',
            'search' => 'nullable|string|max:100',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<FleetReferral>
     */
    private function filtered(array $filters): Builder
    {
        return FleetReferral::query()
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($filters['referred_type'] ?? null, fn (Builder $q, $type) => $q->where('referred_type', $type))
            ->when($filters['referrer_type'] ?? null, fn (Builder $q, $type) => $q->where('referrer_type', $type))
            ->when($filters['referrer_user_id'] ?? null, fn (Builder $q, $userId) => $q->where('referrer_user_id', $userId))
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when(trim((string) ($filters['search'] ?? '')) !== '', function (Builder $q) use ($filters) {
                $term = '%'.addcslashes(trim((string) $filters['search']), '%_\\').'%';

                $q->where(function (Builder $inner) use ($term) {
                    $inner->where('referral_code', 'like', $term)
                        ->orWhereHas('referredUser', fn (Builder $u) => $u->where('name', 'like', $term)->orWhere('phone', 'like', $term))
                        ->orWhereHas('referrer', fn (Builder $u) => $u->where('name', 'like', $term)->orWhere('phone', 'like', $term));
                });
            });
    }

    /**
     * @return list<string>
     */
    private function relations(): array
    {
        return [
            'referrer:id,name,phone,referral_code',
            'referredUser:id,name,phone',
            'reviewer:id,name',
            'walletTransaction:id,transaction_id',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(FleetReferral $referral): array
    {
        $profile = $referral->referredProfile();

        return [
            'id' => $referral->id,
            'status' => $referral->status,
            'source' => $referral->source,
            'referral_code' => $referral->referral_code,
            'referrer' => $this->referrerOf($referral),
            'referred' => [
                'type' => $referral->referred_type,
                'type_label' => FleetReferralRule::TYPE_LABELS[$referral->referred_type] ?? $referral->referred_type,
                'profile_id' => $referral->referred_profile_id,
                'user_id' => $referral->referred_user_id,
                'name' => $referral->referredUser?->name,
                'phone' => $referral->referredUser?->phone,
                'status' => $profile?->status,
            ],
            'incentive_amount' => Money::fromMajor($referral->incentive_amount)->major(),
            'qualifying_jobs' => $referral->qualifying_jobs,
            'required_jobs' => $referral->required_jobs,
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
     * @return array{id: int, name: string|null, phone: string|null, referral_code: string|null, type: string, type_label: string}
     */
    private function referrerOf(FleetReferral $referral): array
    {
        $user = $referral->referrer;

        return [
            'id' => (int) $referral->referrer_user_id,
            'name' => $user?->name,
            'phone' => $user?->phone,
            'referral_code' => $user?->referral_code ?? $referral->referral_code,
            'type' => $referral->referrer_type,
            'type_label' => FleetReferralRule::TYPE_LABELS[$referral->referrer_type] ?? $referral->referrer_type,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rulesPayload(): array
    {
        return array_map(function (string $type) {
            $rule = FleetReferralRule::forType($type);

            return [
                'referred_type' => $type,
                'label' => FleetReferralRule::TYPE_LABELS[$type],
                'is_enabled' => (bool) $rule->is_enabled,
                'incentive_amount' => Money::fromMajor($rule->incentive_amount)->major(),
                'min_completed_jobs' => (int) $rule->min_completed_jobs,
                'window_days' => (int) $rule->window_days,
                'updated_at' => $rule->updated_at?->toIso8601String(),
            ];
        }, FleetReferralRule::TYPES);
    }
}
