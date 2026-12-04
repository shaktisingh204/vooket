<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\OrderRerouteAttempt;
use App\Services\OrderRerouteService;
use Illuminate\Console\Command;

/**
 * R4-7: for orders the vendor has not accepted within the configured
 * acceptance window, record a timeout reroute attempt (and pick a candidate
 * vendor when one is available). The order transfer itself is driven
 * manually by an admin from the reroute attempts console.
 */
class RerouteStaleOrdersCommand extends Command
{
    protected $signature = 'vooket:reroute-stale-orders';

    protected $description = 'Record reroute attempts for orders the vendor has not accepted within the acceptance timeout.';

    public function handle(OrderRerouteService $reroute): int
    {
        $timeout = (int) config('dispatch.vendor_accept_timeout_seconds', 120);
        $cutoff = now()->sub($timeout, 'seconds');

        // NOTE: directive names `placed_at`, which is not a column on orders;
        // the codebase treats `created_at` as the placed timestamp (see
        // OrderBillService / ActiveOrderController).
        Order::query()
            ->whereIn('status', ['PLACED', 'PENDING_VENDOR_ACCEPT'])
            ->where('created_at', '<', $cutoff)
            ->get()
            ->each(function (Order $order) use ($reroute) {
                try {
                    $reroute->attemptReroute($order, OrderRerouteAttempt::REASON_TIMEOUT);
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        return self::SUCCESS;
    }
}
