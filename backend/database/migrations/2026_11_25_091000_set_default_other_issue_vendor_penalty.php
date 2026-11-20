<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Client request: vendors are charged a penalty for "other issues" too.
 *
 * The rule was seeded at ₹0 (amount left to the admin), so an automatic
 * "other issue" rejection charged nothing. It now defaults to a fixed ₹50,
 * the same as an out-of-stock rejection. Only a rule no admin has edited
 * (updated_by NULL, amount still 0) is changed; an admin can set any amount,
 * a free allowance per month, or switch it off in Admin -> Penalty rules.
 */
return new class extends Migration
{
    public const DEFAULT_AMOUNT = 50;

    public function up(): void
    {
        $now = now();

        $updated = DB::table('vendor_penalty_rules')
            ->where('reason', 'other')
            ->whereNull('updated_by')
            ->where('amount', '<=', 0)
            ->update(['charge_type' => 'fixed', 'amount' => self::DEFAULT_AMOUNT, 'updated_at' => $now]);

        if ($updated === 0 && ! DB::table('vendor_penalty_rules')->where('reason', 'other')->exists()) {
            DB::table('vendor_penalty_rules')->insertOrIgnore([
                'reason' => 'other',
                'is_enabled' => true,
                'charge_type' => 'fixed',
                'amount' => self::DEFAULT_AMOUNT,
                'min_amount' => null,
                'max_amount' => null,
                'free_per_month' => 0,
                'applies_to' => 'all',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('vendor_penalty_rules')
            ->where('reason', 'other')
            ->whereNull('updated_by')
            ->where('amount', self::DEFAULT_AMOUNT)
            ->update(['amount' => 0, 'updated_at' => now()]);
    }
};
