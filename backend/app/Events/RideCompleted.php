<?php

namespace App\Events;

use App\Listeners\AwardIncentivesOnOrderCompleted;
use App\Models\Ride;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * R4-9c: fired after a ride reaches COMPLETED. Used by
 * {@see AwardIncentivesOnOrderCompleted} to decide whether
 * an incentive rule's threshold was crossed.
 */
class RideCompleted
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly Ride $ride) {}
}
