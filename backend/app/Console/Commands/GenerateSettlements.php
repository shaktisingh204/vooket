<?php

namespace App\Console\Commands;

use App\Models\Settlement;
use App\Services\PartnerPenaltyService;
use App\Services\SettlementService;
use App\Services\VendorPenaltyService;
use App\Support\SettlementCycle;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Closes the settlement period that ended yesterday, following the configured
 * cycle (daily, or weekly on the settlement day). Driver and delivery-partner
 * earnings are itemised on unpaid settlements; vendor settlements already
 * accrue per period as orders are delivered and are only reported.
 *
 * Scheduled daily. On a weekly cycle it does nothing except on the settlement
 * day. Safe to re-run: earnings already on an open settlement are skipped.
 */
class GenerateSettlements extends Command
{
    protected $signature = 'settlements:generate
        {--date= : Run as if today were this date (YYYY-MM-DD)}';

    protected $description = 'Generate the settlements of the settlement period that closed yesterday (daily or weekly cycle)';

    public function handle(SettlementService $settlementService, VendorPenaltyService $penaltyService): int
    {
        $date = $this->option('date');

        if ($date !== null && (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! strtotime($date))) {
            $this->error('--date must be a date in YYYY-MM-DD form.');

            return self::INVALID;
        }

        $today = $date ? CarbonImmutable::parse($date)->startOfDay() : CarbonImmutable::today();
        $period = SettlementCycle::periodClosedBefore($today);

        if ($period === null) {
            $this->info('No '.SettlementCycle::cycle().' settlement period closed before '.$today->toDateString().'; nothing to generate.');

            return self::SUCCESS;
        }

        $created = $settlementService->generateEarningStatements($period);

        // Vendor penalties that an earlier settlement could not cover are
        // recovered from whatever the vendor has earned since.
        $penaltyVendors = $penaltyService->recoverAllOutstanding();

        $vendorOpen = Settlement::where('party_type', 'vendor')
            ->where('status', SettlementService::STATUS_PROCESSING)
            ->whereDate('period_end', '<=', $period['end']->toDateString())
            ->count();

        $this->info(sprintf(
            'Settlement period %s to %s (%s): %d driver and %d delivery partner settlement(s) generated; %d vendor settlement(s) awaiting payment; penalties recovered for %d vendor(s).',
            $period['start']->toDateString(),
            $period['end']->toDateString(),
            $period['type'],
            $created['driver'],
            $created['delivery_partner'],
            $vendorOpen,
            $penaltyVendors,
        ));

        // Partner / rider penalties carried forward are recovered from the
        // wallet balance earned since (PartnerPenaltyService).
        $penaltyPartners = app(PartnerPenaltyService::class)->recoverAllOutstanding();

        if ($penaltyPartners > 0) {
            $this->info(sprintf('Partner penalties recovered for %d delivery partner(s) / rider(s).', $penaltyPartners));
        }

        return self::SUCCESS;
    }
}
