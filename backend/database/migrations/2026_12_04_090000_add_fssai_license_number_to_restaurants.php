<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The FSSAI licence number printed on the restaurant page (under the name
 * and in the menu footer). A licence belongs to the premises, so it lives on
 * the outlet; the vendor's KYC `fssai_number` stays the source a new or
 * single outlet is filled from (see Vendor::syncOutletFssai).
 *
 * Additive and idempotent. Existing outlets are backfilled from their
 * vendor's KYC number when it is a valid 14-digit licence.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('restaurants', 'fssai_license_number')) {
            Schema::table('restaurants', function (Blueprint $table) {
                $table->string('fssai_license_number', 14)->nullable()->after('phone');
            });
        }

        DB::table('vendors')
            ->whereNotNull('fssai_number')
            ->select(['id', 'fssai_number'])
            ->orderBy('id')
            ->chunkById(500, function ($vendors) {
                foreach ($vendors as $vendor) {
                    $digits = preg_replace('/\s+/', '', (string) $vendor->fssai_number);

                    if (! preg_match('/^\d{14}$/', $digits)) {
                        continue;
                    }

                    DB::table('restaurants')
                        ->where('vendor_id', $vendor->id)
                        ->whereNull('fssai_license_number')
                        ->update(['fssai_license_number' => $digits]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('restaurants', 'fssai_license_number')) {
            Schema::table('restaurants', function (Blueprint $table) {
                $table->dropColumn('fssai_license_number');
            });
        }
    }
};
