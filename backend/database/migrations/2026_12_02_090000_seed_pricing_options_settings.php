<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Admin-chosen pricing options (Settings > Pricing options), read by
 * App\Services\Pricing\PricingOptionsService.
 *
 * Both rows are seeded with the behaviour the platform already had, so the
 * deploy changes no price:
 *  - Delivery GST on the weather surcharge: off.
 *  - Gold discount applies: before the coupon (on the full item total).
 *
 * Idempotent: an existing row keeps the value an admin saved; only its
 * label, help text and grouping are re-asserted.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = [
            'delivery_gst_on_weather_surcharge' => [
                'label' => 'Apply delivery GST to weather surcharge',
                'help_text' => 'Off: delivery GST is charged on the delivery fee and the extra distance charge only. On: the weather surcharge is added to that amount before delivery GST is worked out. Gold free delivery never removes the weather surcharge or its GST.',
                'value' => '0',
                'type' => 'boolean',
                'options' => null,
                'sort_order' => 1,
            ],
            'gold_discount_applies' => [
                'label' => 'Gold discount applies',
                'help_text' => 'Before coupon: the Gold % is taken on the full item total. After coupon: the Gold % is taken on the item total left after the coupon. The plan\'s maximum discount per order applies either way, and the bill never goes below zero.',
                'value' => 'before_coupon',
                'type' => 'select',
                'options' => json_encode(['before_coupon', 'after_coupon']),
                'sort_order' => 2,
            ],
        ];

        foreach ($rows as $key => $row) {
            $attributes = [
                'group' => 'pricing_options',
                'label' => $row['label'],
                'help_text' => $row['help_text'],
                'type' => $row['type'],
                'options' => $row['options'],
                'is_public' => false,
                'sort_order' => $row['sort_order'],
                'updated_at' => now(),
            ];

            if (DB::table('app_settings')->where('key', $key)->exists()) {
                DB::table('app_settings')->where('key', $key)->update($attributes);

                continue;
            }

            DB::table('app_settings')->insert($attributes + [
                'key' => $key,
                'value' => $row['value'],
                'created_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('app_settings')
            ->whereIn('key', ['delivery_gst_on_weather_surcharge', 'gold_discount_applies'])
            ->delete();
    }
};
