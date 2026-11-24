<?php

namespace App\Console\Commands;

use App\Services\Maps\ZoneClosureService;
use Illuminate\Console\Command;

/**
 * Reopens zone service pauses whose planned reopen time has passed.
 *
 * A pause already stops applying the moment its reopen time passes; this
 * command records the automatic reopen in the pause log (reopen_type =
 * scheduled) and bumps the zone configuration version so customer clients
 * refresh their listings.
 */
class ReopenDueZoneClosures extends Command
{
    protected $signature = 'zones:reopen-due-closures';

    protected $description = 'Reopen zone service pauses whose planned reopen time has passed.';

    public function handle(ZoneClosureService $closures): int
    {
        $reopened = $closures->reopenDue();

        $this->info("Reopened {$reopened} zone service pause(s).");

        return self::SUCCESS;
    }
}
