<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\FareRule;
use App\Models\VehicleType;
use App\Models\Zone;
use App\Services\AuditService;
use App\Services\FareCalculationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class FareRuleController extends BaseController
{
    public function __construct(
        private AuditService $audit,
        private FareCalculationService $fareCalculation,
    ) {}

    /**
     * Fare rules with their zone and the commission that actually applies.
     * Filters: zone_id ("global" for the all-zones rules, or a zone id),
     * vehicle_type_id and search (vehicle, city or zone name). Sorted global
     * first, then by zone name and vehicle type.
     */
    public function index(Request $request)
    {
        $query = FareRule::with('vehicleType');

        if ($search = $request->query('search')) {
            $zoneIds = Zone::query()->where('name', 'like', "%{$search}%")->pluck('id')->map(fn ($id) => (string) $id)->all();

            $query->where(function ($q) use ($search, $zoneIds) {
                $q->whereHas('vehicleType', fn ($vt) => $vt->where('name', 'like', "%{$search}%"))
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhereIn('zone_id', $zoneIds);
            });
        }

        if ($request->filled('vehicle_type_id')) {
            $query->where('vehicle_type_id', (int) $request->query('vehicle_type_id'));
        }

        $zoneFilter = $request->query('zone_id');

        if ($zoneFilter === 'global') {
            $query->where(fn ($q) => $q->whereNull('zone_id')->orWhere('zone_id', ''));
        } elseif (filled($zoneFilter)) {
            $zone = $this->fareCalculation->zoneForKey((string) $zoneFilter);

            if (! $zone) {
                return $this->error('Validation failed', ['zone_id' => ['The selected zone does not exist.']], 422);
            }

            $query->whereIn('zone_id', $this->fareCalculation->zoneKeys($zone));
        }

        $rules = $this->present($query->latest('id')->get())
            ->sortBy([
                fn (array $a, array $b) => ($a['is_global'] ? 0 : 1) <=> ($b['is_global'] ? 0 : 1),
                fn (array $a, array $b) => strcasecmp((string) $a['zone_name'], (string) $b['zone_name']),
                fn (array $a, array $b) => strcasecmp((string) ($a['vehicle_type']['name'] ?? ''), (string) ($b['vehicle_type']['name'] ?? '')),
                fn (array $a, array $b) => (int) $b['is_active'] <=> (int) $a['is_active'],
                fn (array $a, array $b) => $b['id'] <=> $a['id'],
            ])
            ->values();

        return $this->success($rules, '', 200, [
            'global_commission_percent' => $this->fareCalculation->globalRideCommissionPercent(),
            'commission_base' => FareCalculationService::COMMISSION_BASE,
        ]);
    }

    public function show(int $id)
    {
        $rule = FareRule::with('vehicleType')->find($id);

        if (! $rule) {
            return $this->error('Fare rule not found', null, 404);
        }

        return $this->success($this->presentOne($rule));
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), $this->rules(true));

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $this->normalizedData($validator->validated());

        if (($zoneError = $this->applyZone($data)) !== null) {
            return $zoneError;
        }

        $willBeActive = ! array_key_exists('is_active', $data) || $data['is_active'] === null || filter_var($data['is_active'], FILTER_VALIDATE_BOOL);

        if ($willBeActive && $this->activeConflictForId((int) $data['vehicle_type_id'], $data['zone_id'] ?? null)) {
            return $this->duplicateError();
        }

        $rule = FareRule::create($data);

        FareRule::flushCaches((int) $rule->vehicle_type_id, $rule->zone_id);
        $this->audit->created($rule, $rule->toArray());

        return $this->success($this->presentOne($rule->fresh('vehicleType')), 'Fare rule created', 201);
    }

    public function update(Request $request, int $id)
    {
        $rule = FareRule::find($id);

        if (! $rule) {
            return $this->error('Fare rule not found', null, 404);
        }

        $validator = Validator::make($request->all(), $this->rules());

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $this->normalizedData($validator->validated());

        if (($zoneError = $this->applyZone($data)) !== null) {
            return $zoneError;
        }

        $data['vehicle_type_id'] = (int) ($data['vehicle_type_id'] ?? $rule->vehicle_type_id);
        $zoneId = array_key_exists('zone_id', $data) ? $data['zone_id'] : $rule->zone_id;

        $turningActive = isset($data['is_active'])
            ? filter_var($data['is_active'], FILTER_VALIDATE_BOOL)
            : (bool) $rule->is_active;

        if ($turningActive && $this->activeConflictForId((int) $data['vehicle_type_id'], $zoneId, $rule->id)) {
            return $this->duplicateError();
        }

        $oldValues = $rule->getOriginal();
        $rule->update($data);

        FareRule::flushCaches((int) $rule->vehicle_type_id, $rule->zone_id);
        $this->audit->updated($rule, $oldValues, $rule->getChanges());

        return $this->success($this->presentOne($rule->fresh('vehicleType')), 'Fare rule updated');
    }

    public function toggle(Request $request, int $id)
    {
        $rule = FareRule::find($id);

        if (! $rule) {
            return $this->error('Fare rule not found', null, 404);
        }

        $next = ! $rule->is_active;

        if ($next && $this->activeConflictForId((int) $rule->vehicle_type_id, $rule->zone_id, $rule->id)) {
            return $this->duplicateError();
        }

        $oldActive = (bool) $rule->is_active;
        $rule->update(['is_active' => $next]);

        FareRule::flushCaches((int) $rule->vehicle_type_id, $rule->zone_id);
        $this->audit->log('fare_rule_toggled', FareRule::class, $rule->id, ['is_active' => $oldActive], ['is_active' => $next], 'Fare rule toggled');

        return $this->success($this->presentOne($rule->fresh('vehicleType')), 'Fare rule updated');
    }

    public function destroy(int $id)
    {
        $rule = FareRule::find($id);

        if (! $rule) {
            return $this->error('Fare rule not found', null, 404);
        }

        $this->audit->deleted($rule);
        $rule->delete();

        FareRule::flushCaches((int) $rule->vehicle_type_id, $rule->zone_id);

        return $this->success(null, 'Fare rule deleted');
    }

    /**
     * Set up a zone's pricing in one go: clone the active global rules (or
     * another zone's) into the zone, one rule per vehicle type. A vehicle
     * type that already has an active rule in the zone is skipped unless
     * `overwrite` is set, in which case that rule takes the source values.
     * `commission_percent` sets our commission for every copied rule (null:
     * fall back to the global ride commission); when it is not sent, a zone
     * source keeps its own commission and a global source copies none.
     */
    public function copyToZone(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'zone_id' => 'required',
            'source_zone_id' => 'nullable',
            'vehicle_type_ids' => 'nullable|array',
            'vehicle_type_ids.*' => 'integer|distinct|exists:vehicle_types,id',
            'overwrite' => 'nullable|boolean',
            'commission_percent' => 'nullable|numeric|min:0|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $zone = $this->zoneFromInput($request->input('zone_id'));

        if (! $zone) {
            return $this->error('Validation failed', ['zone_id' => ['The selected zone does not exist.']], 422);
        }

        $sourceZone = null;

        if (filled($request->input('source_zone_id')) && $request->input('source_zone_id') !== 'global') {
            $sourceZone = $this->zoneFromInput($request->input('source_zone_id'));

            if (! $sourceZone) {
                return $this->error('Validation failed', ['source_zone_id' => ['The selected source zone does not exist.']], 422);
            }

            if ($sourceZone->id === $zone->id) {
                return $this->error('Validation failed', ['source_zone_id' => ['Pick a different zone to copy from.']], 422);
            }
        }

        $vehicleTypeIds = collect($request->input('vehicle_type_ids') ?? [])->map(fn ($id) => (int) $id)->values();
        $overwrite = $request->boolean('overwrite');
        $commissionSent = $request->has('commission_percent');
        $commission = $request->input('commission_percent');

        $sources = FareRule::with('vehicleType')->where('is_active', true)
            ->when($sourceZone, fn ($q) => $q->whereIn('zone_id', $this->fareCalculation->zoneKeys($sourceZone)))
            ->when(! $sourceZone, fn ($q) => $q->where(fn ($g) => $g->whereNull('zone_id')->orWhere('zone_id', '')))
            ->when($vehicleTypeIds->isNotEmpty(), fn ($q) => $q->whereIn('vehicle_type_id', $vehicleTypeIds))
            ->orderByDesc('id')
            ->get()
            ->unique('vehicle_type_id');

        if ($sources->isEmpty()) {
            return $this->error('There are no active fare rules to copy from '.($sourceZone ? $sourceZone->name : 'the global rules').'.', null, 422);
        }

        $copiedFields = ['base_fare', 'per_km', 'per_minute', 'minimum_fare', 'booking_fee', 'platform_fee', 'tax_rate', 'surge_multiplier_max', 'waiting_charge_per_min', 'cancellation_fee', 'meta'];
        $created = [];
        $updated = [];
        $skipped = [];

        foreach ($vehicleTypeIds->diff($sources->pluck('vehicle_type_id')) as $missingId) {
            $skipped[] = ['vehicle_type_id' => $missingId, 'vehicle_type' => VehicleType::find($missingId)?->name, 'reason' => 'no_source_rule'];
        }

        DB::transaction(function () use ($sources, $zone, $sourceZone, $overwrite, $commissionSent, $commission, $copiedFields, &$created, &$updated, &$skipped) {
            foreach ($sources as $source) {
                $values = $source->only($copiedFields);
                $values['driver_earn_percentage'] = match (true) {
                    $commissionSent => $commission === null || $commission === '' ? null : round(100 - (float) $commission, 2),
                    $sourceZone !== null => $source->driver_earn_percentage,
                    default => null,
                };

                $existing = FareRule::query()->where('vehicle_type_id', $source->vehicle_type_id)->where('is_active', true)
                    ->whereIn('zone_id', $this->fareCalculation->zoneKeys($zone))
                    ->orderByDesc('id')->lockForUpdate()->first();

                if ($existing && ! $overwrite) {
                    $skipped[] = ['vehicle_type_id' => (int) $source->vehicle_type_id, 'vehicle_type' => $source->vehicleType?->name, 'reason' => 'already_exists', 'fare_rule_id' => (int) $existing->id];

                    continue;
                }

                if ($existing) {
                    $oldValues = $existing->getOriginal();
                    $existing->update([...$values, 'zone_id' => (string) $zone->id]);
                    $this->audit->updated($existing, $oldValues, $existing->getChanges());
                    $updated[] = (int) $existing->id;
                } else {
                    $rule = FareRule::create([
                        ...$values,
                        'vehicle_type_id' => $source->vehicle_type_id,
                        'zone_id' => (string) $zone->id,
                        'city' => $zone->city,
                        'is_active' => true,
                    ]);
                    $this->audit->created($rule, $rule->toArray());
                    $created[] = (int) $rule->id;
                }

                FareRule::flushCaches((int) $source->vehicle_type_id, (string) $zone->id);
            }
        });

        $this->audit->log('fare_rules_copied_to_zone', Zone::class, $zone->id, [], [
            'source_zone_id' => $sourceZone?->id,
            'created' => $created,
            'updated' => $updated,
            'skipped' => count($skipped),
        ], 'Fare rules copied to zone '.$zone->name);

        $rules = $this->present(FareRule::with('vehicleType')->whereIn('id', [...$created, ...$updated])->get());

        $message = sprintf('%d created, %d updated, %d skipped', count($created), count($updated), count($skipped));

        return $this->success([
            'zone' => ['id' => $zone->id, 'name' => $zone->name],
            'source' => $sourceZone ? ['id' => $sourceZone->id, 'name' => $sourceZone->name] : null,
            'created' => $rules->whereIn('id', $created)->values(),
            'updated' => $rules->whereIn('id', $updated)->values(),
            'skipped' => $skipped,
        ], $message, $created === [] ? 200 : 201);
    }

    /**
     * Server-side fare preview for the admin form. Uses the exact same
     * formula as the customer estimate flow so the admin never re-implements it.
     */
    public function preview(Request $request)
    {
        $validator = Validator::make($request->all(), array_merge($this->rules(true), [
            'distance_km' => 'required|numeric|min:0|max:500',
            'duration_min' => 'required|integer|min:1|max:1440',
        ]));

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $rule = $this->normalizedData($validator->validated());

        $result = $this->fareCalculation->calculate(
            $rule,
            (float) $request->distance_km,
            (int) $request->duration_min,
        );

        $vehicleType = $request->filled('vehicle_type_id')
            ? VehicleType::find((int) $request->vehicle_type_id)
            : null;

        return $this->success([
            'distance_km' => (float) $request->distance_km,
            'duration_min' => (int) $request->duration_min,
            'vehicle_type' => $vehicleType,
            'currency' => config('ride.currency', 'INR'),
            ...$result,
        ]);
    }

    protected function rules(bool $store = false): array
    {
        $requires = $store ? 'required' : 'sometimes';

        return [
            'vehicle_type_id' => "{$requires}|integer|exists:vehicle_types,id",
            'zone_id' => 'nullable',
            'city' => 'nullable|string|max:191',
            'base_fare' => "{$requires}|numeric|min:0",
            'per_km' => "{$requires}|numeric|min:0",
            'per_minute' => "{$requires}|numeric|min:0",
            'minimum_fare' => "{$requires}|numeric|min:0",
            'booking_fee' => 'nullable|numeric|min:0',
            'platform_fee' => 'nullable|numeric|min:0',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'surge_multiplier_max' => 'nullable|numeric|min:1',
            'waiting_charge_per_min' => 'nullable|numeric|min:0',
            'waiting_fee_per_minute' => 'nullable|numeric|min:0',
            'cancellation_fee' => 'nullable|numeric|min:0',
            'driver_earn_percentage' => 'nullable|numeric|min:0|max:100',
            'driver_commission_percent' => 'nullable|numeric|min:0|max:100',
            'commission_percent' => 'nullable|numeric|min:0|max:100',
            'is_active' => 'nullable|boolean',
            'meta' => 'nullable|array',
        ];
    }

    /**
     * Map the admin-facing field names onto the existing fare_rules schema.
     * "driver_commission_percent" is the platform commission (100 - driver share).
     */
    protected function normalizedData(array $data): array
    {
        if (array_key_exists('waiting_fee_per_minute', $data) && ! array_key_exists('waiting_charge_per_min', $data)) {
            $data['waiting_charge_per_min'] = $data['waiting_fee_per_minute'];
        }

        if (array_key_exists('commission_percent', $data) && ! array_key_exists('driver_commission_percent', $data)) {
            $data['driver_commission_percent'] = $data['commission_percent'];
        }

        // A blank / null commission clears the override so the global ride
        // commission setting applies again.
        if (array_key_exists('driver_commission_percent', $data) && ! array_key_exists('driver_earn_percentage', $data)) {
            $data['driver_earn_percentage'] = $data['driver_commission_percent'] === null || $data['driver_commission_percent'] === ''
                ? null
                : round(100 - (float) $data['driver_commission_percent'], 2);
        }

        unset($data['waiting_fee_per_minute'], $data['driver_commission_percent'], $data['commission_percent']);

        return $data;
    }

    /**
     * Whether another active rule already prices this vehicle type in the
     * same scope (the same zone, by id or legacy code, or the global scope).
     */
    protected function activeConflictForId(int $vehicleTypeId, ?string $zoneId, ?int $excludeId = null): bool
    {
        $query = FareRule::where('vehicle_type_id', $vehicleTypeId)->where('is_active', true);

        if (blank($zoneId)) {
            $query->where(fn ($q) => $q->whereNull('zone_id')->orWhere('zone_id', ''));
        } else {
            $zone = $this->fareCalculation->zoneForKey($zoneId);
            $query->whereIn('zone_id', $zone ? $this->fareCalculation->zoneKeys($zone) : [$zoneId]);
        }

        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }

        return $query->exists();
    }

    protected function duplicateError(): JsonResponse
    {
        return $this->error(
            'An active fare rule already exists for this vehicle type in this zone. Edit that rule or disable it first.',
            ['zone_id' => ['An active fare rule already exists for this vehicle type in this zone.']],
            422,
        );
    }

    /**
     * Normalise the submitted zone onto the stored zone id. Blank means the
     * global rule (all zones). An unknown zone is refused.
     *
     * @param  array<string, mixed>  $data
     */
    protected function applyZone(array &$data): ?JsonResponse
    {
        if (! array_key_exists('zone_id', $data)) {
            return null;
        }

        if (blank($data['zone_id']) || $data['zone_id'] === 'global') {
            $data['zone_id'] = null;

            return null;
        }

        $zone = $this->zoneFromInput($data['zone_id']);

        if (! $zone) {
            return $this->error('Validation failed', ['zone_id' => ['The selected zone does not exist.']], 422);
        }

        $data['zone_id'] = (string) $zone->id;

        if (blank($data['city'] ?? null) && filled($zone->city)) {
            $data['city'] = $zone->city;
        }

        return null;
    }

    protected function zoneFromInput(mixed $value): ?Zone
    {
        if (! is_scalar($value) || blank($value)) {
            return null;
        }

        return $this->fareCalculation->zoneForKey((string) $value);
    }

    /**
     * @return array<string, mixed>
     */
    protected function presentOne(FareRule $rule): array
    {
        return $this->present(collect([$rule]))->first();
    }

    /**
     * Each rule with its zone and the commission that applies to rides it
     * prices: its own zone commission, or the global ride commission.
     *
     * @param  Collection<int, FareRule>  $rules
     * @return Collection<int, array<string, mixed>>
     */
    protected function present(Collection $rules): Collection
    {
        $zones = Zone::query()->get(['id', 'name', 'code', 'city', 'is_active']);
        $byId = $zones->keyBy(fn (Zone $zone) => (string) $zone->id);
        $byCode = $zones->filter(fn (Zone $zone) => filled($zone->code))->keyBy(fn (Zone $zone) => mb_strtolower((string) $zone->code));
        $globalCommission = $this->fareCalculation->globalRideCommissionPercent();

        return $rules->map(function (FareRule $rule) use ($byId, $byCode, $globalCommission) {
            $isGlobal = $rule->isGlobal();
            $zone = $isGlobal ? null : ($byId[(string) $rule->zone_id] ?? $byCode[mb_strtolower((string) $rule->zone_id)] ?? null);
            $own = $rule->commission_percent;
            $effective = $own ?? $globalCommission;

            return [
                ...$rule->toArray(),
                'is_global' => $isGlobal,
                'zone' => $zone ? ['id' => $zone->id, 'name' => $zone->name, 'code' => $zone->code, 'is_active' => (bool) $zone->is_active] : null,
                'zone_name' => $isGlobal ? 'All zones (global)' : ($zone?->name ?? 'Unknown zone ('.$rule->zone_id.')'),
                'commission_source' => $own !== null ? 'zone_fare_rule' : 'app_settings',
                'effective_commission_percent' => $effective,
                'effective_driver_earn_percent' => round(100 - $effective, 2),
                'global_commission_percent' => $globalCommission,
            ];
        });
    }
}
