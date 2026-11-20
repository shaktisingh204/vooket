<?php

namespace App\Console\Commands;

use App\Services\FleetReferralService;
use Illuminate\Console\Command;

/**
 * Closes approved partner / rider referrals whose qualifying window has
 * ended: completed in time -> credited, otherwise expired.
 */
class ExpireFleetReferrals extends Command
{
    protected $signature = 'referrals:expire-fleet';

    protected $description = 'Complete or expire partner / rider referrals whose qualifying window has ended.';

    public function handle(FleetReferralService $referrals): int
    {
        $expired = $referrals->expireOverdue();

        $this->info("Expired {$expired} partner / rider referral(s).");

        return self::SUCCESS;
    }
}
