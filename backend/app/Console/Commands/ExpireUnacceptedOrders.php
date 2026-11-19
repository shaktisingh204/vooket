<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\DeliveryService;
use App\Services\VendorPenaltyService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cancels food/grocery orders the store has not accepted within the
 * acceptance timeout, so a customer is never left waiting on a store that
 * does not respond.
 *
 * The clock starts when the order became actionable for the store (placed,
 * released from its schedule, or paid). Cancelling goes through
 * DeliveryService::cancelOrder (stock, slot, wallet spend and refunds are
 * unwound) as a system cancellation. The store is then charged the "store
 * closed" penalty, but only while its outlet is marked open and inside its
 * operating hours (VendorPenaltyService::chargeForAcceptanceTimeout).
 *
 * A timeout of 0 (orders.vendor_acceptance_timeout_minutes) switches this off.
 */
class ExpireUnacceptedOrders extends Command
{
    protected $signature = 'orders:expire-unaccepted
        {--minutes= : Minutes a store may leave an order unaccepted (defaults to config orders.vendor_acceptance_timeout_minutes)}
        {--limit=200 : Maximum orders to expire per run}';

    protected $description = 'Cancel food/grocery orders the store did not accept in time and charge the store-closed penalty.';

    /** Statuses in which the store has not yet accepted the order. */
    public const AWAITING_STATUSES = ['PENDING', 'PLACED'];

    public function handle(DeliveryService $deliveryService, VendorPenaltyService $penalties): int
    {
        $minutes = (int) ($this->option('minutes') ?? config('orders.vendor_acceptance_timeout_minutes', 10));

        if ($minutes <= 0) {
            $this->info('Vendor acceptance timeout is disabled.');

            return self::SUCCESS;
        }

        $cutoff = now()->subMinutes($minutes);

        $ids = $this->awaiting(Order::query())
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        $expired = 0;
        $charged = 0;

        foreach ($ids as $id) {
            try {
                $cancelled = DB::transaction(function () use ($id, $cutoff, $minutes, $deliveryService, $penalties) {
                    $locked = $this->awaiting(Order::whereKey($id))->lockForUpdate()->first();

                    // Accepted or cancelled since the list was read, or it only
                    // reached the store recently (released, activated or paid).
                    if (! $locked || $penalties->awaitingAcceptanceSince($locked)->gt($cutoff)) {
                        return null;
                    }

                    return $deliveryService->cancelOrder(
                        $locked,
                        null,
                        "Not accepted by the store within {$minutes} minutes"
                    );
                });

                if ($cancelled === null) {
                    continue;
                }

                $expired++;

                // Charged once the cancellation has committed, in its own
                // transaction: a penalty failure never undoes the expiry.
                try {
                    $charged += $penalties->chargeForAcceptanceTimeout($cancelled) !== null ? 1 : 0;
                } catch (\Throwable $e) {
                    report($e);
                }
            } catch (\Throwable $e) {
                report($e);
                $this->warn("Order {$id} could not be expired: {$e->getMessage()}");
            }
        }

        $this->info("Expired {$expired} unaccepted order(s); {$charged} store penalty(ies) recorded.");

        return self::SUCCESS;
    }

    /**
     * Food/grocery orders the store can see and has not accepted.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private function awaiting(Builder $query): Builder
    {
        return $query
            ->whereIn('order_type', ['food', 'grocery'])
            ->whereIn('status', self::AWAITING_STATUSES)
            ->visibleToVendor();
    }
}
