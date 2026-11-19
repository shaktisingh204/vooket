<?php

namespace App\Observers\Notifications;

use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\Vendor;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\Orders\VendorOrderVisibility;
use Illuminate\Support\Facades\Log;

/**
 * Proposal §7.2 order events for customer, vendor and delivery partner,
 * derived from Order model changes (status, partner, payment) so the
 * state machine itself stays untouched.
 */
class OrderNotificationObserver
{
    public function __construct(protected NotificationDispatcher $notifications) {}

    public function created(Order $order): void
    {
        $this->guard(function () use ($order) {
            // A prepaid order awaiting payment is not "placed" yet: the
            // customer and the vendor hear about it once payment succeeds.
            if ($order->isAwaitingOnlinePayment()) {
                return;
            }

            $this->customer($order, 'order.placed');

            if (VendorOrderVisibility::visibleAtCreation($order)) {
                $this->vendor($order, 'vendor.order_new');
            }
        });
    }

    public function updated(Order $order): void
    {
        $this->guard(function () use ($order) {
            // Online/wallet order is "placed" for the customer once paid, and
            // becomes visible to the vendor then, or for a scheduled food
            // order when it is released (same rule as
            // Order::scopeVisibleToVendor and 'order.new').
            if (VendorOrderVisibility::paymentSettled($order)) {
                $this->customer($order, 'order.placed');
            }

            if (VendorOrderVisibility::becameVisible($order)) {
                $this->vendor($order, 'vendor.order_new');
            }

            // Vendor-directed updates only for orders the vendor could see.
            $vendorSees = VendorOrderVisibility::wasVisible($order);
            $oldStatus = strtoupper((string) $order->getOriginal('status'));
            $newStatus = strtoupper((string) $order->status);
            $partnerChanged = $order->wasChanged('delivery_partner_id');
            $previousPartnerId = $partnerChanged ? (int) $order->getOriginal('delivery_partner_id') : 0;

            // The partner taken off the order (admin unassign / reassign, or a
            // cancellation that clears the partner) must hear about it.
            if ($previousPartnerId > 0) {
                $this->partnerById(
                    $previousPartnerId,
                    $order,
                    $newStatus === 'CANCELLED' ? 'partner.delivery_cancelled' : 'partner.delivery_unassigned'
                );
            }

            if ($partnerChanged && $order->delivery_partner_id) {
                $this->customer($order, 'order.partner_assigned');
                $this->partner($order, 'partner.delivery_assigned');
                if ($vendorSees) {
                    $this->vendor($order, 'vendor.order_status', ['status_label' => 'assigned to a delivery partner']);
                }
            }

            // Unassigning rolls PARTNER_ASSIGNED back to READY / PACKED /
            // PICKING...; that is not progress, so the customer is not told
            // "ready" or "preparing" again.
            $isUnassignRollback = $previousPartnerId > 0
                && ! $order->delivery_partner_id
                && $oldStatus === 'PARTNER_ASSIGNED';

            if ($order->wasChanged('status') && ! $isUnassignRollback) {
                $this->statusChanged($order, $oldStatus, $newStatus, $vendorSees, $previousPartnerId > 0);
            }
        });
    }

    private function statusChanged(Order $order, string $old, string $new, bool $vendorSees, bool $previousPartnerNotified): void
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
                if ($vendorSees) {
                    $this->vendor($order, 'vendor.order_status', ['status_label' => 'picked up']);
                }
                break;
            case 'OUT_FOR_DELIVERY':
                if ($old !== 'PICKED_UP') {
                    $this->customer($order, 'order.out_for_delivery');
                    if ($vendorSees) {
                        $this->vendor($order, 'vendor.order_status', ['status_label' => 'out for delivery']);
                    }
                }
                break;
            case 'ARRIVED':
                $this->customer($order, 'order.arrived');
                break;
            case 'DELIVERED':
                $this->customer($order, 'order.delivered');
                $this->partner($order, 'partner.delivery_completed');
                if ($vendorSees) {
                    $this->vendor($order, 'vendor.order_status', ['status_label' => 'delivered']);
                }
                break;
            case 'CANCELLED':
                $this->customer($order, 'order.cancelled');
                if ($vendorSees) {
                    $this->vendor($order, 'vendor.order_cancelled');
                }
                if (! $previousPartnerNotified) {
                    $this->partner($order, 'partner.delivery_cancelled');
                }
                break;
        }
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
        $vendor = $order->vendor;
        if (! $vendor) {
            return;
        }

        $vars = $this->vars($order, $extra);
        $options = $this->options($order, 'vendor');

        // The owner plus every staff account operating the store (dark stores
        // are run by staff linked through vendor_users).
        foreach ($this->vendorRecipients($vendor) as $userId) {
            $this->notifications->notify($userId, $key, $vars, $options);
        }
    }

    /**
     * @return list<int>
     */
    private function vendorRecipients(Vendor $vendor): array
    {
        $ids = $vendor->user_id ? [(int) $vendor->user_id] : [];

        try {
            $ids = array_merge($ids, $vendor->staff()->pluck('users.id')->map(fn ($id) => (int) $id)->all());
        } catch (\Throwable $e) {
            Log::warning('notifications.vendor_staff_lookup_failed', ['vendor_id' => $vendor->id, 'error' => $e->getMessage()]);
        }

        return array_values(array_unique($ids));
    }

    private function partner(Order $order, string $key, array $extra = []): void
    {
        if (! $order->delivery_partner_id) {
            return;
        }

        $this->partnerById((int) $order->delivery_partner_id, $order, $key, $extra);
    }

    private function partnerById(int $partnerId, Order $order, string $key, array $extra = []): void
    {
        $userId = DeliveryPartner::query()->whereKey($partnerId)->value('user_id');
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
