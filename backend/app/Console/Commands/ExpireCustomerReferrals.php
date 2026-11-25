<?php

namespace App\Console\Commands;

use App\Services\CustomerReferralService;
use Illuminate\Console\Command;

/**
 * Closes pending customer referrals whose window has ended: qualified in
 * time -> rewarded, otherwise expired.
 */
class ExpireCustomerReferrals extends Command
{
    protected $signature = 'referrals:expire-customer';

    protected $description = 'Reward or expire customer Refer & Earn referrals whose window has ended.';

    public function handle(CustomerReferralService $referrals): int
    {
        $expired = $referrals->expireOverdue();

        $this->info("Expired {$expired} customer referral(s).");

        return self::SUCCESS;
    }
}
