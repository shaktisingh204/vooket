<?php

namespace App\Services\Dispatch;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Ride;
use App\Models\User;
use App\Services\Ride\RideDispatchService;
use App\Services\RideService;
use App\Services\Tracking\OrderTrackingService;
use Illuminate\Support\Facades\DB;

/**
 * Takes a user's driver and delivery-partner profiles offline when the
 * session that drives them ends (logout), so dispatch stops offering work to
 * an app that can no longer answer.
 */
class PartnerPresenceService
{
    public function __construct(
        private RideDispatchService $rideDispatch,
        private OrderDispatchService $orderDispatch,
    ) {}

    /**
     * Go offline on every partner profile the user holds. A driver in the
     * middle of a ride, or a delivery partner with an order in hand, stays
     * online: the job is still theirs and is never abandoned by a logout.
     *
     * @return array{driver: bool, delivery_partner: bool} which profiles were taken offline
     */
    public function goOffline(User $user): array
    {
        return [
            'driver' => $this->driverOffline($user),
            'delivery_partner' => $this->partnerOffline($user),
        ];
    }

    private function driverOffline(User $user): bool
    {
        $driver = Driver::where('user_id', $user->id)->first();

        if (! $driver || ! $driver->is_online) {
            return false;
        }

        $changed = DB::transaction(function () use ($driver): bool {
            $locked = Driver::query()->lockForUpdate()->find($driver->id);

            if (! $locked || ! $locked->is_online) {
                return false;
            }

            $hasActiveRide = Ride::where('driver_id', $locked->id)
                ->whereIn('status', RideService::DRIVER_ACTIVE_STATUSES)
                ->exists();

            if ($hasActiveRide) {
                return false;
            }

            $locked->update(['is_online' => false]);

            return true;
        });

        if ($changed) {
            $this->rideDispatch->withdrawDriverOffers($driver);
        }

        return $changed;
    }

    private function partnerOffline(User $user): bool
    {
        $partner = DeliveryPartner::where('user_id', $user->id)->first();

        if (! $partner || ! $partner->is_online) {
            return false;
        }

        // Same rule as the driver: a partner holding an assigned or
        // in-transit order stays online so the delivery is never abandoned.
        $changed = DB::transaction(function () use ($partner): bool {
            $locked = DeliveryPartner::query()->lockForUpdate()->find($partner->id);

            if (! $locked || ! $locked->is_online) {
                return false;
            }

            $hasActiveDelivery = Order::query()
                ->where('delivery_partner_id', $locked->id)
                ->whereIn('status', OrderTrackingService::ACTIVE_TRACKING_STATUSES)
                ->exists();

            if ($hasActiveDelivery) {
                return false;
            }

            $locked->update(['is_online' => false]);

            return true;
        });

        if ($changed) {
            $this->orderDispatch->withdrawPartnerOffers($partner);
        }

        return $changed;
    }
}
