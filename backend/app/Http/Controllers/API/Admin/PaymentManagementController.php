<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Ride;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Admin payments ledger across every vertical: gateway attempts (including
 * failed / cancelled ones), wallet-paid orders and rides, and cash collected
 * on delivery or at the end of a ride.
 */
class PaymentManagementController extends BaseController
{
    /**
     * Filterable services: food / grocery orders, rides and wallet top-ups.
     *
     * @var list<string>
     */
    public const SERVICES = ['food', 'grocery', 'ride', 'wallet'];

    /**
     * Ledger sources: gateway payment rows, customer-wallet debits for an
     * order or ride, and cash collected at the door (the cash_collected
     * journal entry posted when the partner or driver confirms collection).
     *
     * @var list<string>
     */
    public const SOURCES = ['gateway', 'wallet', 'cash'];

    /**
     * Unified payments ledger across every vertical. COD and wallet-paid
     * orders and rides never create a Payment row (no gateway is involved),
     * so their money movements are read from the records written at the
     * moment the money actually moves: the customer wallet debit and the
     * cash-collection journal entry.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $status = $request->query('status') ? strtoupper((string) $request->query('status')) : null;
        $search = $request->query('search');
        $service = in_array($request->query('service'), self::SERVICES, true) ? (string) $request->query('service') : null;
        $source = in_array($request->query('source'), self::SOURCES, true) ? (string) $request->query('source') : null;

        $paginator = DB::query()
            ->fromSub($this->ledgerQuery(), 'ledger')
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($source, fn ($q) => $q->where('source', $source))
            ->when($request->filled('gateway'), fn ($q) => $q->where('gateway', (string) $request->query('gateway')))
            ->when($request->filled('method'), fn ($q) => $q->where('method', (string) $request->query('method')))
            ->when($service, fn ($q) => $q->where('service', $service))
            ->when($search, fn ($q) => $q->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('provider_reference', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhereIn('user_id', User::query()->select('id')->where(fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")));
            }))
            ->when($request->query('from'), fn ($q, $from) => $q->whereDate('created_at', '>=', $from))
            ->when($request->query('to'), fn ($q, $to) => $q->whereDate('created_at', '<=', $to))
            ->orderByDesc('created_at')
            ->orderByDesc('source_id')
            ->paginate($perPage);

        $users = User::query()
            ->whereIn('id', collect($paginator->items())->pluck('user_id')->filter()->unique())
            ->get(['id', 'name', 'email', 'phone'])
            ->keyBy('id');

        $rows = collect($paginator->items())->map(function (object $row) use ($users) {
            $user = $row->user_id ? $users->get($row->user_id) : null;

            return [
                'id' => (int) $row->source_id,
                'ledger_key' => $row->source.':'.$row->source_id,
                'source' => $row->source,
                'payment_number' => $row->payment_number,
                'amount' => number_format((float) $row->amount, 2, '.', ''),
                'currency' => $row->currency ?? 'INR',
                'method' => $row->method,
                'gateway' => $row->gateway,
                'provider_reference' => $row->provider_reference,
                'reference_number' => $row->reference_number,
                'status' => $row->status,
                'failure_reason' => $row->failure_reason,
                'payable_type' => $row->payable_type ? class_basename($row->payable_type) : null,
                'service' => $row->service,
                'payable_id' => $row->payable_id !== null ? (int) $row->payable_id : null,
                'paid_at' => $this->iso($row->paid_at),
                'failed_at' => $this->iso($row->failed_at),
                'created_at' => $this->iso($row->created_at),
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                ] : null,
            ];
        })->values();

        return $this->success($rows, 'Payments retrieved', 200, [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'failed_count' => Payment::where('status', 'FAILED')->count(),
        ]);
    }

    /**
     * One row shape for every money movement a customer makes.
     */
    private function ledgerQuery(): QueryBuilder
    {
        $gateway = DB::table('payments')
            ->leftJoin('orders as o', fn ($j) => $j->on('o.id', '=', 'payments.payable_id')->where('payments.payable_type', '=', Order::class))
            ->leftJoin('rides as r', fn ($j) => $j->on('r.id', '=', 'payments.payable_id')->where('payments.payable_type', '=', Ride::class))
            ->selectRaw("'gateway' as source")
            ->addSelect([
                'payments.id as source_id',
                'payments.payment_number',
                'payments.amount',
                'payments.currency',
                'payments.method',
                'payments.gateway',
                'payments.provider_reference',
            ])
            ->selectRaw('COALESCE(o.order_number, r.ride_number) as reference_number')
            ->addSelect(['payments.status', 'payments.failure_reason', 'payments.payable_type', 'payments.payable_id'])
            ->selectRaw("CASE WHEN payments.payable_type = ? THEN 'ride' WHEN payments.payable_type = ? THEN 'wallet' ELSE o.order_type END as service", [Ride::class, Wallet::class])
            ->addSelect(['payments.user_id', 'payments.paid_at', 'payments.failed_at', 'payments.created_at']);

        $walletDebits = fn (string $payableType, string $table, string $numberColumn, string $serviceSql) => DB::table('wallet_transactions as wt')
            ->join('wallets as w', 'w.id', '=', 'wt.wallet_id')
            ->join("{$table} as p", 'p.id', '=', 'wt.reference_id')
            ->where('w.wallet_type', 'customer')
            ->where('wt.direction', 'debit')
            ->where('wt.status', 'completed')
            ->where('wt.reference_type', $payableType)
            ->selectRaw("'wallet' as source, wt.id as source_id, wt.transaction_id as payment_number, wt.amount, wt.currency")
            ->selectRaw("'wallet' as method, NULL as gateway, NULL as provider_reference")
            ->selectRaw("p.{$numberColumn} as reference_number, 'SUCCESS' as status, NULL as failure_reason")
            ->selectRaw('? as payable_type, p.id as payable_id', [$payableType])
            ->selectRaw("{$serviceSql} as service, wt.user_id, wt.created_at as paid_at, NULL as failed_at, wt.created_at");

        $cashCollections = fn (string $payableType, string $table, string $numberColumn, string $serviceSql) => DB::table('journal_entries as je')
            ->join("{$table} as p", 'p.id', '=', 'je.source_id')
            ->where('je.entry_type', 'cash_collected')
            ->where('je.source_type', $payableType)
            ->selectRaw("'cash' as source, je.id as source_id, je.entry_number as payment_number, je.total_debit as amount, je.currency")
            ->selectRaw("'cash' as method, NULL as gateway, NULL as provider_reference")
            ->selectRaw("p.{$numberColumn} as reference_number, 'SUCCESS' as status, NULL as failure_reason")
            ->selectRaw('? as payable_type, p.id as payable_id', [$payableType])
            ->selectRaw("{$serviceSql} as service, p.user_id, je.posted_at as paid_at, NULL as failed_at, je.posted_at as created_at");

        return $gateway
            ->unionAll($walletDebits(Order::class, 'orders', 'order_number', 'p.order_type'))
            ->unionAll($walletDebits(Ride::class, 'rides', 'ride_number', "'ride'"))
            ->unionAll($cashCollections(Order::class, 'orders', 'order_number', 'p.order_type'))
            ->unionAll($cashCollections(Ride::class, 'rides', 'ride_number', "'ride'"));
    }

    private function iso(mixed $value): ?string
    {
        return $value ? Carbon::parse($value)->toISOString() : null;
    }
}
