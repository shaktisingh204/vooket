<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Temporary, admin-initiated pauses of a service inside one zone (riots,
 * festivals, bad weather, maintenance).
 *
 * Each row is one pause and doubles as its history entry: who closed it, when,
 * why, when it is planned to reopen and who reopened it (or whether the
 * scheduler did). `service` is food, grocery, ride or all. A pause is active
 * while `reopened_at` is null and `reopens_at` is either null ("until further
 * notice") or still in the future.
 *
 * Additive only: no existing table or row is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded so a database that already has the table (an earlier run
        // under another filename, or a partial run) migrates cleanly.
        if (Schema::hasTable('zone_service_closures')) {
            return;
        }

        Schema::create('zone_service_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zone_id')->constrained('zones')->cascadeOnDelete();
            $table->string('service', 20);
            $table->string('reason_code', 60);
            $table->string('reason_label', 120);
            $table->string('message', 500)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('reopens_at')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->string('reopen_type', 20)->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['zone_id', 'reopened_at']);
            $table->index(['reopened_at', 'reopens_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zone_service_closures');
    }
};
