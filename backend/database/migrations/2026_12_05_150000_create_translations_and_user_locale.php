<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R4-10: backend-owned translations for user-visible strings (push bodies,
 * support templates, SMS, OTP mails) + a preferred locale on the user so
 * the dispatcher can pick the right catalogue row.
 *
 * Client-side strings are handled by i18next catalogues in each app; this
 * migration only addresses the subset the backend emits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('translations', function (Blueprint $table) {
            $table->id();
            $table->string('namespace', 32); // notification | support | sms | mail | generic
            $table->string('key');
            $table->string('locale', 8);
            $table->string('title')->nullable();
            $table->text('body');
            $table->timestamps();

            $table->unique(['namespace', 'key', 'locale'], 'translations_lookup_unique');
        });

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'preferred_locale')) {
                $table->string('preferred_locale', 8)->nullable()->after('user_type');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'preferred_locale')) {
                $table->dropColumn('preferred_locale');
            }
        });

        Schema::dropIfExists('translations');
    }
};
