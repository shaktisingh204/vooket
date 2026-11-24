<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Meals a dish fits (breakfast, lunch, snacks, dinner) for the
     * time-of-day "Picked for you" rail. `meal_times_inferred` marks tags
     * filled in from the dish name rather than chosen by the vendor or admin,
     * so they are re-inferred when the dish is renamed. Existing rows are
     * filled by `php artisan products:infer-meal-times --only-empty`.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'meal_times')) {
                $table->json('meal_times')->nullable()->after('is_veg');
            }

            if (! Schema::hasColumn('products', 'meal_times_inferred')) {
                $table->boolean('meal_times_inferred')->default(false)->after('meal_times');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['meal_times', 'meal_times_inferred']);
        });
    }
};
