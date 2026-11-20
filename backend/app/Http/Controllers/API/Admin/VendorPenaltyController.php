<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Vendor;
use App\Models\VendorPenalty;
use App\Models\VendorPenaltyRule;
use App\Services\AuditService;
use App\Services\VendorPenaltyService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Vendor penalty rules and charges (admin).
 *
 * Permissions (EnsureAdminAccess, module `vendor_penalties`): view to read,
 * update to edit the rules, create to charge a penalty by hand, adjust to
 * waive one. Every change is audited.
 */
class VendorPenaltyController extends BaseController
{
    public function __construct(
        private VendorPenaltyService $penalties,
        private AuditService $audit,
    ) {}

    public function rules(): JsonResponse
    {
        return $this->success($this->rulesPayload());
    }

    /**
     * Replace the rules sent (one per reason). Reasons left out keep their
     * current values.
     */
    public function updateRules(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'rules' => 'required|array|min:1|max:3',
            'rules.*.reason' => ['required', 'distinct', Rule::in(VendorPenaltyRule::REASONS)],
            'rules.*.is_enabled' => 'required|boolean',
            'rules.*.charge_type' => ['required', Rule::in(VendorPenaltyRule::CHARGE_TYPES)],
            'rules.*.amount' => 'required|numeric|min:0|max:100000',
            'rules.*.min_amount' => 'nullable|numeric|min:0|max:100000',
            'rules.*.max_amount' => 'nullable|numeric|min:0|max:100000',
            'rules.*.free_per_month' => 'nullable|integer|min:0|max:1000',
            'rules.*.applies_to' => ['nullable', Rule::in(VendorPenaltyRule::APPLIES_TO)],
        ]);

        $validator->after(function ($validator) use ($request) {
            foreach ((array) $request->input('rules', []) as $index => $rule) {
                if (($rule['charge_type'] ?? null) === 'percent' && is_numeric($rule['amount'] ?? null) && (float) $rule['amount'] > 100) {
                    $validator->errors()->add("rules.{$index}.amount", 'A percentage cannot be more than 100.');
                }

                $min = $rule['min_amount'] ?? null;
                $max = $rule['max_amount'] ?? null;

                if (is_numeric($min) && is_numeric($max) && (float) $max > 0 && (float) $min > (float) $max) {
                    $validator->errors()->add("rules.{$index}.max_amount", 'The maximum must be at least the minimum.');
                }
            }
        });

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        DB::transaction(function () use ($validator, $request) {
            foreach ($validator->validated()['rules'] as $input) {
                $rule = VendorPenaltyRule::where('reason', $input['reason'])->lockForUpdate()->first()
                    ?? new VendorPenaltyRule(['reason' => $input['reason']]);

                $before = $rule->exists ? $rule->only(['is_enabled', 'charge_type', 'amount', 'min_amount', 'max_amount', 'free_per_month', 'applies_to']) : [];

                $rule->fill([
                    'is_enabled' => (bool) $input['is_enabled'],
                    'charge_type' => $input['charge_type'],
                    'amount' => Money::fromMajor($input['amount'])->major(),
                    'min_amount' => isset($input['min_amount']) && $input['min_amount'] !== null ? Money::fromMajor($input['min_amount'])->major() : null,
                    'max_amount' => isset($input['max_amount']) && $input['max_amount'] !== null ? Money::fromMajor($input['max_amount'])->major() : null,
                    'free_per_month' => (int) ($input['free_per_month'] ?? 0),
                    'applies_to' => $input['applies_to'] ?? 'all',
                    'updated_by' => $request->user()->id,
                ]);

                if (! $rule->isDirty() && $rule->exists) {
                    continue;
                }

                $rule->save();

                $this->audit->log(
                    action: 'vendor_penalty_rule.updated',
                    entityType: VendorPenaltyRule::class,
                    entityId: $rule->id,
                    oldValues: $before,
                    newValues: $rule->only(['is_enabled', 'charge_type', 'amount', 'min_amount', 'max_amount', 'free_per_month', 'applies_to']),
                    description: "Vendor penalty rule [{$rule->reason}] updated",
                );
            }
        });

        return $this->success($this->rulesPayload(), 'Penalty rules updated');
    }

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'zone_id' => 'nullable|integer',
            'vendor_id' => 'nullable|integer',
            'order_id' => 'nullable|integer',
            'reason' => ['nullable', Rule::in(VendorPenaltyRule::REASONS)],
            'status' => ['nullable', Rule::in(VendorPenalty::STATUSES)],
            'source' => ['nullable', Rule::in([VendorPenalty::SOURCE_AUTO, VendorPenalty::SOURCE_ADMIN])],
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $filters = $validator->validated();
        $query = $this->filtered($filters);
        $summary = $this->penalties->summarize($this->filtered(array_diff_key($filters, ['status' => true])));

        $page = $query->with($this->relations())
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        $rows = collect($page->items())->map(fn (VendorPenalty $penalty) => $this->present($penalty))->values();

        return $this->success($rows, 'Penalties retrieved', 200, [
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'summary' => $summary,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $penalty = VendorPenalty::with($this->relations())->find($id);

        if (! $penalty) {
            return $this->error('Penalty not found', null, 404);
        }

        return $this->success($this->present($penalty));
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $vendor = Vendor::find($id);

        if (! $vendor) {
            return $this->error('Vendor not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'reason' => ['required', Rule::in(VendorPenaltyRule::REASONS)],
            'amount' => 'required|numeric|min:1|max:100000',
            'description' => 'required|string|min:3|max:1000',
            'order_id' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();

        try {
            $penalty = $this->penalties->chargeManually(
                $vendor,
                $data['reason'],
                Money::fromMajor($data['amount']),
                trim($data['description']),
                isset($data['order_id']) ? (int) $data['order_id'] : null,
                $request->user(),
            );
        } catch (\RuntimeException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }

        return $this->success($this->present($penalty->load($this->relations())), 'Penalty charged', 201);
    }

    public function waive(Request $request, int $id): JsonResponse
    {
        $penalty = VendorPenalty::find($id);

        if (! $penalty) {
            return $this->error('Penalty not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|min:3|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $penalty = $this->penalties->waive($penalty, $request->user(), trim($validator->validated()['reason']));
        } catch (\RuntimeException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }

        return $this->success($this->present($penalty->load($this->relations())), 'Penalty waived');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rulesPayload(): array
    {
        return $this->penalties->rules()->map(fn (VendorPenaltyRule $rule) => [
            'id' => $rule->id,
            'reason' => $rule->reason,
            'label' => VendorPenaltyRule::REASON_LABELS[$rule->reason] ?? $rule->reason,
            'is_enabled' => $rule->is_enabled,
            'charge_type' => $rule->charge_type,
            'amount' => (string) $rule->amount,
            'min_amount' => $rule->min_amount !== null ? (string) $rule->min_amount : null,
            'max_amount' => $rule->max_amount !== null ? (string) $rule->max_amount : null,
            'free_per_month' => $rule->free_per_month,
            'applies_to' => $rule->applies_to,
            'text' => $this->penalties->describeRule($rule),
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<VendorPenalty>
     */
    private function filtered(array $filters): Builder
    {
        return VendorPenalty::query()
            // A vendor's zone is its `vendors.zone_id` (the zone its outlets are served from).
            ->when($filters['zone_id'] ?? null, fn ($q, $v) => $q->whereHas('vendor', fn ($vendor) => $vendor->where('zone_id', $v)))
            ->when($filters['vendor_id'] ?? null, fn ($q, $v) => $q->where('vendor_id', $v))
            ->when($filters['order_id'] ?? null, fn ($q, $v) => $q->where('order_id', $v))
            ->when($filters['reason'] ?? null, fn ($q, $v) => $q->where('reason', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v)->endOfDay()));
    }

    /**
     * @return array<string, \Closure|string>
     */
    private function relations(): array
    {
        return [
            'vendor:id,business_name,vendor_type',
            'order:id,order_number,status,total_amount',
            'creator:id,name',
            'waiver:id,name',
            'settlement:id,settlement_number,status',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(VendorPenalty $penalty): array
    {
        return $penalty->toArray() + [
            'reason_label' => VendorPenaltyRule::REASON_LABELS[$penalty->reason] ?? $penalty->reason,
            'recovered_amount' => $this->penalties->recoveredAmount($penalty)->major(),
            'outstanding_amount' => $this->penalties->outstandingAmount($penalty)->major(),
        ];
    }
}
