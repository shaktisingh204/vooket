<?php

namespace App\Services;

use App\Exceptions\OrderRuleException;
use App\Jobs\BroadcastOrderTracking;
use App\Models\Order;
use App\Models\Payment;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Delivery-partner tip added by the customer from the order tracking screen.
 *
 * The tip is stored on the order's existing `tip_amount` column and folded
 * into `total_amount`, so it is collected with the rest of the order: for a
 * cash-on-delivery order the partner collects the new total at the door. The
 * whole tip is added to the partner's delivery earning when the order is
 * delivered (DeliveryService::markDelivered) and it is never part of the
 * vendor commission base.
 *
 * Only orders whose money has not been taken yet can change their tip:
 * an unpaid cash-on-delivery food/grocery order that is still live, whose
 * cash has not been collected and that has no online checkout open. A prepaid order would need a second payment,
 * which this flow does not take.
 */
class OrderTipService
{
    /** Order states in which the tip can no longer change. */
    private const CLOSED_STATUSES = ['DELIVERED', 'COMPLETED', 'CANCELLED', 'REJECTED', 'FAILED', 'REFUNDED'];

    public function maxTip(): float
    {
        return (float) config('orders.tips.max_amount', 500);
    }

    /**
     * Why a tip cannot be set on the order right now, or null when it can.
     */
    public function blockedReason(Order $order): ?string
    {
        if (! in_array($order->order_type, ['food', 'grocery'], true)) {
            return 'Tips are only available on delivery orders.';
        }

        if (in_array(strtoupper((string) $order->status), self::CLOSED_STATUSES, true)) {
            return 'This order is closed, so the tip can no longer be changed.';
        }

        if ($order->payment_method !== 'cash_on_delivery') {
            return 'Tips can be added to cash on delivery orders. Prepaid orders cannot be changed after payment.';
        }

        // Any money taken (paid or partial_paid) fixes the bill: changing the
        // tip afterwards would leave an over- or under-charge nothing settles.
        if (! in_array((string) $order->payment_status, ['', 'pending'], true) || $order->delivery_payment_collected_at !== null) {
            return 'Payment for this order has already been collected.';
        }

        // An open "Pay now" checkout was priced at the current total; a tip
        // change now would make that capture over- or under-pay the order.
        if (Payment::where('payable_type', Order::class)
            ->where('payable_id', $order->id)
            ->whereIn('status', ['INITIATED', 'PENDING'])
            ->exists()) {
            return 'An online payment for this order is in progress, so the tip can no longer be changed.';
        }

        return null;
    }

    public function canTip(Order $order): bool
    {
        return $this->blockedReason($order) === null;
    }

    /**
     * Replace the order's tip with $amount (0 removes it) and move the total by
     * the difference.
     *
     * @throws OrderRuleException when the order cannot take a tip
     */
    public function setTip(Order $order, float $amount): Order
    {
        $amount = round($amount, 2);

        if ($amount < 0 || $amount > $this->maxTip()) {
            throw new OrderRuleException('Tip must be between ₹0 and ₹'.(int) $this->maxTip().'.', 'tip_out_of_range');
        }

        $updated = DB::transaction(function () use ($order, $amount) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            $reason = $this->blockedReason($locked);
            if ($reason !== null) {
                throw new OrderRuleException($reason, 'tip_not_allowed');
            }

            $oldTip = Money::fromMajor($locked->tip_amount ?? 0);
            $newTip = Money::fromMajor($amount);
            $total = Money::fromMajor($locked->total_amount ?? 0)->sub($oldTip)->add($newTip);

            $meta = is_array($locked->meta) ? $locked->meta : [];
            $meta['tip'] = [
                'amount' => (float) $newTip->major(),
                'updated_at' => now()->toISOString(),
                'source' => 'order_tracking',
            ];

            $locked->update([
                'tip_amount' => $newTip->major(),
                'total_amount' => $total->major(),
                'meta' => $meta,
            ]);

            return $locked->fresh();
        });

        DB::afterCommit(function () use ($updated) {
            BroadcastOrderTracking::dispatch($updated->id, [
                ['type' => 'order_updated'],
            ]);
        });

        return $updated;
    }
}
