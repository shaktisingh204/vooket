<?php

namespace App\Services\Pricing;

use App\Exceptions\DeliveryConfigurationException;
use App\Models\AppSetting;
use App\Models\Zone;
use App\Models\ZoneDeliveryConfig;
use App\Support\Money;

/**
 * Delivery distance rules: maximum delivery distance, extra per-km charge
 * beyond a base distance, and the cash on delivery radius.
 *
 * Each rule is resolved per zone from the existing `zone_delivery_configs`
 * row for the module/mode:
 *  - a rule listed in the row's `distance_rules_off` is OFF in that zone,
 *    whatever the global default says;
 *  - otherwise a value on the row overrides the global default;
 *  - a NULL column (or no row at all) inherits the global default from
 *    `app_settings` (group `delivery_distance_rules`).
 * A blank global value disables that rule everywhere it is inherited.
 */
class DeliveryDistanceRuleService
{
    public const MAX_DISTANCE_KEY = 'delivery_max_distance_km';

    public const EXTRA_AFTER_KEY = 'delivery_extra_distance_after_km';

    public const EXTRA_FEE_KEY = 'delivery_extra_distance_fee_per_km';

    public const COD_MAX_DISTANCE_KEY = 'delivery_cod_max_distance_km';

    public const RULE_MAX_DISTANCE = 'max_delivery_distance';

    public const RULE_EXTRA_CHARGE = 'extra_distance_charge';

    public const RULE_COD_RADIUS = 'cod_radius';

    /**
     * Rule => the fields it switches off when turned off for a zone.
     *
     * @var array<string, list<string>>
     */
    public const RULE_FIELDS = [
        self::RULE_MAX_DISTANCE => ['max_delivery_distance_km'],
        self::RULE_EXTRA_CHARGE => ['extra_distance_after_km', 'extra_distance_fee_per_km'],
        self::RULE_COD_RADIUS => ['cod_max_distance_km'],
    ];

    /**
     * Rule field => global setting key.
     *
     * @var array<string, string>
     */
    public const GLOBAL_KEYS = [
        'max_delivery_distance_km' => self::MAX_DISTANCE_KEY,
        'extra_distance_after_km' => self::EXTRA_AFTER_KEY,
        'extra_distance_fee_per_km' => self::EXTRA_FEE_KEY,
        'cod_max_distance_km' => self::COD_MAX_DISTANCE_KEY,
    ];

    /**
     * Global defaults. A blank value means the rule is off.
     *
     * @return array{max_delivery_distance_km: float|null, extra_distance_after_km: float|null, extra_distance_fee_per_km: float|null, cod_max_distance_km: float|null}
     */
    public function globalDefaults(): array
    {
        $values = AppSetting::query()->whereIn('key', array_values(self::GLOBAL_KEYS))->pluck('value', 'key');

        $rules = [];

        foreach (self::GLOBAL_KEYS as $field => $key) {
            $rules[$field] = $this->number($values[$key] ?? null);
        }

        /** @var array{max_delivery_distance_km: float|null, extra_distance_after_km: float|null, extra_distance_fee_per_km: float|null, cod_max_distance_km: float|null} $rules */
        return $rules;
    }

    /**
     * Effective rules for one zone + module + mode, with the source of each
     * value (`zone` override or `global` default).
     *
     * @return array{max_delivery_distance_km: float|null, extra_distance_after_km: float|null, extra_distance_fee_per_km: float|null, cod_max_distance_km: float|null, sources: array<string, string>}
     */
    public function resolve(?Zone $zone, string $module, string $deliveryMode): array
    {
        $config = $zone === null
            ? null
            : ZoneDeliveryConfig::query()
                ->where('zone_id', $zone->id)
                ->where('module', $module)
                ->where('delivery_mode', $deliveryMode)
                ->first();

        $defaults = $this->globalDefaults();
        $offFields = $this->offFields($config?->distance_rules_off);
        $rules = [];
        $sources = [];

        foreach (array_keys(self::GLOBAL_KEYS) as $field) {
            if (in_array($field, $offFields, true)) {
                $rules[$field] = null;
                $sources[$field] = ZoneDeliveryConfigService::SOURCE_ZONE;

                continue;
            }

            $override = $config === null ? null : $this->number($config->{$field});
            $rules[$field] = $override ?? $defaults[$field];
            $sources[$field] = $override === null ? ZoneDeliveryConfigService::SOURCE_GLOBAL : ZoneDeliveryConfigService::SOURCE_ZONE;
        }

        $rules['sources'] = $sources;

        /** @var array{max_delivery_distance_km: float|null, extra_distance_after_km: float|null, extra_distance_fee_per_km: float|null, cod_max_distance_km: float|null, sources: array<string, string>} $rules */
        return $rules;
    }

