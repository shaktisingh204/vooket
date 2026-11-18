<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A NULL driver share means "no zone commission override": the ride
     * commission comes from the global admin setting (app_settings
     * ride_commission). Previously the column defaulted to 80, so every zone
     * rule saved without a commission silently charged 20%.
     */
    public function up(): void
    {
        Schema::table('fare_rules', function (Blueprint $table) {
            $table->decimal('driver_earn_percentage', 5, 2)->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        DB::table('fare_rules')->whereNull('driver_earn_percentage')->update(['driver_earn_percentage' => 80]);

        Schema::table('fare_rules', function (Blueprint $table) {
            $table->decimal('driver_earn_percentage', 5, 2)->nullable(false)->default(80)->change();
        });
    }
};
