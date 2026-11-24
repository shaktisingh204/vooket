<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery distance rules (per zone, global defaults).
 *
 *  - Maximum delivery distance: a restaurant/store farther than this from the
 *    delivery address cannot deliver there.
 *  - Extra distance charge: beyond the base distance, every extra kilometre
 *    adds a separate customer charge ("Extra distance charge" bill line).
 *  - Cash on delivery radius: beyond it only online payment is accepted.
 *
 * The four zone columns extend the existing `zone_delivery_configs` row for
 * each module/mode. NULL means "use the global default", which lives in
 * `app_settings` (group `delivery_distance_rules`) and is editable from the
 * admin Settings screen. The maximum delivery distance and the COD radius
 * are seeded blank (rule off), so no live zone loses outlets or cash on
 * delivery until an admin sets them. `carts` and `orders` get one additive money column
 * for the extra distance charge; it defaults to 0 so every existing cart and
 * order keeps exactly the total it already had.
 *
 * Additive and idempotent: nothing existing is altered or deleted.
 */
return new class extends Migration
{
    public const GROUP = 'delivery_distance_rules';

    public function up(): void
    {
        Schema::table('zone_delivery_configs', function (Blueprint $table) {
            if (! Schema::hasColumn('zone_delivery_configs', 'max_delivery_distance_km')) {
                $table->decimal('max_delivery_distance_km', 8, 2)->nullable();
            }

            if (! Schema::hasColumn('zone_delivery_configs', 'extra_distance_after_km')) {
                $table->decimal('extra_distance_after_km', 8, 2)->nullable();
            }

            if (! Schema::hasColumn('zone_delivery_configs', 'extra_distance_fee_per_km')) {
                $table->decimal('extra_distance_fee_per_km', 12, 2)->nullable();
            }

            if (! Schema::hasColumn('zone_delivery_configs', 'cod_max_distance_km')) {
                $table->decimal('cod_max_distance_km', 8, 2)->nullable();
            }
        });

        foreach (['carts', 'orders'] as $tableName) {
            if (! Schema::hasColumn($tableName, 'extra_distance_fee')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->decimal('extra_distance_fee', 10, 2)->default(0);
                });
            }
        }

        $now = now();
        $existing = DB::table('app_settings')->where('group', self::GROUP)->pluck('key');

        $rows = array_values(array_filter([
            $this->row('delivery_max_distance_km', 'Maximum delivery distance (km)', 'Restaurants and stores farther than this from the delivery address cannot deliver. Leave blank for no limit.', null, 1, $now),
            $this->row('delivery_extra_distance_after_km', 'Base delivery distance (km)', 'Beyond this distance an extra charge per km is added to the bill.', '7', 2, $now),
            $this->row('delivery_extra_distance_fee_per_km', 'Extra charge per km beyond base distance', 'Amount charged to the customer for every km beyond the base distance. 0 means no extra charge.', '0', 3, $now),
            $this->row('delivery_cod_max_distance_km', 'Cash on delivery allowed within (km)', 'Beyond this distance only online payment is accepted. Leave blank to allow cash on delivery at any distance.', null, 4, $now),
        ], fn (array $row): bool => ! $existing->contains($row['key'])));

        if ($rows !== []) {
            DB::table('app_settings')->insertOrIgnore($rows);
        }
    }

    public function down(): void
    {
        DB::table('app_settings')->where('group', self::GROUP)->delete();

        foreach (['carts', 'orders'] as $tableName) {
            if (Schema::hasColumn($tableName, 'extra_distance_fee')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('extra_distance_fee');
                });
            }
        }

        Schema::table('zone_delivery_configs', function (Blueprint $table) {
            foreach (['max_delivery_distance_km', 'extra_distance_after_km', 'extra_distance_fee_per_km', 'cod_max_distance_km'] as $column) {
                if (Schema::hasColumn('zone_delivery_configs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $key, string $label, string $help, ?string $value, int $sortOrder, Carbon $now): array
    {
        return [
            'group' => self::GROUP,
            'key' => $key,
            'label' => $label,
            'help_text' => $help,
            'value' => $value,
            'type' => 'number',
            'is_public' => false,
            'options' => null,
            'sort_order' => $sortOrder,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
};
