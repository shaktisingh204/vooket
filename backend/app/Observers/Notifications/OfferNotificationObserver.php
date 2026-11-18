<?php

namespace App\Observers\Notifications;

use App\Models\DeliveryPartner;
use App\Models\DispatchLog;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * "New delivery request" / "new ride request" pushes. An offer becomes live
 * when it is created as, or promoted to, the pending (active) offer.
 * Observes both DispatchLog (delivery offers) and RideRequest (ride offers).
 */
class OfferNotificationObserver
{
    public function __construct(protected NotificationDispatcher $notifications) {}

    public function created(Model $offer): void
    {
        $this->handle($offer);
    }

    public function updated(Model $offer): void
    {
        if ($offer->wasChanged('status')) {
            $this->handle($offer);
        }
    }

    private function handle(Model $offer): void
    {
        if ($offer->status !== 'pending') {
            return;
        }

        try {
            if ($offer instanceof RideRequest) {
                $this->rideOffer($offer->ride_id, $offer->driver_id, $offer->distance_km, $offer->expires_at, $offer->id);

                return;
            }

            if ($offer instanceof DispatchLog) {
                if ($offer->candidate_type === DispatchLog::CANDIDATE_TYPE_DELIVERY_PARTNER && $offer->order_id) {
                    $this->deliveryOffer($offer);
                } elseif ($offer->candidate_type === DispatchLog::CANDIDATE_TYPE_DRIVER && $offer->ride_id) {
                    $this->rideOffer($offer->ride_id, $offer->candidate_id, $offer->distance_km, $offer->expires_at, $offer->id);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('notifications.offer_observer_failed', ['error' => $e->getMessage()]);
        }
    }

    private function deliveryOffer(DispatchLog $offer): void
    {
        $userId = DeliveryPartner::query()->whereKey($offer->candidate_id)->value('user_id');
        $order = Order::query()->find($offer->order_id);
        if (! $userId || ! $order) {
            return;
        }

        $this->notifications->notify($userId, 'partner.offer_new', [
            'order_number' => $order->order_number ?? $order->id,
            'vendor_name' => $order->vendor?->business_name ?? 'the store',
            'distance_suffix' => $offer->distance_km !== null ? sprintf(' (%.1f km away)', (float) $offer->distance_km) : '',
        ], [
            'reference' => ['order', $order->id],
            'data' => [
                'order_id' => $order->id,
                'dispatch_log_id' => $offer->id,
                'expires_at' => $offer->expires_at?->toISOString(),
                'estimated_earning' => $offer->meta['estimated_earning'] ?? null,
                'audience' => 'delivery_partner',
            ],
        ]);
    }

    private function rideOffer(?int $rideId, ?int $driverId, $distance, $expiresAt, int $offerId): void
    {
        $userId = $driverId ? Driver::query()->whereKey($driverId)->value('user_id') : null;
        $ride = $rideId ? Ride::query()->find($rideId) : null;
        if (! $userId || ! $ride) {
            return;
        }

        $this->notifications->notify($userId, 'driver.ride_request', [
            'ride_number' => $ride->ride_number ?? $ride->id,
            'pickup' => $ride->pickup_address ?: 'nearby',
            'destination' => $ride->destination_address,
            'distance_suffix' => $distance !== null ? sprintf(' (%.1f km away)', (float) $distance) : '',
        ], [
            'reference' => ['ride', $ride->id],
            'data' => [
                'ride_id' => $ride->id,
                'ride_request_id' => $offerId,
                'expires_at' => $expiresAt?->toISOString(),
                'estimated_fare' => $ride->estimated_fare,
                'audience' => 'driver',
            ],
        ]);
    }
}
