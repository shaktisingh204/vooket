<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The spec treats each zone as carrying its own default commission % that
 * admin uses when approving a new vendor inside that zone. Food and grocery
 * get their own columns so an operator can keep different economics per
 * service (ride uses fare_rules.driver_earn_percentage and is intentionally
 * not duplicated here).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zones', function (Blueprint $table) {
            $table->decimal('default_food_commission_percent', 5, 2)->nullable()->after('ride_enabled');
            $table->decimal('default_grocery_commission_percent', 5, 2)->nullable()->after('default_food_commission_percent');
        });
    }

    public function down(): void
    {
        Schema::table('zones', function (Blueprint $table) {
            $table->dropColumn(['default_food_commission_percent', 'default_grocery_commission_percent']);
        });
    }
};
