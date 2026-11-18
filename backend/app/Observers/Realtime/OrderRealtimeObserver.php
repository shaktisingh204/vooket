<?php

namespace App\Observers\Realtime;

use App\Events\Realtime\OrderStatusUpdated;
use App\Events\Realtime\VendorOrderEvent;
use App\Models\Order;
use App\Support\Orders\VendorOrderVisibility;
use App\Support\Realtime\RealtimePublisher;

/**
 * Publishes order lifecycle events (order.status, order.new, order.cancelled)
 * without touching OrderService / OrderStateMachine.
 */
class OrderRealtimeObserver
{
    /**
     * 'order.new' reaches the vendor only once the order is visible to them:
     * at placement for cash orders, on payment success for online/wallet.
     */
    public function created(Order $order): void
    {
        if (VendorOrderVisibility::visibleAtCreation($order)) {
            RealtimePublisher::publish(new VendorOrderEvent(VendorOrderEvent::NEW, (int) $order->vendor_id, $this->vendorPayload($order)));
        }
    }

    public function updated(Order $order): void
    {
        if (VendorOrderVisibility::becameVisible($order)) {
            RealtimePublisher::publish(new VendorOrderEvent(VendorOrderEvent::NEW, (int) $order->vendor_id, $this->vendorPayload($order)));
        }

        if (! $order->wasChanged('status')) {
            return;
        }

        $status = (string) $order->status;
        $previous = $order->getOriginal('status');
        // An unpaid prepaid order was never shown to the vendor; keep its
        // status changes (e.g. the customer abandoning checkout) off their channel.
        $vendorSees = VendorOrderVisibility::wasVisible($order);

        RealtimePublisher::publish(new OrderStatusUpdated(
            orderId: (int) $order->id,
            status: $status,
            updatedAt: ($order->updated_at ?? now())->toISOString(),
            vendorId: $vendorSees ? (int) $order->vendor_id : null,
            deliveryPartnerId: $order->delivery_partner_id ? (int) $order->delivery_partner_id : null,
            previousStatus: $previous !== null ? (string) $previous : null,
        ));

        if ($vendorSees && strtoupper($status) === 'CANCELLED') {
            RealtimePublisher::publish(new VendorOrderEvent(VendorOrderEvent::CANCELLED, (int) $order->vendor_id, $this->vendorPayload($order)));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function vendorPayload(Order $order): array
    {
        return [
            'order_id' => (int) $order->id,
            'order_number' => $order->order_number,
            'order_type' => $order->order_type,
            'status' => (string) $order->status,
            'payment_method' => $order->payment_method,
            'payment_status' => $order->payment_status,
            'total_amount' => (float) $order->total_amount,
            'cancel_reason' => $order->cancel_reason,
            'created_at' => $order->created_at?->toISOString(),
            'updated_at' => ($order->updated_at ?? now())->toISOString(),
        ];
    }
}
