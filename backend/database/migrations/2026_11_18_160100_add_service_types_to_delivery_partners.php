<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A delivery partner can now serve several verticals (food AND grocery).
 * `service_types` holds the full set; the legacy `service_type` column stays
 * as the partner's primary vertical (kept in sync by the model) so existing
 * reads keep working.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('delivery_partners', 'service_types')) {
            Schema::table('delivery_partners', function (Blueprint $table) {
                $table->json('service_types')->nullable()->after('service_type');
            });
        }

        DB::table('delivery_partners')
            ->whereNull('service_types')
            ->orderBy('id')
            ->select(['id', 'service_type'])
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('delivery_partners')->where('id', $row->id)->update([
                        'service_types' => json_encode([$row->service_type ?: 'food']),
                    ]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('delivery_partners', 'service_types')) {
            Schema::table('delivery_partners', function (Blueprint $table) {
                $table->dropColumn('service_types');
            });
        }
    }
};
