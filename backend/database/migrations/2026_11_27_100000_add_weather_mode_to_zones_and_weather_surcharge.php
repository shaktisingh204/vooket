<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-zone weather mode (Normal / Rain / Heavy rain / Extreme heat).
 *
 * While a zone is in a weather mode the customer home shows a weather banner,
 * delivery ETAs get the zone's buffer and the active DeliveryFeeRule
 * `weather_surcharge` is added to the bill as its own line. The surcharge is
 * frozen on the cart quote and the order, like packaging and handling.
 *
 * Purely additive: every new column has a default, so existing zones stay in
 * normal mode and existing carts/orders keep a zero surcharge.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zones', function (Blueprint $table) {
            if (! Schema::hasColumn('zones', 'weather_mode')) {
                $table->string('weather_mode', 20)->default('normal');
            }
            if (! Schema::hasColumn('zones', 'weather_eta_buffer_minutes')) {
                $table->unsignedSmallInteger('weather_eta_buffer_minutes')->default(0);
            }
            if (! Schema::hasColumn('zones', 'weather_message')) {
                $table->string('weather_message', 255)->nullable();
            }
            if (! Schema::hasColumn('zones', 'weather_updated_at')) {
                $table->timestamp('weather_updated_at')->nullable();
            }
            if (! Schema::hasColumn('zones', 'weather_updated_by')) {
                $table->unsignedBigInteger('weather_updated_by')->nullable();
            }
        });

        Schema::table('carts', function (Blueprint $table) {
            if (! Schema::hasColumn('carts', 'weather_surcharge')) {
                $table->decimal('weather_surcharge', 10, 2)->default(0);
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'weather_surcharge')) {
                $table->decimal('weather_surcharge', 10, 2)->default(0);
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'weather_surcharge')) {
                $table->dropColumn('weather_surcharge');
            }
        });

        Schema::table('carts', function (Blueprint $table) {
            if (Schema::hasColumn('carts', 'weather_surcharge')) {
                $table->dropColumn('weather_surcharge');
            }
        });

        Schema::table('zones', function (Blueprint $table) {
            foreach (['weather_updated_by', 'weather_updated_at', 'weather_message', 'weather_eta_buffer_minutes', 'weather_mode'] as $column) {
                if (Schema::hasColumn('zones', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
