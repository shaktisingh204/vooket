<?php

namespace App\Services;

use App\Exceptions\InvalidOrderTransitionException;
use App\Models\Order;

/**
 * Server-authoritative legal transition map for orders.
 *
 * Food chain:
 *   PENDING -> PLACED -> ACCEPTED/CONFIRMED -> PREPARING -> READY
 * Grocery chain:
 *   PENDING -> PLACED -> ACCEPTED/CONFIRMED -> (PICKING | PROCESSING)
 *     -> PACKING -> PACKED -> READY
 * Scheduled food chain:
 *   SCHEDULED -> PENDING (released at slot minus preparation minus buffer),
 *     then the normal food chain; hidden from the vendor until released
 * Scheduled grocery chain:
 *   SCHEDULED -> PENDING (only when the booked slot starts)
 *     or SCHEDULED -> ACCEPTED -> (PICKING | PROCESSING | PREPARING) -> PACKED
 *     -> READY, with partner dispatch held until the slot's dispatch lead time
 * Dispatch chain (both services):
 *   (vendor-accepted state) -> PARTNER_ASSIGNED -> PICKED_UP
 *     -> OUT_FOR_DELIVERY -> ARRIVED -> DELIVERED
 *
 * Proposal flow: "Restaurant Accepts -> Preparation -> Delivery Partner
 * Assigned". A partner may therefore be assigned once the vendor has accepted
 * the order (food: ACCEPTED / CONFIRMED / PREPARING / READY; grocery also
 * PICKING / PROCESSING / PACKED), never while it is still PENDING or PLACED.
 * Once assigned the order keeps PARTNER_ASSIGNED while the vendor finishes
 * preparing it (the vendor's READY/PACKED step is recorded through `ready_at`
 * / `packed_at`, see `retainsPartnerAssignment()`), and the partner may only
 * pick it up after the vendor has marked it ready (`isReadyForPickup()`).
 *
 * DELIVERED and CANCELLED are terminal. Customers and vendors may only cancel
 * from pre-dispatch states; an admin may additionally cancel an order whose
 * partner is assigned or has already picked it up (`ACTOR_ADMIN`).
 */
class OrderStateMachine
{
    /** Actor scope that unlocks the admin-only recovery transitions. */
    public const ACTOR_ADMIN = 'admin';

    /**
     * Vendor-accepted food statuses from which a delivery partner may be
     * offered / assigned the order.
     *
     * @var list<string>
     */
    public const FOOD_DISPATCHABLE_STATUSES = ['ACCEPTED', 'CONFIRMED', 'PREPARING', 'READY'];

    /**
     * Vendor-accepted grocery statuses from which a delivery partner may be
     * offered / assigned the order.
     *
     * @var list<string>
     */
    public const GROCERY_DISPATCHABLE_STATUSES = ['ACCEPTED', 'CONFIRMED', 'PICKING', 'PROCESSING', 'PACKING', 'PACKED', 'PREPARING', 'READY'];

    /**
     * Payment methods whose outstanding balance is settled at the door; such
     * an order is dispatchable before the full amount has been captured.
     * `wallet` is deliberately NOT here: a wallet order is prepaid (see
     * Order::PREPAID_PAYMENT_METHODS) and checkout rejects a balance that
     * cannot cover it, so dispatch follows the same rule as vendor visibility.
     *
     * @var list<string>
     */
    public const CASH_PAYMENT_METHODS = ['cash_on_delivery', 'cod', 'cash'];

    /**
     * Vendor preparation steps that may still be recorded after a partner has
     * been assigned (the order stays PARTNER_ASSIGNED, only the step's
     * timestamp is stamped).
     *
     * @var list<string>
     */
    public const PREPARATION_STATUSES = ['PREPARING', 'PICKING', 'PROCESSING', 'PACKING', 'PACKED', 'READY'];

    /**
     * Statuses an admin may still cancel from once dispatch has started.
     *
     * @var list<string>
     */
    public const ADMIN_CANCELABLE_DISPATCH_STATUSES = ['PARTNER_ASSIGNED', 'PICKED_UP'];

    private const PRE_DELIVERY_SHARED = [
        'PLACED' => ['PENDING'],
        'ACCEPTED' => ['PENDING', 'PLACED'],
        'CONFIRMED' => ['PENDING', 'PLACED', 'ACCEPTED', 'CONFIRMED'],
    ];

    private const FOOD_PRE_DELIVERY = [
        'PREPARING' => ['PENDING', 'PLACED', 'ACCEPTED', 'CONFIRMED', 'PARTNER_ASSIGNED'],
        'READY' => ['PENDING', 'PLACED', 'ACCEPTED', 'CONFIRMED', 'PREPARING', 'PARTNER_ASSIGNED'],
    ];

