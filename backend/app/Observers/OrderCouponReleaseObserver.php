<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\CouponService;

/**
 * Releases an order's coupon redemption when the order is cancelled or
 * fully refunded, whichever code path changed the order.
 */
class OrderCouponReleaseObserver
{
    public function __construct(private CouponService $couponService) {}

    public function updated(Order $order): void
    {
        $cancelled = $order->wasChanged('status')
            && strtoupper((string) $order->status) === 'CANCELLED';

        $fullyRefunded = $order->wasChanged('payment_status')
            && strtoupper((string) $order->payment_status) === 'REFUNDED';

        if ($cancelled || $fullyRefunded) {
            $this->couponService->releaseForOrder((int) $order->id);
        }
    }
}
