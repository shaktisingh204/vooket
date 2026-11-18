<?php

namespace App\Support\Orders;

use App\Models\Order;

/**
 * When an order becomes visible to its vendor (Order::scopeVisibleToVendor /
 * Order::isAwaitingOnlinePayment): cash orders at placement, online/wallet
 * orders once their payment succeeds. The vendor 'order.new' realtime event
 * and the vendor new-order notification both fire at exactly that moment.
 */
class VendorOrderVisibility
{
    private const TERMINAL = ['DELIVERED', 'CANCELLED', 'REJECTED', 'FAILED'];

    /**
     * A freshly created order the vendor may already see.
     */
    public static function visibleAtCreation(Order $order): bool
    {
        return (bool) $order->vendor_id && ! $order->isAwaitingOnlinePayment();
    }

    /**
     * An update that just moved a prepaid order from awaiting payment to
     * visible (its payment succeeded).
     */
    public static function becameVisible(Order $order): bool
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
     * Whether the vendor could already see the order before the update being
     * observed. Vendor-directed notifications and broadcasts about an update
     * (status, partner, cancellation) are sent only when this holds; an
     * unpaid prepaid order the vendor never saw stays silent to them.
     */
    public static function wasVisible(Order $order): bool
    {
        return (bool) $order->vendor_id && ! self::wasAwaitingPayment($order);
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
