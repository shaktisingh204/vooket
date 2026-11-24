<?php

use App\Services\Geography\DistrictBackfillService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Map every existing zone's free-text state/city (e.g. Balasore, Soro,
     * Bhadrak in Odisha) onto the new State/District rows, then copy the
     * zone's State/District onto its vendors, restaurants and stores.
     *
     * Safe to re-run: rows that already have a district are left alone. The
     * same logic is available as `php artisan geography:backfill-districts`.
     */
    public function up(): void
    {
        app(DistrictBackfillService::class)->run();
    }

    public function down(): void
    {
        // Data backfill only; the columns are dropped by the schema migration.
    }
};
