<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Admin-configurable threshold of the automatic COD rule: after this many
     * cancellations by the customer (food / grocery orders and rides), cash on
     * delivery and cash rides are disabled for them. 0 switches the rule off.
     * Read by App\Services\CodCancellationRuleService.
     */
    public function up(): void
    {
        $now = now();

        DB::table('app_settings')->insertOrIgnore([
            'group' => 'payment',
            'key' => 'cod_disable_after_cancellations',
            'label' => 'Disable COD After Cancellations',
            'help_text' => 'Cash on delivery and cash rides are turned off automatically for a customer who cancels this many of their own orders or rides (any reason). An admin can turn COD back on from the customer page. 0 switches the rule off.',
            'value' => '2',
            'type' => 'number',
            'is_public' => false,
            'sort_order' => 4,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('app_settings')->where('key', 'cod_disable_after_cancellations')->delete();
    }
};
