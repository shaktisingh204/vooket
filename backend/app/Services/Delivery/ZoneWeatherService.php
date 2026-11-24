<?php

namespace App\Services\Delivery;

use App\Models\DeliveryFeeRule;
use App\Models\User;
use App\Models\Zone;
use App\Services\Maps\ZoneService;

/**
 * Per-zone weather mode.
 *
 * Admin switches a zone between Normal, Rain, Heavy rain and Extreme heat
 * (manual only — there is no weather integration). While a zone is in a
 * weather mode:
 *
 *  - the customer home shows a weather banner for addresses in the zone;
 *  - browsing delivery ETAs add the zone's configured buffer; and
 *  - the active DeliveryFeeRule `weather_surcharge` for the service is added
 *    to Food and Grocery bills as a separate "Weather surcharge" line. A
 *    zone-specific rule wins over the global (zone-less) rule.
 *
 * The surcharge is resolved here only, so the cart quote and the order are
 * always priced by the same rule.
 */
class ZoneWeatherService
{
    public const MODE_NORMAL = 'normal';

    public const MODE_RAIN = 'rain';

    public const MODE_HEAVY_RAIN = 'heavy_rain';

    public const MODE_EXTREME_HEAT = 'extreme_heat';

    public const MODES = [
        self::MODE_NORMAL,
        self::MODE_RAIN,
        self::MODE_HEAVY_RAIN,
        self::MODE_EXTREME_HEAT,
    ];

    /** Longest ETA buffer an admin can configure, in minutes. */
    public const MAX_ETA_BUFFER_MINUTES = 120;

    private const LABELS = [
        self::MODE_NORMAL => 'Normal',
        self::MODE_RAIN => 'Rain',
        self::MODE_HEAVY_RAIN => 'Heavy rain',
        self::MODE_EXTREME_HEAT => 'Extreme heat',
    ];

    private const MESSAGES = [
        self::MODE_RAIN => "It's raining in your area — deliveries may take longer.",
        self::MODE_HEAVY_RAIN => 'Heavy rain in your area — deliveries may take longer than usual.',
        self::MODE_EXTREME_HEAT => 'Extreme heat in your area — deliveries may take a little longer.',
    ];

    public function __construct(private ZoneService $zones) {}

    public function label(string $mode): string
    {
        return self::LABELS[$mode] ?? self::LABELS[self::MODE_NORMAL];
    }

    public function isActive(?Zone $zone): bool
    {
        return $zone !== null && $this->modeOf($zone) !== self::MODE_NORMAL;
    }

    public function modeOf(Zone $zone): string
    {
        $mode = (string) ($zone->weather_mode ?? self::MODE_NORMAL);

        return in_array($mode, self::MODES, true) ? $mode : self::MODE_NORMAL;
    }

    /**
     * Minutes added to browsing ETAs while the zone is in a weather mode.
     */
    public function etaBufferMinutes(?Zone $zone): int
    {
        if (! $this->isActive($zone)) {
            return 0;
        }

        return max(0, min(self::MAX_ETA_BUFFER_MINUTES, (int) $zone->weather_eta_buffer_minutes));
    }

    /**
     * ETA buffer for a customer coordinate (the zone holding it).
     *
     * @param  array{latitude: float|int|string|null, longitude: float|int|string|null}|null  $destination
     */
    public function etaBufferAt(?array $destination): int
    {
        if ($destination === null || ! is_numeric($destination['latitude'] ?? null) || ! is_numeric($destination['longitude'] ?? null)) {
            return 0;
        }

        return $this->etaBufferMinutes($this->zoneAt((float) $destination['latitude'], (float) $destination['longitude']));
    }

    /**
     * Add the weather buffer to an estimated `delivery_eta` payload. Closed or
     * unavailable estimates carry no minutes and are returned unchanged.
     *
     * @param  array<string, mixed>  $eta
     * @return array<string, mixed>
     */
    public function applyEtaBuffer(array $eta, int $minutes): array
    {
        if ($minutes <= 0 || ! isset($eta['min_minutes']) || $eta['min_minutes'] === null) {
            return $eta;
        }

        $eta['min_minutes'] = (int) $eta['min_minutes'] + $minutes;
        $eta['max_minutes'] = isset($eta['max_minutes']) && $eta['max_minutes'] !== null ? (int) $eta['max_minutes'] + $minutes : null;
        $eta['weather_buffer_minutes'] = $minutes;

        return $eta;
    }

    /**
     * The weather surcharge for a Food or Grocery bill delivered into the zone.
     * Zero in normal mode, outside every zone, or without an active rule.
     */
    public function surcharge(string $service, ?Zone $zone): float
    {
        if (! $this->isActive($zone)) {
            return 0.0;
        }

        $rule = $this->surchargeRule($service, $zone);

        return $rule === null ? 0.0 : round(max(0.0, (float) $rule->weather_surcharge), 2);
    }

