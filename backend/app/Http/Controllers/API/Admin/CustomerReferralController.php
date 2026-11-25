<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Referral;
use App\Models\ReferralRule;
use App\Services\AuditService;
use App\Services\CustomerReferralService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Customer Refer & Earn (admin), under /admin/referrals/customers.
 *
 * Permissions (EnsureAdminAccess, module `referrals`): view for the register
 * and rules; update to edit the rules; approve for the review actions
 * (reject, restore, reward — reward credits both wallets). Audited.
 */
class CustomerReferralController extends BaseController
{
    public function __construct(
        private CustomerReferralService $referrals,
        private AuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'status' => ['nullable', Rule::in(Referral::STATUSES)],
            'referrer_id' => 'nullable|integer',
            'search' => 'nullable|string|max:100',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $filters = $validator->validated();
        $summary = $this->referrals->totals($this->filtered(array_diff_key($filters, ['status' => true])));

        $page = $this->filtered($filters)
            ->with(['referrer:id,name,phone,referral_code', 'referee:id,name,phone', 'reviewer:id,name'])
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return $this->success(
            collect($page->items())->map(fn (Referral $referral) => $this->present($referral))->values(),
            'Customer referrals retrieved',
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

    public function rules(): JsonResponse
    {
        return $this->success($this->rulePayload(ReferralRule::customer()));
    }

    public function updateRules(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'is_active' => 'required|boolean',
            'referrer_reward' => 'required|numeric|min:0|max:100000',
            'referee_reward' => 'required|numeric|min:0|max:100000',
            'min_orders_for_reward' => 'required|integer|min:1|max:100',
            'min_order_amount_threshold' => 'required|numeric|min:0|max:100000',
            'window_days' => 'required|integer|min:1|max:730',
            'apply_within_days' => 'required|integer|min:0|max:365',
            'max_rewards_per_referrer' => 'nullable|integer|min:1|max:100000',
            'max_earnings_per_referrer' => 'nullable|numeric|min:1|max:10000000',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $input = $validator->validated();
        $fields = array_keys($input);

        $rule = DB::transaction(function () use ($input, $fields, $request) {
            $rule = ReferralRule::where('user_type', ReferralRule::TYPE_CUSTOMER)->orderBy('id')->lockForUpdate()->first()
                ?? new ReferralRule(ReferralRule::CUSTOMER_DEFAULTS);

            $before = $rule->exists ? $rule->only($fields) : [];

            $rule->fill([
                'is_active' => (bool) $input['is_active'],
                'referrer_reward' => Money::fromMajor($input['referrer_reward'])->major(),
                'referee_reward' => Money::fromMajor($input['referee_reward'])->major(),
                'reward_type' => 'wallet',
                'min_orders_for_reward' => (int) $input['min_orders_for_reward'],
                'min_order_amount_threshold' => Money::fromMajor($input['min_order_amount_threshold'])->major(),
                'window_days' => (int) $input['window_days'],
                'apply_within_days' => (int) $input['apply_within_days'],
                'max_rewards_per_referrer' => isset($input['max_rewards_per_referrer']) ? (int) $input['max_rewards_per_referrer'] : null,
                'max_earnings_per_referrer' => isset($input['max_earnings_per_referrer']) ? Money::fromMajor($input['max_earnings_per_referrer'])->major() : null,
                'updated_by' => $request->user()->id,
            ]);

            if ($rule->exists && ! $rule->isDirty($fields)) {
                return $rule;
            }

            $rule->save();

            $this->audit->log(
                action: 'customer_referral_rule.updated',
                entityType: ReferralRule::class,
                entityId: $rule->id,
                oldValues: $before,
                newValues: $rule->only($fields),
                description: 'Customer Refer & Earn rule updated',
            );

            return $rule;
        });

        return $this->success($this->rulePayload($rule->fresh() ?? $rule), 'Refer & Earn rules updated');
    }

    public function review(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'action' => 'required|in:reject,restore,reward',
            'reason' => 'required_if:action,reject|nullable|string|min:3|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $referral = Referral::find($id);

        if (! $referral) {
            return $this->error('Referral not found', null, 404);
        }

        $admin = $request->user();

        try {
            $referral = match ($request->input('action')) {
                'reject' => $this->referrals->reject($referral, $admin, trim((string) $request->input('reason'))),
                'restore' => $this->referrals->restore($referral, $admin),
                'reward' => $this->referrals->reward($referral, null, $admin),
            };
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success(
            $this->present($referral->load(['referrer:id,name,phone,referral_code', 'referee:id,name,phone', 'reviewer:id,name'])),
            'Referral updated',
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Referral>
     */
    private function filtered(array $filters): Builder
    {
        return Referral::query()
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($filters['referrer_id'] ?? null, fn (Builder $q, $id) => $q->where('referrer_id', $id))
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when(trim((string) ($filters['search'] ?? '')) !== '', function (Builder $q) use ($filters) {
                $term = '%'.addcslashes(trim((string) $filters['search']), '%_\\').'%';

                $q->where(function (Builder $inner) use ($term) {
                    $inner->where('referral_code', 'like', $term)
                        ->orWhereHas('referee', fn (Builder $u) => $u->where('name', 'like', $term)->orWhere('phone', 'like', $term))
                        ->orWhereHas('referrer', fn (Builder $u) => $u->where('name', 'like', $term)->orWhere('phone', 'like', $term));
                });
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Referral $referral): array
    {
        return [
            'id' => $referral->id,
            'status' => $referral->status,
            'source' => $referral->source,
            'referral_code' => $referral->referral_code,
            'referrer' => [
                'id' => (int) $referral->referrer_id,
                'name' => $referral->referrer?->name,
                'phone' => $referral->referrer?->phone,
            ],
            'referee' => [
                'id' => (int) $referral->referee_id,
                'name' => $referral->referee?->name,
                'phone' => $referral->referee?->phone,
            ],
            'referrer_reward' => Money::fromMajor($referral->referrer_reward)->major(),
            'referee_reward' => Money::fromMajor($referral->referee_reward)->major(),
            'referrer_capped' => (bool) $referral->referrer_capped,
            'required_orders' => $referral->required_orders,
            'min_order_amount' => Money::fromMajor($referral->min_order_amount ?? 0)->major(),
            'qualifying_order_id' => $referral->qualifying_order_id,
            'device_id' => $referral->device_id,
            'signup_ip' => $referral->signup_ip,
            'rejection_reason' => $referral->rejection_reason,
            'reviewer' => $referral->reviewer ? ['id' => $referral->reviewer->id, 'name' => $referral->reviewer->name] : null,
            'created_at' => $referral->created_at?->toIso8601String(),
            'expires_at' => $referral->expires_at?->toIso8601String(),
            'rewarded_at' => $referral->rewarded_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rulePayload(ReferralRule $rule): array
    {
        return [
            'is_active' => (bool) $rule->is_active,
            'referrer_reward' => Money::fromMajor($rule->referrer_reward)->major(),
            'referee_reward' => Money::fromMajor($rule->referee_reward)->major(),
            'min_orders_for_reward' => (int) $rule->min_orders_for_reward,
            'min_order_amount_threshold' => Money::fromMajor($rule->min_order_amount_threshold ?? 0)->major(),
            'window_days' => (int) $rule->window_days,
            'apply_within_days' => (int) $rule->apply_within_days,
            'max_rewards_per_referrer' => $rule->max_rewards_per_referrer,
            'max_earnings_per_referrer' => $rule->max_earnings_per_referrer !== null ? Money::fromMajor($rule->max_earnings_per_referrer)->major() : null,
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ];
    }
}
