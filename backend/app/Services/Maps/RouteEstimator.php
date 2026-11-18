<?php

namespace App\Services\Maps;

use App\Services\Integration\IntegrationConfigResolver;
use App\Services\Integration\IntegrationManager;
use Illuminate\Support\Facades\Cache;

/**
 * Single source of truth for server-side distance and ETA.
 *
 * Routed (Google Distance Matrix) when the maps provider is "google";
 * otherwise haversine distance x road factor at one configurable average
 * speed (config/routing.php). Rides, orders, tracking, dispatch and admin all
 * read ETA from here so the apps never show conflicting numbers.
 */
class RouteEstimator
{
    public const SOURCE_ROUTED = 'routed';

    public const SOURCE_HAVERSINE = 'haversine';

    public function __construct(
        private IntegrationConfigResolver $resolver,
        private IntegrationManager $integrationManager,
    ) {}

    public function averageSpeedKmh(): float
    {
        return max(1.0, (float) config('routing.average_speed_kmh', 25));
    }

    public function roadFactor(): float
    {
        return max(1.0, (float) config('routing.road_factor', 1.3));
    }

    /**
     * Great-circle distance in km (2dp).
     */
    public function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return round($earthRadius * $c, 2);
    }

    /**
     * Estimated road distance from coordinates without calling a provider.
     */
    public function approximateRoadKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        return round($this->haversineKm($lat1, $lng1, $lat2, $lng2) * $this->roadFactor(), 2);
    }

    /**
     * Travel minutes for a road distance at the unified average speed.
     */
    public function minutesForKm(float $roadKm, int $minimum = 1): int
    {
        return max($minimum, (int) round($roadKm / $this->averageSpeedKmh() * 60));
    }

    /**
     * Quick ETA (no provider call) between two points; for hot paths such as
     * polling, nearby-driver lists and dispatch offers.
     */
    public function quickEtaMinutes(float $lat1, float $lng1, float $lat2, float $lng2, int $minimum = 1): int
    {
        return $this->minutesForKm($this->approximateRoadKm($lat1, $lng1, $lat2, $lng2), $minimum);
    }

    /**
     * Routed estimate when configured, approximate otherwise.
     *
     * @return array{source: string, distance_km: float, duration_min: int}
     */
    public function estimate(float $lat1, float $lng1, float $lat2, float $lng2): array
    {
        $roadKm = $this->approximateRoadKm($lat1, $lng1, $lat2, $lng2);
        $durationMin = $this->minutesForKm($roadKm);

        if (config('routing.use_provider', true) && $this->resolver->provider('maps') === 'google') {
            // Routed results are cached briefly by ~11m-rounded coordinates, so
            // a fare estimate across vehicle types (and the booking that
            // follows it) costs one Distance Matrix call, not one per call.
            $cacheKey = sprintf('route-estimate:%.4f,%.4f:%.4f,%.4f', $lat1, $lng1, $lat2, $lng2);
            $cached = Cache::get($cacheKey);

            if (is_array($cached) && ($cached['source'] ?? null) === self::SOURCE_ROUTED) {
                return $cached;
            }

            try {
                $routed = $this->integrationManager->maps()->calculateDistanceAndTime(
                    ['latitude' => $lat1, 'longitude' => $lng1],
                    ['latitude' => $lat2, 'longitude' => $lng2],
                );

                $routedKm = (float) ($routed['distance_km'] ?? 0);

                if ($routedKm > 0) {
                    $routedMin = (int) ($routed['duration_min'] ?? $routed['duration_mins'] ?? 0);

                    $result = [
                        'source' => self::SOURCE_ROUTED,
                        'distance_km' => round($routedKm, 2),
                        'duration_min' => $routedMin > 0 ? $routedMin : $this->minutesForKm($routedKm),
                    ];

                    // Only routed results are cached: a transient provider
                    // failure must not pin the haversine fallback.
                    Cache::put($cacheKey, $result, max(1, (int) config('routing.cache_ttl_seconds', 180)));

                    return $result;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return [
            'source' => self::SOURCE_HAVERSINE,
            'distance_km' => $roadKm,
            'duration_min' => $durationMin,
        ];
    }
}
