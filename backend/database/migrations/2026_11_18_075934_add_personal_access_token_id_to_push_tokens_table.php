<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ties a push token to the Sanctum session that registered it, so a device
     * stops receiving pushes once that session is revoked or expires (logout,
     * refresh rotation, password reset, revoke-all, expiry) even when the app
     * never got the chance to call DELETE /push-tokens.
     */
    public function up(): void
    {
        if (Schema::hasColumn('push_tokens', 'personal_access_token_id')) {
            return;
        }

        Schema::table('push_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('personal_access_token_id')->nullable()->after('user_id')->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('push_tokens', 'personal_access_token_id')) {
            return;
        }

        Schema::table('push_tokens', function (Blueprint $table) {
            $table->dropIndex(['personal_access_token_id']);
            $table->dropColumn('personal_access_token_id');
        });
    }
};
