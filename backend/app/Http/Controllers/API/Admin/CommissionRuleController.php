<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\CommissionRule;
use App\Models\Vendor;
use App\Services\AuditService;
use App\Services\CommissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as ValidationValidator;

/**
 * Admin management of advanced vendor commission rules.
 *
 * {@see CommissionService::calculateForOrder()} picks the highest-priority
 * active rule for the order's service (optionally scoped to one vendor and
 * an effective date window) before the vendor's own rate and the platform
 * default. Only fields that resolver honours are accepted here, so a rule
 * the admin saves is always a rule that is applied.
 */
class CommissionRuleController extends BaseController
{
    public function __construct(private AuditService $auditService) {}

    public function index(Request $request): JsonResponse
    {
        $rules = CommissionRule::query()
            ->where('applicable_to', 'vendor')
            ->when($request->query('service'), fn ($q, $service) => $q->where('service', $service))
            ->when($request->query('vendor_id'), fn ($q, $vendorId) => $q->where('vendor_id', $vendorId))
            ->orderBy('service')
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->get();

        $vendors = Vendor::whereIn('id', $rules->pluck('vendor_id')->filter()->unique())
            ->get(['id', 'business_name', 'vendor_type'])
            ->keyBy('id');

        return $this->success($rules->map(fn (CommissionRule $rule) => $this->shape($rule, $vendors->get($rule->vendor_id)))->values());
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->rules(true));
        $this->afterValidation($validator);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $rule = CommissionRule::create($this->normalise($validator->validated()) + ['applicable_to' => 'vendor']);
        $this->auditService->created($rule, $rule->toArray());

        return $this->success($this->shape($rule->fresh(), $rule->vendor_id ? Vendor::find($rule->vendor_id) : null), 'Commission rule created', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $rule = CommissionRule::where('applicable_to', 'vendor')->find($id);

        if (! $rule) {
            return $this->error('Commission rule not found', null, 404);
        }

        $validator = Validator::make($request->all(), $this->rules(false));
        $this->afterValidation($validator, $rule);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $this->normalise($validator->validated(), $rule);
        $old = $rule->only(array_keys($data));
        $rule->update($data);
        $this->auditService->updated($rule, $old, $data);

        $rule->refresh();

        return $this->success($this->shape($rule, $rule->vendor_id ? Vendor::find($rule->vendor_id) : null), 'Commission rule updated');
    }

    public function destroy(int $id): JsonResponse
    {
        $rule = CommissionRule::where('applicable_to', 'vendor')->find($id);

        if (! $rule) {
            return $this->error('Commission rule not found', null, 404);
        }

        $this->auditService->deleted($rule);
        $rule->delete();

        return $this->success(null, 'Commission rule deleted');
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => "{$required}|string|max:255",
            'service' => "{$required}|in:food,grocery",
            'type' => "{$required}|in:percentage,fixed",
            'percentage_rate' => 'nullable|numeric|min:0|max:100',
            'fixed_amount' => 'nullable|numeric|min:0|max:1000000',
            'min_amount' => 'sometimes|nullable|numeric|min:0|max:10000000',
            'max_amount' => 'sometimes|nullable|numeric|min:0|max:10000000',
            'vendor_id' => 'sometimes|nullable|integer|exists:vendors,id',
            'effective_from' => 'sometimes|nullable|date',
            'effective_to' => 'sometimes|nullable|date',
            'priority' => 'sometimes|integer|min:-1000|max:1000',
            'is_active' => 'sometimes|boolean',
        ];
    }

    /**
     * Cross-field checks against the rule as it will be saved.
     */
    private function afterValidation(ValidationValidator $validator, ?CommissionRule $rule = null): void
    {
        $validator->after(function (ValidationValidator $validator) use ($rule) {
            $data = $validator->getData();
            $pick = fn (string $key) => array_key_exists($key, $data) ? $data[$key] : $rule?->{$key};

            $type = $pick('type');
            $service = $pick('service');

            if ($type === 'percentage' && ! is_numeric($pick('percentage_rate'))) {
                $validator->errors()->add('percentage_rate', 'A percentage rule needs a rate.');
            }

            if ($type === 'fixed' && ! is_numeric($pick('fixed_amount'))) {
                $validator->errors()->add('fixed_amount', 'A fixed rule needs an amount.');
            }

            $from = $pick('effective_from');
            $to = $pick('effective_to');
            if ($from && $to && strtotime((string) $to) < strtotime((string) $from)) {
                $validator->errors()->add('effective_to', 'The end date must be on or after the start date.');
            }

            $vendorId = $pick('vendor_id');
            if ($vendorId && in_array($service, ['food', 'grocery'], true)) {
                $vendorType = Vendor::whereKey($vendorId)->value('vendor_type');
                $expected = $service === 'food' ? 'restaurant' : 'grocery';

                if ($vendorType !== null && $vendorType !== $expected) {
                    $validator->errors()->add('vendor_id', "This vendor does not sell {$service} orders.");
                }
            }
        });
    }

    /**
     * Clear the amount field the chosen type does not use so a stale value
     * can never be read back as part of the rule.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalise(array $data, ?CommissionRule $rule = null): array
    {
        $type = $data['type'] ?? $rule?->type;

        if ($type === 'fixed') {
            $data['percentage_rate'] = null;
            $data['min_amount'] = null;
            $data['max_amount'] = null;
        } elseif ($type === 'percentage') {
            $data['fixed_amount'] = null;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(CommissionRule $rule, ?Vendor $vendor): array
    {
        $today = today();
        $live = $rule->is_active
            && ($rule->effective_from === null || $rule->effective_from->lte($today))
            && ($rule->effective_to === null || $rule->effective_to->gte($today));

        return [
            'id' => $rule->id,
            'name' => $rule->name,
            'service' => $rule->service,
            'type' => $rule->type,
            'percentage_rate' => $rule->percentage_rate !== null ? (string) $rule->percentage_rate : null,
            'fixed_amount' => $rule->fixed_amount !== null ? (string) $rule->fixed_amount : null,
            'min_amount' => $rule->min_amount !== null ? (string) $rule->min_amount : null,
            'max_amount' => $rule->max_amount !== null ? (string) $rule->max_amount : null,
            'vendor_id' => $rule->vendor_id,
            'vendor' => $vendor ? ['id' => $vendor->id, 'business_name' => $vendor->business_name, 'vendor_type' => $vendor->vendor_type] : null,
            'effective_from' => $rule->effective_from?->toDateString(),
            'effective_to' => $rule->effective_to?->toDateString(),
            'priority' => (int) $rule->priority,
            'is_active' => (bool) $rule->is_active,
            'is_live' => $live,
            'created_at' => $rule->created_at?->toIso8601String(),
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ];
    }
}
