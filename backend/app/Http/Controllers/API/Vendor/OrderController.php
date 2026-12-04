<?php

namespace App\Http\Controllers\API\Vendor;

use App\Events\OrderReady;
use App\Exceptions\InvalidOrderTransitionException;
use App\Exceptions\ManualDispatchException;
use App\Http\Controllers\API\BaseController;
use App\Jobs\BroadcastOrderTracking;
use App\Models\DeliveryPartner;
use App\Models\DispatchLog;
use App\Models\Order;
use App\Models\OrderRerouteAttempt;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Services\DeliveryService;
use App\Services\Dispatch\ManualVendorDispatchService;
use App\Services\Dispatch\OrderDispatchService;
use App\Services\Dispatch\OrderServiceTypeResolver;
use App\Services\Integration\WebhookNotifier;
use App\Services\OrderRerouteService;
use App\Services\OrderStateMachine;
use App\Services\VendorPenaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\PersonalAccessToken;

class OrderController extends BaseController
{
    /**
     * A scheduled grocery order may be accepted and prepared before its slot
     * starts. Everything past packing belongs to the delivery partner.
     */
    private const SCHEDULED_PREPARATION_STATUSES = ['ACCEPTED', 'CONFIRMED'];

    /**
     * Statuses a vendor may request. Partner-owned statuses (picked up, out
     * for delivery, arrived, delivered) are deliberately absent: the platform
     * has no vendor self-delivery mode, so only the assigned delivery partner
     * moves an order past READY.
     */
    private const VENDOR_SETTABLE_STATUSES = [
        'accepted', 'confirmed', 'preparing', 'picking', 'packing', 'processing', 'packed', 'ready', 'cancelled',
    ];

    /** Statuses in which the vendor has not yet accepted the order. */
    private const PRE_ACCEPT_STATUSES = ['PENDING', 'PLACED', 'SCHEDULED'];

    /**
     * Preparation progress per service. A delivery partner can claim an order
     * while it is still being prepared (ASAP grocery dispatches on accept), so
     * the vendor keeps progressing these steps after PARTNER_ASSIGNED.
     */
    private const FOOD_PREPARATION_RANK = [
        'ACCEPTED' => 0, 'CONFIRMED' => 0, 'PREPARING' => 1, 'READY' => 2,
    ];

    private const GROCERY_PREPARATION_RANK = [
        'ACCEPTED' => 0, 'CONFIRMED' => 0, 'PICKING' => 1, 'PROCESSING' => 1, 'PREPARING' => 1, 'PACKING' => 2, 'PACKED' => 3, 'READY' => 4,
    ];

    /** The vendor's forward path, in order, used to suggest the next action. */
    private const FOOD_CHAIN = ['ACCEPTED', 'PREPARING', 'READY'];

    private const GROCERY_CHAIN = ['ACCEPTED', 'PICKING', 'PACKING', 'PACKED', 'READY'];

    public function index(Request $request)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $query = Order::with([
            'user:id,name,phone',
            'items' => fn ($q) => $q->select('id', 'order_id', 'product_variant_id', 'product_name', 'quantity', 'unit_price', 'vendor_unit_price', 'line_total', 'refunded_amount', 'selected_options', 'selected_addons', 'special_instructions', 'meta')
                ->with('productVariant:id,name'),
            'deliveryPartner.user:id,name,phone',
            'dispatchLogs' => fn ($q) => $q->where('status', DispatchLog::STATUS_PENDING)->latest('id'),
        ]);

