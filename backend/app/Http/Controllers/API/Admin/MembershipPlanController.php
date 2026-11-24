<?php

namespace App\Http\Controllers\API\Admin;

use App\Exceptions\MembershipException;
use App\Http\Controllers\API\BaseController;
use App\Models\CustomerMembership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CustomerLevelService;
use App\Services\GoldMembershipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin Vooket Gold: plans (loyalty.*) and customer memberships (list,
 * admin grant, cancel). Every grant and cancellation needs a reason and is
 * written to the customer account history and the audit log.
 */
class MembershipPlanController extends BaseController
{
    public function __construct(
        private GoldMembershipService $gold,
        private AuditService $audit,
    ) {}

    public function index(): JsonResponse
    {
        $plans = MembershipPlan::query()
            ->withCount(['memberships as active_members_count' => fn ($q) => $q->current()])
            ->orderBy('sort_order')
            ->orderBy('price')
            ->get();

        return $this->success($plans);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->rules());
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $plan = MembershipPlan::create($this->attributes($request) + ['updated_by' => $request->user()->id]);
        $this->audit->log('membership_plan_created', MembershipPlan::class, $plan->id, [], $plan->snapshot(), 'Gold plan created', 'info', [], $request->user());

        return $this->success($plan->fresh(), 'Gold plan created', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $plan = MembershipPlan::find($id);
        if (! $plan) {
            return $this->error('Gold plan not found', null, 404);
        }

        $validator = Validator::make($request->all(), $this->rules());
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $before = $plan->snapshot();
        $plan->fill($this->attributes($request) + ['updated_by' => $request->user()->id])->save();
        $this->audit->log('membership_plan_updated', MembershipPlan::class, $plan->id, $before, $plan->snapshot(), 'Gold plan updated', 'info', [], $request->user());

        return $this->success($plan->fresh(), 'Gold plan updated');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $plan = MembershipPlan::find($id);
        if (! $plan) {
            return $this->error('Gold plan not found', null, 404);
        }

        if ($plan->memberships()->exists()) {
            return $this->error('Customers have bought this plan. Turn it off instead of deleting it.', null, 422);
        }

        $before = $plan->snapshot();
        $plan->delete();
        $this->audit->log('membership_plan_deleted', MembershipPlan::class, $id, $before, [], 'Gold plan deleted', 'warning', [], $request->user());

        return $this->success(null, 'Gold plan deleted');
    }

    public function memberships(Request $request): JsonResponse
    {
        $query = CustomerMembership::query()
            ->with(['user:id,name,email,phone', 'grantedBy:id,name'])
            ->latest('id');

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->query('status') === 'current') {
            $query->current();
        }

        $page = $query->paginate(min(100, max(1, $request->integer('per_page', 20))));
        $page->getCollection()->transform(fn (CustomerMembership $membership) => $this->gold->membershipPayload($membership) + [
            'user' => $membership->user?->only(['id', 'name', 'email', 'phone']),
            'granted_by' => $membership->grantedBy?->only(['id', 'name']),
        ]);

        return $this->success($page);
    }

    public function grant(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id',
            'plan_id' => 'required|integer|exists:membership_plans,id',
            'days' => 'sometimes|nullable|integer|min:1|max:3650',
            'reason' => 'required|string|min:5|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $customer = User::findOrFail($request->integer('user_id'));
        if ($customer->user_type !== 'customer') {
            return $this->error('Gold can only be given to customer accounts.', null, 422);
        }

        $membership = $this->gold->grant(
            $customer,
            MembershipPlan::findOrFail($request->integer('plan_id')),
            $request->user(),
            (string) $request->input('reason'),
            $request->filled('days') ? $request->integer('days') : null,
        );

        return $this->success($this->gold->membershipPayload($membership), 'Gold membership activated', 201);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|min:5|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $membership = CustomerMembership::find($id);
        if (! $membership) {
            return $this->error('Membership not found', null, 404);
        }

        try {
            $membership = $this->gold->cancel($membership, $request->user(), (string) $request->input('reason'));
        } catch (MembershipException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success($this->gold->membershipPayload($membership), 'Gold membership cancelled');
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'name' => 'required|string|max:80',
            'description' => 'nullable|string|max:500',
            'price' => 'required|numeric|min:0|max:100000',
            'validity_days' => 'required|integer|min:1|max:3650',
            'order_limit' => 'nullable|integer|min:1|max:100000',
            'free_delivery_min_order' => 'nullable|numeric|min:0|max:100000',
            'discount_percent' => 'required|numeric|min:0|max:100',
            'max_discount_per_order' => 'nullable|numeric|min:0|max:100000',
            'min_order_value' => 'nullable|numeric|min:0|max:100000',
            'min_completed_orders' => 'nullable|integer|min:0|max:100000',
            'min_rank' => ['nullable', 'string', Rule::exists('customer_level_tiers', 'slug')],
            'rank_discounts' => 'nullable|array|max:'.CustomerLevelService::MAX_TIERS,
            'rank_discounts.*.rank' => ['required', 'string', 'distinct', Rule::exists('customer_level_tiers', 'slug')],
            'rank_discounts.*.extra_discount_percent' => 'required|numeric|min:0|max:100',
            'included_ranks' => 'nullable|array',
            'included_ranks.*' => ['string', 'distinct', Rule::exists('customer_level_tiers', 'slug')],
            'zone_ids' => 'nullable|array',
            'zone_ids.*' => 'integer|distinct|exists:zones,id',
            'features' => 'nullable|array|max:12',
            'features.*' => 'nullable|string|max:120',
            'is_active' => 'sometimes|boolean',
            'sort_order' => 'sometimes|integer|min:0|max:1000',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Request $request): array
    {
        $nullableMoney = fn (string $key) => $request->filled($key) ? round((float) $request->input($key), 2) : null;
        $rankDiscounts = collect((array) $request->input('rank_discounts', []))
            ->filter(fn ($row) => (float) ($row['extra_discount_percent'] ?? 0) > 0)
            ->map(fn ($row) => ['rank' => (string) $row['rank'], 'extra_discount_percent' => round((float) $row['extra_discount_percent'], 2)])
            ->values()->all();
        $list = fn (string $key) => ($values = array_values(array_unique(array_filter((array) $request->input($key, []), fn ($v) => $v !== null && $v !== '')))) === [] ? null : $values;

        return [
            'name' => trim((string) $request->input('name')),
            'description' => $request->input('description'),
            'price' => round((float) $request->input('price'), 2),
            'validity_days' => $request->integer('validity_days'),
            'order_limit' => $request->filled('order_limit') ? $request->integer('order_limit') : null,
            'free_delivery_min_order' => $nullableMoney('free_delivery_min_order'),
            'discount_percent' => round((float) $request->input('discount_percent'), 2),
            'max_discount_per_order' => $nullableMoney('max_discount_per_order'),
            'min_order_value' => (float) ($nullableMoney('min_order_value') ?? 0),
            'min_completed_orders' => $request->integer('min_completed_orders'),
            'min_rank' => $request->filled('min_rank') ? (string) $request->input('min_rank') : null,
            'rank_discounts' => $rankDiscounts === [] ? null : $rankDiscounts,
            'included_ranks' => $list('included_ranks'),
            'zone_ids' => ($zones = $list('zone_ids')) === null ? null : array_map('intval', $zones),
            'features' => CustomerLevelService::cleanBenefits($request->input('features')),
            'is_active' => $request->boolean('is_active', true),
            'sort_order' => $request->integer('sort_order'),
        ];
    }
}
