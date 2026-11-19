<?php

namespace App\Console\Commands;

use App\Services\Food\ScheduledFoodOrderService;
use Illuminate\Console\Command;

/**
 * Releases SCHEDULED food orders into the vendor's queue once their release
 * time (slot minus average preparation minus buffer) has come. Until then a
 * scheduled food order is invisible to the vendor and never dispatched.
 */
class ReleaseScheduledFoodOrders extends Command
{
    protected $signature = 'food:release-scheduled-orders {--limit=200 : Maximum orders to release per run}';

    protected $description = 'Release scheduled food orders whose preparation should start now.';

    public function handle(ScheduledFoodOrderService $scheduledOrders): int
    {
        $released = $scheduledOrders->releaseDueOrders((int) $this->option('limit'));

        $this->info("Released {$released} scheduled food order(s).");

        return self::SUCCESS;
    }
}
