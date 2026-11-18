<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin payments ledger, including failed / cancelled gateway attempts.
 */
class PaymentManagementController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $status = $request->query('status') ? strtoupper((string) $request->query('status')) : null;
        $search = $request->query('search');

        $paginator = Payment::query()
            ->with('user:id,name,email,phone')
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($request->filled('gateway'), fn ($q) => $q->where('gateway', (string) $request->query('gateway')))
            ->when($search, fn ($q) => $q->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('provider_reference', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"));
            }))
            ->when($request->query('from'), fn ($q, $from) => $q->whereDate('created_at', '>=', $from))
            ->when($request->query('to'), fn ($q, $to) => $q->whereDate('created_at', '<=', $to))
            ->latest('id')
            ->paginate($perPage);

        $rows = collect($paginator->items())->map(fn (Payment $p) => [
            'id' => $p->id,
            'payment_number' => $p->payment_number,
            'amount' => (string) $p->amount,
            'currency' => $p->currency,
            'method' => $p->method,
            'gateway' => $p->gateway,
            'provider_reference' => $p->provider_reference,
            'status' => $p->status,
            'failure_reason' => $p->failure_reason,
            'payable_type' => $p->payable_type ? class_basename($p->payable_type) : null,
            'payable_id' => $p->payable_id,
            'paid_at' => $p->paid_at?->toISOString(),
            'failed_at' => $p->failed_at?->toISOString(),
            'created_at' => $p->created_at?->toISOString(),
            'user' => $p->user ? [
                'id' => $p->user->id,
                'name' => $p->user->name,
                'email' => $p->user->email,
                'phone' => $p->user->phone,
            ] : null,
        ])->values();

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
}
