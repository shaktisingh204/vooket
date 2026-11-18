<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Seed the admin-controlled cash handling settings. With
     * `cash_float_required` off (default), partners and drivers can complete
     * COD orders / cash rides without pre-funding their wallet; the cash is
     * booked as a payable (negative wallet balance) up to the limit.
     */
    public function up(): void
    {
        $now = now();

        DB::table('app_settings')->insertOrIgnore([
            [
                'group' => 'partner_payout',
                'key' => 'cash_float_required',
                'label' => 'Require Cash Float',
                'help_text' => 'When on, delivery partners and drivers must pre-fund their wallet with the full cash amount before completing a cash job.',
                'value' => '0',
                'type' => 'boolean',
                'is_public' => false,
                'sort_order' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'group' => 'partner_payout',
                'key' => 'cash_negative_balance_limit',
                'label' => 'Cash Payable Limit',
                'help_text' => 'Maximum cash a delivery partner or driver may owe the platform (negative wallet balance) when a cash float is not required.',
                'value' => '5000',
                'type' => 'number',
                'is_public' => false,
                'sort_order' => 3,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('app_settings')->whereIn('key', ['cash_float_required', 'cash_negative_balance_limit'])->delete();
    }
};
