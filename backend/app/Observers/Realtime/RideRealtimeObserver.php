<?php

namespace App\Observers\Realtime;

use App\Events\Realtime\RideStatusUpdated;
use App\Models\Ride;
use App\Support\Realtime\RealtimePublisher;

/**
 * Publishes 'ride.status' whenever a ride's status column changes, without
 * touching RideService.
 */
class RideRealtimeObserver
{
    public function updated(Ride $ride): void
    {
        if (! $ride->wasChanged('status')) {
            return;
        }

        $previous = $ride->getOriginal('status');

        RealtimePublisher::publish(new RideStatusUpdated(
            rideId: (int) $ride->id,
            status: (string) $ride->status,
            updatedAt: ($ride->updated_at ?? now())->toISOString(),
            driverId: $ride->driver_id ? (int) $ride->driver_id : null,
            previousStatus: $previous !== null ? (string) $previous : null,
        ));
    }
}
