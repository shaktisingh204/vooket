<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MySQL rejected two values the refund flow writes (strict mode), so refunds
 * failed there while passing on SQLite:
 * - refunds.reason was varchar(30); automatic refunds record reasons such as
 *   "Automatic refund: duplicate payment";
 * - orders.refund_status was enum('pending','completed','failed'); a partial
 *   refund records 'partial'.
 * SQLite does not enforce either limit, so only MySQL/MariaDB are altered.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        Schema::table('refunds', function (Blueprint $table) {
            $table->string('reason', 255)->nullable()->change();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('refund_status', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Narrowing again would truncate recorded refund reasons.
    }
};
