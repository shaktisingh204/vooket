<?php

use App\Support\MealTimes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Admin-configurable meal windows (Settings > recommendations) that decide
     * whether the customer Food home shows breakfast, lunch, evening snack or
     * dinner picks. Read by App\Support\MealTimes.
     *
     * Idempotent: an existing row keeps the windows the admin already saved;
     * only its label, help text and grouping are re-asserted.
     */
    public function up(): void
    {
        $attributes = [
            'group' => 'recommendations',
            'label' => 'Meal time windows',
            'help_text' => 'When the Food home switches between breakfast, lunch, evening snack and dinner picks (24-hour India time). A window that ends before it starts runs past midnight.',
            'type' => 'json',
            'is_public' => false,
            'sort_order' => 10,
            'updated_at' => now(),
        ];

        if (DB::table('app_settings')->where('key', MealTimes::SETTING_KEY)->exists()) {
            DB::table('app_settings')->where('key', MealTimes::SETTING_KEY)->update($attributes);

            return;
        }

        DB::table('app_settings')->insert($attributes + [
            'key' => MealTimes::SETTING_KEY,
            'value' => json_encode(MealTimes::DEFAULT_WINDOWS),
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_settings')->where('key', MealTimes::SETTING_KEY)->delete();
    }
};
