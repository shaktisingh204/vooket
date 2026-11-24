<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets an admin turn a delivery distance rule OFF for one zone even while
 * the global default is on. The column lists the rules switched off for the
 * zone/module/mode row (`max_delivery_distance`, `extra_distance_charge`,
 * `cod_radius`). NULL (every existing row) keeps today's behaviour: each
 * rule uses the zone's own value, or the global default when blank.
 *
 * Additive and idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('zone_delivery_configs', 'distance_rules_off')) {
            Schema::table('zone_delivery_configs', function (Blueprint $table) {
                $table->json('distance_rules_off')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('zone_delivery_configs', 'distance_rules_off')) {
            Schema::table('zone_delivery_configs', function (Blueprint $table) {
                $table->dropColumn('distance_rules_off');
            });
        }
    }
};
