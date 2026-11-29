<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Seeds the admin-tunable daily-cancellation cap for partners / drivers
 * (R4-9d) and a matching default penalty reason. Both rows are inserted
 * disabled-by-default: the cap is 3 but the reason is left is_enabled=false
 * and auto_apply=false until admin reviews the amount and switches it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('app_settings')->insertOrIgnore([
            'group' => 'partner_penalties',
            'key' => 'daily_cancel_cap',
            'label' => 'Daily cancellation cap',
            'value' => '3',
            'type' => 'number',
            'sort_order' => 20,
            'options' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('partner_penalty_reasons')->insertOrIgnore([
            'code' => 'daily_cancel_cap',
            'label' => 'Daily cancellation cap exceeded',
            'description' => 'Fires once per day when the partner crosses the admin-set cancellation cap.',
            'applies_to' => 'all',
            'charge_type' => 'fixed',
            'amount' => 0,
            'min_amount' => 0,
            'max_amount' => 0,
            'is_enabled' => false,
            'requires_note' => false,
            'auto_trigger' => 'daily_cancel_cap',
            'auto_apply' => false,
            'is_system' => true,
            'sort_order' => 90,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('app_settings')
            ->where('group', 'partner_penalties')
            ->where('key', 'daily_cancel_cap')
            ->delete();

        DB::table('partner_penalty_reasons')
            ->where('code', 'daily_cancel_cap')
            ->delete();
    }
};
