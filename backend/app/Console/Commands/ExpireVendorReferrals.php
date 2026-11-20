<?php

namespace App\Console\Commands;

use App\Services\VendorReferralService;
use Illuminate\Console\Command;

/**
 * Closes approved restaurant referrals whose qualifying window has ended:
 * a referral whose vendor reached the required delivered orders in time is
 * completed (and the referrer credited), the rest expire.
 */
class ExpireVendorReferrals extends Command
{
    protected $signature = 'referrals:expire-vendor';

    protected $description = 'Complete or expire restaurant referrals whose qualifying window has ended.';

    public function handle(VendorReferralService $referrals): int
    {
        $expired = $referrals->expireOverdue();

        $this->info("Expired {$expired} restaurant referral(s).");

        return self::SUCCESS;
    }
}
