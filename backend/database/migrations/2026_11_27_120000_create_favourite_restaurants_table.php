<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restaurants a customer saved with the bookmark on the listing card or the
 * restaurant page ("Saved restaurants" in the profile).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded so a database that already has the table (an earlier run
        // under another filename, or a partial run) migrates cleanly.
        if (Schema::hasTable('favourite_restaurants')) {
            return;
        }

        Schema::create('favourite_restaurants', function (Blueprint $table) {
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
        Schema::dropIfExists('favourite_restaurants');
    }
};
