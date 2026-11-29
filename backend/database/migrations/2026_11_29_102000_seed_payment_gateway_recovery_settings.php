<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Seeds the per-order payment-gateway recovery settings (R4-2a): a
 * configurable percentage of every vendor payout is withheld so the vendor
 * carries the cost of the Razorpay/UPI fee we pay on their behalf.
 *
 * Both settings are seeded as disabled defaults (0% and online-only) so
 * nothing changes until an admin turns the feature on from the Settings UI.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('app_settings')->insertOrIgnore([
            [
                'group' => 'payouts',
                'key' => 'pg_recovery_percent',
                'label' => 'Payment gateway recovery %',
                'value' => '0',
                'type' => 'number',
                'sort_order' => 10,
                'options' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'group' => 'payouts',
                'key' => 'pg_recovery_applies_to',
                'label' => 'PG recovery applies to',
                'value' => 'online_only',
                'type' => 'select',
                'sort_order' => 11,
                'options' => json_encode(['online_only', 'all']),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('app_settings')
            ->where('group', 'payouts')
            ->whereIn('key', ['pg_recovery_percent', 'pg_recovery_applies_to'])
            ->delete();
    }
};
