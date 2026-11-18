<?php

namespace App\Providers;

use App\Models\DeliveryPartner;
use App\Models\DispatchLog;
use App\Models\Driver;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Observers\Realtime\LocationRealtimeObserver;
use App\Observers\Realtime\NotificationRealtimeObserver;
use App\Observers\Realtime\OfferRealtimeObserver;
use App\Observers\Realtime\OrderRealtimeObserver;
use App\Observers\Realtime\RideRealtimeObserver;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the realtime (Reverb) broadcast observers — contract C3.
 */
class RealtimeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Order::observe(OrderRealtimeObserver::class);
        Ride::observe(RideRealtimeObserver::class);
        DispatchLog::observe(OfferRealtimeObserver::class);
        RideRequest::observe(OfferRealtimeObserver::class);
        DeliveryPartner::observe(LocationRealtimeObserver::class);
        Driver::observe(LocationRealtimeObserver::class);
        Notification::observe(NotificationRealtimeObserver::class);
    }
}
