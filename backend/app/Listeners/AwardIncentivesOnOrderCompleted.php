<?php

namespace App\Listeners;

use App\Events\OrderCompleted;
use App\Events\RideCompleted;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\PartnerShiftBooking;
use App\Services\IncentiveService;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * R4-9c: translate an order/ride completion into an incentive evaluation
 * for the partner who served it. Queued so the dispatching request
 * (delivery OTP verify, ride complete) is never slowed by wallet writes.
 */
class AwardIncentivesOnOrderCompleted implements ShouldQueue
{
    public function __construct(private readonly IncentiveService $incentives) {}

    public function handle(OrderCompleted|RideCompleted $event): void
    {
        if ($event instanceof OrderCompleted) {
            $this->handleOrder($event);

            return;
        }

        $this->handleRide($event);
    }

    private function handleOrder(OrderCompleted $event): void
    {
        $order = $event->order;

        if (empty($order->delivery_partner_id)) {
            return;
        }

        $partner = DeliveryPartner::with('user')->find($order->delivery_partner_id);

        if ($partner === null || $partner->user === null) {
            return;
        }

        $service = (string) ($order->order_type ?? 'food');
        $zoneId = $order->drop_zone_id ?? $order->pickup_zone_id;

        $this->incentives->evaluateForCompletion(
            $partner->user,
            PartnerShiftBooking::PARTY_DELIVERY_PARTNER,
            $service,
            $zoneId !== null ? (int) $zoneId : null,
            $order->updated_at,
        );
    }

    private function handleRide(RideCompleted $event): void
    {
        $ride = $event->ride;

        if (empty($ride->driver_id)) {
            return;
        }

        $driver = Driver::with('user')->find($ride->driver_id);

        if ($driver === null || $driver->user === null) {
            return;
        }

        $zoneId = $ride->drop_zone_id ?? $ride->pickup_zone_id ?? null;

        $this->incentives->evaluateForCompletion(
            $driver->user,
            PartnerShiftBooking::PARTY_DRIVER,
            'ride',
            $zoneId !== null ? (int) $zoneId : null,
            $ride->trip_completed_at ?? now(),
        );
    }
}
