<?php

use App\Models\User;
use App\Support\Realtime\ChannelAccess;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels (contract C3)
|--------------------------------------------------------------------------
|
| Private channels authorised through POST /api/v1/broadcasting/auth with a
| Sanctum bearer token. Every rule lives in ChannelAccess and fails closed.
|
*/

Broadcast::channel('user.{userId}', fn (User $user, $userId) => ChannelAccess::user($user, $userId));

Broadcast::channel('order.{orderId}', fn (User $user, $orderId) => ChannelAccess::order($user, $orderId));

Broadcast::channel('ride.{rideId}', fn (User $user, $rideId) => ChannelAccess::ride($user, $rideId));

Broadcast::channel('vendor.{vendorId}', fn (User $user, $vendorId) => ChannelAccess::vendor($user, $vendorId));

Broadcast::channel('partner.{partnerId}', fn (User $user, $partnerId) => ChannelAccess::partner($user, $partnerId));

Broadcast::channel('driver.{driverId}', fn (User $user, $driverId) => ChannelAccess::driver($user, $driverId));

Broadcast::channel('admin', fn (User $user) => ChannelAccess::isAdmin($user));

/*
| Legacy channel names still published by OrderTrackingBroadcaster and the
| dispatch services (private-orders.{id}, private-delivery_partner.{id}).
*/
Broadcast::channel('orders.{orderId}', fn (User $user, $orderId) => ChannelAccess::order($user, $orderId));

Broadcast::channel('delivery_partner.{partnerId}', fn (User $user, $partnerId) => ChannelAccess::partner($user, $partnerId));
