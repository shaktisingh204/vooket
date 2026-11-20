<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fare rules point at real service zones by id. Older rules typed the
     * zone as free text (a zone code or name); those that match a zone are
     * rewritten to its id. Keys that match no zone are left untouched (the
     * fare engine still resolves a zone code) and show as unknown in admin.
     *
     * A zone code wins over another zone's name when both match a key.
     *
     * Rewriting can leave two active rules for one vehicle type in a zone
     * (say one keyed by id and one by name). Only one is kept active: the
     * newest rule the fare engine could already resolve (keyed by zone id or
     * code, or global), so the price riders were paying does not change; a
     * rule matched only by zone name is kept only when nothing else prices
     * that vehicle in the zone.
     */
    public function up(): void
    {
        $zones = DB::table('zones')->orderBy('id')->get(['id', 'code', 'name']);
        $byId = [];
        $byCode = [];
        $byName = [];

        foreach ($zones as $zone) {
            $byId[(string) $zone->id] = (string) $zone->id;

            if (filled($zone->code)) {
                $byCode[mb_strtolower(trim((string) $zone->code))] ??= (string) $zone->id;
            }

            if (filled($zone->name)) {
                $byName[mb_strtolower(trim((string) $zone->name))] ??= (string) $zone->id;
            }
        }

        // Rules matched only by zone name were never applied by the fare engine.
        $nameOnly = [];
        $rules = DB::table('fare_rules')->whereNotNull('zone_id')->get(['id', 'zone_id']);

        foreach ($rules as $rule) {
            $key = trim((string) $rule->zone_id);
            $lower = mb_strtolower($key);
            $zoneId = match (true) {
                $key === '' => null,
                isset($byId[$key]) => $byId[$key],
                isset($byCode[$lower]) => $byCode[$lower],
                isset($byName[$lower]) => $byName[$lower],
                default => $key,
            };

            if ($key !== '' && ! isset($byId[$key]) && ! isset($byCode[$lower]) && isset($byName[$lower])) {
                $nameOnly[$rule->id] = true;
            }

            if ($zoneId !== $rule->zone_id) {
                DB::table('fare_rules')->where('id', $rule->id)->update(['zone_id' => $zoneId]);
            }
        }

        $active = DB::table('fare_rules')->where('is_active', true)
            ->orderByDesc('id')
            ->get(['id', 'vehicle_type_id', 'zone_id'])
            ->sortBy(fn ($rule) => isset($nameOnly[$rule->id]) ? 1 : 0)
            ->values();
        $kept = [];

        foreach ($active as $rule) {
            $scope = $rule->vehicle_type_id.'|'.($rule->zone_id ?? 'global');

            if (isset($kept[$scope])) {
                DB::table('fare_rules')->where('id', $rule->id)->update(['is_active' => false]);

                continue;
            }

            $kept[$scope] = true;
        }

        Schema::table('fare_rules', function (Blueprint $table) {
            $table->index(['zone_id', 'vehicle_type_id', 'is_active'], 'fare_rules_zone_vehicle_active_index');
        });
    }

    public function down(): void
    {
        Schema::table('fare_rules', function (Blueprint $table) {
            $table->dropIndex('fare_rules_zone_vehicle_active_index');
        });
    }
};
