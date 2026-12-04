<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            // Fee the business owes to list on Vooket. Default comes from
            // config('onboarding.fee_amount'); nullable so a waiver stays null.
            $table->decimal('onboarding_fee_total', 10, 2)->nullable()->after('is_dark_store');
            // 'prepay' or 'emi'. Null until the vendor picks.
            $table->string('onboarding_fee_mode', 16)->nullable()->after('onboarding_fee_total');
            // Number of EMI installments when mode='emi' (3, 6, 12…).
            $table->unsignedSmallInteger('onboarding_fee_emi_months')->nullable()->after('onboarding_fee_mode');
            // Per-installment amount when mode='emi' (total / months).
            $table->decimal('onboarding_fee_per_installment', 10, 2)->nullable()->after('onboarding_fee_emi_months');
            // Running total of installments + prepay that have been collected.
            $table->decimal('onboarding_fee_paid', 10, 2)->default(0)->after('onboarding_fee_per_installment');
            // Lifecycle: pending (not chosen) → prepaid | emi_active → completed.
            $table->string('onboarding_fee_status', 20)->default('pending')->after('onboarding_fee_paid');
            $table->timestamp('onboarding_fee_chosen_at')->nullable()->after('onboarding_fee_status');
            $table->timestamp('onboarding_fee_completed_at')->nullable()->after('onboarding_fee_chosen_at');
        });

        // One row per installment or prepay invoice. Paid status drives the
        // running total on `vendors.onboarding_fee_paid`.
        Schema::create('vendor_fee_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();
            $table->string('kind', 16); // 'prepay' | 'emi'
            $table->unsignedSmallInteger('installment_number')->nullable();
            $table->decimal('amount', 10, 2);
            $table->string('status', 16)->default('pending'); // pending | paid | failed | waived
            $table->string('source', 24)->nullable(); // 'razorpay' | 'payout_deduction' | 'manual' | 'mock'
            $table->string('gateway_order_id')->nullable();
            $table->string('gateway_payment_id')->nullable();
            // When kind='emi' and source='payout_deduction', the settling payout.
            $table->foreignId('payout_id')->nullable()->constrained('payouts')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['vendor_id', 'status']);
            $table->index(['vendor_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_fee_invoices');
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn([
                'onboarding_fee_total',
                'onboarding_fee_mode',
                'onboarding_fee_emi_months',
                'onboarding_fee_per_installment',
                'onboarding_fee_paid',
                'onboarding_fee_status',
                'onboarding_fee_chosen_at',
                'onboarding_fee_completed_at',
            ]);
        });
    }
};
