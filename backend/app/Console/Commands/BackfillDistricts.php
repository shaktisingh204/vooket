<?php

namespace App\Console\Commands;

use App\Services\Geography\DistrictBackfillService;
use Illuminate\Console\Command;

class BackfillDistricts extends Command
{
    protected $signature = 'geography:backfill-districts';

    protected $description = 'Link zones to State/District rows from their state/city text, then copy them onto vendors, restaurants and stores.';

    public function handle(DistrictBackfillService $backfill): int
    {
        $summary = $backfill->run();

        $this->table(
            ['Zones', 'Vendors', 'Restaurants', 'Stores'],
            [[$summary['zones'], $summary['vendors'], $summary['restaurants'], $summary['stores']]]
        );

        $this->info('District backfill complete. Rows that already had a district were not changed.');

        if ($summary['unmapped'] !== []) {
            $this->warn('These zones still have no district (set it in Admin > Zones so vendors can pick them): '.implode(', ', $summary['unmapped']));
        }

        return self::SUCCESS;
    }
}
