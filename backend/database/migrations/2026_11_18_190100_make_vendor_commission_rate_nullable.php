<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A NULL vendor commission rate means "no negotiated override": the
     * commission is resolved from the current commission rules / platform
     * defaults when each order settles instead of a rate frozen at approval.
     */
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->decimal('commission_rate', 5, 2)->nullable()->default(15)->change();
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->decimal('commission_rate', 5, 2)->nullable(false)->default(15)->change();
        });
    }
};
