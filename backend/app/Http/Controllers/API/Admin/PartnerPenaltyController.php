<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\PartnerPenalty;
use App\Models\PartnerPenaltyReason;
use App\Services\AuditService;
use App\Services\PartnerPenaltyService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Delivery partner and rider penalties (admin).
 *
 * Permissions (EnsureAdminAccess, module `partner_penalties`): view to read,
 * create / update to manage reasons and the automatic switch, create to
 * charge a penalty, adjust to waive one. Every change is audited.
 */
class PartnerPenaltyController extends BaseController
{
    public function __construct(
        private PartnerPenaltyService $penalties,
        private AuditService $audit,
    ) {}

    // -----------------------------------------------------------------
    // Reasons and the automatic switch
    // -----------------------------------------------------------------

    public function reasons(): JsonResponse
    {
        return $this->success($this->reasonsPayload());
    }

    public function storeReason(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->reasonRules(true));
        $this->validateReasonBounds($validator, $request->all());

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $code = $this->uniqueCode($data['label']);

        $reason = PartnerPenaltyReason::create($this->reasonAttributes($data, null) + [
            'code' => $code,
            'is_system' => false,
            'auto_trigger' => null,
            'auto_apply' => false,
            'sort_order' => (int) ($data['sort_order'] ?? ((int) PartnerPenaltyReason::max('sort_order') + 10)),
            'updated_by' => $request->user()->id,
        ]);

        $this->audit->log(
            action: 'partner_penalty_reason.created',
            entityType: PartnerPenaltyReason::class,
            entityId: $reason->id,
            newValues: $reason->only(['code', 'label', 'applies_to', 'charge_type', 'amount', 'is_enabled']),
            description: "Partner penalty reason [{$reason->label}] added",
        );

