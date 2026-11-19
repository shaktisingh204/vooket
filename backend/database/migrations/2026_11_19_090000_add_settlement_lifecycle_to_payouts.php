<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settlement lifecycle: a payout marked paid now closes the settlements it
 * covers.
 *
 * - `settlement_payouts` links each paid payout to the settlements it paid,
 *   with the amount applied to each, so one payout can close several daily
 *   settlements and one settlement can be paid across several payouts.
 * - `settlements.amount_paid` keeps the running total, so "due" is the unpaid
 *   remainder and drops as payouts are marked paid.
 * - `payouts.utr` stores the bank reference (UTR) of the manual transfer. It is
 *   unique, so one bank transfer cannot be recorded against two payouts.
 * - `payouts.paid_by` records which admin marked the payout paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settlements', function (Blueprint $table) {
            $table->decimal('amount_paid', 12, 2)->default(0)->after('net_payable');
        });

        Schema::table('payouts', function (Blueprint $table) {
            $table->string('utr', 40)->nullable()->unique()->after('provider_reference');
            $table->foreignId('paid_by')->nullable()->after('processed_at')->constrained('users')->nullOnDelete();
        });

        Schema::create('settlement_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('settlement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payout_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();
            $table->unique(['settlement_id', 'payout_id']);
            $table->index('payout_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_payouts');

        Schema::table('payouts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paid_by');
            $table->dropUnique(['utr']);
            $table->dropColumn('utr');
        });

        Schema::table('settlements', function (Blueprint $table) {
            $table->dropColumn('amount_paid');
        });
    }
};
