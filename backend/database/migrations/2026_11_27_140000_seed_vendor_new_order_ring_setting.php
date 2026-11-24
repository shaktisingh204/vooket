<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Admin-configurable length of the new-order ring in the vendor panel and
     * vendor app: a new order keeps ringing for this many minutes or until
     * the store accepts, rejects or acknowledges it.
     * Read by App\Support\VendorOrderAlertSettings.
     */
    public function up(): void
    {
        $now = now();

        DB::table('app_settings')->insertOrIgnore([
            'group' => 'vendor',
            'key' => 'vendor_new_order_ring_minutes',
            'label' => 'New Order Ring (minutes)',
            'help_text' => 'How long the store panel and store app keep ringing for a new order that has not been accepted, rejected or acknowledged. Between 1 and 30 minutes.',
            'value' => '5',
            'type' => 'number',
            'is_public' => false,
            'sort_order' => 20,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('app_settings')->where('key', 'vendor_new_order_ring_minutes')->delete();
    }
};
