<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partner / rider referral programme: approved delivery partners and riders
 * refer NEW delivery partners and riders.
 *
 * - fleet_referral_rules: one admin-editable rule per referred type
 *   (delivery_partner, driver): whether it is open, the fixed incentive and
 *   the qualifying condition (N completed deliveries / rides within D days of
 *   the new partner's approval). Defaults are seeded idempotently.
 * - fleet_referrals: one row per referred profile (`referred_type` +
 *   `referred_profile_id` unique, so a partner can only be referred once).
 *   The rule in force when the referral is recorded is snapshotted on the row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fleet_referral_rules')) {
            Schema::create('fleet_referral_rules', function (Blueprint $table) {
                $table->id();
                $table->string('referred_type', 30)->unique(); // delivery_partner | driver
                $table->boolean('is_enabled')->default(true);
                $table->decimal('incentive_amount', 10, 2)->default(0);
                $table->unsignedInteger('min_completed_jobs')->default(20);
                $table->unsignedInteger('window_days')->default(30);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('fleet_referrals')) {
            Schema::create('fleet_referrals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('referrer_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('referrer_type', 30); // delivery_partner | driver
                $table->string('referral_code', 20);
                $table->string('referred_type', 30); // delivery_partner | driver
                $table->unsignedBigInteger('referred_profile_id');
                $table->foreignId('referred_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('status', 20)->default('pending'); // pending | approved | completed | rejected | expired
                $table->string('source', 20)->default('registration'); // registration | admin
                $table->decimal('incentive_amount', 10, 2)->default(0);
                $table->unsignedInteger('required_jobs')->default(20);
                $table->unsignedInteger('window_days')->default(30);
                $table->unsignedInteger('qualifying_jobs')->default(0);
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->string('rejection_reason', 500)->nullable();
                $table->unsignedBigInteger('wallet_transaction_id')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['referred_type', 'referred_profile_id']);
                $table->index(['referrer_user_id', 'status']);
                $table->index(['status', 'expires_at']);
            });
        }

        $now = now();

        DB::table('fleet_referral_rules')->insertOrIgnore([
            [
                'referred_type' => 'delivery_partner',
                'is_enabled' => true,
                'incentive_amount' => 300,
                'min_completed_jobs' => 20,
                'window_days' => 30,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'referred_type' => 'driver',
                'is_enabled' => true,
                'incentive_amount' => 300,
                'min_completed_jobs' => 20,
                'window_days' => 30,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('fleet_referrals');
        Schema::dropIfExists('fleet_referral_rules');
    }
};
