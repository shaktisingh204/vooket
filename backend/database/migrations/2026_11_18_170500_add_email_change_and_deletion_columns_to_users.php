<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'pending_email')) {
                $table->string('pending_email')->nullable();
            }
            if (! Schema::hasColumn('users', 'pending_email_code')) {
                $table->string('pending_email_code')->nullable();
            }
            if (! Schema::hasColumn('users', 'pending_email_expires_at')) {
                $table->timestamp('pending_email_expires_at')->nullable();
            }
            if (! Schema::hasColumn('users', 'anonymized_at')) {
                $table->timestamp('anonymized_at')->nullable();
            }
            if (! Schema::hasColumn('users', 'deletion_reason')) {
                $table->string('deletion_reason', 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['pending_email', 'pending_email_code', 'pending_email_expires_at', 'anonymized_at', 'deletion_reason'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
