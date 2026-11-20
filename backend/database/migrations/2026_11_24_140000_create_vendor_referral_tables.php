<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Restaurant / store referral programme.
 *
 * - vendor_referral_rules: one admin-editable rule per referrer type
 *   (vendor, delivery_partner, driver): whether the type may refer, the fixed
 *   incentive and the qualifying condition (N delivered orders within D days
 *   of the referred vendor's approval). Defaults are seeded idempotently.
 * - vendor_referrals: one row per referred vendor (`referred_vendor_id` is
 *   unique, so a restaurant can only ever be referred once). The rule in force
 *   when the referral is recorded is snapshotted on the row, so a later rule
 *   change never alters a referral already promised.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vendor_referral_rules')) {
            Schema::create('vendor_referral_rules', function (Blueprint $table) {
                $table->id();
                $table->string('referrer_type', 30)->unique(); // vendor | delivery_partner | driver
                $table->boolean('is_enabled')->default(true);
                $table->decimal('incentive_amount', 10, 2)->default(0);
                $table->unsignedInteger('min_delivered_orders')->default(10);
                $table->unsignedInteger('window_days')->default(60);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('vendor_referrals')) {
            Schema::create('vendor_referrals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('referrer_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('referrer_type', 30);
                $table->string('referral_code', 20);
                $table->foreignId('referred_vendor_id')->unique()->constrained('vendors')->cascadeOnDelete();
                $table->foreignId('referred_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('status', 20)->default('pending'); // pending | approved | completed | rejected | expired
                $table->string('source', 20)->default('registration'); // registration | admin
                $table->decimal('incentive_amount', 10, 2)->default(0);
                $table->unsignedInteger('required_orders')->default(10);
                $table->unsignedInteger('window_days')->default(60);
                $table->unsignedInteger('qualifying_orders')->default(0);
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->string('rejection_reason', 500)->nullable();
                $table->unsignedBigInteger('wallet_transaction_id')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['referrer_user_id', 'status']);
                $table->index(['status', 'expires_at']);
                $table->index(['referrer_type', 'status']);
            });
        }

        $this->seedDefaultRules();
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_referrals');
        Schema::dropIfExists('vendor_referral_rules');
    }

    /**
     * Defaults: every referrer type may refer, ₹500 once the referred vendor
     * delivers 10 orders within 60 days of approval. insertOrIgnore keeps any
     * rule an admin already edited.
     */
    private function seedDefaultRules(): void
    {
        $now = now();

        DB::table('vendor_referral_rules')->insertOrIgnore(array_map(fn (string $type) => [
            'referrer_type' => $type,
            'is_enabled' => true,
            'incentive_amount' => 500,
            'min_delivered_orders' => 10,
            'window_days' => 60,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['vendor', 'delivery_partner', 'driver']));
    }
};
