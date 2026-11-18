<?php

namespace App\Observers\Realtime;

use App\Events\Realtime\LocationUpdated;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Ride;
use App\Services\Tracking\OrderTrackingService;
use App\Support\Realtime\RealtimePublisher;
use Illuminate\Support\Facades\Cache;

/**
 * Fans a partner's / driver's fresh position out as 'location' on the
 * channel of the job they are actively serving. Throttled per courier so a
 * chatty GPS client cannot flood the websocket server.
 */
class LocationRealtimeObserver
{
    public const ACTIVE_RIDE_STATUSES = [
        Ride::STATUS_DRIVER_ASSIGNED,
        Ride::STATUS_DRIVER_ARRIVING,
        Ride::STATUS_DRIVER_ARRIVED,
        Ride::STATUS_IN_PROGRESS,
    ];

    public function updated(DeliveryPartner|Driver $courier): void
    {
        if (! $courier->wasChanged(['latitude', 'longitude']) || $courier->latitude === null || $courier->longitude === null) {
            return;
        }

        $kind = $courier instanceof Driver ? 'driver' : 'partner';
        $interval = max(1, (int) config('broadcasting.location_throttle_seconds', 3));

        if (! Cache::add("realtime:location:{$kind}:{$courier->id}", 1, $interval)) {
            return;
        }

        $subjectIds = $courier instanceof Driver
            ? Ride::query()->where('driver_id', $courier->id)->whereIn('status', self::ACTIVE_RIDE_STATUSES)->latest('id')->limit(1)->pluck('id')
            : Order::query()->where('delivery_partner_id', $courier->id)->whereIn('status', OrderTrackingService::ACTIVE_TRACKING_STATUSES)->latest('id')->limit(5)->pluck('id');

        $heading = $courier->heading !== null ? (float) $courier->heading : null;
        $at = ($courier->last_location_at ?? now())->toISOString();

        foreach ($subjectIds as $subjectId) {
            RealtimePublisher::publish(new LocationUpdated(
                subject: $kind === 'driver' ? 'ride' : 'order',
                subjectId: (int) $subjectId,
                lat: (float) $courier->latitude,
                lng: (float) $courier->longitude,
                heading: $heading,
                at: $at,
            ));
        }
    }
}
