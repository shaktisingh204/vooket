<?php

namespace App\Providers;

use App\Events\OrderCompleted;
use App\Events\RideCompleted;
use App\Listeners\AwardIncentivesOnOrderCompleted;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

/**
 * R4-9c wiring: route order/ride completion events through the incentive
 * evaluator so admin-configured rules can pay out automatically.
 */
class EventServiceProvider extends ServiceProvider
{
    /**
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        OrderCompleted::class => [
            AwardIncentivesOnOrderCompleted::class,
        ],
        RideCompleted::class => [
            AwardIncentivesOnOrderCompleted::class,
        ],
    ];

    public function shouldDiscoverEvents(): bool
    {
        return false;
    }
}
