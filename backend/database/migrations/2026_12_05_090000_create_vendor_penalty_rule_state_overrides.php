<?php

use App\Models\VendorPenaltyRule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-state override of {@see VendorPenaltyRule} amounts (R4-2b):
 * Delhi can charge a different amount from Gujarat for the same reason.
 *
 * When computing a penalty for a vendor whose `state_id` matches an active
 * override row of the same rule, the override's `amount` wins. A missing or
 * disabled override falls back to the rule's own `amount`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_penalty_rule_state_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('vendor_penalty_rules')->cascadeOnDelete();
            $table->foreignId('state_id')->constrained('states')->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['rule_id', 'state_id'], 'vendor_pen_rule_state_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_penalty_rule_state_overrides');
    }
};