        return $this->success($this->presentReason($reason), 'Penalty reason added', 201);
    }

    public function updateReason(Request $request, int $id): JsonResponse
    {
        $reason = PartnerPenaltyReason::find($id);

        if (! $reason) {
            return $this->error('Penalty reason not found', null, 404);
        }

        $validator = Validator::make($request->all(), $this->reasonRules(false));
        $this->validateReasonBounds($validator, $request->all() + ['charge_type' => $reason->charge_type, 'amount' => $reason->amount]);

        $validator->after(function ($validator) use ($request, $reason) {
            if ($request->boolean('auto_apply') && $reason->auto_trigger === null) {
                $validator->errors()->add('auto_apply', 'This reason has no automatic trigger; it can only be applied by an admin.');
            }
        });

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $before = $reason->only(['label', 'description', 'applies_to', 'charge_type', 'amount', 'min_amount', 'max_amount', 'is_enabled', 'requires_note', 'auto_apply', 'sort_order']);

        $reason->fill($this->reasonAttributes($validator->validated(), $reason) + ['updated_by' => $request->user()->id]);

        if ($reason->isDirty()) {
            $reason->save();

            $this->audit->log(
                action: 'partner_penalty_reason.updated',
                entityType: PartnerPenaltyReason::class,
                entityId: $reason->id,
                oldValues: $before,
                newValues: $reason->only(array_keys($before)),
                description: "Partner penalty reason [{$reason->label}] updated",
            );
        }

        return $this->success($this->presentReason($reason->fresh()), 'Penalty reason updated');
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['auto_penalties_enabled' => 'required|boolean']);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $this->penalties->setAutoPenaltiesEnabled($request->boolean('auto_penalties_enabled'), $request->user());

        return $this->success($this->reasonsPayload(), 'Penalty settings updated');
    }

    // -----------------------------------------------------------------
    // Penalties
    // -----------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'party_type' => ['nullable', Rule::in(PartnerPenalty::PARTY_TYPES)],
            'zone_id' => 'nullable|integer',
            'delivery_partner_id' => 'nullable|integer',
            'driver_id' => 'nullable|integer',
            'reason' => 'nullable|string|max:60',
            'status' => ['nullable', Rule::in(PartnerPenalty::STATUSES)],
            'source' => ['nullable', Rule::in([PartnerPenalty::SOURCE_AUTO, PartnerPenalty::SOURCE_ADMIN])],
            'order_id' => 'nullable|integer',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $filters = $validator->validated();
        $summary = $this->penalties->summarize($this->filtered(array_diff_key($filters, ['status' => true])));

        $page = $this->filtered($filters)
            ->with($this->relations())
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return $this->success(
            collect($page->items())->map(fn (PartnerPenalty $penalty) => $this->present($penalty))->values(),
            'Penalties retrieved',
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

    public function show(int $id): JsonResponse
    {
        $penalty = PartnerPenalty::with($this->relations())->find($id);

        if (! $penalty) {
            return $this->error('Penalty not found', null, 404);
        }

        return $this->success($this->present($penalty));
    }

    /**
     * Partners or riders for the penalty filters and the charge form,
     * narrowed by zone (current zone) and a name / phone search.
     */
    public function parties(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'party_type' => ['required', Rule::in(PartnerPenalty::PARTY_TYPES)],
            'zone_id' => 'nullable|integer',
            'search' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $filters = $validator->validated();
        $model = $filters['party_type'] === PartnerPenalty::PARTY_DRIVER ? Driver::class : DeliveryPartner::class;
        $search = trim((string) ($filters['search'] ?? ''));

        $rows = $model::query()
            ->with('user:id,name,phone')
            ->when($filters['zone_id'] ?? null, fn ($q, $zone) => $q->where('current_zone_id', $zone))
            ->when($search !== '', fn ($q) => $q->whereHas('user', fn ($user) => $user
                ->where('name', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")))
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->map(fn ($subject) => [
                'id' => $subject->id,
                'name' => $subject->user?->name,
                'phone' => $subject->user?->phone,
                'status' => $subject->status,
                'zone_id' => $subject->current_zone_id,
            ])
            ->values();

        return $this->success($rows);
    }

    public function storeForPartner(Request $request, int $id): JsonResponse
    {
        $partner = DeliveryPartner::find($id);

        if (! $partner) {
            return $this->error('Delivery partner not found', null, 404);
        }

        return $this->charge($request, PartnerPenalty::PARTY_DELIVERY_PARTNER, $partner);
    }

    public function storeForDriver(Request $request, int $id): JsonResponse
    {
        $driver = Driver::find($id);

        if (! $driver) {
            return $this->error('Rider not found', null, 404);
        }

        return $this->charge($request, PartnerPenalty::PARTY_DRIVER, $driver);
    }

    public function waive(Request $request, int $id): JsonResponse
    {
        $penalty = PartnerPenalty::find($id);

        if (! $penalty) {
            return $this->error('Penalty not found', null, 404);
        }

        $validator = Validator::make($request->all(), ['reason' => 'required|string|min:3|max:500']);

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

    private function charge(Request $request, string $partyType, DeliveryPartner|Driver $subject): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reason_id' => 'required|integer',
            'amount' => 'nullable|numeric|min:1|max:100000',
            'description' => 'nullable|string|max:1000',
            'order_id' => 'nullable|integer',
            'ride_id' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $reason = PartnerPenaltyReason::find($data['reason_id']);

        if (! $reason || ! $reason->is_enabled) {
            return $this->error('Validation failed', ['reason_id' => ['Choose an active penalty reason.']], 422);
        }

        try {
            $penalty = $this->penalties->chargeManually(
                $partyType,
                $subject,
                $reason,
                isset($data['amount']) ? Money::fromMajor($data['amount']) : null,
                trim((string) ($data['description'] ?? '')),
                isset($data['order_id']) ? (int) $data['order_id'] : null,
                isset($data['ride_id']) ? (int) $data['ride_id'] : null,
                $request->user(),
            );
        } catch (\RuntimeException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }

        return $this->success($this->present($penalty->load($this->relations())), 'Penalty applied', 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function reasonRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'label' => "{$required}|string|min:3|max:120",
            'description' => 'nullable|string|max:500',
            'applies_to' => [$required, Rule::in(PartnerPenaltyReason::APPLIES_TO)],
            'charge_type' => [$required, Rule::in(PartnerPenaltyReason::CHARGE_TYPES)],
            'amount' => "{$required}|numeric|min:0|max:100000",
            'min_amount' => 'nullable|numeric|min:0|max:100000',
            'max_amount' => 'nullable|numeric|min:0|max:100000',
            'is_enabled' => 'sometimes|boolean',
            'requires_note' => 'sometimes|boolean',
            'auto_apply' => 'sometimes|boolean',
            'sort_order' => 'nullable|integer|min:0|max:100000',
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function validateReasonBounds(\Illuminate\Validation\Validator $validator, array $input): void
    {
        $validator->after(function ($validator) use ($input) {
            if (($input['charge_type'] ?? null) === 'percent' && is_numeric($input['amount'] ?? null) && (float) $input['amount'] > 100) {
                $validator->errors()->add('amount', 'A percentage cannot be more than 100.');
            }

            $min = $input['min_amount'] ?? null;
            $max = $input['max_amount'] ?? null;

            if (is_numeric($min) && is_numeric($max) && (float) $max > 0 && (float) $min > (float) $max) {
                $validator->errors()->add('max_amount', 'The maximum must be at least the minimum.');
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function reasonAttributes(array $data, ?PartnerPenaltyReason $reason): array
    {
        $money = fn ($value) => $value !== null && $value !== '' ? Money::fromMajor($value)->major() : null;
        $attributes = [];

        foreach (['label', 'description', 'applies_to', 'charge_type'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
            }
        }

        if (array_key_exists('amount', $data)) {
            $attributes['amount'] = Money::fromMajor($data['amount'])->major();
        }

        foreach (['min_amount', 'max_amount'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $money($data[$field]);
            }
        }

        foreach (['is_enabled', 'requires_note', 'auto_apply'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = (bool) $data[$field];
            }
        }

        if (array_key_exists('sort_order', $data) && $data['sort_order'] !== null) {
            $attributes['sort_order'] = (int) $data['sort_order'];
        }

        if ($reason === null) {
            $attributes += ['is_enabled' => true, 'requires_note' => false];
        }

        return $attributes;
    }

    private function uniqueCode(string $label): string
    {
        $base = Str::limit(Str::snake(Str::ascii(trim($label))), 50, '') ?: 'reason';
        $code = $base;
        $suffix = 2;

        while (PartnerPenaltyReason::where('code', $code)->exists()) {
            $code = $base.'_'.$suffix++;
        }

        return $code;
    }

    /**
     * @return array{auto_penalties_enabled: bool, reasons: list<array<string, mixed>>}
     */
    private function reasonsPayload(): array
    {
        return [
            'auto_penalties_enabled' => $this->penalties->autoPenaltiesEnabled(),
            'reasons' => $this->penalties->reasons()->map(fn (PartnerPenaltyReason $reason) => $this->presentReason($reason))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentReason(PartnerPenaltyReason $reason): array
    {
        return [
            'id' => $reason->id,
            'code' => $reason->code,
            'label' => $reason->label,
            'description' => $reason->description,
            'applies_to' => $reason->applies_to,
            'charge_type' => $reason->charge_type,
            'amount' => (string) $reason->amount,
            'min_amount' => $reason->min_amount !== null ? (string) $reason->min_amount : null,
            'max_amount' => $reason->max_amount !== null ? (string) $reason->max_amount : null,
            'is_enabled' => $reason->is_enabled,
            'requires_note' => $reason->requires_note,
            'auto_trigger' => $reason->auto_trigger,
            'auto_apply' => $reason->auto_apply,
            'is_system' => $reason->is_system,
            'sort_order' => $reason->sort_order,
            'text' => $this->penalties->describeReason($reason),
            'updated_at' => $reason->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<PartnerPenalty>
     */
    private function filtered(array $filters): Builder
    {
        return PartnerPenalty::query()
            ->when($filters['party_type'] ?? null, fn ($q, $v) => $q->where('party_type', $v))
            ->when($filters['zone_id'] ?? null, fn ($q, $v) => $q->where('zone_id', $v))
            ->when($filters['delivery_partner_id'] ?? null, fn ($q, $v) => $q->where('delivery_partner_id', $v))
            ->when($filters['driver_id'] ?? null, fn ($q, $v) => $q->where('driver_id', $v))
            ->when($filters['reason'] ?? null, fn ($q, $v) => $q->where('reason_code', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
            ->when($filters['order_id'] ?? null, fn ($q, $v) => $q->where('order_id', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v)->endOfDay()));
    }

    /**
     * @return list<string>
     */
    private function relations(): array
    {
        return [
            'deliveryPartner:id,user_id',
            'deliveryPartner.user:id,name,phone',
            'driver:id,user_id',
            'driver.user:id,name,phone',
            'zone:id,name',
            'order:id,order_number,status',
            'ride:id,ride_number,status',
            'creator:id,name',
            'waiver:id,name',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PartnerPenalty $penalty): array
    {
        $subject = $penalty->party_type === PartnerPenalty::PARTY_DRIVER ? $penalty->driver : $penalty->deliveryPartner;

        return [
            'id' => $penalty->id,
            'penalty_number' => $penalty->penalty_number,
            'party_type' => $penalty->party_type,
            'party_id' => $this->penalties->subjectId($penalty),
            'party_name' => $subject?->user?->name,
            'party_phone' => $subject?->user?->phone,
            'zone_id' => $penalty->zone_id,
            'zone_name' => $penalty->zone?->name,
            'reason_id' => $penalty->reason_id,
            'reason' => $penalty->reason_code,
            'reason_label' => $penalty->reason_label,
            'description' => $penalty->description,
            'order_id' => $penalty->order_id,
            'order_number' => $penalty->order?->order_number,
            'ride_id' => $penalty->ride_id,
            'ride_number' => $penalty->ride?->ride_number,
            'amount' => (string) $penalty->amount,
            'base_amount' => $penalty->base_amount !== null ? (string) $penalty->base_amount : null,
            'status' => $penalty->status,
            'source' => $penalty->source,
            'trigger' => $penalty->trigger,
            'created_by_name' => $penalty->creator?->name,
            'waived_by_name' => $penalty->waiver?->name,
            'waived_reason' => $penalty->waived_reason,
            'waived_at' => $penalty->waived_at?->toIso8601String(),
            'recovered_amount' => $this->penalties->recoveredAmount($penalty)->major(),
            'outstanding_amount' => $this->penalties->outstandingAmount($penalty)->major(),
            'created_at' => $penalty->created_at?->toIso8601String(),
        ];
    }
}
