<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R4-4: aggregate counters on vendor_ad_campaigns so the admin review panel
 * and the vendor Grow dashboard can read campaign performance without
 * re-aggregating the vendor_ad_impressions log on every request. The
 * VendorAdImpressionService increments them atomically.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_ad_campaigns', function (Blueprint $table) {
            if (! Schema::hasColumn('vendor_ad_campaigns', 'impressions_count')) {
                $table->unsignedBigInteger('impressions_count')->default(0)->after('status');
            }
            if (! Schema::hasColumn('vendor_ad_campaigns', 'clicks_count')) {
                $table->unsignedBigInteger('clicks_count')->default(0)->after('impressions_count');
            }
            if (! Schema::hasColumn('vendor_ad_campaigns', 'orders_count')) {
                $table->unsignedBigInteger('orders_count')->default(0)->after('clicks_count');
            }
        });

        // R4-4: optional billing_cycle_days on the plan catalog. The vendor
        // SubscriptionController falls back to 30 when the column is absent;
        // adding it here lets admin override the cycle per plan.
        Schema::table('vendor_subscription_plans', function (Blueprint $table) {
            if (! Schema::hasColumn('vendor_subscription_plans', 'billing_cycle_days')) {
                $table->unsignedSmallInteger('billing_cycle_days')->default(30)->after('annual_price');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vendor_ad_campaigns', function (Blueprint $table) {
            foreach (['impressions_count', 'clicks_count', 'orders_count'] as $column) {
                if (Schema::hasColumn('vendor_ad_campaigns', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('vendor_subscription_plans', function (Blueprint $table) {
            if (Schema::hasColumn('vendor_subscription_plans', 'billing_cycle_days')) {
                $table->dropColumn('billing_cycle_days');
            }
        });
    }
};
