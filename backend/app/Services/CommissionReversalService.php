<?php

namespace App\Services;

use App\Models\Commission;
use App\Models\CommissionReversal;
use App\Models\Order;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Books refunds against platform commission as append-only reversal entries.
 *
 * The commission row keeps the amount that was originally earned; every
 * correction is a CommissionReversal keyed by its cause, so replaying the same
 * refund never reverses twice. The commission's `status` label is moved to
 * `partially_reversed` / `reversed` only as a summary of those entries.
 */
class CommissionReversalService
{
    /**
     * Reverse the commission share of an order refund.
     *
     * With `$cumulative` false, `$refundAmount` is one refund and its share
     * of the commission is reversed. With `$cumulative` true it is the
     * order's total refunded amount and only the part not yet reversed is
     * booked (the reconciliation path).
     *
     * @return list<CommissionReversal>
     */
    public function reverseForOrderRefund(
        Order $order,
        float $refundAmount,
        string $reversalKey,
        bool $cumulative = false,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $recordedBy = null,
    ): array {
        if ($refundAmount <= 0) {
            return [];
        }

        $orderTotal = max(0.0001, (float) $order->total_amount);
        $isFull = abs($refundAmount - (float) $order->total_amount) < 0.005;
        $ratio = min(1.0, $refundAmount / $orderTotal);

        $commissions = Commission::where('source_type', 'order')
            ->where('source_id', $order->id)
            ->lockForUpdate()
            ->get();

        $booked = [];

        foreach ($commissions as $commission) {
            $commissionPaise = $this->paise($commission->commission_amount);
            $alreadyPaise = $this->paise($commission->reversedTotal());
            $remainingPaise = max(0, $commissionPaise - $alreadyPaise);

            if ($remainingPaise === 0) {
                continue;
            }

            $sharePaise = (int) round($commissionPaise * $ratio);
            $amountPaise = match (true) {
                $isFull => $remainingPaise,
                $cumulative => max(0, $sharePaise - $alreadyPaise),
                default => min($remainingPaise, $sharePaise),
            };

            $reversal = $this->book($commission, $reversalKey, $amountPaise, $ratio, $referenceType, $referenceId, $recordedBy);

            if ($reversal !== null) {
                $booked[] = $reversal;
            }
        }

        return $booked;
    }

    /**
     * Book one reversal entry (idempotent per commission and key) and move
     * the commission's summary label to match the entries.
     */
    public function book(
        Commission $commission,
        string $reversalKey,
        int $amountPaise,
        ?float $ratio = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $recordedBy = null,
        ?string $reason = null,
    ): ?CommissionReversal {
        if ($amountPaise <= 0) {
            return null;
        }

        if ($commission->reversals()->where('reversal_key', $reversalKey)->exists()) {
            return null;
        }

        try {
            $reversal = DB::transaction(fn () => $commission->reversals()->create([
                'reversal_key' => $reversalKey,
                'amount' => number_format($amountPaise / 100, 2, '.', ''),
                'ratio' => $ratio !== null ? round($ratio, 6) : null,
                'reason' => $reason ?? 'Refund',
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'recorded_by' => $recordedBy,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        $this->syncStatusLabel($commission);

        return $reversal;
    }

    private function syncStatusLabel(Commission $commission): void
    {
        $commission = Commission::whereKey($commission->id)->firstOrFail();
        $current = strtolower((string) $commission->getRawOriginal('status'));

        if ($current === Commission::STATUS_REVERSED) {
            return;
        }

        $label = $this->paise($commission->reversedTotal()) >= $this->paise($commission->commission_amount)
            ? Commission::STATUS_REVERSED
            : Commission::STATUS_PARTIALLY_REVERSED;

        if ($label !== $current) {
            $commission->update(['status' => $label]);
        }
    }

    private function paise(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
