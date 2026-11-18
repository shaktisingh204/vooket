<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Split product availability into two independent flags:
 *
 *  - manual_available: the vendor/admin "available" toggle.
 *  - in_stock: maintained by InventoryService from tracked stock
 *    (quantity - reserved_quantity > 0).
 *
 * products.is_available stays the effective, customer-facing flag
 * (manual_available AND in_stock), so every existing catalogue/cart/order
 * reader keeps working unchanged. Variants get their own in_stock flag.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('manual_available')->default(true)->after('is_available');
            $table->boolean('in_stock')->default(true)->after('manual_available');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->boolean('in_stock')->default(true)->after('is_active');
        });

        DB::table('products')->update(['manual_available' => DB::raw('is_available')]);

        $soldOutProductIds = DB::table('inventories')
            ->where('track_inventory', true)
            ->whereNull('product_variant_id')
            ->whereColumn('quantity', '<=', 'reserved_quantity')
            ->pluck('product_id')
            ->all();

        foreach (array_chunk($soldOutProductIds, 500) as $chunk) {
            // The old code flipped is_available off whenever stock hit zero,
            // so a sold-out product's "unavailable" is treated as stock-driven:
            // it comes back automatically once the vendor restocks.
            DB::table('products')->whereIn('id', $chunk)->update([
                'in_stock' => false,
                'manual_available' => true,
                'is_available' => false,
            ]);
        }

        $soldOutVariantIds = DB::table('inventories')
            ->where('track_inventory', true)
            ->whereNotNull('product_variant_id')
            ->whereColumn('quantity', '<=', 'reserved_quantity')
            ->pluck('product_variant_id')
            ->all();

        foreach (array_chunk($soldOutVariantIds, 500) as $chunk) {
            DB::table('product_variants')->whereIn('id', $chunk)->update(['in_stock' => false]);
        }
    }

    public function down(): void
    {
        DB::table('products')->update([
            'is_available' => DB::raw('manual_available'),
        ]);

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('in_stock');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['manual_available', 'in_stock']);
        });
    }
};
