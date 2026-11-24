<?php

namespace App\Services\Tracking;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Ride;
use App\Models\User;
use App\Services\Dispatch\GroceryBatchService;
use App\Services\RideService;

/**
 * The ordering customer's live position (POST /customer/location) as the
 * assigned delivery partner / driver may see it on their active job.
 *
 * The consent sheet promises the customer that the position goes to "your
 * delivery partner / driver while this order / ride is active", so it is
 * returned only when every one of these holds:
 *  - the customer has allowed sharing (users.live_location_consent = true);
 *  - the order / ride is assigned to this partner / driver;
 *  - the order / ride is still active (not delivered, completed or cancelled);
 *  - the position is fresher than tracking.customer_live_location
 *    .assignee_stale_after_minutes.
 * Anything else gives null, so the apps fall back to the delivery address /
 * pickup point.
 */
class CustomerLiveLocationService
{
    /**
     * @return array{latitude: float, longitude: float, accuracy: float|null, updated_at: string, age_seconds: int}|null
     */
    public function forPartner(Order $order, DeliveryPartner $partner): ?array
    {
        if ((int) $order->delivery_partner_id !== (int) $partner->id) {
            return null;
        }

        if (! in_array(strtoupper((string) $order->status), GroceryBatchService::ACTIVE_ORDER_STATUSES, true)) {
            return null;
        }

        return $this->position($order->user_id);
    }

    /**
     * @return array{latitude: float, longitude: float, accuracy: float|null, updated_at: string, age_seconds: int}|null
     */
    public function forDriver(Ride $ride, Driver $driver): ?array
    {
        if ((int) $ride->driver_id !== (int) $driver->id) {
            return null;
        }

        if (! in_array($ride->status, RideService::DRIVER_ACTIVE_STATUSES, true)) {
            return null;
        }

        return $this->position($ride->user_id);
    }

    /**
     * Reads the customer's position straight from the users table so the
     * hidden live_* columns never ride along on an eager-loaded user.
     *
     * @return array{latitude: float, longitude: float, accuracy: float|null, updated_at: string, age_seconds: int}|null
     */
    private function position(?int $customerId): ?array
    {
        if (! $customerId || ! config('tracking.customer_live_location.enabled', true)) {
            return null;
        }

        $customer = User::query()
            ->select(['id', 'live_location_consent', 'live_latitude', 'live_longitude', 'live_location_accuracy', 'live_location_at'])
            ->find($customerId);

        if (! $customer
            || $customer->live_location_consent !== true
            || $customer->live_latitude === null
            || $customer->live_longitude === null
            || $customer->live_location_at === null) {
            return null;
        }

        $staleAfter = max(1, (int) config('tracking.customer_live_location.assignee_stale_after_minutes', 10));

        if ($customer->live_location_at->lt(now()->subMinutes($staleAfter))) {
            return null;
        }

        return [
            'latitude' => (float) $customer->live_latitude,
            'longitude' => (float) $customer->live_longitude,
            'accuracy' => $customer->live_location_accuracy !== null ? (float) $customer->live_location_accuracy : null,
            'updated_at' => $customer->live_location_at->toIso8601String(),
            'age_seconds' => max(0, (int) $customer->live_location_at->diffInSeconds(now(), true)),
        ];
    }
}
