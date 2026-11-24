<?php

namespace App\Services\Dispatch;

use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\Zone;
use App\Services\Maps\ZoneClosureService;
use App\Services\Maps\ZoneService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Defines which delivery partners may be dispatched an order.
 *
 * A partner is eligible when they:
 *  - serve the order's service type (food|grocery),
 *  - have an accepted/online standing (not pending/rejected/suspended),
 *  - are currently online,
 *  - have room in their current trip (see `GroceryBatchService`),
 *  - have a live geographic location (freshness window is optional).
 *
 * `is_busy` deliberately does NOT gate eligibility. It means "has any active
 * work", which is true for a partner already carrying a batch, and capacity is
 * tracked separately in `active_batch_order_count`. When batching is disabled
 * (`GROCERY_MAX_SCHEDULED_ORDERS_PER_BATCH = 1`) `allowsAdditionalOrders()`
 * still rejects any partner who already holds an order, so the strict
 * one-order-per-partner behaviour is preserved.
 */
class DeliveryPartnerEligibilityService
{
    private const UNAVAILABLE_STATUSES = ['pending', 'rejected', 'suspended'];

    public function eligibleQuery(Order $order, string $serviceType): Builder
    {
        $query = DeliveryPartner::query()
            ->servingService($serviceType)
            ->whereNotIn('status', self::UNAVAILABLE_STATUSES)
            ->where('is_online', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude');

        if (! $this->allowsAdditionalOrders($order)) {
            // Batching off for this order: fall back to a partner who is not
            // already carrying work.
            $query->where('is_busy', false);
        }

        if ($order->pickup_zone_id !== null) {
            // `current_zone_id` is resolved for the partner's primary vertical
            // only, so a partner who also serves this order's vertical can be
            // standing inside the pickup zone with a different (or no) stored
            // zone. Keep them as a candidate when their position falls inside
            // the zone's bounding box; eligibleCandidates() then applies the
            // exact containment test.
            $box = $this->pickupZoneBoundingBox($order);

            $query->where(function (Builder $zoneQuery) use ($order, $box) {
                $zoneQuery->where('current_zone_id', $order->pickup_zone_id);

                if ($box !== null) {
                    $zoneQuery->orWhere(function (Builder $inBox) use ($box) {
                        $inBox->whereBetween('latitude', [$box['min_lat'], $box['max_lat']])
                            ->whereBetween('longitude', [$box['min_lng'], $box['max_lng']]);
                    });
                }
            });
        }

        // No new dispatch while an admin has paused this service in the
        // pickup zone, nor to partners standing in a paused zone.
        $pausedZoneIds = app(ZoneClosureService::class)->closedZoneIds($serviceType);

        if ($pausedZoneIds !== []) {
            if ($order->pickup_zone_id !== null && in_array((int) $order->pickup_zone_id, $pausedZoneIds, true)) {
                $query->whereRaw('1 = 0');
            }

            $query->where(function (Builder $zone) use ($pausedZoneIds) {
                $zone->whereNull('current_zone_id')->orWhereNotIn('current_zone_id', $pausedZoneIds);
            });
        }

        $freshnessMinutes = config('dispatch.location_freshness_minutes');

        if ($freshnessMinutes !== null) {
            $query->where('last_location_at', '>=', now()->subMinutes((int) $freshnessMinutes));
        }

        return $query;
    }

    /**
     * Every service-matchable partner of a given service type, regardless of
     * online state, live location, zone or dispatch capacity.
     *
     * Used by the admin manual-assignment candidate list only: the admin must
     * be able to see ALL partners who could serve the order so they can decide
     * who to target, even when automatic dispatch (and the vendor's own list)
     * would hide them for being offline, out of radius or stale. Pending,
     * rejected and suspended stands are still excluded, and soft-deleted
     * partners are excluded by the model's global scope.
     */
    public function servicePartners(string $serviceType): Builder
    {
        return DeliveryPartner::query()
            ->servingService($serviceType)
            ->whereNotIn('status', self::UNAVAILABLE_STATUSES);
    }

    /**
     * Whether this order may be batched onto a trip the partner already has.
     *
     * Only scheduled Grocery orders batch, and only while the admin capacity
     * above 1. Everything else — Food, Ride, ASAP grocery, and the 1 = disabled
     * setting — keeps the original single-order rule.
     */
    public function allowsAdditionalOrders(Order $order): bool
    {
        // Only scheduled grocery orders are batchable. An ASAP grocery order
        // has no delivery window to merge, so a busy partner must never be
        // offered it.
        if ($order->order_type !== 'grocery' || ! $order->delivery_slot_id) {
            return false;
        }

        return GroceryBatchService::maxOrdersPerBatch() > 1;
    }

    /**
     * Fetch all eligible partners for the order's service type.
     */
    public function eligibleCandidates(Order $order): Collection
    {
        $serviceType = app(OrderServiceTypeResolver::class)->resolve($order);

        return $this->eligibleQuery($order, $serviceType)
            ->get()
            ->filter(fn (DeliveryPartner $partner) => $this->isInPickupZone($partner, $order))
            ->values();
    }

    public function isEligible(DeliveryPartner $partner, Order $order): bool
    {
        $serviceType = app(OrderServiceTypeResolver::class)->resolve($order);

        if (! $partner->servesService($serviceType)) {
            return false;
        }

        if (in_array($partner->status, self::UNAVAILABLE_STATUSES, true)) {
            return false;
        }

        if (! $partner->is_online) {
            return false;
        }

        if ($partner->is_busy && ! $this->allowsAdditionalOrders($order)) {
            return false;
        }

        if ($partner->latitude === null || $partner->longitude === null) {
            return false;
        }

        if ($this->serviceIsPaused($serviceType, $order->pickup_zone_id, $partner->current_zone_id)) {
            return false;
        }

        return $this->isInPickupZone($partner, $order);
    }

    /**
     * Whether an admin has paused the service in the pickup zone or in the
     * zone the partner is currently in.
     */
    private function serviceIsPaused(string $serviceType, ?int $pickupZoneId, ?int $partnerZoneId): bool
    {
        $closures = app(ZoneClosureService::class);

        return $closures->activeClosure($pickupZoneId, $serviceType) !== null
            || $closures->activeClosure($partnerZoneId, $serviceType) !== null;
    }

    /**
     * Whether the partner is in the order's pickup zone. The stored
     * `current_zone_id` is only resolved for the partner's primary vertical,
     * so a multi-service partner standing in the pickup zone of a secondary
     * vertical (e.g. a grocery-only zone around a dark store) is matched on
     * their live position instead.
     */
    public function isInPickupZone(DeliveryPartner $partner, Order $order): bool
    {
        if ($order->pickup_zone_id === null) {
            return true;
        }

        if ((int) $partner->current_zone_id === (int) $order->pickup_zone_id) {
            return true;
        }

        if ($partner->latitude === null || $partner->longitude === null) {
            return false;
        }

        $zone = $this->pickupZone($order);

        return $zone !== null
            && app(ZoneService::class)->contains($zone, (float) $partner->latitude, (float) $partner->longitude);
    }

    private function pickupZone(Order $order): ?Zone
    {
        if ($order->pickup_zone_id === null) {
            return null;
        }

        $zone = $order->relationLoaded('pickupZone') ? $order->pickupZone : null;

        if ($zone === null || (int) $zone->id !== (int) $order->pickup_zone_id) {
            $zone = Zone::find($order->pickup_zone_id);
        }

        return $zone;
    }

    /**
     * Lat/lng bounds of the pickup zone (polygon extent or radius circle), or
     * null when the zone has no usable geometry.
     *
     * @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}|null
     */
    private function pickupZoneBoundingBox(Order $order): ?array
    {
        $zone = $this->pickupZone($order);

        if ($zone === null) {
            return null;
        }

        $boundary = $zone->getBoundaryAttribute();

        if ($boundary !== []) {
            $lats = array_column($boundary, 'latitude');
            $lngs = array_column($boundary, 'longitude');

            return [
                'min_lat' => (float) min($lats),
                'max_lat' => (float) max($lats),
                'min_lng' => (float) min($lngs),
                'max_lng' => (float) max($lngs),
            ];
        }

        if ($zone->radius_km === null || $zone->center_latitude === null || $zone->center_longitude === null) {
            return null;
        }

        $lat = (float) $zone->center_latitude;
        $lng = (float) $zone->center_longitude;
        $latDelta = (float) $zone->radius_km / 111.0;
        $lngDelta = (float) $zone->radius_km / (111.0 * max(cos(deg2rad($lat)), 0.01));

        return [
            'min_lat' => $lat - $latDelta,
            'max_lat' => $lat + $latDelta,
            'min_lng' => $lng - $lngDelta,
            'max_lng' => $lng + $lngDelta,
        ];
    }
}
