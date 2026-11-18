<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\DeliveryService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cancels prepaid (online / wallet) orders whose payment never succeeded.
 *
 * Such an order reserves stock and books its delivery slot at checkout but
 * stays hidden from the vendor until it is paid. Without this command a
 * closed or failed payment sheet would hold that stock (possibly the last
 * unit, hiding the product from everyone) and slot capacity forever.
 *
 * Cancelling goes through DeliveryService::cancelOrder, so the reservation,
 * slot, coupon and any wallet spend are all unwound. A capture that arrives
 * after the cancellation is auto-refunded by PaymentService (closed payable).
 */
class ExpireUnpaidOrders extends Command
{
    protected $signature = 'orders:expire-unpaid
        {--minutes= : Minutes an order may stay unpaid (defaults to config orders.unpaid_timeout_minutes)}
        {--limit=200 : Maximum orders to cancel per run}';

    protected $description = 'Cancel online/wallet orders still unpaid after the payment timeout and release what they hold.';

    /**
     * Statuses before vendor acceptance; an unpaid prepaid order never
     * leaves them because the vendor cannot see it.
     *
     * @var list<string>
     */
    public const EXPIRABLE_STATUSES = ['PENDING', 'PLACED', 'SCHEDULED'];

    /**
     * Payment attempts that may still complete at the gateway.
     *
     * @var list<string>
     */
    public const OPEN_PAYMENT_STATUSES = ['INITIATED', 'PENDING'];

    public function handle(DeliveryService $deliveryService): int
    {
        $minutes = max(1, (int) ($this->option('minutes') ?? config('orders.unpaid_timeout_minutes', 20)));
        $cutoff = now()->subMinutes($minutes);

        $ids = $this->expirable(Order::query(), $cutoff)
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        $cancelled = 0;

        foreach ($ids as $id) {
            try {
                $didCancel = DB::transaction(function () use ($id, $cutoff, $deliveryService, $minutes) {
                    // Re-check on the locked row: the payment may have been
                    // captured since the candidate list was read.
                    $locked = $this->expirable(Order::whereKey($id), $cutoff)->lockForUpdate()->first();

                    if (! $locked) {
                        return false;
                    }

                    $deliveryService->cancelOrder(
                        $locked,
                        null,
                        "Payment not completed within {$minutes} minutes"
                    );

                    return true;
                });

                $cancelled += $didCancel ? 1 : 0;
            } catch (\Throwable $e) {
                report($e);
                $this->warn("Order {$id} could not be expired: {$e->getMessage()}");
            }
        }

        $this->info("Cancelled {$cancelled} unpaid order(s).");

        return self::SUCCESS;
    }

    /**
     * Prepaid, unsettled, not yet accepted, older than the cutoff, and with
     * no payment attempt touched since the cutoff.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private function expirable(Builder $query, \DateTimeInterface $cutoff): Builder
    {
        return $query
            ->whereIn('payment_method', Order::PREPAID_PAYMENT_METHODS)
            ->where(function (Builder $q) {
                $q->whereNull('payment_status')
                    ->orWhereNotIn('payment_status', Order::SETTLED_PAYMENT_STATUSES);
            })
            ->whereIn('status', self::EXPIRABLE_STATUSES)
            ->where('created_at', '<=', $cutoff)
            ->whereDoesntHave('payments', function (Builder $q) use ($cutoff) {
                $q->whereIn('status', self::OPEN_PAYMENT_STATUSES)
                    ->where('updated_at', '>', $cutoff);
            });
    }
}
