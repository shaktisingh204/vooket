<?php

namespace App\Listeners;

use App\Events\OrderReady;
use App\Services\Dispatch\OrderDispatchService;

/**
 * Runs the delivery dispatch flow synchronously when an order becomes READY.
 *
 * Dispatch only touches the database and is fast, so it is kept synchronous
 * to guarantee offers are created for the vendor response (no queue worker
 * is guaranteed to be running). Failures never bubble up and block the
 * vendor status update.
 */
class DispatchOrder
{
    public function handle(OrderReady $event): void
    {
        try {
            $dispatch = app(OrderDispatchService::class);
            $order = $event->order->fresh() ?? $event->order;

            // Same eligibility gate as the requeue command: never offer an
            // order that is unpaid, not yet vendor-accepted, already taken,
            // or outside its scheduled slot.
            if (! $dispatch->isDispatchable($order)) {
                return;
            }

            $dispatch->dispatchForOrder($order);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
