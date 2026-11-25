<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Refer & Earn.
 *
 * - referral_rules (the `customer` row): adds the qualifying window
 *   (`window_days`: the referee must complete the qualifying order within N
 *   days of joining), how long after joining a code can still be applied
 *   (`apply_within_days`), and the per-referrer caps (number of rewarded
 *   referrals and total ₹ earned; null = no cap).
 * - referrals: snapshots the rule on each row (both reward amounts, required
 *   orders, minimum order value, expiry), records the device / IP the referee
 *   joined from (fraud checks), the qualifying order and both wallet
 *   transactions, and admin review fields. `referee_id` becomes unique so a
 *   customer can be referred (and rewarded) only once.
 * - users.signup_device_id: the app/browser install id the account was
 *   created from, used to block same-device referrals.
 *
 * Additive only; every column is nullable or defaulted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('referral_rules', function (Blueprint $table) {
            if (! Schema::hasColumn('referral_rules', 'window_days')) {
                $table->unsignedInteger('window_days')->default(30)->after('min_order_amount_threshold');
            }
            if (! Schema::hasColumn('referral_rules', 'apply_within_days')) {
                $table->unsignedInteger('apply_within_days')->default(7)->after('window_days');
            }
            if (! Schema::hasColumn('referral_rules', 'max_rewards_per_referrer')) {
                $table->unsignedInteger('max_rewards_per_referrer')->nullable()->after('apply_within_days');
            }
            if (! Schema::hasColumn('referral_rules', 'max_earnings_per_referrer')) {
                $table->decimal('max_earnings_per_referrer', 10, 2)->nullable()->after('max_rewards_per_referrer');
            }
            if (! Schema::hasColumn('referral_rules', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->after('is_active')->constrained('users')->nullOnDelete();
            }
        });

        Schema::table('referrals', function (Blueprint $table) {
            if (! Schema::hasColumn('referrals', 'referrer_reward')) {
                $table->decimal('referrer_reward', 10, 2)->default(0)->after('award_type');
            }
            if (! Schema::hasColumn('referrals', 'referee_reward')) {
                $table->decimal('referee_reward', 10, 2)->default(0)->after('referrer_reward');
            }
            if (! Schema::hasColumn('referrals', 'required_orders')) {
                $table->unsignedInteger('required_orders')->default(1)->after('referee_reward');
            }
            if (! Schema::hasColumn('referrals', 'min_order_amount')) {
                $table->decimal('min_order_amount', 10, 2)->default(0)->after('required_orders');
            }
            if (! Schema::hasColumn('referrals', 'source')) {
                $table->string('source', 20)->default('signup')->after('min_order_amount'); // signup | applied | admin
            }
            if (! Schema::hasColumn('referrals', 'device_id')) {
                $table->string('device_id', 100)->nullable()->after('source')->index();
            }
            if (! Schema::hasColumn('referrals', 'signup_ip')) {
                $table->string('signup_ip', 45)->nullable()->after('device_id');
            }
            if (! Schema::hasColumn('referrals', 'expires_at')) {
                $table->timestamp('expires_at')->nullable()->after('signup_ip');
            }
            if (! Schema::hasColumn('referrals', 'qualifying_order_id')) {
                $table->unsignedBigInteger('qualifying_order_id')->nullable()->after('expires_at');
            }
            if (! Schema::hasColumn('referrals', 'referrer_transaction_id')) {
                $table->unsignedBigInteger('referrer_transaction_id')->nullable()->after('qualifying_order_id');
            }
            if (! Schema::hasColumn('referrals', 'referee_transaction_id')) {
                $table->unsignedBigInteger('referee_transaction_id')->nullable()->after('referrer_transaction_id');
            }
            if (! Schema::hasColumn('referrals', 'referrer_capped')) {
                $table->boolean('referrer_capped')->default(false)->after('referee_transaction_id');
            }
            if (! Schema::hasColumn('referrals', 'rejection_reason')) {
                $table->string('rejection_reason', 500)->nullable()->after('referrer_capped');
            }
            if (! Schema::hasColumn('referrals', 'reviewed_by')) {
                $table->foreignId('reviewed_by')->nullable()->after('rejection_reason')->constrained('users')->nullOnDelete();
            }
        });

        if (! $this->hasIndex('referrals', 'referrals_status_expires_at_index')) {
            Schema::table('referrals', fn (Blueprint $table) => $table->index(['status', 'expires_at']));
        }

        // One referral (and so one reward) per referee. Earlier code never
        // wrote referral rows, but keep the oldest row if duplicates exist.
        if (! $this->hasIndex('referrals', 'referrals_referee_id_unique')) {
            $duplicates = DB::table('referrals')
                ->select('referee_id', DB::raw('MIN(id) as keep_id'))
                ->groupBy('referee_id')
                ->havingRaw('COUNT(*) > 1')
                ->get();

            foreach ($duplicates as $row) {
                DB::table('referrals')->where('referee_id', $row->referee_id)->where('id', '<>', $row->keep_id)->delete();
            }

            Schema::table('referrals', fn (Blueprint $table) => $table->unique('referee_id'));
        }

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'signup_device_id')) {
                $table->string('signup_device_id', 100)->nullable()->after('referred_by')->index();
            }
        });

        // The customer programme row: create it when the platform has none.
        if (! DB::table('referral_rules')->where('user_type', 'customer')->exists()) {
            $now = now();
            DB::table('referral_rules')->insert([
                'user_type' => 'customer',
                'referrer_reward' => 100,
                'referee_reward' => 50,
                'reward_type' => 'wallet',
                'min_orders_for_reward' => 1,
                'min_order_amount_threshold' => 100,
                'window_days' => 30,
                'apply_within_days' => 7,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'signup_device_id')) {
                $table->dropIndex(['signup_device_id']);
                $table->dropColumn('signup_device_id');
            }
        });

        Schema::table('referrals', function (Blueprint $table) {
            $table->dropUnique(['referee_id']);
            $table->dropIndex(['status', 'expires_at']);
            $table->dropIndex(['device_id']);
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn([
                'referrer_reward', 'referee_reward', 'required_orders', 'min_order_amount', 'source', 'device_id',
                'signup_ip', 'expires_at', 'qualifying_order_id', 'referrer_transaction_id', 'referee_transaction_id',
                'referrer_capped', 'rejection_reason',
            ]);
        });

        Schema::table('referral_rules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn(['window_days', 'apply_within_days', 'max_rewards_per_referrer', 'max_earnings_per_referrer']);
        });
    }

    private function hasIndex(string $table, string $index): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $i) => $i['name'] === $index);
    }
};