        if ($status = $request->query('status')) {
            $query->where('status', strtoupper($status));
        } else {
            $query->whereIn('status', ['SCHEDULED', 'PENDING', 'PLACED', 'ACCEPTED', 'CONFIRMED', 'PREPARING', 'PICKING', 'PROCESSING', 'PACKING', 'PACKED', 'READY', 'PARTNER_ASSIGNED', 'PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED']);
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"));
            });
        }

        if ($from = $request->query('from')) {
            $query->whereDate('created_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('created_at', '<=', $to);
        }

        $query->where('vendor_id', $vendor->id)->visibleToVendor();

        // The cancelled tab (and the panel's cancellation alert) needs the
        // most recently cancelled orders first, not the most recently placed.
        if (strtoupper((string) $request->query('status')) === 'CANCELLED') {
            $query->orderByDesc('cancelled_at')->orderByDesc('id');
        } else {
            $query->latest();
        }

        $orders = $query->paginate(min(max($request->integer('per_page', 20), 1), 100));

        // The vendor sees what they are paid per unit on markup-priced lines.
        $items = array_map(function (Order $order) {
            $order->items->each->makeVisible(['vendor_unit_price']);

            return $this->withVendorActions($order);
        }, $orders->items());

        return $this->success($items, 'Orders retrieved', 200, [
            'pagination' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    public function show(Request $request, int $id)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $order = Order::with([
            'user:id,name,phone',
            'deliveryPartner.user:id,name,phone',
            'address',
            'dispatchLogs',
            'items' => fn ($q) => $q->with(['product:id,name,image', 'productVariant:id,name']),
            'statusHistory',
        ])->where('vendor_id', $vendor->id)->visibleToVendor()->find($id);

        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        // The vendor sees what they are paid per unit on markup-priced lines.
        $order->items->each->makeVisible(['vendor_unit_price']);

        return $this->success($this->withVendorActions($order));
    }

    /**
     * Vendor-driven order status change.
     *
     * The order row is locked for the whole decision so two concurrent
     * actions (the vendor double-clicking, a customer cancelling while the
     * vendor accepts, a partner claiming the order while the vendor marks it
     * ready) can never both apply. A transition that is no longer legal for
     * the order's current state is answered with 409 and the current status,
     * so the client can refresh instead of guessing.
     *
     * Self-delivery is not a supported mode: every Food/Grocery order is
     * delivered by a delivery partner (DeliveryService::markDelivered needs a
     * partner, its earning and the partner OTP flow), so the vendor can never
     * move an order into a partner-owned status.
     */
    public function updateStatus(Request $request, int $id)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:'.implode(',', self::VENDOR_SETTABLE_STATUSES),
            'expected_status' => 'sometimes|nullable|string|max:40',
            'reason' => 'sometimes|nullable|string|max:255',
            // Why the store rejects/cancels (drives the penalty rules); older
            // clients that only send free text keep working.
            'reason_code' => 'sometimes|nullable|string|in:'.implode(',', VendorPenaltyService::VENDOR_REASON_CODES),
            'note' => 'sometimes|nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $status = strtoupper($request->input('status'));
        $expected = $request->filled('expected_status') ? strtoupper((string) $request->input('expected_status')) : null;
        $user = $request->user();

        if (! Order::where('vendor_id', $vendor->id)->visibleToVendor()->whereKey($id)->exists()) {
            return $this->error('Order not found', null, 404);
        }

        $outcome = null;

        try {
            $result = DB::transaction(function () use ($vendor, $id, $status, $expected, $user, $request, &$outcome) {
                $order = Order::where('vendor_id', $vendor->id)->visibleToVendor()->whereKey($id)->lockForUpdate()->first();

                if (! $order) {
                    return $this->error('Order not found', null, 404);
                }

                $current = strtoupper((string) $order->status);

                if ($expected !== null && $expected !== $current) {
                    return $this->staleTransition($order, $status,
                        "This order changed to {$this->statusLabel($current)} before your update. Refresh to see its latest state.");
                }

                if ($current === 'SCHEDULED'
                    && $status !== 'CANCELLED'
                    && ! in_array($status, self::SCHEDULED_PREPARATION_STATUSES, true)) {
                    return $this->error(
                        'This order is scheduled for a later delivery slot. It moves into your queue when the slot starts.',
                        null,
                        422
                    );
                }

                if ($status === 'CANCELLED') {
                    $outcome = 'cancelled';

                    return $this->cancelLocked($order, $user, $request);
                }

                // Repeating the step the order is already in (double click,
                // retried request) is a no-op: it must not re-run dispatch,
                // re-fire OrderReady or write another history row.
                if ($current === $status) {
                    $outcome = 'noop';

                    return $order;
                }

                if (! OrderStateMachine::canTransition($order, $status)) {
                    return $this->staleTransition($order, $status);
                }

                if ($this->isPartnerHeld($order)) {
                    return $this->recordPartnerHeldStage($order, $status, $user, $request->input('note'), $outcome);
                }

                $order->update(['status' => $status] + $this->statusTimestamps($status));

                $this->recordHistory($order, $status, $user, 'vendor', $request->input('note'), $current);

                $outcome = 'transitioned';

                return $order;
            });
        } catch (InvalidOrderTransitionException $e) {
            $fresh = Order::find($id);

            return $fresh
                ? $this->staleTransition($fresh, $status, $this->safeMessage($e))
                : $this->error('Order not found', null, 404);
        } catch (\Throwable $e) {
            return $this->serverError($e);
        }

        if ($result instanceof JsonResponse) {
            return $result;
        }

        /** @var Order $order */
        $order = $result;

        if ($outcome === 'noop') {
            return $this->success(
                $this->withVendorActions($order->fresh(['statusHistory', 'deliveryPartner.user:id,name,phone'])),
                'Order is already '.$this->statusLabel($status)
            );
        }

        // DeliveryService::cancelOrder already sends the cancellation webhooks.
        if ($status !== 'CANCELLED') {
            app(WebhookNotifier::class)->orderUpdated($order->fresh());
        }

        BroadcastOrderTracking::dispatch($order->id, [
            ['type' => 'order_updated'],
            ['type' => 'vendor_order_updated'],
        ]);

        if ($outcome === 'transitioned') {
            // ASAP grocery dispatches on acceptance. A scheduled grocery order
            // is held back by the dispatch-eligibility gate inside
            // OrderDispatchService until its slot start minus the configured
            // dispatch lead, and until it has been packed.
            if ($status === 'ACCEPTED'
                && $order->delivery_slot_id === null
                && app(OrderServiceTypeResolver::class)->resolve($order) === OrderServiceTypeResolver::GROCERY) {
                try {
                    app(OrderDispatchService::class)->dispatchForOrder($order->fresh());
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            if ($status === 'READY') {
                OrderReady::dispatch($order->fresh());
            }
        }

        return $this->success(
            $this->withVendorActions($order->fresh(['statusHistory', 'deliveryPartner.user:id,name,phone'])),
            'Order status updated'
        );
    }

    /**
     * All service-eligible delivery partners for a manual Food/Grocery order
     * that is ready (or packed) for vendor-manual assignment.
     *
     * Uses the same candidate source as the admin list: the whole service
     * pool, with no automatic-dispatch radius filter — distance is display
     * only and every partner carries `available_for_assignment`. Access is
     * still restricted to the authenticated vendor's own order.
     */
    public function eligibleDeliveryPartners(Request $request, int $id)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $order = Order::where('vendor_id', $vendor->id)->find($id);
        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        try {
            $result = app(ManualVendorDispatchService::class)->manualCandidates($order);
        } catch (ManualDispatchException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }

        return $this->success($result['partners'], 'Eligible delivery partners retrieved', 200, [
            'pickup' => $result['pickup'],
            'service' => $result['service'],
            'service_label' => $result['service_label'],
        ]);
    }

    /**
     * Target a delivery partner for a scheduled grocery order. The partner
     * still has to accept the request through the existing offer flow — this
     * never assigns the order directly.
     */
    public function assignDeliveryPartner(Request $request, int $id)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $order = Order::where('vendor_id', $vendor->id)->find($id);
        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'delivery_partner_id' => 'required|integer',
            'note' => 'sometimes|string|max:255',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $partner = DeliveryPartner::find((int) $request->input('delivery_partner_id'));
        if (! $partner) {
            return $this->error('Delivery partner not found', null, 422);
        }

        try {
            $result = app(ManualVendorDispatchService::class)->assign(
                $order,
                $partner,
                $request->user(),
                $request->input('note'),
            );
        } catch (ManualDispatchException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        } catch (\Throwable $e) {
            report($e);

            return $this->serverError($e);
        }

        $order = $result['order']->load('deliveryPartner.user', 'dispatchLogs');

        return $this->success([
            'order' => $order,
            'offer' => [
                'id' => $result['offer']->id,
                'status' => $result['offer']->status,
                'expires_at' => $result['offer']->expires_at?->toIso8601String(),
                'partner_id' => $result['offer']->candidate_id,
            ],
        ], 'Delivery partner assigned');
    }

    /**
     * Cancel (reject) the already-locked order on behalf of the vendor.
     *
     * Before acceptance this is a plain reject. Once the vendor has accepted
     * (e.g. an item turned out to be out of stock) a reason is mandatory, as
     * the customer sees it. DeliveryService::cancelOrder releases inventory
     * reservations and the delivery slot, frees the partner, credits wallet
     * spend back and opens RefundService refunds for captured payments.
     */
    private function cancelLocked(Order $order, User $user, Request $request): Order|JsonResponse
    {
        $current = strtoupper((string) $order->status);

        if ($current === 'CANCELLED') {
            $by = $order->cancelled_by_type && $order->cancelled_by_type !== 'vendor'
                ? ' by the '.str_replace('_', ' ', (string) $order->cancelled_by_type)
                : '';

            return $this->staleTransition($order, 'CANCELLED', "This order has already been cancelled{$by}.");
        }

        if (! $this->vendorCanCancel($order)) {
            return $this->staleTransition(
                $order,
                'CANCELLED',
                "This order is {$this->statusLabel($current)} and can no longer be cancelled by the store. Contact support if it cannot be fulfilled."
            );
        }

        $reason = trim((string) ($request->input('reason') ?? $request->input('note') ?? ''));
        $accepted = ! in_array($current, self::PRE_ACCEPT_STATUSES, true);

        if ($accepted && $reason === '') {
            return $this->error(
                'A cancellation reason is required once the order has been accepted',
                ['reason' => ['Tell the customer why the order is being cancelled.']],
                422
            );
        }

        $cancelled = app(DeliveryService::class)->cancelOrder(
            $order,
            $user,
            $reason !== '' ? $reason : 'Rejected by vendor',
            $this->cancellationScope($order),
        );

        // An admin impersonating the store is an admin cancellation: no
        // automatic penalty (the admin can still charge one by hand).
        if (! $this->isImpersonating($user)) {
            $this->chargeCancellationPenalty((int) $cancelled->id, $request->input('reason_code'), $reason);
        }

        // R4-7: vendor rejected — try to reroute to a neighbouring vendor
        // that carries the same canonical dish. Deferred to afterCommit so a
        // reroute lookup never rolls back the customer's cancellation.
        DB::afterCommit(function () use ($cancelled) {
            try {
                app(OrderRerouteService::class)
                    ->attemptReroute($cancelled, OrderRerouteAttempt::REASON_REJECTED);
            } catch (\Throwable $e) {
                report($e);
            }
        });

        return $cancelled;
    }

    /**
     * Charge the store's penalty for rejecting/cancelling (out of stock,
     * store closed, other) once the cancellation has committed, in its own
     * transaction: a penalty failure (even a deadlock, which would roll back
     * an enclosing transaction) is reported but never undoes the customer's
     * cancellation and refund.
     */
    private function chargeCancellationPenalty(int $orderId, ?string $reasonCode, string $reason): void
    {
        DB::afterCommit(function () use ($orderId, $reasonCode, $reason) {
            try {
                $order = Order::find($orderId);

                if ($order && strtoupper((string) $order->status) === 'CANCELLED') {
                    app(VendorPenaltyService::class)->chargeForVendorCancellation($order, $reasonCode, $reason);
                }
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    private function isImpersonating(User $user): bool
    {
        $token = $user->currentAccessToken();

        return $token instanceof PersonalAccessToken
            && is_string($token->name)
            && str_starts_with($token->name, 'impersonation:');
    }

    /**
     * Whether the store may still cancel the order.
     *
     * The state machine's default (customer/vendor) rules stop at
     * PARTNER_ASSIGNED, but ASAP grocery orders are dispatched the moment
     * they are accepted and food orders can be claimed mid-preparation, so a
     * store that discovers an item is out of stock usually already has a
     * partner on the way. The store may therefore also cancel an order a
     * partner holds as long as the partner has not picked it up: the goods
     * are still in the store and DeliveryService::cancelOrder drops the order
     * from the partner's trip, frees the partner and expires the offers.
     * PICKED_UP and later stay admin-only.
     */
    private function vendorCanCancel(Order $order): bool
    {
        if (OrderStateMachine::canTransition($order, 'CANCELLED')) {
            return true;
        }

        return $this->isCancellablePartnerHeldOrder($order);
    }

    private function isCancellablePartnerHeldOrder(Order $order): bool
    {
        return $this->isPartnerHeld($order) && $order->picked_up_at === null;
    }

    /**
     * Actor scope handed to DeliveryService::cancelOrder. The state machine
     * only exposes the admin scope for cancelling a dispatched order, so it
     * is passed solely for a partner-held order that vendorCanCancel() has
     * already narrowed to "assigned but not picked up"; every other cancel
     * runs under the default rules.
     */
    private function cancellationScope(Order $order): ?string
    {
        if (OrderStateMachine::canTransition($order, 'CANCELLED')) {
            return null;
        }

        return $this->isCancellablePartnerHeldOrder($order) ? OrderStateMachine::ACTOR_ADMIN : null;
    }

    /**
     * A partner already holds the order while the vendor is still preparing
     * it. The order keeps its PARTNER_ASSIGNED status — the partner app,
     * grocery trip and partner busy state all key off it — and the vendor's
     * progress is recorded on the stage timestamps and in the history.
     */
    private function isPartnerHeld(Order $order): bool
    {
        return $order->delivery_partner_id !== null
            && strtoupper((string) $order->status) === 'PARTNER_ASSIGNED';
    }

    private function recordPartnerHeldStage(Order $order, string $stage, User $user, ?string $note, ?string &$outcome): Order|JsonResponse
    {
        $rank = $this->preparationRank($order, $stage);
        $progress = $this->preparationProgress($order);

        if ($rank === null || $rank <= $progress) {
            return $this->staleTransition(
                $order,
                $stage,
                "This order is already past {$this->statusLabel($stage)}. Refresh to see its latest state."
            );
        }

        $order->update($this->statusTimestamps($stage));

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'status' => $stage,
            'old_status' => 'PARTNER_ASSIGNED',
            'new_status' => 'PARTNER_ASSIGNED',
            'changed_at' => now(),
            'notes' => $note ?? 'Vendor marked '.$this->statusLabel($stage).' (delivery partner assigned)',
            'changed_by' => $user->id,
            'changed_by_type' => 'vendor',
            'meta' => ['vendor_stage' => $stage, 'partner_held' => true],
        ]);

        $outcome = 'stage';

        return $order;
    }

    /**
     * @return array<string, int>
     */
    private function preparationRanks(Order $order): array
    {
        return $order->order_type === 'grocery' ? self::GROCERY_PREPARATION_RANK : self::FOOD_PREPARATION_RANK;
    }

    private function preparationRank(Order $order, string $status): ?int
    {
        return $this->preparationRanks($order)[strtoupper($status)] ?? null;
    }

    /**
     * How far the vendor has prepared the order. For an order a partner
     * already holds, the stage timestamps are the record.
     */
    private function preparationProgress(Order $order): int
    {
        $ranks = $this->preparationRanks($order);
        $current = strtoupper((string) $order->status);

        if (! $this->isPartnerHeld($order)) {
            if (in_array($current, self::PRE_ACCEPT_STATUSES, true)) {
                return -1;
            }

            return $ranks[$current] ?? PHP_INT_MAX;
        }

        return match (true) {
            $order->ready_at !== null => $ranks['READY'],
            $order->order_type === 'grocery' && $order->packed_at !== null => $ranks['PACKED'],
            $order->order_type === 'grocery' && $order->packing_at !== null => $ranks['PACKING'],
            $order->picking_at !== null || $order->preparing_at !== null => 1,
            default => 0,
        };
    }

    /**
     * Actions the vendor can take right now: the next preparation step (if
     * any) followed by `cancelled` when the order may still be cancelled.
     * Computed server-side from the state machine so the panel never offers
     * a button the API would reject.
     *
     * @return list<string>
     */
    private function vendorActions(Order $order): array
    {
        $current = strtoupper((string) $order->status);

        if (in_array($current, ['DELIVERED', 'CANCELLED'], true)) {
            return [];
        }

        $actions = [];
        $progress = $this->preparationProgress($order);
        $chain = $order->order_type === 'grocery' ? self::GROCERY_CHAIN : self::FOOD_CHAIN;

        foreach ($chain as $step) {
            $rank = $this->preparationRank($order, $step);

            if ($rank === null || $rank <= $progress) {
                continue;
            }

            if ($current === 'SCHEDULED' && ! in_array($step, self::SCHEDULED_PREPARATION_STATUSES, true)) {
                continue;
            }

            if (OrderStateMachine::canTransition($order, $step)) {
                $actions[] = strtolower($step);
                break;
            }
        }

        if ($this->vendorCanCancel($order)) {
            $actions[] = 'cancelled';
        }

        return $actions;
    }

    private function withVendorActions(Order $order): Order
    {
        return $order->setAttribute('vendor_actions', $this->vendorActions($order));
    }

    private function staleTransition(Order $order, string $target, ?string $message = null): JsonResponse
    {
        $current = strtoupper((string) $order->status);
        $message ??= "This order is {$this->statusLabel($current)} and can't be moved to {$this->statusLabel($target)}. Refresh to see its latest state.";

        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => ['status' => [$message]],
            'current_status' => $current,
            'requested_status' => strtoupper($target),
        ], 409);
    }

    private function statusLabel(string $status): string
    {
        return strtolower(str_replace('_', ' ', $status));
    }

    protected function statusTimestamps(string $status): array
    {
        return match ($status) {
            'ACCEPTED', 'CONFIRMED' => ['confirmed_at' => now()],
            'PREPARING' => ['preparing_at' => now()],
            'PICKING', 'PROCESSING' => ['picking_at' => now()],
            'PACKING' => ['packing_at' => now()],
            'PACKED' => ['packed_at' => now()],
            'READY' => ['ready_at' => now()],
            default => [],
        };
    }

    protected function recordHistory(Order $order, string $newStatus, $user, string $changedByType, ?string $note, ?string $oldStatus = null): void
    {
        $previous = strtoupper((string) ($oldStatus ?? $order->status));

        if ($previous === strtoupper($newStatus)) {
            return;
        }

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'status' => $newStatus,
            'old_status' => $previous,
            'new_status' => strtoupper($newStatus),
            'changed_at' => now(),
            'notes' => $note,
            'changed_by' => $user->id,
            'changed_by_type' => $changedByType,
        ]);
    }
}
