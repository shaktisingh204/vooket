<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Commission corrections become their own append-only rows instead of
 * rewriting the commission. Commissions that an earlier release already
 * marked reversed are backfilled with the matching reversal entry so the
 * net figure (commission_amount minus reversals) stays correct.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_reversals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commission_id')->constrained('commissions')->restrictOnDelete();
            $table->string('reversal_key', 120);
            $table->decimal('amount', 12, 2);
            $table->decimal('ratio', 9, 6)->nullable();
            $table->string('reason')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['commission_id', 'reversal_key']);
            $table->index(['reference_type', 'reference_id']);
        });

        $this->backfillLegacyReversals();
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_reversals');
    }

    private function backfillLegacyReversals(): void
    {
        $legacy = DB::table('commissions')
            ->whereRaw("LOWER(status) IN ('reversed', 'partially_reversed')")
            ->get(['id', 'source_type', 'source_id', 'commission_amount', 'status', 'gross_amount']);

        foreach ($legacy as $commission) {
            $commissionAmount = (float) $commission->commission_amount;
            $ratio = 1.0;

            if (strtolower((string) $commission->status) === 'partially_reversed') {
                $ratio = $this->refundedRatio($commission);
            }

            $amount = round(min($commissionAmount, $commissionAmount * $ratio), 2);

            if ($amount <= 0) {
                continue;
            }

            DB::table('commission_reversals')->insert([
                'commission_id' => $commission->id,
                'reversal_key' => 'legacy-status:'.strtolower((string) $commission->status),
                'amount' => $amount,
                'ratio' => round($ratio, 6),
                'reason' => 'Backfilled from the commission status written before reversals were append-only',
                'created_at' => now(),
            ]);
        }
    }

    /**
     * Share of the order refunded by completed refunds, capped at 1.
     */
    private function refundedRatio(object $commission): float
    {
        if ($commission->source_type !== 'order') {
            return 0.0;
        }

        $orderTotal = (float) DB::table('orders')->where('id', $commission->source_id)->value('total_amount');

        if ($orderTotal <= 0) {
            return 0.0;
        }

        $refunded = (float) DB::table('refunds')
            ->where('refundable_type', 'App\\Models\\Order')
            ->where('refundable_id', $commission->source_id)
            ->whereRaw("UPPER(status) = 'COMPLETED'")
            ->sum('amount');

        return min(1.0, $refunded / $orderTotal);
    }
};
