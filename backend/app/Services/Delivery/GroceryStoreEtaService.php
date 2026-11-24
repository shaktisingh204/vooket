<?php

namespace App\Services\Delivery;

use App\Models\DeliveryPartner;
use App\Models\Store;
use Illuminate\Support\Collection;

/**
 * Estimated delivery time (ETA) for a grocery store to a customer location,
 * computed on the server from the store's coordinates and the routed
 * store → customer leg, with the same payload shape as the food estimate
 * ({@see FoodRestaurantEtaService}) so clients render both the same way:
 *
 *     ETA = max(packing_minutes, rider_arrival_minutes)   // they overlap
 *           + store_to_customer_minutes
 *           + operational_buffer_minutes
 *
 * Closed stores and requests without usable coordinates get
 * `status = closed|unavailable` with null minute boundaries, never a number
 * that looks like a promise.
 */
class GroceryStoreEtaService
{
    private const RIDER_UNAVAILABLE_STATUSES = ['pending', 'rejected', 'suspended'];

    public function __construct(
        private FoodEtaRouteResolver $routes,
    ) {}

    /**
     * Attach a `delivery_eta` payload to every store in the collection, with
     * one batched distance-matrix call for all store → customer legs.
     *
     * @param  Collection<int, Store>|array<int, Store>  $stores
     * @param  array{latitude: float|int, longitude: float|int}|null  $destination
     */
    public function attach(Collection|array $stores, ?array $destination = null): void
    {
        $stores = collect($stores)->filter(fn ($store) => $store instanceof Store)->values();

        if ($stores->isEmpty()) {
            return;
        }

        $destination = $this->point($destination);
        $partners = $destination === null ? collect() : $this->availablePartners();
        $legs = [];

        if ($destination !== null) {
            $origins = [];

            foreach ($stores as $index => $store) {
                $origin = $this->point(['latitude' => $store->latitude, 'longitude' => $store->longitude]);

                if ($store->is_open_now && $origin !== null) {
                    $origins[$index] = $origin;
                }
            }

            if ($origins !== []) {
                $legs = $this->routes->travelMany($origins, $destination);
            }
        }

        $weather = app(ZoneWeatherService::class);
        $weatherBuffer = $weather->etaBufferAt($destination);

        foreach ($stores as $index => $store) {
            $eta = $weather->applyEtaBuffer($this->estimate($store, $destination, $partners, $legs[$index] ?? null, true), $weatherBuffer);
            $store->setAttribute('delivery_eta', $eta);
            // §7.3: server distance (routed leg, else great-circle) for every store.
            $store->setAttribute('distance_km', FoodRestaurantEtaService::outletDistanceKm($store->latitude, $store->longitude, $destination, $eta));
        }
    }

