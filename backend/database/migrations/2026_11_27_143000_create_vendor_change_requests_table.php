<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor changes that wait for an admin before they apply: new operating
 * hours, and a changed payout bank account (the first account a vendor adds
 * is saved straight away).
 *
 * `payload` (the requested values) and `previous` (the values in force when
 * the request was made) are stored encrypted because a bank request carries
 * a full account number.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vendor_change_requests')) {
            return;
        }

        Schema::create('vendor_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30); // opening_hours | bank_details
            $table->string('status', 20)->default('pending'); // pending | approved | rejected | superseded | cancelled
            $table->text('payload');
            $table->text('previous')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();

            $table->index(['vendor_id', 'type', 'status']);
            $table->index(['status', 'type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_change_requests');
    }
};
