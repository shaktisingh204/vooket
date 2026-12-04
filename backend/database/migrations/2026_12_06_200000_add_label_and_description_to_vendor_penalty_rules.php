<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lets admins add their own penalty rules alongside the three built-in ones.
 *
 * - `label` is the human-readable name (what vendors see on their statement).
 * - `description` lets admins annotate when a rule should be applied.
 * - `is_system` marks the built-in reasons (out_of_stock, store_closed, other)
 *   so the UI prevents them from being deleted; admin-created rules are not
 *   system rules and can be edited or removed freely.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_penalty_rules', function (Blueprint $table) {
            $table->string('label', 120)->nullable()->after('reason');
            $table->string('description', 500)->nullable()->after('label');
            $table->boolean('is_system')->default(false)->after('description');
        });

        $defaults = [
            'out_of_stock' => ['label' => 'Out of stock', 'description' => 'Vendor rejected or cancelled an order, or removed items, because they were unavailable.'],
            'store_closed' => ['label' => 'Store closed / too busy', 'description' => 'Vendor rejected for being closed or too busy, or let an order expire while marked open within hours.'],
            'other' => ['label' => 'Other issue', 'description' => 'Any other vendor-side issue. Admins enter the amount each time.'],
        ];

        foreach ($defaults as $reason => $cols) {
            DB::table('vendor_penalty_rules')
                ->where('reason', $reason)
                ->update([
                    'label' => $cols['label'],
                    'description' => $cols['description'],
                    'is_system' => true,
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('vendor_penalty_rules', function (Blueprint $table) {
            $table->dropColumn(['label', 'description', 'is_system']);
        });
    }
};
