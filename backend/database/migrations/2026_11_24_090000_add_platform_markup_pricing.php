<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor pricing with an automatic platform markup.
 *
 * Vendors enter their actual price (`vendor_price`, stored unchanged); the
 * customer price (`price`) is derived from it with the platform markup and
 * the whole-rupee rounding rule. `products.markup_rate` set means the product
 * is markup-priced; NULL means it still uses the legacy model (the stored
 * price is the customer price and the commission rules apply).
 *
 * Existing rows are backfilled with vendor_price = price but are NOT
 * re-priced: no customer price changes until an operator runs
 * `php artisan pricing:apply-markup` (with `--dry-run` to preview first).
 *
 * Order lines snapshot vendor_unit_price / customer_unit_price /
 * markup_amount (per unit) and the markup_rate used, so payouts and the
 * platform's markup revenue never depend on later catalogue edits.
 */
return new class extends Migration
{
    public const GROUP = 'pricing';

    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('vendor_price', 10, 2)->nullable()->after('price');
            $table->decimal('markup_rate', 6, 2)->nullable()->after('vendor_price');
            $table->boolean('markup_capped_at_mrp')->default(false)->after('markup_rate');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->decimal('vendor_price', 10, 2)->nullable()->after('price');
        });

        Schema::table('variation_option_values', function (Blueprint $table) {
            $table->decimal('vendor_price_adjustment', 10, 2)->nullable()->after('price_adjustment');
        });

        Schema::table('vendors', function (Blueprint $table) {
            $table->decimal('price_markup_rate', 6, 2)->nullable();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('vendor_unit_price', 10, 2)->nullable()->after('unit_price');
            $table->decimal('customer_unit_price', 10, 2)->nullable()->after('vendor_unit_price');
            $table->decimal('markup_amount', 10, 2)->default(0)->after('customer_unit_price');
            $table->decimal('markup_rate', 6, 2)->nullable()->after('markup_amount');
        });

        DB::table('products')->whereNull('vendor_price')->update(['vendor_price' => DB::raw('price')]);
        DB::table('product_variants')->whereNull('vendor_price')->update(['vendor_price' => DB::raw('price')]);
        DB::table('variation_option_values')->whereNull('vendor_price_adjustment')
            ->update(['vendor_price_adjustment' => DB::raw('price_adjustment')]);

        $now = now();
        $existing = DB::table('app_settings')->where('group', self::GROUP)->pluck('key');

        $rows = array_filter([
            $this->row('markup_enabled', 'Automatic platform markup', 'When on, vendor prices are marked up automatically to give the customer price.', '1', 'boolean', 1, $now),
            $this->row('markup_percent', 'Platform markup %', 'Added on top of the vendor price. Default 20.', '20', 'number', 2, $now),
            $this->row('food_markup_percent', 'Food markup % (override)', 'Leave empty to use the platform markup.', null, 'number', 3, $now),
            $this->row('grocery_markup_percent', 'Grocery markup % (override)', 'Leave empty to use the platform markup.', null, 'number', 4, $now),
            $this->row('markup_stack_commission', 'Also charge commission on markup-priced items', 'Off: the vendor receives the full vendor price and the markup is the platform revenue.', '0', 'boolean', 5, $now),
        ], fn (array $row): bool => ! $existing->contains($row['key']));

        DB::table('app_settings')->insertOrIgnore(array_values($rows));
    }

    public function down(): void
    {
        DB::table('app_settings')->where('group', self::GROUP)->whereIn('key', [
            'markup_enabled', 'markup_percent', 'food_markup_percent', 'grocery_markup_percent', 'markup_stack_commission',
        ])->delete();

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['vendor_unit_price', 'customer_unit_price', 'markup_amount', 'markup_rate']);
        });

        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn('price_markup_rate');
        });

        Schema::table('variation_option_values', function (Blueprint $table) {
            $table->dropColumn('vendor_price_adjustment');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('vendor_price');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['vendor_price', 'markup_rate', 'markup_capped_at_mrp']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $key, string $label, string $help, ?string $value, string $type, int $sortOrder, mixed $now): array
    {
        return [
            'group' => self::GROUP,
            'key' => $key,
            'label' => $label,
            'help_text' => $help,
            'value' => $value,
            'type' => $type,
            'is_public' => false,
            'options' => null,
            'sort_order' => $sortOrder,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
};
