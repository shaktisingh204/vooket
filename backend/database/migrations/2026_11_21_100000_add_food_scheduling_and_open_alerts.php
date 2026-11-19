<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled food orders and "notify me when open" alerts.
 *
 * - restaurants.supports_scheduling: the restaurant takes orders for a later
 *   delivery slot (on by default; a vendor/admin can switch it off).
 * - carts.scheduled_for: the delivery slot a food cart is being prepared for.
 * - orders.scheduled_release_at: when a SCHEDULED food order is released into
 *   the vendor's queue (slot start minus preparation time minus a buffer).
 * - restaurant_open_subscriptions: one-time "tell me when it opens" alerts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->boolean('supports_scheduling')->default(true);
        });

        Schema::table('carts', function (Blueprint $table) {
            $table->timestamp('scheduled_for')->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('scheduled_release_at')->nullable();
            $table->index(['order_type', 'status', 'scheduled_release_at'], 'orders_scheduled_release_index');
        });

        Schema::create('restaurant_open_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'restaurant_id']);
            $table->index('restaurant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_open_subscriptions');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_scheduled_release_index');
            $table->dropColumn('scheduled_release_at');
        });

        Schema::table('carts', function (Blueprint $table) {
            $table->dropColumn('scheduled_for');
        });

        Schema::table('restaurants', function (Blueprint $table) {
            $table->dropColumn('supports_scheduling');
        });
    }
};
