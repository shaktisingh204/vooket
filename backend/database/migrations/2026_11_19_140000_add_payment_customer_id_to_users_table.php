<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The payment gateway's customer id (e.g. Razorpay `cust_…`) that holds a
     * customer's tokenised saved cards. Created lazily the first time saved
     * cards are used; never exposed through the API.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('payment_customer_id', 64)->nullable()->after('remember_token');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('payment_customer_id');
        });
    }
};
