<?php

namespace App\Observers\Notifications;

use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Support\Facades\Log;

/**
 * Proposal §7.2 order events for customer, vendor and delivery partner,
 * derived from Order model changes (status, partner, payment) so the
 * state machine itself stays untouched.
 */
class OrderNotificationObserver
{
    private const PAY_ON_DELIVERY = ['cash_on_delivery', 'cod', 'cash'];

    private const PAID = ['paid', 'completed', 'captured'];

    public function __construct(protected NotificationDispatcher $notifications) {}

    public function created(Order $order): void
    {
        $this->guard(function () use ($order) {
            $this->customer($order, 'order.placed');

            if ($this->vendorCanSeeAtCreation($order)) {
                $this->vendor($order, 'vendor.order_new');
            }
        });
    }

    public function updated(Order $order): void
    {
        $this->guard(function () use ($order) {
            // Online-paid order becomes visible to the vendor once paid.
            if ($order->wasChanged('payment_status')
                && in_array(strtolower((string) $order->payment_status), self::PAID, true)
                && ! in_array(strtolower((string) $order->getOriginal('payment_status')), self::PAID, true)
                && ! in_array(strtolower((string) $order->payment_method), self::PAY_ON_DELIVERY, true)
                && ! in_array(strtoupper((string) $order->status), ['DELIVERED', 'CANCELLED'], true)) {
                $this->vendor($order, 'vendor.order_new');
            }

            if ($order->wasChanged('delivery_partner_id') && $order->delivery_partner_id) {
                $this->customer($order, 'order.partner_assigned');
                $this->partner($order, 'partner.delivery_assigned');
                $this->vendor($order, 'vendor.order_status', ['status_label' => 'assigned to a delivery partner']);
            }

            if ($order->wasChanged('status')) {
                $this->statusChanged($order, strtoupper((string) $order->getOriginal('status')), strtoupper((string) $order->status));
            }
        });
    }

    private function statusChanged(Order $order, string $old, string $new): void
    {
        switch ($new) {
            case 'ACCEPTED':
                $this->customer($order, 'order.accepted');
                break;
            case 'CONFIRMED':
                if ($old !== 'ACCEPTED') {
                    $this->customer($order, 'order.accepted');
                }
                break;
            case 'PREPARING':
            case 'PICKING':
                if (! in_array($old, ['PREPARING', 'PICKING', 'PROCESSING'], true)) {
                    $this->customer($order, 'order.preparing');
                }
                break;
            case 'READY':
            case 'PACKED':
                if (! in_array($old, ['READY', 'PACKED'], true)) {
                    $this->customer($order, 'order.ready');
                    if ($order->delivery_partner_id && ! $order->wasChanged('delivery_partner_id')) {
                        $this->partner($order, 'partner.pickup_ready');
                    }
                }
                break;
            case 'PICKED_UP':
                $this->customer($order, 'order.out_for_delivery');
                $this->vendor($order, 'vendor.order_status', ['status_label' => 'picked up']);
                break;
            case 'OUT_FOR_DELIVERY':
                if ($old !== 'PICKED_UP') {
                    $this->customer($order, 'order.out_for_delivery');
                    $this->vendor($order, 'vendor.order_status', ['status_label' => 'out for delivery']);
                }
                break;
            case 'ARRIVED':
                $this->customer($order, 'order.arrived');
                break;
            case 'DELIVERED':
                $this->customer($order, 'order.delivered');
                $this->partner($order, 'partner.delivery_completed');
                $this->vendor($order, 'vendor.order_status', ['status_label' => 'delivered']);
                break;
            case 'CANCELLED':
                $this->customer($order, 'order.cancelled');
                $this->vendor($order, 'vendor.order_cancelled');
                $this->partner($order, 'partner.delivery_cancelled');
                break;
        }
    }

    private function vendorCanSeeAtCreation(Order $order): bool
    {
        return in_array(strtolower((string) $order->payment_status), self::PAID, true)
            || in_array(strtolower((string) $order->payment_method), self::PAY_ON_DELIVERY, true);
    }

    private function vars(Order $order, array $extra = []): array
    {
        $partnerName = $order->delivery_partner_id
            ? (DeliveryPartner::query()->with('user:id,name')->find($order->delivery_partner_id)?->user?->name)
            : null;

        return array_merge([
            'order_number' => $order->order_number ?? $order->id,
            'order_id' => $order->id,
            'vendor_name' => $order->vendor?->business_name ?? 'The store',
            'partner_name' => $partnerName ?: 'A delivery partner',
            'amount' => number_format((float) $order->total_amount, 2),
        ], $extra);
    }

    private function options(Order $order, string $audience): array
    {
        return [
            'reference' => ['order', $order->id],
            'data' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'order_type' => $order->order_type,
                'audience' => $audience,
            ],
        ];
    }

    private function customer(Order $order, string $key, array $extra = []): void
    {
        $this->notifications->notify($order->user_id, $key, $this->vars($order, $extra), $this->options($order, 'customer'));
    }

    private function vendor(Order $order, string $key, array $extra = []): void
    {
        $userId = $order->vendor?->user_id;
        $this->notifications->notify($userId, $key, $this->vars($order, $extra), $this->options($order, 'vendor'));
    }

    private function partner(Order $order, string $key, array $extra = []): void
    {
        if (! $order->delivery_partner_id) {
            return;
        }
        $userId = DeliveryPartner::query()->whereKey($order->delivery_partner_id)->value('user_id');
        $this->notifications->notify($userId, $key, $this->vars($order, $extra), $this->options($order, 'delivery_partner'));
    }

    private function guard(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Log::warning('notifications.order_observer_failed', ['error' => $e->getMessage()]);
        }
    }
}