    /**
     * @param  array{latitude: float|int, longitude: float|int}|null  $destination
     * @param  Collection<int, DeliveryPartner>|null  $partners
     * @param  array{minutes: float, distance_km: float, source: string, approximate: bool}|null  $travel
     * @return array<string, mixed>
     */
    public function estimate(
        Store $store,
        ?array $destination = null,
        ?Collection $partners = null,
        ?array $travel = null,
        bool $travelResolved = false,
    ): array {
        $destination = $this->point($destination);
        $packing = max(1, (int) config('delivery_eta.grocery_packing_minutes', 8));
        $buffer = (int) config('delivery_eta.buffer_minutes', 5);

        $base = [
            'status' => FoodRestaurantEtaService::STATUS_UNAVAILABLE,
            'min_minutes' => null,
            'max_minutes' => null,
            'preparation_minutes' => $packing,
            'pickup_minutes' => null,
            'pickup_source' => 'fallback',
            'travel_minutes' => null,
            'travel_distance_km' => null,
            'route_source' => null,
            'buffer_minutes' => $buffer,
            'approximate' => false,
            'reason' => null,
            'computed_at' => now()->toIso8601String(),
        ];

        if (! $store->is_open || ! $store->is_open_now) {
            return array_replace($base, ['status' => FoodRestaurantEtaService::STATUS_CLOSED, 'reason' => 'closed']);
        }

        $origin = $this->point(['latitude' => $store->latitude, 'longitude' => $store->longitude]);

        if ($origin === null) {
            return array_replace($base, ['reason' => 'store_location_missing']);
        }

        if ($destination === null) {
            return array_replace($base, ['reason' => 'customer_location_missing']);
        }

        if (! $travelResolved) {
            $travel = $this->routes->travel($origin['latitude'], $origin['longitude'], $destination['latitude'], $destination['longitude']);
        }

        if ($travel === null) {
            return array_replace($base, ['reason' => 'route_unavailable']);
        }

        $pickup = $this->pickupPhase($origin, $partners ?? $this->availablePartners());
        $total = max($packing, $pickup['minutes']) + (float) $travel['minutes'] + $buffer;
        $min = max(1, (int) round($total));
        $spread = max(0, (int) config('delivery_eta.range_spread_minutes', 5));

        return array_replace($base, [
            'status' => FoodRestaurantEtaService::STATUS_ESTIMATED,
            'min_minutes' => $min,
            'max_minutes' => $min + $spread,
            'pickup_minutes' => (int) round($pickup['minutes']),
            'pickup_source' => $pickup['source'],
            'travel_minutes' => (int) round($travel['minutes']),
            'travel_distance_km' => $travel['distance_km'],
            'route_source' => $travel['source'],
            'approximate' => (bool) $travel['approximate'],
        ]);
    }

    /**
     * How long until a partner can reach the store: the nearest available,
     * online grocery partner within the rider radius, else the configured
     * conservative fallback. Never invents a partner.
     *
     * @param  array{latitude: float, longitude: float}  $origin
     * @param  Collection<int, DeliveryPartner>  $partners
     * @return array{minutes: float, source: string}
     */
    private function pickupPhase(array $origin, Collection $partners): array
    {
        $fallback = ['minutes' => (float) config('delivery_eta.fallback_pickup_minutes', 12), 'source' => 'fallback'];
        $radius = (float) config('delivery_eta.rider_radius_km', 4);
        $nearest = null;
        $nearestDistance = null;

        foreach ($partners as $partner) {
            $distance = $this->distanceKm($origin['latitude'], $origin['longitude'], (float) $partner->latitude, (float) $partner->longitude);

            if ($distance <= $radius && ($nearestDistance === null || $distance < $nearestDistance)) {
                $nearest = $partner;
                $nearestDistance = $distance;
            }
        }

        if ($nearest === null) {
            return $fallback;
        }

        $leg = $this->routes->travel((float) $nearest->latitude, (float) $nearest->longitude, $origin['latitude'], $origin['longitude']);

        return $leg === null ? $fallback : ['minutes' => max(1.0, (float) $leg['minutes']), 'source' => 'partner'];
    }

    /**
     * @return Collection<int, DeliveryPartner>
     */
    private function availablePartners(): Collection
    {
        $query = DeliveryPartner::query()
            ->servingService('grocery')
            ->whereNotIn('status', self::RIDER_UNAVAILABLE_STATUSES)
            ->where('is_online', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude');

        $freshnessMinutes = config('dispatch.location_freshness_minutes');

        if ($freshnessMinutes !== null) {
            $query->where('last_location_at', '>=', now()->subMinutes((int) $freshnessMinutes));
        }

        return $query
            ->limit((int) config('delivery_eta.rider_candidate_limit', 500))
            ->get(['id', 'latitude', 'longitude']);
    }

    /**
     * @param  array{latitude: mixed, longitude: mixed}|null  $point
     * @return array{latitude: float, longitude: float}|null
     */
    private function point(?array $point): ?array
    {
        if ($point === null || ! isset($point['latitude'], $point['longitude'])) {
            return null;
        }

        $latitude = (float) $point['latitude'];
        $longitude = (float) $point['longitude'];

        if (($latitude == 0.0 && $longitude == 0.0) || abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        return ['latitude' => $latitude, 'longitude' => $longitude];
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * 6371.0 * asin(min(1.0, sqrt($a)));
    }
}