    /**
     * Rules for a cart/order: Food uses its standard row, Grocery its
     * instant or scheduled row.
     *
     * @return array{max_delivery_distance_km: float|null, extra_distance_after_km: float|null, extra_distance_fee_per_km: float|null, cod_max_distance_km: float|null, sources: array<string, string>}
     */
    public function forService(?Zone $zone, string $service, ?string $groceryMode = null): array
    {
        if ($service === ZoneDeliveryConfig::MODULE_GROCERY) {
            return $this->resolve(
                $zone,
                ZoneDeliveryConfig::MODULE_GROCERY,
                $groceryMode === ZoneDeliveryConfig::MODE_SCHEDULED ? ZoneDeliveryConfig::MODE_SCHEDULED : ZoneDeliveryConfig::MODE_INSTANT
            );
        }

        return $this->resolve($zone, ZoneDeliveryConfig::MODULE_FOOD, ZoneDeliveryConfig::MODE_STANDARD);
    }

    /**
     * Whether the distance is within the maximum delivery distance. An
     * unknown distance or a disabled rule never blocks delivery.
     *
     * @param  array<string, mixed>  $rules
     */
    public function isDeliverable(array $rules, ?float $distanceKm): bool
    {
        $max = $rules['max_delivery_distance_km'] ?? null;

        return $max === null || $distanceKm === null || $distanceKm <= $max;
    }

    /**
     * Whether cash on delivery is allowed at this distance.
     *
     * @param  array<string, mixed>  $rules
     */
    public function codAllowed(array $rules, ?float $distanceKm): bool
    {
        $max = $rules['cod_max_distance_km'] ?? null;

        return $max === null || $distanceKm === null || $distanceKm <= $max;
    }

    /**
     * Kilometres beyond the base distance (0 when within it or unknown).
     *
     * @param  array<string, mixed>  $rules
     */
    public function extraDistanceKm(array $rules, ?float $distanceKm): float
    {
        $after = $rules['extra_distance_after_km'] ?? null;

        if ($after === null || $distanceKm === null || $distanceKm <= $after) {
            return 0.0;
        }

        return round($distanceKm - $after, 2);
    }

    /**
     * Extra customer charge for the distance beyond the base distance, in
     * whole rupees like every other customer bill line.
     *
     * @param  array<string, mixed>  $rules
     */
    public function extraDistanceFee(array $rules, ?float $distanceKm): float
    {
        $perKm = (float) ($rules['extra_distance_fee_per_km'] ?? 0);
        $extraKm = $this->extraDistanceKm($rules, $distanceKm);

        if ($perKm <= 0 || $extraKm <= 0) {
            return 0.0;
        }

        $paise = PlatformMarkupService::roundToRupeePaise(
            (int) round($extraKm * Money::fromMajor($perKm)->paise())
        );

        return $paise / 100;
    }

    /**
     * @param  array<string, mixed>  $rules
     *
     * @throws DeliveryConfigurationException
     */
    public function assertDeliverable(array $rules, ?float $distanceKm): void
    {
        if (! $this->isDeliverable($rules, $distanceKm)) {
            throw DeliveryConfigurationException::beyondMaxDistance((float) $rules['max_delivery_distance_km']);
        }
    }

    /**
     * @param  array<string, mixed>  $rules
     *
     * @throws DeliveryConfigurationException
     */
    public function assertCodAllowed(array $rules, ?float $distanceKm): void
    {
        if (! $this->codAllowed($rules, $distanceKm)) {
            throw DeliveryConfigurationException::codNotAllowed((float) $rules['cod_max_distance_km']);
        }
    }

    public static function formatKm(float $km): string
    {
        return rtrim(rtrim(number_format($km, 2, '.', ''), '0'), '.');
    }

    /**
     * Known rule names from a stored `distance_rules_off` value, in a stable
     * order. Anything unknown is dropped.
     *
     * @return list<string>
     */
    public static function normalizeOffRules(mixed $rules): array
    {
        $rules = is_array($rules) ? array_map('strval', $rules) : [];

        return array_values(array_filter(
            array_keys(self::RULE_FIELDS),
            fn (string $rule): bool => in_array($rule, $rules, true)
        ));
    }

    /**
     * @return list<string>
     */
    private function offFields(mixed $rules): array
    {
        $fields = [];

        foreach (self::normalizeOffRules($rules) as $rule) {
            array_push($fields, ...self::RULE_FIELDS[$rule]);
        }

        return $fields;
    }

    private function number(mixed $value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return round((float) $value, 2);
    }
}
