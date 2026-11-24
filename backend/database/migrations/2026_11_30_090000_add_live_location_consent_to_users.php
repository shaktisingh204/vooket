<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer's answer to "Share your live location with your delivery
 * partner / driver while this order or ride is active": null = not asked yet,
 * true = allowed, false = declined. POST /customer/location is refused unless
 * it is true.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('live_location_consent')->nullable();
            $table->timestamp('live_location_consent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['live_location_consent', 'live_location_consent_at']);
        });
    }
};
