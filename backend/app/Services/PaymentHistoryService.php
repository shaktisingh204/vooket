<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Ride;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A customer's combined payment history: food/grocery orders, rides and
 * customer-wallet movements in one newest-first, paginated feed.
 *
 * The three sources are merged with a single UNION query so pagination is
 * exact across them. An order or ride that was cancelled before any money
 * changed hands is left out (nothing was charged). A wallet debit for an
 * order or ride that is listed is left out of the combined feed because that
 * row already shows the payment (method `wallet`); a debit for an unlisted
 * one (e.g. a cancellation fee) and wallet credits such as top-ups and
 * refunds are always listed.
 */
class PaymentHistoryService
{
    public const SOURCES = ['order', 'ride', 'wallet'];

    /** Payment states in which money actually moved. */
    private const SETTLED = ['paid', 'refunded', 'partially_refunded', 'captured'];

    /** Order/ride states that end without a trip or delivery. */
    private const UNFULFILLED = ['cancelled', 'rejected', 'failed', 'no_driver_found'];

    /** wallet_transactions.reference_type values that point at an order / a ride. */
    private const ORDER_REFERENCES = [Order::class, 'Order', 'order'];

    private const RIDE_REFERENCES = [Ride::class, 'Ride', 'ride'];

    /**
     * @param  'all'|'order'|'ride'|'wallet'  $source
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function forUser(User $user, string $source = 'all', int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        $parts = array_values(array_filter([
            in_array($source, ['all', 'order'], true) ? $this->orders($user) : null,
            in_array($source, ['all', 'ride'], true) ? $this->rides($user) : null,
            in_array($source, ['all', 'wallet'], true) ? $this->wallet($user, $source === 'wallet') : null,
        ]));

        $union = array_shift($parts);

        foreach ($parts as $part) {
            $union->unionAll($part);
        }

        $paginator = DB::query()
            ->fromSub($union, 'payment_history')
            ->orderByDesc('occurred_at')
            ->orderByDesc('source_id')
            ->paginate($perPage, ['*'], 'page', $page);

        $paginator->setCollection($paginator->getCollection()->map(fn (object $row): array => $this->present($row)));

        return $paginator;
    }

    private function orders(User $user): Builder
    {
        return DB::table('orders')
            ->where('user_id', $user->id)
            ->where(fn (Builder $q) => $this->chargedOnly($q, 'orders'))
            ->selectRaw("'order' as source, id as source_id, order_type as service, order_number as reference, total_amount as amount, 'debit' as direction, payment_method, payment_status, status, NULL as description, created_at as occurred_at");
    }

    private function rides(User $user): Builder
    {
        return DB::table('rides')
            ->where('user_id', $user->id)
            ->where(fn (Builder $q) => $this->chargedOnly($q, 'rides'))
            ->selectRaw("'ride' as source, id as source_id, 'rides' as service, ride_number as reference, COALESCE(final_fare, estimated_fare) as amount, 'debit' as direction, payment_method, payment_status, status, NULL as description, created_at as occurred_at");
    }

    private function wallet(User $user, bool $includePurchaseDebits): Builder
    {
        $query = DB::table('wallet_transactions')
            ->join('wallets', 'wallets.id', '=', 'wallet_transactions.wallet_id')
            ->where('wallet_transactions.user_id', $user->id)
            ->where('wallets.wallet_type', 'customer');

        if (! $includePurchaseDebits) {
            // A debit is hidden only when the order/ride it paid for is itself
            // listed. A charge on an unlisted (cancelled) order or ride, e.g. a
            // ride cancellation fee taken from the wallet, stays visible here.
            $query->where(function (Builder $q) {
                $q->where('wallet_transactions.direction', '!=', 'debit')
                    ->orWhere(function (Builder $q) {
                        $q->whereNotExists(fn (Builder $s) => $s->from('orders')
                            ->whereColumn('orders.id', 'wallet_transactions.reference_id')
                            ->whereIn('wallet_transactions.reference_type', self::ORDER_REFERENCES)
                            ->where(fn (Builder $c) => $this->chargedOnly($c, 'orders')))
                            ->whereNotExists(fn (Builder $s) => $s->from('rides')
                                ->whereColumn('rides.id', 'wallet_transactions.reference_id')
                                ->whereIn('wallet_transactions.reference_type', self::RIDE_REFERENCES)
                                ->where(fn (Builder $c) => $this->chargedOnly($c, 'rides')));
                    });
            });
        }

        return $query->selectRaw("'wallet' as source, wallet_transactions.id as source_id, wallet_transactions.service as service, wallet_transactions.transaction_id as reference, wallet_transactions.amount as amount, wallet_transactions.direction as direction, 'wallet' as payment_method, wallet_transactions.status as payment_status, wallet_transactions.type as status, wallet_transactions.description as description, wallet_transactions.created_at as occurred_at");
    }

    /**
     * Keep a row unless it ended unfulfilled with nothing charged.
     */
    private function chargedOnly(Builder $query, string $table): void
    {
        $query->whereNotIn(DB::raw("LOWER({$table}.status)"), self::UNFULFILLED)
            ->orWhereIn(DB::raw("LOWER({$table}.payment_status)"), self::SETTLED);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(object $row): array
    {
        $service = $row->service ? (string) $row->service : null;

        $title = match ($row->source) {
            'order' => ($service === 'grocery' ? 'Grocery order' : 'Food order').' #'.$row->reference,
            'ride' => 'Ride #'.$row->reference,
            default => $row->description ?: ($row->direction === 'credit' ? 'Wallet credit' : 'Wallet debit'),
        };

        return [
            'id' => $row->source.'-'.$row->source_id,
            'source' => $row->source,
            'source_id' => (int) $row->source_id,
            'service' => $service,
            'reference' => $row->reference,
            'title' => $title,
            'amount' => round((float) $row->amount, 2),
            'direction' => strtolower((string) $row->direction) === 'credit' ? 'credit' : 'debit',
            'payment_method' => $row->payment_method,
            'payment_status' => $row->payment_status !== null ? strtolower((string) $row->payment_status) : null,
            'status' => $row->status,
            'occurred_at' => $row->occurred_at ? Carbon::parse($row->occurred_at)->toIso8601String() : null,
        ];
    }
}
