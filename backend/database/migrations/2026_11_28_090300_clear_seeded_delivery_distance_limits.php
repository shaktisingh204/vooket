<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An earlier build of the delivery distance rules migration seeded a 10 km
 * maximum delivery distance and a 5 km cash on delivery radius as global
 * defaults. Every zone without its own override inherited them the moment
 * the migration ran, which blocked outlets farther than 10 km and cash on
 * delivery beyond 5 km in live zones.
 *
 * Where those two settings still hold the untouched seeded value, clear them
 * so the rules stay off until an admin turns them on. A value an admin saved
 * (any other value, or one edited after it was seeded) is left alone.
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private const SEEDED = [
        'delivery_max_distance_km' => '10',
        'delivery_cod_max_distance_km' => '5',
    ];

    public function up(): void
    {
        foreach (self::SEEDED as $key => $seeded) {
            DB::table('app_settings')
                ->where('group', 'delivery_distance_rules')
                ->where('key', $key)
                ->where('value', $seeded)
                ->whereColumn('updated_at', 'created_at')
                ->update(['value' => null]);
        }
    }

    public function down(): void
    {
        // Nothing to restore: the old defaults were the problem.
    }
};
