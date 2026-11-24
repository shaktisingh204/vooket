<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The round-3 geography, zone-pause and saved-restaurant migrations first ran
 * on their feature branches (some under other filenames). Running them again
 * on a database that already has their tables and columns must be a no-op,
 * not a "table already exists" / "duplicate column" failure.
 */
class Cr3MigrationsRerunTest extends TestCase
{
    use RefreshDatabase;

    public function test_cr3_schema_migrations_can_run_again_on_an_already_migrated_database(): void
    {
        foreach ([
            '2026_11_27_090000_create_zone_service_closures_table.php',
            '2026_11_27_120000_create_favourite_restaurants_table.php',
            '2026_11_28_090000_create_districts_table.php',
            '2026_11_28_090100_add_geography_columns_to_zones_vendors_and_outlets.php',
            '2026_11_28_090200_backfill_districts_from_zone_locations.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        foreach (['zones', 'vendors', 'restaurants', 'stores'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'district_id'), $table.'.district_id');
            $this->assertTrue(Schema::hasColumn($table, 'state_id'), $table.'.state_id');
        }
        $this->assertTrue(Schema::hasTable('districts'));
    }

    public function test_geography_columns_are_added_back_when_only_some_exist(): void
    {
        // A partial run: the zones ALTER landed, the outlet ones did not.
        Schema::table('stores', function ($table) {
            $table->dropConstrainedForeignId('district_id');
        });

        (require database_path('migrations/2026_11_28_090100_add_geography_columns_to_zones_vendors_and_outlets.php'))->up();

        $this->assertTrue(Schema::hasColumn('stores', 'district_id'));
    }
}
