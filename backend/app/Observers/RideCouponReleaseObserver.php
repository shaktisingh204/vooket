<?php

namespace App\Observers;

use App\Models\Ride;
use App\Services\CouponService;

/**
 * Releases a ride's coupon redemption when the ride ends without a trip
 * (customer/admin cancellation or no driver found), whichever code path
 * changed the ride, so the customer can use the coupon again.
 */
class RideCouponReleaseObserver
{
    public function __construct(private CouponService $couponService) {}

    public function updated(Ride $ride): void
    {
        if (! $ride->coupon_code || ! $ride->wasChanged('status')) {
            return;
        }

        if (in_array($ride->status, [Ride::STATUS_CANCELLED, Ride::STATUS_NO_DRIVER_FOUND], true)) {
            $this->couponService->releaseForRide((int) $ride->id);
        }
    }
}
