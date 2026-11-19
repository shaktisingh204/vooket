<?php

namespace App\Services\Tracking;

use App\Models\Order;
use App\Models\Ride;

/**
 * One server ETA for every screen.
 *
 * The customer tracking screens read their ETA from OrderTrackingService /
 * RideTrackingService (`etaFor()` over the cached `routeFor()` route). Admin
 * live boards, admin order/ride detail and the partner/driver active-job
 * screens read it from here, which calls exactly the same methods with the
 * same route cache key, so every viewer sees the same number at the same
 * moment instead of each client estimating its own.
 *
 * Only orders/rides that are actually moving get an ETA: anything else
 * returns the empty shape without asking the maps provider for a route, so a
 * board listing many waiting orders costs nothing extra.
 */
class LiveEtaService
{
    public const STAGE_TO_PICKUP = 'to_pickup';

    public const STAGE_TO_CUSTOMER = 'to_customer';

    public const STAGE_TO_DESTINATION = 'to_destination';

    public function __construct(
        private OrderTrackingService $orders,
        private RideTrackingService $rides,
    ) {}

    /**
     * @return array{minutes: int|null, distance_km: float|null, stage: string|null, source: string|null, arrives_at: string|null}
     */
    public function forOrder(Order $order): array
    {
        $status = strtoupper((string) $order->status);

        if (! in_array($status, OrderTrackingService::ACTIVE_TRACKING_STATUSES, true)) {
            return self::empty();
        }

        // ARRIVED is 0 minutes by definition; no route needed.
        $route = $status === 'ARRIVED' ? [] : $this->orders->routeFor($order);

        // OrderTrackingService routes every active tracking status to the
        // customer's drop-off (see its destinationFor()).
        return $this->shape($this->orders->etaFor($order, $route), $route, self::STAGE_TO_CUSTOMER);
    }

    /**
     * @return array{minutes: int|null, distance_km: float|null, stage: string|null, source: string|null, arrives_at: string|null}
     */
    public function forRide(Ride $ride): array
    {
        if (! in_array($ride->status, RideTrackingService::ACTIVE_TRACKING_STATUSES, true)) {
            return self::empty();
        }

        $route = $ride->status === Ride::STATUS_DRIVER_ARRIVED ? [] : $this->rides->routeFor($ride);
        $stage = $ride->status === Ride::STATUS_IN_PROGRESS ? self::STAGE_TO_DESTINATION : self::STAGE_TO_PICKUP;

        return $this->shape($this->rides->etaFor($ride, $route), $route, $stage);
    }

    /**
     * @return array{minutes: null, distance_km: null, stage: null, source: null, arrives_at: null}
     */
    public static function empty(): array
    {
        return ['minutes' => null, 'distance_km' => null, 'stage' => null, 'source' => null, 'arrives_at' => null];
    }

    /**
     * @param  array<string, mixed>  $route
     * @return array{minutes: int|null, distance_km: float|null, stage: string|null, source: string|null, arrives_at: string|null}
     */
    private function shape(?int $minutes, array $route, string $stage): array
    {
        if ($minutes === null) {
            return self::empty();
        }

        $routed = isset($route['duration_min']) && $route['duration_min'] !== null;

        return [
            'minutes' => $minutes,
            'distance_km' => isset($route['distance_km']) ? round((float) $route['distance_km'], 2) : null,
            'stage' => $stage,
            // `estimate` = straight-line heuristic used when no route was
            // available; otherwise the route provider that measured it.
            'source' => $routed ? (string) ($route['source'] ?? 'route') : ($minutes === 0 ? 'arrived' : 'estimate'),
            'arrives_at' => now()->addMinutes($minutes)->toISOString(),
        ];
    }
}
