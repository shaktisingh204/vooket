<?php

namespace App\Services\Delivery;

use App\Models\Restaurant;
use App\Models\Zone;
use App\Models\ZoneDeliveryConfig;
use App\Services\Maps\ZoneClosureService;
use App\Services\Maps\ZoneService;
use App\Services\Maps\ZoneTimeBandService;
use App\Services\Pricing\DeliveryDistanceRuleService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Food discovery serviceability.
 *
 * Resolves the customer's active Food zone with the shared {@see ZoneService}
 * (polygon preferred, radius fallback, highest priority wins) and narrows a
 * restaurant query to the outlets that can actually deliver to that location:
 *
 *  - the restaurant must lie within the resolved zone's food search radius
 *    (`food_partner_search_radius_km`, falling back to the zone radius); and
 *  - the restaurant must belong to the resolved zone (its vendor's `zone_id`),
 *    unless that zone allows cross-zone food delivery.
 *
 * A restaurant whose vendor has no zone is only listed when cross-zone food
 * delivery is enabled, so an unzoned outlet can never leak into every zone's
 * listing. When the location cannot be resolved to an eligible zone the query
 * matches nothing — the backend never falls back to "all restaurants".
 */
class FoodServiceabilityService
{
    public const REASON_LOCATION_REQUIRED = 'LOCATION_REQUIRED';

    /**
     * Haversine great-circle distance in kilometres, computed in SQL against
     * the `restaurants` table so the radius filter never loads rows it drops.
     *
     * The radius parameter is compared as `? + 0` rather than a bare `?`: PDO
     * can hand the bound radius to SQLite as a TEXT value, and SQLite sorts any
     * TEXT after every REAL, which would make the radius check silently pass
     * for every row. `+ 0` forces a numeric comparison on both SQLite and
     * MySQL without changing the result.
     */
    private const HAVERSINE_KM_SQL = '(6371 * 2 * ASIN(SQRT(POWER(SIN(RADIANS(restaurants.latitude - ?) / 2), 2) + COS(RADIANS(?)) * COS(RADIANS(restaurants.latitude)) * POWER(SIN(RADIANS(restaurants.longitude - ?) / 2), 2))))';

    public function __construct(
        private ZoneService $zones,
        private DeliveryDistanceRuleService $distanceRules,
        private ZoneTimeBandService $timeBands,
    ) {}

    /**
     * Resolve the serviceability of a customer coordinate for Food.
     *
     * @return array<string, mixed> `serviceable` plus the resolved zone details,
     *                              or `serviceable = false` with a `reason`.
     */
    public function resolve(?float $latitude, ?float $longitude): array
    {
        if ($latitude === null || $longitude === null) {
            return $this->unavailable(self::REASON_LOCATION_REQUIRED);
        }

        $check = $this->zones->isServiceable($latitude, $longitude, ZoneService::SERVICE_FOOD);

        if (! $check['serviceable']) {
            return $this->unavailable(
                $check['reason'] ?? ZoneService::REASON_OUTSIDE_SERVICE_AREA,
                $check['closure'] ?? null,
                ($check['reason'] ?? null) === ZoneService::REASON_TEMPORARILY_CLOSED ? $check['model'] : null,
            );
        }

        $zone = $check['model'];

        if ($zone === null) {
            return $this->unavailable(ZoneService::REASON_OUTSIDE_SERVICE_AREA);
        }

        return [
            'serviceable' => true,
            'reason' => null,
            'zone' => $zone,
            'zone_id' => $zone->id,
            'zone_name' => $zone->name,
            'service' => ZoneService::SERVICE_FOOD,
            'search_radius_km' => $this->deliverableRadiusKm($zone),
            'allows_cross_zone_food_delivery' => (bool) $zone->allow_cross_zone_food_delivery,
            // Cross-zone outlets whose own zone has this service paused must
            // not be offered either.
            'paused_zone_ids' => $zone->allow_cross_zone_food_delivery
                ? app(ZoneClosureService::class)->closedZoneIds(ZoneService::SERVICE_FOOD)
                : [],
            'time_band' => $this->timeBands->payload($zone, ZoneService::SERVICE_FOOD),
            'closure' => null,
            'latitude' => $latitude,
            'longitude' => $longitude,
        ];
    }

    /**
     * Convenience wrapper that reads the coordinate pair off a request.
     *
     * @return array<string, mixed>
     */
    public function resolveFromRequest(Request $request): array
    {
        return $this->resolve(
            $this->coordinate($request->input('latitude')),
            $this->coordinate($request->input('longitude')),
        );
    }

    /**
     * Public, client-facing serviceability envelope (never exposes internals).
     *
     * @param  array<string, mixed>  $resolved
     * @return array<string, mixed>
     */
    public function payload(array $resolved): array
    {
        return [
            'is_serviceable' => (bool) ($resolved['serviceable'] ?? false),
            'reason' => $resolved['reason'] ?? null,
            'service' => ZoneService::SERVICE_FOOD,
            'zone_id' => $resolved['zone_id'] ?? null,
            'zone_name' => $resolved['zone_name'] ?? null,
            'search_radius_km' => $resolved['search_radius_km'] ?? null,
            'allows_cross_zone_food_delivery' => (bool) ($resolved['allows_cross_zone_food_delivery'] ?? false),
            'closure' => $resolved['closure'] ?? null,
            'time_band' => $resolved['time_band'] ?? null,
            'zone_version' => $this->zones->configurationVersion(),
        ];
    }

    /**
     * Apply the resolved zone rules to a restaurant query. An unresolvable
     * location collapses the query to an empty result set on purpose.
     *
     * @param  array<string, mixed>  $resolved
     */
    public function constrain(Builder $query, array $resolved): Builder
    {
        if (! ($resolved['serviceable'] ?? false)) {
            return $query->whereRaw('1 = 0');
        }

        $query->whereNotNull('restaurants.latitude')->whereNotNull('restaurants.longitude');

        $radius = $resolved['search_radius_km'] ?? null;

        if ($radius !== null) {
            $query->whereRaw(self::HAVERSINE_KM_SQL.' <= (? + 0)', [
                $resolved['latitude'],
                $resolved['latitude'],
                $resolved['longitude'],
                $radius,
            ]);
        }

        if (! ($resolved['allows_cross_zone_food_delivery'] ?? false)) {
            $query->whereHas('vendor', fn ($vendor) => $vendor->where('zone_id', $resolved['zone_id']));
        } elseif (($resolved['paused_zone_ids'] ?? []) !== []) {
            $query->whereHas('vendor', fn ($vendor) => $vendor->where(function ($zone) use ($resolved) {
                $zone->whereNull('zone_id')->orWhereNotIn('zone_id', $resolved['paused_zone_ids']);
            }));
        }

        return $query;
    }

    /**
     * Whether one restaurant (already loaded) is serviceable for the resolved
     * location. Mirrors {@see constrain()} for search results that come from a
     * provider instead of an Eloquent query.
     *
     * @param  array<string, mixed>  $resolved
     */
    public function restaurantIsServiceable(Restaurant $restaurant, array $resolved): bool
    {
        if (! ($resolved['serviceable'] ?? false)) {
            return false;
        }

        $latitude = $restaurant->latitude;
        $longitude = $restaurant->longitude;

        if ($latitude === null || $longitude === null) {
            return false;
        }

        $radius = $resolved['search_radius_km'] ?? null;

        if ($radius !== null && $this->zones->distanceKm(
            $resolved['latitude'],
            $resolved['longitude'],
            (float) $latitude,
            (float) $longitude,
        ) > $radius) {
            return false;
        }

        if (! ($resolved['allows_cross_zone_food_delivery'] ?? false)) {
            return (int) $restaurant->vendor?->zone_id === (int) $resolved['zone_id'];
        }

        $vendorZoneId = $restaurant->vendor?->zone_id;

        return $vendorZoneId === null || ! in_array((int) $vendorZoneId, $resolved['paused_zone_ids'] ?? [], true);
    }

    /**
     * The zone's search radius, capped by the maximum delivery distance
     * (delivery distance rules) and then by any active time band, so an
     * outlet that could never deliver to the customer is not listed and a
     * late-evening shrinking band drops out-of-range outlets from the
     * discovery list immediately.
     */
    private function deliverableRadiusKm(Zone $zone): ?float
    {
        $radius = $zone->searchRadiusKm(ZoneService::SERVICE_FOOD);
        $maxDistance = $this->distanceRules->resolve(
            $zone,
            ZoneDeliveryConfig::MODULE_FOOD,
            ZoneDeliveryConfig::MODE_STANDARD
        )['max_delivery_distance_km'];

        $baseline = $maxDistance === null
            ? $radius
            : ($radius === null ? $maxDistance : min($radius, $maxDistance));

        return $this->timeBands->effectiveRadiusKm($zone, ZoneService::SERVICE_FOOD, $baseline);
    }

    /**
     * @param  array<string, mixed>|null  $closure
     * @return array<string, mixed>
     */
    private function unavailable(string $reason, ?array $closure = null, ?Zone $zone = null): array
    {
        return [
            'serviceable' => false,
            'reason' => $reason,
            'zone' => null,
            'zone_id' => $zone?->id,
            'zone_name' => $zone?->name,
            'closure' => $closure,
            'paused_zone_ids' => [],
            'service' => ZoneService::SERVICE_FOOD,
            'search_radius_km' => null,
            'allows_cross_zone_food_delivery' => false,
            'latitude' => null,
            'longitude' => null,
        ];
    }

    private function coordinate(mixed $value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }
}