    private const GROCERY_PRE_DELIVERY = [
        'PICKING' => ['PENDING', 'PLACED', 'ACCEPTED', 'CONFIRMED', 'PARTNER_ASSIGNED'],
        'PROCESSING' => ['PENDING', 'PLACED', 'ACCEPTED', 'CONFIRMED', 'PICKING', 'PARTNER_ASSIGNED'],
        'PACKING' => ['PICKING', 'PROCESSING', 'PARTNER_ASSIGNED'],
        'PACKED' => ['PICKING', 'PACKING', 'PROCESSING', 'ACCEPTED', 'CONFIRMED', 'PLACED', 'PARTNER_ASSIGNED'],
        'PREPARING' => ['PENDING', 'PLACED', 'ACCEPTED', 'CONFIRMED', 'PARTNER_ASSIGNED'],
        'READY' => ['PENDING', 'PLACED', 'ACCEPTED', 'CONFIRMED', 'PREPARING', 'PICKING', 'PACKING', 'PROCESSING', 'PACKED', 'PARTNER_ASSIGNED'],
    ];

    /**
     * PARTNER_ASSIGNED is resolved per service through
     * `dispatchableStatuses()` and is therefore absent here.
     */
    private const DISPATCH_CHAIN = [
        'PICKED_UP' => ['PARTNER_ASSIGNED', 'READY'],
        'OUT_FOR_DELIVERY' => ['PICKED_UP', 'READY'],
        'ARRIVED' => ['OUT_FOR_DELIVERY'],
        'DELIVERED' => ['OUT_FOR_DELIVERY', 'ARRIVED', 'PICKED_UP'],
    ];

    private const DISPATCH_STATUSES = [
        'PARTNER_ASSIGNED',
        'PICKED_UP',
        'OUT_FOR_DELIVERY',
        'ARRIVED',
        'DELIVERED',
        'CANCELLED',
    ];

    private const CANCELABLE_BEFORE_READY = [
        'PENDING', 'PLACED', 'ACCEPTED', 'CONFIRMED', 'SCHEDULED',
    ];

    private const GROCERY_ONLY_STATUSES = ['PICKING', 'PACKING', 'PROCESSING', 'PACKED', 'SCHEDULED'];

    /**
     * A scheduled grocery order leaves its inert state either when its slot
     * starts (`PENDING`, by the activation command) or when the vendor
     * accepts it early and prepares it ahead of the slot (`ACCEPTED`).
     *
     * Dispatch statuses are deliberately absent: a scheduled order can only
     * reach a partner through the normal offer flow, never by a direct status
     * change.
     */
    private const SCHEDULED_TRANSITIONS = [
        'PENDING' => ['SCHEDULED'],
        'ACCEPTED' => ['SCHEDULED'],
        'CONFIRMED' => ['SCHEDULED'],
    ];

    public static function canTransition(Order $order, string $target, ?string $actor = null): bool
    {
        $current = strtoupper((string) $order->status);
        $target = strtoupper($target);

        if ($current === $target) {
            return true;
        }

        if (in_array($current, ['DELIVERED', 'CANCELLED'], true)) {
            return false;
        }

        if ($target === 'CANCELLED') {
            if ($actor === self::ACTOR_ADMIN && in_array($current, self::ADMIN_CANCELABLE_DISPATCH_STATUSES, true)) {
                return true;
            }

            if (in_array($current, self::DISPATCH_STATUSES, true)) {
                return false;
            }

            if (in_array($current, self::CANCELABLE_BEFORE_READY, true)) {
                return true;
            }

            return self::isCancelableAfterAccept($order, $current);
        }

        if ($target === 'PARTNER_ASSIGNED') {
            return in_array($current, self::dispatchableStatuses($order), true);
        }

        if (in_array($target, self::DISPATCH_STATUSES, true)) {
            if ($target === 'DELIVERED' && in_array($current, ['PICKED_UP', 'OUT_FOR_DELIVERY'], true)) {
                return true;
            }

            return in_array($current, self::DISPATCH_CHAIN[$target] ?? [], true);
        }

        if (in_array($target, self::GROCERY_ONLY_STATUSES, true) && $order->order_type !== 'grocery') {
            return false;
        }

        if ($current === 'SCHEDULED') {
            // A scheduled food order is hidden from the vendor until it is
            // released into the normal queue, so its only way forward is
            // PENDING (by food:release-scheduled-orders).
            if ($order->order_type === 'food') {
                return $target === 'PENDING';
            }

            return in_array($current, self::SCHEDULED_TRANSITIONS[$target] ?? [], true);
        }

        $preDelivery = $order->order_type === 'grocery'
            ? self::PRE_DELIVERY_SHARED + self::GROCERY_PRE_DELIVERY
            : self::PRE_DELIVERY_SHARED + self::FOOD_PRE_DELIVERY;

        return in_array($current, $preDelivery[$target] ?? [], true);
    }

    /**
     * @throws InvalidOrderTransitionException
     */
    public static function assertCanTransition(Order $order, string $target, ?string $actor = null): void
    {
        if (! self::canTransition($order, $target, $actor)) {
            throw new InvalidOrderTransitionException(
                "Cannot move order {$order->order_number} from {$order->status} to ".strtoupper($target),
                (string) $order->status,
                strtoupper($target),
                (int) $order->id
            );
        }
    }

