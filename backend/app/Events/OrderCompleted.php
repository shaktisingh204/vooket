<?php

namespace App\Events;

use App\Listeners\AwardIncentivesOnOrderCompleted;
use App\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * R4-9c: fired after an order reaches its terminal delivered state. Used
 * by {@see AwardIncentivesOnOrderCompleted} to decide
 * whether an incentive rule's threshold was crossed.
 */
class OrderCompleted
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly Order $order) {}
}
