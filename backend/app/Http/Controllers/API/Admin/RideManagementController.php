<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Driver;
use App\Models\Refund;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\RideStatusHistory;
use App\Models\SosIncident;
use App\Models\SupportTicket;
use App\Services\AuditService;
use App\Services\RefundService;
use App\Services\Tracking\LiveEtaService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Admin ride management: list / filter / detail / force-cancel.
 *
 * Rides live in their own id space, so the admin panel lists them on a
 * dedicated page instead of mixing them into the orders table.
 */
class RideManagementController extends BaseController
{
    /** Ride statuses that count as "live" on the admin boards. */
    public const ACTIVE_STATUSES = [
        Ride::STATUS_REQUESTING,
        Ride::STATUS_DRIVER_ASSIGNED,
        Ride::STATUS_DRIVER_ARRIVING,
        Ride::STATUS_DRIVER_ARRIVED,
        Ride::STATUS_IN_PROGRESS,
    ];

    public function __construct(
        private readonly AuditService $audit,
        private readonly RefundService $refunds,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $status = $request->query('status') ? strtoupper((string) $request->query('status')) : null;
        $search = $request->query('search');
        $from = $request->query('from');
        $to = $request->query('to');

        $paginator = Ride::query()
            ->with([
                'user:id,name,email,phone',
                'driver.user:id,name,phone',
                'vehicleType:id,name',
                'earning',
            ])
            ->when($status === 'ACTIVE', fn ($q) => $q->whereIn('status', self::ACTIVE_STATUSES))
            ->when($status && $status !== 'ACTIVE', fn ($q) => $q->where('status', $status))
            ->when($request->filled('driver_id'), fn ($q) => $q->where('driver_id', $request->integer('driver_id')))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($search, fn ($q) => $q->where(function ($q) use ($search) {
                $q->where('ride_number', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                    ->orWhereHas('driver.user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"));
            }))
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
            ->latest('id')
            ->paginate($perPage);

        return $this->success(
            collect($paginator->items())->map(fn (Ride $ride) => self::rideShape($ride))->values(),
            'Rides retrieved',
            200,
            ['pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ]]
        );
    }

    public function show(int $id): JsonResponse
    {
        $ride = Ride::with([
            'user:id,name,email,phone',
            'driver.user:id,name,phone',
            'vehicleType:id,name',
            'earning',
            'statusHistory',
            'payments',
        ])->find($id);

        if (! $ride) {
            return $this->error('Ride not found', null, 404);
        }

        return $this->success(array_merge(self::rideShape($ride), [
            'cancel_reason' => $ride->cancel_reason,
            'cancelled_by_type' => $ride->cancelled_by_type,
            'cancelled_at' => $ride->cancelled_at?->toISOString(),
            'otp_verified' => (bool) $ride->otp_verified,
            'cash_collected' => (bool) $ride->cash_collected,
            // Same server ETA the customer's tracking screen shows.
            'live_eta' => app(LiveEtaService::class)->forRide($ride),
            'status_history' => $ride->statusHistory->sortBy('id')->values()->map(fn ($h) => [
                'status' => $h->status,
                'notes' => $h->notes,
                'changed_by' => $h->changed_by,
                'created_at' => $h->created_at?->toISOString(),
            ]),
            'payments' => $ride->payments->map(fn ($p) => [
                'id' => $p->id,
                'payment_number' => $p->payment_number,
                'amount' => (string) $p->amount,
                'method' => $p->method,
                'gateway' => $p->gateway,
                'status' => $p->status,
                'failure_reason' => $p->failure_reason,
                'created_at' => $p->created_at?->toISOString(),
            ]),
            'refunds' => Refund::where('refundable_type', Ride::class)
                ->where('refundable_id', $ride->id)
                ->latest('id')
                ->get()
                ->map(fn (Refund $r) => [
                    'id' => $r->id,
                    'refund_number' => $r->refund_number,
                    'amount' => (string) $r->amount,
                    'status' => $r->status,
                    'reason' => $r->reason,
                    'notes' => $r->notes,
                    'destination' => $r->meta['destination'] ?? null,
                    'ticket_id' => $r->meta['ticket_id'] ?? null,
                    'created_at' => $r->created_at?->toISOString(),
                    'processed_at' => $r->processed_at?->toISOString(),
                ])->values(),
            'refund_summary' => $this->refunds->rideRefundSummary($ride),
            'sos_incidents' => SosIncident::where('ride_id', $ride->id)
                ->latest('id')
                ->get()
                ->map(fn (SosIncident $s) => [
                    'id' => $s->id,
                    'status' => $s->status,
                    'ride_status' => $s->ride_status,
                    'message' => $s->message,
                    'admin_notes' => $s->admin_notes,
                    'latitude' => $s->latitude,
                    'longitude' => $s->longitude,
                    'created_at' => $s->created_at?->toISOString(),
                    'acknowledged_at' => $s->acknowledged_at?->toISOString(),
                    'resolved_at' => $s->resolved_at?->toISOString(),
                ])->values(),
            'support_tickets' => SupportTicket::where('reference_type', 'ride')
                ->where('reference_id', $ride->id)
                ->with('user:id,name,user_type')
                ->latest('id')
                ->get()
                ->map(fn (SupportTicket $t) => [
                    'id' => $t->id,
                    'ticket_number' => $t->ticket_number,
                    'subject' => $t->subject,
                    'status' => $t->status,
                    'priority' => $t->priority,
                    'ticket_type' => $t->ticket_type,
                    'raised_by' => $t->user ? ['id' => $t->user->id, 'name' => $t->user->name, 'user_type' => $t->user->user_type] : null,
                    'created_at' => $t->created_at?->toISOString(),
                ])->values(),
        ]));
    }

    /**
     * Admin refund of a completed or cancelled ride (e.g. a complaint taken
     * by phone, or an overcharge found later). Online rides are refunded
     * against the captured payment; wallet and cash rides are credited to
     * the customer's wallet. The total never exceeds the fare.
     *
     * An `Idempotency-Key` header makes a retried request return the same
     * refund instead of issuing a second one.
     */
    public function refund(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|gt:0',
            'reason' => 'required|string|min:3|max:1000',
            'destination' => 'sometimes|in:wallet,original_payment',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $ride = Ride::find($id);
        if (! $ride) {
            return $this->error('Ride not found', null, 404);
        }

        $header = (string) $request->header('Idempotency-Key', '');
        $key = $header !== '' && preg_match('/^[A-Za-z0-9_\-:.]{8,100}$/', $header)
            ? 'ADMIN_RIDE_REFUND_'.$ride->id.'_'.$header
            : 'ADMIN_RIDE_REFUND_'.$ride->id.'_'.Str::uuid()->toString();

        try {
            $refund = $this->refunds->refundRide(
                $ride,
                $request->user(),
                Money::fromMajor((float) $request->input('amount')),
                'admin_ride_refund',
                (string) $request->input('reason'),
                (string) $request->input('destination', 'wallet'),
                $key,
                ['source' => 'admin_ride_refund'],
            );
        } catch (\Throwable $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }

        $this->audit->log(
            'admin.ride.refunded',
            Ride::class,
            $ride->id,
            [],
            ['refund_id' => $refund->id, 'amount' => (string) $refund->amount, 'status' => $refund->status],
            "Admin refunded ride {$ride->ride_number}",
            'warning'
        );

        return $this->success([
            'refund' => [
                'id' => $refund->id,
                'refund_number' => $refund->refund_number,
                'amount' => (string) $refund->amount,
                'status' => $refund->status,
                'destination' => $refund->meta['destination'] ?? null,
            ],
            'ride' => $this->show($ride->id)->getData(true)['data'] ?? null,
        ], 'Ride refund issued', 201);
    }

    /** Payment statuses that mean the customer's online payment was captured. */
    private const CAPTURED_PAYMENT_STATUSES = ['SUCCESS', 'PAID', 'PARTIALLY_REFUNDED'];

    /**
     * Admin force-cancel. Works at any non-terminal stage (including an
     * in-progress trip, e.g. after an SOS). No cancellation fee is charged to
     * the customer; the assigned driver is freed and pending offers are
     * withdrawn.
     *
     * A ride whose cash was already collected is refused (the cash and its
     * journal entries must be reconciled first). A ride whose online payment
     * was captured is refused unless `refund: true` is sent, in which case
     * the captured amount is refunded to the original source once the cancel
     * has committed.
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|min:3|max:500',
            'refund' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $admin = $request->user();
        $reason = (string) $request->input('reason');
        $refundRequested = $request->boolean('refund');

        $result = DB::transaction(function () use ($id, $admin, $reason, $refundRequested) {
            $ride = Ride::query()->lockForUpdate()->find($id);

            if (! $ride) {
                return [404, 'Ride not found', null];
            }

            if (in_array($ride->status, [Ride::STATUS_COMPLETED, Ride::STATUS_CANCELLED], true)) {
                return [422, 'Ride is already '.strtolower($ride->status).' and cannot be cancelled', null];
            }

            if ($ride->cash_collected) {
                return [422, 'Cash has already been collected for this ride. Reconcile the cash with the driver before cancelling it.', null];
            }

            $capturedPayment = $ride->payments()
                ->whereIn(DB::raw('UPPER(status)'), self::CAPTURED_PAYMENT_STATUSES)
                ->latest('id')
                ->first();
            $markedPaid = strtoupper((string) $ride->payment_status) === Ride::PAYMENT_STATUS_PAID;

            if (($capturedPayment || $markedPaid) && ! $refundRequested) {
                return [422, 'The customer has already paid for this ride. Cancel with refund enabled to refund the payment.', null];
            }

            if ($markedPaid && ! $capturedPayment) {
                return [422, 'This ride is marked paid but has no captured online payment to refund. Resolve the payment before cancelling.', null];
            }

            $previous = $ride->status;

            RideRequest::where('ride_id', $ride->id)
                ->whereIn('status', [RideRequest::STATUS_PENDING, RideRequest::STATUS_SENT])
                ->update(['status' => RideRequest::STATUS_CANCELLED]);

            if ($ride->driver_id) {
                Driver::whereKey($ride->driver_id)->update(['is_busy' => false]);
            }

            $meta = $ride->meta ?? [];
            $meta['cancellation'] = ['fee' => 0, 'applied' => false, 'phase' => strtolower($previous), 'by' => 'admin'];

            $ride->update([
                'status' => Ride::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'cancelled_by_type' => 'admin',
                'cancelled_by' => $admin->id,
                'meta' => $meta,
            ]);

            RideStatusHistory::create([
                'ride_id' => $ride->id,
                'status' => Ride::STATUS_CANCELLED,
                'notes' => 'Cancelled by admin: '.$reason,
                'changed_by' => $admin->id,
            ]);

            return [200, 'Ride cancelled', [$ride, $previous, $capturedPayment]];
        });

        [$status, $message, $payload] = $result;

        if ($status !== 200) {
            return $this->error($message, null, $status);
        }

        [$ride, $previous, $capturedPayment] = $payload;

        $this->audit->log(
            'admin.ride.cancelled',
            Ride::class,
            $ride->id,
            ['status' => $previous],
            ['status' => Ride::STATUS_CANCELLED, 'reason' => $reason],
            "Admin cancelled ride {$ride->ride_number}",
            'warning'
        );

        if ($capturedPayment) {
            // The gateway is never called inside the cancel transaction. A
            // failed gateway call leaves the refund FAILED in the refund queue,
            // where it can be retried.
            try {
                $fare = Money::fromMajor((float) ($ride->final_fare ?? $ride->estimated_fare));
                $paid = Money::fromMajor((float) $capturedPayment->amount);
                $this->refunds->refundRide(
                    $ride,
                    $admin,
                    $paid->compareTo($fare) > 0 ? $fare : $paid,
                    'ride_cancelled_by_admin',
                    $reason,
                );
            } catch (\Throwable $e) {
                report($e);

                return $this->error('Ride cancelled, but the refund could not be issued: '.$e->getMessage().'. Retry it from the refunds queue.', null, 502);
            }
        }

        return $this->show($ride->id)->setStatusCode(200);
    }

    public static function rideShape(Ride $ride): array
    {
        $earning = $ride->relationLoaded('earning') ? $ride->earning : null;

        return [
            'id' => $ride->id,
            'ride_number' => $ride->ride_number,
            'status' => (string) $ride->status,
            'payment_status' => (string) $ride->payment_status,
            'payment_method' => $ride->payment_method,
            'estimated_fare' => (string) $ride->estimated_fare,
            'final_fare' => $ride->final_fare !== null ? (string) $ride->final_fare : null,
            'total_amount' => (string) ($ride->final_fare ?? $ride->estimated_fare),
            'distance_km' => $ride->distance_km !== null ? (float) $ride->distance_km : null,
            'duration_min' => $ride->duration_min !== null ? (int) $ride->duration_min : null,
            'fare_breakdown' => [
                'base' => (string) $ride->base_fare,
                'distance' => (string) $ride->distance_charge,
                'time' => (string) $ride->time_charge,
                'waiting' => (string) $ride->waiting_charge,
                'platform_fee' => (string) $ride->platform_fee,
                'surge' => (string) $ride->surge_amount,
                'tax' => (string) $ride->tax_amount,
                'discount' => (string) $ride->discount_amount,
            ],
            'driver_earning' => $earning ? (string) $earning->earning_amount : null,
            'admin_commission' => $earning ? (string) $earning->commission_amount : null,
            'created_at' => $ride->created_at?->toISOString(),
            'updated_at' => $ride->updated_at?->toISOString(),
            'completed_at' => $ride->trip_completed_at?->toISOString(),
            'user' => $ride->user ? [
                'id' => $ride->user->id,
                'name' => $ride->user->name,
                'email' => $ride->user->email,
                'phone' => $ride->user->phone,
            ] : null,
            'driver' => $ride->driver ? [
                'id' => $ride->driver->id,
                'name' => $ride->driver->user?->name,
                'phone' => $ride->driver->user?->phone,
                'vehicle_number' => $ride->driver->vehicle_number,
            ] : null,
            'vehicle_type' => $ride->vehicleType?->name,
            'pickup' => [
                'address' => $ride->pickup_address,
                'latitude' => $ride->pickup_latitude !== null ? (float) $ride->pickup_latitude : null,
                'longitude' => $ride->pickup_longitude !== null ? (float) $ride->pickup_longitude : null,
            ],
            'drop' => [
                'address' => $ride->destination_address,
                'latitude' => $ride->destination_latitude !== null ? (float) $ride->destination_latitude : null,
                'longitude' => $ride->destination_longitude !== null ? (float) $ride->destination_longitude : null,
            ],
        ];
    }
}
