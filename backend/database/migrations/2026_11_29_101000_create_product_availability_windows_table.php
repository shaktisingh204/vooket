<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled availability windows for a product (R4-5): a dish that only runs
 * on Sundays, an item that returns in stock on a specific date, a weekend
 * breakfast combo.
 *
 * `type` decides how the other columns are read:
 *  - `weekly`     — `days_of_week` (bitmap 0=Sun..6=Sat) + `starts_at` /
 *                   `ends_at` (daily wall-clock window, nullable = all day).
 *  - `date_range` — `starts_on` / `ends_on` (inclusive date window), plus
 *                   optional `starts_at` / `ends_at` for the time of day.
 *  - `one_off`    — `starts_on` only (or `starts_on` + `ends_on`), with a
 *                   `note` for the customer-facing "Available again at…"
 *                   string.
 *
 * Reading: the product is available when at least one active window covers
 * `now()`, or (back-compat) when no windows exist at all — so adding windows
 * is opt-in and legacy products keep today's behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_availability_windows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('type', 16); // weekly | date_range | one_off
            $table->json('days_of_week')->nullable(); // [0,1,2,…]
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('note', 200)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['product_id', 'is_active'], 'pav_product_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_availability_windows');
    }
};
