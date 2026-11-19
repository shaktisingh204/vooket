<?php

namespace App\Console\Commands;

use App\Services\SettlementService;
use Illuminate\Console\Command;

class LinkPaidPayoutsToSettlements extends Command
{
    protected $signature = 'settlements:link-payouts';

    protected $description = 'Link payouts marked paid before settlement linking to the settlements they paid (safe to re-run)';

    public function handle(SettlementService $settlementService): int
    {
        $linked = $settlementService->linkUnlinkedPaidPayouts();

        $this->info("Linked {$linked} paid payout(s) to settlements.");

        return self::SUCCESS;
    }
}
