<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ordering customer's last device location, reported by the customer
 * apps only while they have an active order or ride (POST /customer/location)
 * and shown on the admin live map next to partners and drivers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('live_latitude', 10, 7)->nullable();
            $table->decimal('live_longitude', 10, 7)->nullable();
            $table->decimal('live_location_accuracy', 8, 2)->nullable();
            $table->timestamp('live_location_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['live_latitude', 'live_longitude', 'live_location_accuracy', 'live_location_at']);
        });
    }
};