    /**
     * Vendor-accepted statuses from which a partner may be offered or
     * assigned this order, by service.
     *
     * @return list<string>
     */
    public static function dispatchableStatuses(Order|string $order): array
    {
        $type = $order instanceof Order ? (string) $order->order_type : $order;

        return $type === 'grocery' ? self::GROCERY_DISPATCHABLE_STATUSES : self::FOOD_DISPATCHABLE_STATUSES;
    }

    /**
     * Every status any service may be dispatched from (for broad queries
     * that are then narrowed per order).
     *
     * @return list<string>
     */
    public static function allDispatchableStatuses(): array
    {
        return array_values(array_unique(array_merge(self::FOOD_DISPATCHABLE_STATUSES, self::GROCERY_DISPATCHABLE_STATUSES)));
    }

    /**
     * Whether the vendor has accepted the order and it is still waiting for
     * a partner (status-wise; payment and slot timing are checked separately).
     */
    public static function isDispatchableStatus(Order $order): bool
    {
        return in_array(strtoupper((string) $order->status), self::dispatchableStatuses($order), true);
    }

    /**
     * An order may only be handed to a partner when it is paid, or when the
     * customer settles at the door (cash on delivery). A pending online or
     * wallet payment must never put a partner on the road.
     */
    public static function isPaymentClearedForDispatch(Order $order): bool
    {
        if (in_array(strtolower((string) $order->payment_method), self::CASH_PAYMENT_METHODS, true)) {
            return true;
        }

        if (strtolower((string) $order->payment_status) === 'paid') {
            return true;
        }

        $totalPaise = (int) round(((float) ($order->total_amount ?? 0)) * 100);
        $walletPaise = (int) round(((float) ($order->wallet_used ?? 0)) * 100);

        // Fully covered by the wallet at checkout (or a zero-value order).
        return $totalPaise <= 0 || $walletPaise >= $totalPaise;
    }

    /**
     * A vendor preparation step recorded on an order whose partner is
     * already assigned keeps the order PARTNER_ASSIGNED: the step is only
     * stamped (`ready_at`, `packed_at`, ...) so the partner keeps the job and
     * every client keeps a single, coherent dispatch status.
     */
    public static function retainsPartnerAssignment(Order $order, string $target): bool
    {
        return strtoupper((string) $order->status) === 'PARTNER_ASSIGNED'
            && $order->delivery_partner_id !== null
            && in_array(strtoupper($target), self::PREPARATION_STATUSES, true);
    }

    /**
     * The status an order actually lands in when `$target` is applied.
     */
    public static function resultingStatus(Order $order, string $target): string
    {
        return self::retainsPartnerAssignment($order, $target) ? 'PARTNER_ASSIGNED' : strtoupper($target);
    }

    /**
     * Whether the vendor has finished the order so the assigned partner may
     * collect it: food must have been marked READY, grocery READY or PACKED
     * (picking and packing done).
     */
    public static function isReadyForPickup(Order $order): bool
    {
        $status = strtoupper((string) $order->status);

        if ($status === 'READY' || $order->ready_at !== null) {
            return true;
        }

        if ($order->order_type === 'grocery') {
            return $status === 'PACKED' || $order->packed_at !== null;
        }

        return false;
    }

    /**
     * Whether an admin may take the assigned partner off this order: the
     * partner holds it but has not collected it yet.
     */
    public static function canUnassignPartner(Order $order): bool
    {
        if ($order->delivery_partner_id === null) {
            return false;
        }

        $status = strtoupper((string) $order->status);

        return $status === 'PARTNER_ASSIGNED' || in_array($status, self::dispatchableStatuses($order), true);
    }

    /**
     * The vendor-side status an unassigned order returns to, derived from the
     * preparation steps the vendor has actually recorded.
     */
    public static function statusAfterUnassign(Order $order): string
    {
        $status = strtoupper((string) $order->status);

        if ($status !== 'PARTNER_ASSIGNED') {
            return $status;
        }

        if ($order->ready_at !== null) {
            return 'READY';
        }

        if ($order->order_type === 'grocery') {
            if ($order->packed_at !== null) {
                return 'PACKED';
            }

            if ($order->packing_at !== null) {
                return 'PACKING';
            }

            if ($order->picking_at !== null) {
                return 'PICKING';
            }
        }

        if ($order->preparing_at !== null) {
            return 'PREPARING';
        }

        return 'ACCEPTED';
    }

    private static function isCancelableAfterAccept(Order $order, string $current): bool
    {
        if ($order->order_type === 'grocery') {
            return in_array($current, ['PREPARING', 'PICKING', 'PACKING', 'PROCESSING', 'PACKED', 'READY'], true);
        }

        return in_array($current, ['PREPARING', 'READY'], true);
    }
}
