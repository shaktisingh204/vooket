<?php

namespace App\Support\Orders;

use App\Models\Order;

/**
 * When an order becomes visible to its vendor (Order::scopeVisibleToVendor /
 * Order::isAwaitingOnlinePayment): cash orders at placement, online/wallet
 * orders once their payment succeeds, and a scheduled food order only when
 * it is released from SCHEDULED into the vendor's queue. The vendor
 * 'order.new' realtime event and the vendor new-order notification both fire
 * at exactly that moment.
 */
class VendorOrderVisibility
{
    private const TERMINAL = ['DELIVERED', 'CANCELLED', 'REJECTED', 'FAILED'];

    /**
     * A freshly created order the vendor may already see.
     */
    public static function visibleAtCreation(Order $order): bool
    {
        return (bool) $order->vendor_id && ! $order->isAwaitingOnlinePayment() && ! $order->isHeldForSchedule();
    }

    /**
     * An update that just made the order visible to its vendor: a prepaid
     * order's payment succeeded (and it is not held for a later slot), or a
     * paid / cash scheduled food order was released into the vendor's queue.
     */
    public static function becameVisible(Order $order): bool
    {
        if (! $order->vendor_id || $order->isHeldForSchedule()) {
            return false;
        }

        return self::paymentSettled($order) || self::releasedFromSchedule($order);
    }

    /**
     * An update that just moved a prepaid order from awaiting payment to
     * paid (the customer's "order placed" moment), whether or not the vendor
     * can see it yet.
     */
    public static function paymentSettled(Order $order): bool
    {
        if (! $order->vendor_id || ! ($order->wasChanged('payment_status') || $order->wasChanged('payment_method'))) {
            return false;
        }

        if ($order->isAwaitingOnlinePayment() || in_array(strtoupper((string) $order->status), self::TERMINAL, true)) {
            return false;
        }

        return self::wasAwaitingPayment($order);
    }

    /**
     * An update that released a scheduled food order (SCHEDULED to a live
     * status) whose payment is already settled.
     */
    public static function releasedFromSchedule(Order $order): bool
    {
        return $order->order_type === 'food'
            && $order->wasChanged('status')
            && self::wasHeldForSchedule($order)
            && ! $order->isHeldForSchedule()
            && ! $order->isAwaitingOnlinePayment()
            && ! in_array(strtoupper((string) $order->status), self::TERMINAL, true);
    }

    /**
     * Whether the vendor could already see the order before the update being
     * observed. Vendor-directed notifications and broadcasts about an update
     * (status, partner, cancellation) are sent only when this holds; an
     * unpaid prepaid order, or a scheduled food order not yet released, the
     * vendor never saw stays silent to them.
     */
    public static function wasVisible(Order $order): bool
    {
        return (bool) $order->vendor_id && ! self::wasAwaitingPayment($order) && ! self::wasHeldForSchedule($order);
    }

    private static function wasHeldForSchedule(Order $order): bool
    {
        return $order->getOriginal('order_type', $order->order_type) === 'food'
            && strtoupper((string) $order->getOriginal('status')) === 'SCHEDULED';
    }

    private static function wasAwaitingPayment(Order $order): bool
    {
        $before = (new Order)->forceFill([
            'payment_method' => $order->getOriginal('payment_method'),
            'payment_status' => $order->getOriginal('payment_status'),
        ]);

        return $before->isAwaitingOnlinePayment();
    }
}
