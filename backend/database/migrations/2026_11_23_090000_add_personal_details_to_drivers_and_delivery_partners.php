<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Residential address of a ride driver / delivery partner, entered by the
     * partner in the delivery app and shown to admins on the personal details
     * card. The profile photo is the account avatar (users.avatar) with the
     * public `profile_photo` KYC document as fallback, so it needs no column.
     */
    public function up(): void
    {
        foreach (['drivers', 'delivery_partners'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('address', 500)->nullable()->after('user_id');
                $table->string('city', 100)->nullable()->after('address');
                $table->string('state', 100)->nullable()->after('city');
                $table->string('pincode', 10)->nullable()->after('state');
            });
        }
    }

    public function down(): void
    {
        foreach (['drivers', 'delivery_partners'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn(['address', 'city', 'state', 'pincode']);
            });
        }
    }
};
