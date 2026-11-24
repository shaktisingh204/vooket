<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Link zones to a State and District, and give vendors, restaurants and
     * stores the same State -> District -> Zone columns so admin lists can be
     * filtered by location. Every column is nullable, so existing rows stay
     * valid until the backfill runs.
     */
    public function up(): void
    {
        Schema::table('zones', function (Blueprint $table) {
            $table->foreignId('state_id')->nullable()->after('city')->constrained('states')->nullOnDelete();
            $table->foreignId('district_id')->nullable()->after('state_id')->constrained('districts')->nullOnDelete();
        });

        Schema::table('vendors', function (Blueprint $table) {
            $table->foreignId('state_id')->nullable()->after('zone_id')->constrained('states')->nullOnDelete();
            $table->foreignId('district_id')->nullable()->after('state_id')->constrained('districts')->nullOnDelete();
        });

        foreach (['restaurants', 'stores'] as $outletTable) {
            Schema::table($outletTable, function (Blueprint $table) {
                $table->foreignId('zone_id')->nullable()->after('longitude')->constrained('zones')->nullOnDelete();
                $table->foreignId('state_id')->nullable()->after('zone_id')->constrained('states')->nullOnDelete();
                $table->foreignId('district_id')->nullable()->after('state_id')->constrained('districts')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['restaurants', 'stores'] as $outletTable) {
            Schema::table($outletTable, function (Blueprint $table) {
                $table->dropConstrainedForeignId('district_id');
                $table->dropConstrainedForeignId('state_id');
                $table->dropConstrainedForeignId('zone_id');
            });
        }

        Schema::table('vendors', function (Blueprint $table) {
            $table->dropConstrainedForeignId('district_id');
            $table->dropConstrainedForeignId('state_id');
        });

        Schema::table('zones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('district_id');
            $table->dropConstrainedForeignId('state_id');
        });
    }
};
