<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Closes abandoned online checkouts so they stop looking "in progress".
 *
 * Only INITIATED checkouts older than `payments.stale_checkout_minutes` are
 * considered, and one is marked FAILED only when nothing can have been paid
 * on it:
 *  - it never reached the gateway (no provider order), or
 *  - the gateway reports no payment attempt on its order at all, or
 *  - the gateway reports the attempt failed / cancelled.
 *
 * Anything else (captured, authorized, attempted, an unknown status or a
 * gateway error) is left untouched for the webhook / verify flow, as are
 * PENDING payments, which the gateway has already accepted for processing.
 * A FAILED checkout can still be captured late (Payment::statusTransitions),
 * so expiring one never loses money.
 */
class ExpireStalePayments extends Command
{
    protected $signature = 'payments:expire-stale
        {--minutes= : Minutes an INITIATED checkout may stay open (defaults to config payments.stale_checkout_minutes)}
        {--limit=200 : Maximum checkouts to look at per run}';

    protected $description = 'Mark abandoned INITIATED online checkouts as failed when the gateway confirms nothing was paid.';

    public function handle(PaymentService $payments): int
    {
        // Never shorter than the window in which an open checkout is reused.
        $minutes = max(
            PaymentService::OPEN_CHECKOUT_REUSE_MINUTES,
            (int) ($this->option('minutes') ?? config('payments.stale_checkout_minutes', 60))
        );
        $cutoff = now()->subMinutes($minutes);

        $candidates = Payment::where('status', 'INITIATED')
            ->where('created_at', '<=', $cutoff)
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $expired = 0;
        $skipped = 0;

        foreach ($candidates as $payment) {
            try {
                if ($this->expire($payments, $payment)) {
                    $expired++;
                } else {
                    $skipped++;
                }
            } catch (\Throwable $e) {
                $skipped++;
                report($e);
                $this->warn("Payment {$payment->payment_number} could not be checked: {$e->getMessage()}");
            }
        }

        $this->info("Expired {$expired} stale checkout(s); left {$skipped} for the gateway to settle.");

        return self::SUCCESS;
    }

    /**
     * Fail the checkout when the gateway cannot have taken money on it.
     */
    private function expire(PaymentService $payments, Payment $payment): bool
    {
        if (! $payment->provider_order_id) {
            return $payments->markFailed($payment, PaymentService::STALE_CHECKOUT_REASON)->status === 'FAILED';
        }

        $status = $payments->gateway()->fetchOrderStatus((string) $payment->provider_order_id);
        $providerStatus = $status['status'] ?? 'unknown';

        if ($providerStatus === 'pending' && empty($status['payment_id'])) {
            return $payments->markFailed($payment, PaymentService::STALE_CHECKOUT_REASON)->status === 'FAILED';
        }

        if (in_array($providerStatus, ['failed', 'cancelled'], true)) {
            return $payments->markFailed($payment, 'Provider reported the payment as '.$providerStatus)->status === 'FAILED';
        }

        if ($providerStatus === 'captured') {
            Log::warning('Stale checkout is captured at the gateway but not recorded; awaiting webhook or verify', [
                'payment_number' => $payment->payment_number,
                'provider_order_id' => $payment->provider_order_id,
            ]);
        }

        return false;
    }
}
