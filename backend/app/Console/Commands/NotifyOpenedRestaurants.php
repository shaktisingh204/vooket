<?php

namespace App\Console\Commands;

use App\Services\Food\RestaurantOpenAlertService;
use Illuminate\Console\Command;

/**
 * Sends the one-time "restaurant is open now" alert to customers who asked
 * to be notified, for every subscribed restaurant that has opened.
 */
class NotifyOpenedRestaurants extends Command
{
    protected $signature = 'food:notify-opened-restaurants {--limit=500 : Maximum restaurants to check per run}';

    protected $description = 'Notify customers subscribed to a closed restaurant once it opens.';

    public function handle(RestaurantOpenAlertService $alerts): int
    {
        $sent = $alerts->notifyOpenedRestaurants((int) $this->option('limit'));

        $this->info("Sent {$sent} restaurant-open alert(s).");

        return self::SUCCESS;
    }
}