    /**
     * The active rule whose `weather_surcharge` applies: the zone's own rule
     * first, then the global (zone-less) rule for the service.
     */
    public function surchargeRule(string $service, Zone $zone): ?DeliveryFeeRule
    {
        $rules = DeliveryFeeRule::query()
            ->where('service', $service)
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('zone_id', (string) $zone->id)->orWhereNull('zone_id'))
            ->orderByDesc('id')
            ->get();

        return $rules->first(fn (DeliveryFeeRule $rule) => (string) $rule->zone_id === (string) $zone->id)
            ?? $rules->first(fn (DeliveryFeeRule $rule) => $rule->zone_id === null);
    }

    /**
     * Save the zone's own weather surcharge for a service. A zone-specific rule
     * is created on first use so the global rule is never changed from here.
     */
    public function setZoneSurcharge(Zone $zone, string $service, float $amount): DeliveryFeeRule
    {
        return DeliveryFeeRule::updateOrCreate(
            ['service' => $service, 'zone_id' => (string) $zone->id],
            [
                'name' => ucfirst($service).' weather surcharge — '.$zone->name,
                'weather_surcharge' => round(max(0.0, $amount), 2),
                'is_active' => true,
            ]
        );
    }

    /**
     * @param  array{weather_mode: string, weather_eta_buffer_minutes?: int|null, weather_message?: string|null}  $data
     */
    public function update(Zone $zone, array $data, ?User $actor = null): Zone
    {
        $zone->fill([
            'weather_mode' => $data['weather_mode'],
            'weather_eta_buffer_minutes' => (int) ($data['weather_eta_buffer_minutes'] ?? $zone->weather_eta_buffer_minutes ?? 0),
            'weather_message' => array_key_exists('weather_message', $data)
                ? (trim((string) $data['weather_message']) ?: null)
                : $zone->weather_message,
            'weather_updated_at' => now(),
            'weather_updated_by' => $actor?->id,
        ])->save();

        return $zone;
    }

    /**
     * The zone that holds a customer coordinate, regardless of service: the
     * Food zone first (the home the banner sits on), then Grocery, then any
     * active zone containing the point.
     */
    public function zoneAt(?float $latitude, ?float $longitude): ?Zone
    {
        if ($latitude === null || $longitude === null) {
            return null;
        }

        return $this->zones->resolve($latitude, $longitude, ZoneService::SERVICE_FOOD)
            ?? $this->zones->resolve($latitude, $longitude, ZoneService::SERVICE_GROCERY)
            ?? $this->zones->candidateZones($latitude, $longitude)->first();
    }

    /**
     * Customer-facing weather state for a zone (safe values only).
     *
     * @return array{mode: string, label: string, is_active: bool, message: string|null, eta_buffer_minutes: int, surcharge: array{food: float, grocery: float}, zone_id: int|null}
     */
    public function publicPayload(?Zone $zone): array
    {
        $mode = $zone === null ? self::MODE_NORMAL : $this->modeOf($zone);
        $active = $mode !== self::MODE_NORMAL;

        return [
            'mode' => $mode,
            'label' => $this->label($mode),
            'is_active' => $active,
            'message' => $active ? ($zone->weather_message ?: self::MESSAGES[$mode]) : null,
            'eta_buffer_minutes' => $this->etaBufferMinutes($zone),
            'surcharge' => [
                'food' => $this->surcharge('food', $zone),
                'grocery' => $this->surcharge('grocery', $zone),
            ],
            'zone_id' => $zone?->id,
        ];
    }

    /**
     * Admin view: the saved settings plus the zone's own and effective
     * surcharge for each service.
     *
     * @return array<string, mixed>
     */
    public function adminPayload(Zone $zone): array
    {
        $surcharges = [];

        foreach (['food', 'grocery'] as $service) {
            $rule = $this->surchargeRule($service, $zone);
            $surcharges[$service] = [
                'amount' => $rule === null ? 0.0 : round((float) $rule->weather_surcharge, 2),
                'source' => $rule === null ? 'none' : ($rule->zone_id === null ? 'global' : 'zone'),
            ];
        }

        return [
            'zone_id' => $zone->id,
            'weather_mode' => $this->modeOf($zone),
            'label' => $this->label($this->modeOf($zone)),
            'weather_eta_buffer_minutes' => (int) $zone->weather_eta_buffer_minutes,
            'weather_message' => $zone->weather_message,
            'default_message' => self::MESSAGES[$this->modeOf($zone)] ?? null,
            'weather_updated_at' => $zone->weather_updated_at?->toIso8601String(),
            'surcharge' => $surcharges,
            'modes' => collect(self::MODES)->map(fn (string $mode) => [
                'value' => $mode,
                'label' => $this->label($mode),
                'default_message' => self::MESSAGES[$mode] ?? null,
            ])->all(),
        ];
    }
}
