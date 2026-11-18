<?php

namespace App\Observers\Realtime;

use App\Events\Realtime\OfferCreated;
use App\Models\DispatchLog;
use App\Models\RideRequest;
use App\Support\Realtime\RealtimePublisher;

/**
 * Publishes 'offer.new' when a delivery (DispatchLog) or ride (RideRequest)
 * offer becomes the active, answerable offer for its candidate — either on
 * creation or when a queued offer is promoted to pending.
 */
class OfferRealtimeObserver
{
    public function created(DispatchLog|RideRequest $offer): void
    {
        if ($this->isActive($offer)) {
            $this->publish($offer);
        }
    }

    public function updated(DispatchLog|RideRequest $offer): void
    {
        if ($offer->wasChanged('status') && $this->isActive($offer)) {
            $this->publish($offer);
        }
    }

    private function isActive(DispatchLog|RideRequest $offer): bool
    {
        return (string) $offer->status === 'pending';
    }

    private function publish(DispatchLog|RideRequest $offer): void
    {
        if ($offer instanceof RideRequest) {
            RealtimePublisher::publish(new OfferCreated('driver', (int) $offer->driver_id, [
                'offer_id' => (int) $offer->id,
                'type' => 'ride',
                'ride_id' => (int) $offer->ride_id,
                'distance_km' => $offer->distance_km !== null ? (float) $offer->distance_km : null,
                'expires_at' => $offer->expires_at?->toISOString(),
            ]));

            return;
        }

        $audience = $offer->candidate_type === DispatchLog::CANDIDATE_TYPE_DRIVER ? 'driver' : 'partner';
        $meta = is_array($offer->meta) ? $offer->meta : [];

        RealtimePublisher::publish(new OfferCreated($audience, (int) $offer->candidate_id, [
            'offer_id' => (int) $offer->id,
            'dispatch_log_id' => (int) $offer->id,
            'type' => $offer->ride_id ? 'ride' : 'delivery',
            'order_id' => $offer->order_id ? (int) $offer->order_id : null,
            'ride_id' => $offer->ride_id ? (int) $offer->ride_id : null,
            'distance_km' => $offer->distance_km !== null ? (float) $offer->distance_km : null,
            'expires_at' => $offer->expires_at?->toISOString(),
            'service_type' => $meta['service_type'] ?? null,
            'estimated_earning' => $meta['estimated_partner_earning'] ?? ($meta['estimated_earning'] ?? null),
        ]));
    }
}
