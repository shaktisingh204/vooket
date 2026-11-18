<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Set when a capture arrived for a payable that was already fully
            // paid (double capture). Such payments are auto-refunded and never
            // count toward the payable's paid amount.
            $table->unsignedBigInteger('duplicate_of_payment_id')->nullable()->after('idempotency_key');
            $table->index('duplicate_of_payment_id');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['duplicate_of_payment_id']);
            $table->dropColumn('duplicate_of_payment_id');
        });
    }
};
