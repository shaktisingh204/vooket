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
        // Each column is guarded: these migrations first ran on cr3/stores
        // under 2026_11_27_00000x names, and MySQL DDL does not roll back, so
        // a re-run (renamed file or a partial run) must skip what exists.
        $this->addForeign('zones', 'state_id', 'states', 'city');
        $this->addForeign('zones', 'district_id', 'districts', 'state_id');

        $this->addForeign('vendors', 'state_id', 'states', 'zone_id');
        $this->addForeign('vendors', 'district_id', 'districts', 'state_id');

        foreach (['restaurants', 'stores'] as $outletTable) {
            $this->addForeign($outletTable, 'zone_id', 'zones', 'longitude');
            $this->addForeign($outletTable, 'state_id', 'states', 'zone_id');
            $this->addForeign($outletTable, 'district_id', 'districts', 'state_id');
        }
    }

    private function addForeign(string $tableName, string $column, string $references, string $after): void
    {
        if (Schema::hasColumn($tableName, $column)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($column, $references, $after) {
            $table->foreignId($column)->nullable()->after($after)->constrained($references)->nullOnDelete();
        });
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
