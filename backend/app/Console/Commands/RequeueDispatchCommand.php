<?php

namespace App\Console\Commands;

use App\Models\DispatchLog;
use App\Models\Order;
use App\Services\Dispatch\OrderDispatchService;
use App\Services\OrderStateMachine;
use Illuminate\Console\Command;

/**
 * Expire lapsed delivery offers, then re-attempt delivery dispatch for
 * unassigned, dispatchable orders that exhausted their offer queue (every
 * candidate rejected or expired without anyone accepting).
 *
 * Runs on a schedule; orders with a fresh dispatch attempt within the retry
 * interval are skipped so the command never churns a live offer chain.
 */
class RequeueDispatchCommand extends Command
{
    protected $signature = 'dispatch:requeue';

    protected $description = 'Re-attempt delivery dispatch for unassigned orders with no active offers.';

    public function handle(OrderDispatchService $dispatch): int
    {
        $intervalSeconds = (int) config('dispatch.requeue_interval_seconds', 180);

        // Expire lapsed offers (and offers whose order was cancelled or taken)
        // and promote the next queued candidate, so expiry never depends on
        // the offered partner happening to poll.
        $expired = $dispatch->expireStaleOffers();

        $orders = Order::query()
            ->whereNull('delivery_partner_id')
            // Vendor-accepted orders only; PENDING / PLACED orders are never
            // offered to a partner. Payment, slot timing and per-service
            // statuses are enforced by OrderDispatchService::dispatchBlocker.
            ->whereIn('status', OrderStateMachine::allDispatchableStatuses())
            ->whereDoesntHave('dispatchLogs', fn ($query) => $query->whereIn('status', [DispatchLog::STATUS_PENDING, DispatchLog::STATUS_SENT]))
            ->get();

        $requeued = 0;

        foreach ($orders as $order) {
            if (! $dispatch->isDispatchable($order)) {
                continue;
            }

            $recentAttempt = DispatchLog::query()
                ->where('order_id', $order->id)
                ->where('created_at', '>=', now()->subSeconds($intervalSeconds))
                ->exists();

            if ($recentAttempt) {
                continue;
            }

            $freshOrder = $order->fresh() ?? $order;

            $result = $dispatch->dispatchForOrder($freshOrder);

            if (in_array($result['status'] ?? '', ['offered', 'promoted'], true)) {
                $requeued++;
            }
        }

        $this->info("Expired {$expired} stale offer(s). Requeued {$requeued} order(s).");

        return self::SUCCESS;
    }
}
