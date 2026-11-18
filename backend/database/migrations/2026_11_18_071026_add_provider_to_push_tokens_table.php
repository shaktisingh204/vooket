<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('push_tokens', 'provider')) {
            return;
        }

        Schema::table('push_tokens', function (Blueprint $table) {
            // Which push service the token belongs to: fcm|expo.
            $table->string('provider', 20)->default('fcm')->after('platform');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('push_tokens', 'provider')) {
            return;
        }

        Schema::table('push_tokens', function (Blueprint $table) {
            $table->dropColumn('provider');
        });
    }
};
