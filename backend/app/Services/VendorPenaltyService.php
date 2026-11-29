<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Payout;
use App\Models\Restaurant;
use App\Models\Settlement;
use App\Models\SettlementItem;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorPenalty;
use App\Models\VendorPenaltyRule;
use App\Models\WalletTransaction;
use App\Services\Dispatch\OrderServiceTypeResolver;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\Money;
use App\Support\SettlementCycle;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Vendor penalty charges: out of stock, store closed, other issues.
 *
 * Automatic triggers (each charges an order at most once, enforced by the
 * unique `order_key`):
 * - the vendor rejects/cancels an order as out of stock, or an admin removes
 *   items from a grocery order as out of stock;
 * - the vendor rejects/cancels an order because the store is closed or too
 *   busy, or an order expires without acceptance while the outlet is open
 *   and inside its operating hours.
 * Nothing is charged for orders cancelled by the customer or an admin, for
 * dark stores (platform-operated), or when the outlet was outside its hours
 * (the platform should not have taken the order).
 *
 * Money: a penalty is recovered from the vendor's open settlements as debit
 * lines (`vendor_penalty`) together with a matching vendor wallet debit, never
 * more than the vendor's unpaid balance, so a payout never goes negative.
 * Whatever cannot be recovered yet carries forward and is recovered as new
 * earnings arrive (CommissionService) or at the settlement run. A waiver
 * never edits the amount: it books credit lines (`vendor_penalty_reversal`)
 * on an open settlement and credits the wallet back.
 */
class VendorPenaltyService
{
    public const TRIGGER_VENDOR_CANCELLATION = 'vendor_cancellation';

    public const TRIGGER_ACCEPTANCE_TIMEOUT = 'acceptance_timeout';

    public const TRIGGER_ITEM_ADJUSTMENT = 'item_adjustment';

    public const TRIGGER_ADMIN = 'admin';

    /** Reason codes the vendor panel sends when rejecting or cancelling. */
    public const VENDOR_REASON_CODES = ['out_of_stock', 'item_unavailable', 'store_closed', 'too_busy', 'other'];

    public const WALLET_DEBIT_TYPE = 'PENALTY';

    public const WALLET_CREDIT_TYPE = 'PENALTY_REVERSAL';

    public function __construct(
        private WalletService $walletService,
        private AuditService $auditService,
        private NotificationDispatcher $notifications,
        private OrderRulesService $orderRules,
        private OrderServiceTypeResolver $serviceTypeResolver,
    ) {}

    /**
     * Map a vendor reason code (or, from older clients, the free-text reason)
     * to a penalty reason.
     */
    public static function classifyReason(?string $code, ?string $text = null): string
    {
        $code = strtolower(trim((string) $code));

        $fromCode = match ($code) {
            'out_of_stock', 'item_unavailable', 'unavailable' => VendorPenaltyRule::REASON_OUT_OF_STOCK,
            'store_closed', 'closed', 'too_busy', 'busy' => VendorPenaltyRule::REASON_STORE_CLOSED,
            'other' => VendorPenaltyRule::REASON_OTHER,
            default => null,
        };

        if ($fromCode !== null) {
            return $fromCode;
        }

        $text = strtolower((string) $text);

        // Only stock wording: a bare "unavailable" also covers reasons that
        // are not the store's fault ("delivery partner unavailable").
        if (preg_match('/out[\s-]*of[\s-]*stock|sold[\s-]*out|no stock|\b(items?|products?|dish(es)?)\s+(is\s+|are\s+)?(not available|unavailable)|\bunavailable\s+(items?|products?|dish(es)?)\b/', $text) === 1) {
            return VendorPenaltyRule::REASON_OUT_OF_STOCK;
        }

        if (preg_match('/\bclos(ed|ing)\b|too busy|\bbusy\b|shut/', $text) === 1) {
            return VendorPenaltyRule::REASON_STORE_CLOSED;
        }

        return VendorPenaltyRule::REASON_OTHER;
    }

    /**
     * The vendor rejected or cancelled the order. Called inside the
     * cancellation transaction, after the order is CANCELLED.
     */
    public function chargeForVendorCancellation(Order $order, ?string $reasonCode, ?string $reasonText): ?VendorPenalty
    {
        // Only the store's own cancellation: never one by the customer, an
        // admin, a delivery partner or the system.
        if ($order->cancelled_by_type !== null && $order->cancelled_by_type !== 'vendor') {
            return null;
        }

        $reason = self::classifyReason($reasonCode, $reasonText);

        // The store says it is closed, but the order was placed outside its
        // hours: the platform should never have taken it.
        if ($reason === VendorPenaltyRule::REASON_STORE_CLOSED
            && ! $this->outletWithinHours($order, $this->awaitingAcceptanceSince($order))) {
            return null;
        }

        $label = VendorPenaltyRule::REASON_LABELS[$reason];
        $detail = trim((string) $reasonText);

        return $this->autoCharge(
            $order,
            $reason,
            self::TRIGGER_VENDOR_CANCELLATION,
            "{$label}: order #{$order->order_number} cancelled by the store".($detail !== '' ? " ({$detail})" : ''),
        );
    }

    /**
     * The order expired without the vendor accepting it. Charged as "store
     * closed" only while the outlet is marked open and inside its hours.
     */
    public function chargeForAcceptanceTimeout(Order $order): ?VendorPenalty
    {
        if (strtoupper((string) $order->status) !== 'CANCELLED' || ($order->cancelled_by_type !== null && $order->cancelled_by_type !== 'system')) {
            return null;
        }

        $outlet = $this->outletFor($order);

        if ($outlet !== null && ! (bool) ($outlet->is_open ?? true)) {
            return null;
        }

        if (! $this->outletWithinHours($order, now()) || ! $this->outletWithinHours($order, $this->awaitingAcceptanceSince($order))) {
            return null;
        }

        return $this->autoCharge(
            $order,
            VendorPenaltyRule::REASON_STORE_CLOSED,
            self::TRIGGER_ACCEPTANCE_TIMEOUT,
            "Store closed / not responding: order #{$order->order_number} expired without being accepted",
        );
    }

    /**
     * An admin removed items from a grocery order. Only an out-of-stock /
     * unavailable reason charges the vendor; damaged or missing items are
     * handled by the refund itself.
     */
    public function chargeForItemAdjustment(Order $order, ?string $reasonCode, ?string $reasonText, ?User $admin = null): ?VendorPenalty
    {
        $code = strtolower(trim((string) $reasonCode));

        $reason = $code !== ''
            ? (in_array($code, ['out_of_stock', 'item_unavailable', 'unavailable'], true) ? VendorPenaltyRule::REASON_OUT_OF_STOCK : null)
            : (self::classifyReason(null, $reasonText) === VendorPenaltyRule::REASON_OUT_OF_STOCK ? VendorPenaltyRule::REASON_OUT_OF_STOCK : null);

        if ($reason === null) {
            return null;
        }

        return $this->autoCharge(
            $order,
            $reason,
            self::TRIGGER_ITEM_ADJUSTMENT,
            "Out of stock: items removed from order #{$order->order_number}".(trim((string) $reasonText) !== '' ? ' ('.trim((string) $reasonText).')' : ''),
            $admin,
        );
    }

    /**
     * Admin charges a penalty by hand. The amount is the admin's; an order,
     * when given, must belong to the vendor and must not already carry an
     * applied penalty.
     */
    public function chargeManually(Vendor $vendor, string $reason, Money $amount, string $description, ?int $orderId, User $admin): VendorPenalty
    {
        if (! in_array($reason, VendorPenaltyRule::REASONS, true)) {
            throw new RuntimeException('Unknown penalty reason');
        }

        if (! $amount->isPositive()) {
            throw new RuntimeException('Penalty amount must be positive');
        }

        $penalty = DB::transaction(function () use ($vendor, $reason, $amount, $description, $orderId, $admin) {
            Vendor::whereKey($vendor->id)->lockForUpdate()->first();

            $order = null;

            if ($orderId !== null) {
                $order = Order::whereKey($orderId)->lockForUpdate()->first();

                if (! $order || (int) $order->vendor_id !== (int) $vendor->id) {
                    throw new RuntimeException('The order does not belong to this vendor');
                }

                if (VendorPenalty::where('order_id', $order->id)->where('status', VendorPenalty::STATUS_APPLIED)->exists()) {
                    throw new RuntimeException('This order already has a penalty. Waive it first to charge a different amount.');
                }
            }

            $penalty = VendorPenalty::create([
                'penalty_number' => $this->penaltyNumber(),
                'vendor_id' => $vendor->id,
                'order_id' => $order?->id,
                'order_key' => null,
                'reason' => $reason,
                'trigger' => self::TRIGGER_ADMIN,
                'service' => $order ? $this->serviceOf($order) : $this->vendorService($vendor),
                'description' => $description,
                'amount' => $amount->major(),
                'base_amount' => $order ? $this->baseAmount($order)->major() : null,
                'is_grace' => false,
                'status' => VendorPenalty::STATUS_APPLIED,
                'source' => VendorPenalty::SOURCE_ADMIN,
                'created_by' => $admin->id,
            ]);

            $this->auditService->log(
                action: 'vendor_penalty.charged',
                entityType: VendorPenalty::class,
                entityId: $penalty->id,
                newValues: ['reason' => $reason, 'amount' => $amount->major(), 'order_id' => $order?->id, 'source' => VendorPenalty::SOURCE_ADMIN],
                description: "Penalty {$penalty->penalty_number} of ₹{$amount->major()} charged to {$vendor->business_name} by admin",
                meta: ['vendor_id' => $vendor->id],
                actor: $admin,
            );

            $this->recoverOutstanding($vendor->id);
            $this->notifyApplied($penalty, $vendor);

            return $penalty;
        });

        return $penalty->fresh();
    }

    /**
     * Waive (or reverse) an applied penalty. The amount stays as recorded;
     * every recovered rupee is credited back to an open settlement and the
     * vendor wallet. The part not yet recovered simply stops being collected.
     */
    public function waive(VendorPenalty $penalty, User $actor, string $reason, string $status = VendorPenalty::STATUS_WAIVED): VendorPenalty
    {
        if (! in_array($status, [VendorPenalty::STATUS_WAIVED, VendorPenalty::STATUS_REVERSED], true)) {
            throw new RuntimeException('A penalty can only be waived or reversed');
        }

        return DB::transaction(function () use ($penalty, $actor, $reason, $status) {
            Vendor::whereKey($penalty->vendor_id)->lockForUpdate()->first();
            $locked = VendorPenalty::whereKey($penalty->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== VendorPenalty::STATUS_APPLIED) {
                throw new RuntimeException("This penalty is already {$locked->status}");
            }

            $recovered = $this->recoveredAmount($locked);

            $locked->update([
                'status' => $status,
                'waived_by' => $actor->id,
                'waived_reason' => $reason,
                'waived_at' => now(),
            ]);

            $this->reverseRecovery($locked);

            $vendor = Vendor::find($locked->vendor_id);

            $this->auditService->log(
                action: 'vendor_penalty.'.$status,
                entityType: VendorPenalty::class,
                entityId: $locked->id,
                oldValues: ['status' => VendorPenalty::STATUS_APPLIED],
                newValues: ['status' => $status, 'waived_reason' => $reason, 'credited_back' => $recovered->major()],
                description: "Penalty {$locked->penalty_number} {$status}".($vendor ? " for {$vendor->business_name}" : ''),
                meta: ['vendor_id' => $locked->vendor_id, 'amount' => (string) $locked->amount],
                actor: $actor,
            );

            if ($vendor?->user_id && Money::fromMajor((string) $locked->amount)->isPositive()) {
                $this->notifications->notify((int) $vendor->user_id, 'vendor.penalty_waived', $this->notificationVars($locked), $this->notificationOptions($locked));
            }

            return $locked->fresh();
        });
    }

    /**
     * Recover what the vendor's applied penalties still owe from the unpaid
     * settlement balance, oldest penalty first. Never takes more than the
     * vendor's withdrawable settlement balance or the wallet balance left
     * after in-flight payouts, so nothing goes negative; the rest carries
     * forward to the next run.
     *
     * Runs in (or opens) a transaction and locks the vendor row, so two
     * concurrent recoveries cannot both spend the same headroom.
     */
    public function recoverOutstanding(int $vendorId): Money
    {
        $hasApplied = $this->unrecovered(VendorPenalty::where('vendor_id', $vendorId))->exists();

        if (! $hasApplied) {
            return Money::zero();
        }

        return DB::transaction(function () use ($vendorId) {
            $vendor = Vendor::whereKey($vendorId)->lockForUpdate()->first();

            if (! $vendor) {
                return Money::zero();
            }

            $penalties = $this->unrecovered(VendorPenalty::where('vendor_id', $vendorId))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->map(fn (VendorPenalty $penalty) => [$penalty, $this->outstandingAmount($penalty)])
                ->filter(fn (array $row) => $row[1]->isPositive())
                ->values();

            if ($penalties->isEmpty()) {
                return Money::zero();
            }

            $capacity = $this->recoveryCapacity($vendor);

            if (! $capacity->isPositive()) {
                return Money::zero();
            }

            $settlements = Settlement::where('vendor_id', $vendorId)
                ->where('party_type', 'vendor')
                ->where('status', SettlementService::STATUS_PROCESSING)
                ->orderBy('period_start')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $recovered = Money::zero();

            foreach ($settlements as $settlement) {
                $room = Money::fromMajor((string) $settlement->net_payable)->sub(Money::fromMajor((string) $settlement->amount_paid));
                $touched = false;

                foreach ($penalties as $index => [$penalty, $owed]) {
                    if (! $room->isPositive() || ! $capacity->isPositive()) {
                        break;
                    }

                    if (! $owed->isPositive()) {
                        continue;
                    }

                    $take = $this->min($owed, $this->min($room, $capacity));

                    $item = SettlementItem::create([
                        'settlement_id' => $settlement->id,
                        'source_type' => Settlement::ITEM_VENDOR_PENALTY,
                        'source_id' => $penalty->id,
                        'amount' => $take->major(),
                        'direction' => 'debit',
                        'description' => 'Penalty '.$penalty->penalty_number.' ('.(VendorPenaltyRule::REASON_LABELS[$penalty->reason] ?? $penalty->reason).')',
                        'meta' => [
                            'penalty_id' => $penalty->id,
                            'penalty_number' => $penalty->penalty_number,
                            'reason' => $penalty->reason,
                            'order_id' => $penalty->order_id,
                            'penalty_amount' => (string) $penalty->amount,
                            'part_recovery' => $take->compareTo($owed) < 0,
                        ],
                    ]);

                    if ($vendor->user) {
                        $this->walletService->debit(
                            $vendor->user,
                            'vendor',
                            $take->major(),
                            self::WALLET_DEBIT_TYPE,
                            VendorPenalty::class,
                            $penalty->id,
                            'Penalty '.$penalty->penalty_number,
                            'vendor-penalty:'.$penalty->id.':item:'.$item->id,
                            ['penalty_id' => $penalty->id, 'settlement_id' => $settlement->id, 'settlement_item_id' => $item->id],
                        );
                    }

                    if ($penalty->settlement_id === null) {
                        $penalty->update(['settlement_id' => $settlement->id]);
                    }

                    $owed = $owed->sub($take);
                    $penalties[$index] = [$penalty, $owed];
                    $room = $room->sub($take);
                    $capacity = $capacity->sub($take);
                    $recovered = $recovered->add($take);
                    $touched = true;
                }

                if ($touched) {
                    $settlement->recalculateTotals();
                }

                if (! $capacity->isPositive()) {
                    break;
                }
            }

            return $recovered;
        });
    }

    /**
     * Recover outstanding penalties for every vendor that has any. Used by the
     * settlement run; each vendor is recovered in its own transaction.
     */
    public function recoverAllOutstanding(): int
    {
        $count = 0;

        $vendorIds = $this->unrecovered(VendorPenalty::query())
            ->distinct()
            ->pluck('vendor_id');

        foreach ($vendorIds as $vendorId) {
            try {
                if ($this->recoverOutstanding((int) $vendorId)->isPositive()) {
                    $count++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $count;
    }

    /**
     * Recovery that must never break the caller (CommissionService runs it
     * after an order's delivery commits): only reports a failure.
     */
    public function recoverOutstandingSafely(int $vendorId): void
    {
        try {
            DB::transaction(fn () => $this->recoverOutstanding($vendorId));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Applied penalties that still have something to recover. Fully
     * recovered ones stay `applied` forever, so filtering them in SQL keeps
     * the per-delivery recovery check cheap.
     *
     * @param  Builder<VendorPenalty>  $query
     * @return Builder<VendorPenalty>
     */
    private function unrecovered(Builder $query): Builder
    {
        return $query
            ->where('vendor_penalties.status', VendorPenalty::STATUS_APPLIED)
            ->where('vendor_penalties.amount', '>', 0)
            ->whereRaw(
                'vendor_penalties.amount > (SELECT COALESCE(SUM(settlement_items.amount), 0) FROM settlement_items WHERE settlement_items.source_type = ? AND settlement_items.source_id = vendor_penalties.id)',
                [Settlement::ITEM_VENDOR_PENALTY],
            );
    }

    public function recoveredAmount(VendorPenalty $penalty): Money
    {
        return Money::fromMajor((string) SettlementItem::where('source_type', Settlement::ITEM_VENDOR_PENALTY)
            ->where('source_id', $penalty->id)
            ->sum('amount'));
    }

    /**
     * What an applied penalty still has to recover. Zero once waived.
     */
    public function outstandingAmount(VendorPenalty $penalty): Money
    {
        if ($penalty->status !== VendorPenalty::STATUS_APPLIED) {
            return Money::zero();
        }

        $outstanding = Money::fromMajor((string) $penalty->amount)->sub($this->recoveredAmount($penalty));

        return $outstanding->isNegative() ? Money::zero() : $outstanding;
    }

    /**
     * Penalty figures for the given rows (and a total), applied net of waivers.
     *
     * @param  Builder<VendorPenalty>  $query
     * @return array{total_count: int, total_amount: float, waived_count: int, waived_amount: float, by_reason: list<array{reason: string, label: string, count: int, amount: float, waived_count: int, waived_amount: float}>}
     */
    public function summarize($query): array
    {
        $rows = (clone $query)
            ->reorder()
            ->select('reason', 'status', DB::raw('COUNT(*) as penalty_count'), DB::raw('SUM(amount) as penalty_amount'))
            ->groupBy('reason', 'status')
            ->get();

        $byReason = [];

        foreach (VendorPenaltyRule::REASONS as $reason) {
            $byReason[$reason] = ['reason' => $reason, 'label' => VendorPenaltyRule::REASON_LABELS[$reason], 'count' => 0, 'amount' => Money::zero(), 'waived_count' => 0, 'waived_amount' => Money::zero()];
        }

        foreach ($rows as $row) {
            $reason = (string) $row->reason;
            $byReason[$reason] ??= ['reason' => $reason, 'label' => Str::headline($reason), 'count' => 0, 'amount' => Money::zero(), 'waived_count' => 0, 'waived_amount' => Money::zero()];

            if ($row->status === VendorPenalty::STATUS_APPLIED) {
                $byReason[$reason]['count'] += (int) $row->penalty_count;
                $byReason[$reason]['amount'] = $byReason[$reason]['amount']->add(Money::fromMajor((string) ($row->penalty_amount ?? 0)));
            } else {
                $byReason[$reason]['waived_count'] += (int) $row->penalty_count;
                $byReason[$reason]['waived_amount'] = $byReason[$reason]['waived_amount']->add(Money::fromMajor((string) ($row->penalty_amount ?? 0)));
            }
        }

        $total = Money::zero();
        $waived = Money::zero();
        $count = 0;
        $waivedCount = 0;

        foreach ($byReason as $entry) {
            $total = $total->add($entry['amount']);
            $waived = $waived->add($entry['waived_amount']);
            $count += $entry['count'];
            $waivedCount += $entry['waived_count'];
        }

        return [
            'total_count' => $count,
            'total_amount' => (float) $total->major(),
            'waived_count' => $waivedCount,
            'waived_amount' => (float) $waived->major(),
            'by_reason' => array_values(array_map(fn (array $entry) => [
                'reason' => $entry['reason'],
                'label' => $entry['label'],
                'count' => $entry['count'],
                'amount' => (float) $entry['amount']->major(),
                'waived_count' => $entry['waived_count'],
                'waived_amount' => (float) $entry['waived_amount']->major(),
            ], $byReason)),
        ];
    }

    /**
     * The rules as the vendor sees them, each with a plain policy sentence.
     *
     * @return list<array<string, mixed>>
     */
    public function rulesForVendor(): array
    {
        return $this->rules()->map(fn (VendorPenaltyRule $rule) => [
            'reason' => $rule->reason,
            'label' => VendorPenaltyRule::REASON_LABELS[$rule->reason] ?? Str::headline($rule->reason),
            'is_enabled' => $rule->is_enabled,
            'charge_type' => $rule->charge_type,
            'amount' => (string) $rule->amount,
            'min_amount' => $rule->min_amount !== null ? (string) $rule->min_amount : null,
            'max_amount' => $rule->max_amount !== null ? (string) $rule->max_amount : null,
            'free_per_month' => $rule->free_per_month,
            'applies_to' => $rule->applies_to,
            'text' => $this->describeRule($rule),
        ])->values()->all();
    }

    /**
     * @return Collection<int, VendorPenaltyRule>
     */
    public function rules(): Collection
    {
        $rules = VendorPenaltyRule::whereIn('reason', VendorPenaltyRule::REASONS)->get()->keyBy('reason');

        return collect(VendorPenaltyRule::REASONS)
            ->filter(fn (string $reason) => $rules->has($reason))
            ->map(fn (string $reason) => $rules[$reason])
            ->values();
    }

    public function describeRule(VendorPenaltyRule $rule): string
    {
        $label = VendorPenaltyRule::REASON_LABELS[$rule->reason] ?? Str::headline($rule->reason);

        if (! $rule->is_enabled) {
            return "{$label}: no penalty.";
        }

        $amount = Money::fromMajor((string) $rule->amount);

        if (! $amount->isPositive()) {
            $charge = 'the admin decides the amount for each case';
        } elseif ($rule->charge_type === 'percent') {
            $bounds = array_filter([
                $rule->min_amount !== null && (float) $rule->min_amount > 0 ? 'min ₹'.$this->rupees((string) $rule->min_amount) : null,
                $rule->max_amount !== null && (float) $rule->max_amount > 0 ? 'max ₹'.$this->rupees((string) $rule->max_amount) : null,
            ]);
            $charge = $this->rupees((string) $rule->amount).'% of the order value'.($bounds !== [] ? ' ('.implode(', ', $bounds).')' : '');
        } else {
            $charge = '₹'.$this->rupees((string) $rule->amount).' per order';
        }

        $scope = match ($rule->applies_to) {
            'food' => ' (food orders)',
            'grocery' => ' (grocery orders)',
            default => '',
        };

        $free = (int) $rule->free_per_month;
        $grace = $free > 0 ? " The first {$free} each month ".($free === 1 ? 'is' : 'are').' free.' : '';

        return "{$label}{$scope}: {$charge}.{$grace} Deducted from your next settlement.";
    }

    /**
     * Penalty a rule charges on an order value: fixed rupees, or a percentage
     * clamped to the rule's min and max.
     */
    public function computeAmount(VendorPenaltyRule $rule, Money $base, ?Vendor $vendor = null): Money
    {
        // R4-2b: an active per-state override overrides the rule's own amount
        // for vendors registered in that state.
        $ruleAmount = $rule->effectiveAmountForVendor($vendor);

        $amount = $rule->charge_type === 'percent'
            ? ($base->isPositive() ? $base->percent($ruleAmount) : Money::zero())
            : Money::fromMajor($ruleAmount);

        if ($rule->min_amount !== null && Money::fromMajor((string) $rule->min_amount)->isPositive() && $amount->compareTo(Money::fromMajor((string) $rule->min_amount)) < 0) {
            $amount = Money::fromMajor((string) $rule->min_amount);
        }

        if ($rule->max_amount !== null && Money::fromMajor((string) $rule->max_amount)->isPositive() && $amount->compareTo(Money::fromMajor((string) $rule->max_amount)) > 0) {
            $amount = Money::fromMajor((string) $rule->max_amount);
        }

        // A percent rule with no order value and no minimum charges nothing.
        return $amount->isNegative() ? Money::zero() : $amount;
    }

    /**
     * When the order became actionable for the vendor: placed, released from
     * its schedule, or paid (prepaid orders stay hidden until paid).
     */
    public function awaitingAcceptanceSince(Order $order): Carbon
    {
        $moments = [Carbon::parse($order->created_at ?? now())];

        if ($order->scheduled_release_at !== null) {
            $moments[] = Carbon::parse($order->scheduled_release_at);
        }

        $released = OrderStatusHistory::where('order_id', $order->id)
            ->where(fn ($query) => $query->whereIn('new_status', ['PENDING', 'PLACED'])->orWhereIn('status', ['PENDING', 'PLACED']))
            ->whereNotNull('changed_at')
            ->max('changed_at');

        if ($released !== null) {
            $moments[] = Carbon::parse($released);
        }

        if (in_array($order->payment_method, Order::PREPAID_PAYMENT_METHODS, true)) {
            $paidAt = $order->payments()->where('status', 'SUCCESS')->max('paid_at');

            if ($paidAt !== null) {
                $moments[] = Carbon::parse($paidAt);
            }
        }

        return collect($moments)->sortDesc()->first();
    }

    /**
     * Charge a rule-based penalty for an order, once. Returns null when no
     * penalty applies (rule off, not applicable, ₹0 rule, dark store, already
     * charged).
     */
    private function autoCharge(Order $order, string $reason, string $trigger, string $description, ?User $actor = null): ?VendorPenalty
    {
        $vendor = $order->vendor;

        if (! $vendor || $vendor->is_dark_store) {
            return null;
        }

        try {
            return DB::transaction(function () use ($order, $vendor, $reason, $trigger, $description, $actor) {
                Vendor::whereKey($vendor->id)->lockForUpdate()->first();

                $orderKey = 'order:'.$order->id;

                if (VendorPenalty::where('order_key', $orderKey)->exists()
                    || VendorPenalty::where('order_id', $order->id)->where('status', VendorPenalty::STATUS_APPLIED)->exists()) {
                    return null;
                }

                $rule = VendorPenaltyRule::where('reason', $reason)->first();
                $service = $this->serviceOf($order);

                if (! $rule || ! $rule->is_enabled || ! $rule->appliesToService($service)) {
                    return null;
                }

                $base = $this->baseAmount($order);
                $amount = $this->computeAmount($rule, $base, $vendor);

                if (! $amount->isPositive()) {
                    return null;
                }

                $usedGrace = 0;
                $isGrace = false;

                if ((int) $rule->free_per_month > 0) {
                    $usedGrace = VendorPenalty::where('vendor_id', $vendor->id)
                        ->where('reason', $reason)
                        ->where('source', VendorPenalty::SOURCE_AUTO)
                        // A free case stays used even if it is later waived.
                        ->where(fn ($query) => $query->where('status', VendorPenalty::STATUS_APPLIED)->orWhere('is_grace', true))
                        ->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()])
                        ->count();

                    $isGrace = $usedGrace < (int) $rule->free_per_month;
                }

                $charged = $isGrace ? Money::zero() : $amount;

                $penalty = VendorPenalty::create([
                    'penalty_number' => $this->penaltyNumber(),
                    'vendor_id' => $vendor->id,
                    'order_id' => $order->id,
                    'order_key' => $orderKey,
                    'reason' => $reason,
                    'trigger' => $trigger,
                    'service' => $service,
                    'description' => $isGrace
                        ? $description.'. Free this month ('.($usedGrace + 1).' of '.$rule->free_per_month.'); ₹'.$amount->major().' from the next one.'
                        : $description,
                    'amount' => $charged->major(),
                    'base_amount' => $base->major(),
                    'is_grace' => $isGrace,
                    'rule_snapshot' => [
                        'rule_id' => $rule->id,
                        'charge_type' => $rule->charge_type,
                        'amount' => (string) $rule->amount,
                        'min_amount' => $rule->min_amount !== null ? (string) $rule->min_amount : null,
                        'max_amount' => $rule->max_amount !== null ? (string) $rule->max_amount : null,
                        'free_per_month' => (int) $rule->free_per_month,
                        'applies_to' => $rule->applies_to,
                        'computed_amount' => $amount->major(),
                    ],
                    'status' => VendorPenalty::STATUS_APPLIED,
                    'source' => VendorPenalty::SOURCE_AUTO,
                    'created_by' => $actor?->id,
                ]);

                $this->auditService->log(
                    action: 'vendor_penalty.charged',
                    entityType: VendorPenalty::class,
                    entityId: $penalty->id,
                    newValues: ['reason' => $reason, 'amount' => $charged->major(), 'order_id' => $order->id, 'trigger' => $trigger, 'is_grace' => $isGrace],
                    description: "Penalty {$penalty->penalty_number} of ₹{$charged->major()} charged to {$vendor->business_name} ({$trigger})",
                    meta: ['vendor_id' => $vendor->id, 'order_number' => $order->order_number],
                    actor: $actor,
                );

                if ($charged->isPositive()) {
                    $this->recoverOutstanding($vendor->id);
                }

                $this->notifyApplied($penalty, $vendor);

                return $penalty;
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent trigger charged this order first.
            return null;
        }
    }

    /**
     * Book the waiver of a penalty's recovered amount: a credit line for
     * every debit line (on the same settlement while it is still open, else
     * on the vendor's current open settlement) and a wallet credit for what
     * the wallet gave up.
     */
    private function reverseRecovery(VendorPenalty $penalty): void
    {
        $debits = SettlementItem::where('source_type', Settlement::ITEM_VENDOR_PENALTY)
            ->where('source_id', $penalty->id)
            ->orderBy('id')
            ->get();

        $reversedItemIds = SettlementItem::where('source_type', Settlement::ITEM_VENDOR_PENALTY_REVERSAL)
            ->where('source_id', $penalty->id)
            ->get()
            ->map(fn (SettlementItem $item) => (int) (($item->meta ?? [])['reverses_item_id'] ?? 0))
            ->all();

        foreach ($debits as $debit) {
            if (in_array((int) $debit->id, $reversedItemIds, true)) {
                continue;
            }

            $original = Settlement::whereKey($debit->settlement_id)->lockForUpdate()->first();
            $target = $original && $original->status === SettlementService::STATUS_PROCESSING
                ? $original
                : $this->currentOpenSettlement((int) $penalty->vendor_id);

            SettlementItem::create([
                'settlement_id' => $target->id,
                'source_type' => Settlement::ITEM_VENDOR_PENALTY_REVERSAL,
                'source_id' => $penalty->id,
                'amount' => (string) $debit->amount,
                'direction' => 'credit',
                'description' => 'Penalty '.$penalty->penalty_number.' '.$penalty->status.' (credited back)',
                'meta' => [
                    'penalty_id' => $penalty->id,
                    'penalty_number' => $penalty->penalty_number,
                    'reverses_item_id' => $debit->id,
                    'original_settlement_id' => $debit->settlement_id,
                ],
            ]);

            $target->recalculateTotals();
        }

        $walletDebited = Money::fromMajor((string) WalletTransaction::where('reference_type', VendorPenalty::class)
            ->where('reference_id', $penalty->id)
            ->where('type', self::WALLET_DEBIT_TYPE)
            ->where('direction', 'debit')
            ->sum('amount'));

        $vendor = Vendor::find($penalty->vendor_id);

        if ($walletDebited->isPositive() && $vendor?->user) {
            $this->walletService->credit(
                $vendor->user,
                'vendor',
                $walletDebited->major(),
                self::WALLET_CREDIT_TYPE,
                VendorPenalty::class,
                $penalty->id,
                'Penalty '.$penalty->penalty_number.' '.$penalty->status,
                'vendor-penalty:'.$penalty->id.':reversal',
                ['penalty_id' => $penalty->id],
            );
        }
    }

    /**
     * The vendor's open settlement for the current settlement period, created
     * when there is none yet (same keying as CommissionService).
     */
    private function currentOpenSettlement(int $vendorId): Settlement
    {
        $period = SettlementCycle::periodFor(now());
        $periodStart = $period['start']->toDateString();
        $periodEnd = $period['end']->toDateString();

        return Settlement::where('party_type', 'vendor')
            ->where('vendor_id', $vendorId)
            ->where('status', SettlementService::STATUS_PROCESSING)
            ->where('period_type', $period['type'])
            ->whereDate('period_start', $periodStart)
            ->whereDate('period_end', $periodEnd)
            ->orderBy('id')
            ->lockForUpdate()
            ->first()
            ?? Settlement::create([
                'party_type' => 'vendor',
                'vendor_id' => $vendorId,
                'status' => SettlementService::STATUS_PROCESSING,
                'period_type' => $period['type'],
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'settlement_number' => 'STL_'.now()->format('YmdHis').'_'.strtoupper(Str::random(6)),
                'gross_earnings' => 0,
                'total_commission' => 0,
                'net_payable' => 0,
            ]);
    }

    /**
     * How much can be recovered right now: the vendor's withdrawable
     * settlement balance (net of in-flight payouts) and the wallet balance
     * left once in-flight payouts are paid, whichever is lower.
     */
    private function recoveryCapacity(Vendor $vendor): Money
    {
        $settled = app(WithdrawalService::class)->vendorAvailableBalance($vendor, lock: true);

        if ($vendor->user) {
            $inFlight = Money::fromMajor((string) Payout::where('vendor_id', $vendor->id)
                ->whereIn('status', SettlementService::IN_FLIGHT_PAYOUT_STATUSES)
                ->sum('amount'));
            $wallet = $this->walletService->availableForUpdate($vendor->user, 'vendor')->sub($inFlight);
            $settled = $this->min($settled, $wallet);
        }

        return $settled->isNegative() ? Money::zero() : $settled;
    }

    private function notifyApplied(VendorPenalty $penalty, Vendor $vendor): void
    {
        if (! $vendor->user_id) {
            return;
        }

        $key = $penalty->is_grace ? 'vendor.penalty_warning' : 'vendor.penalty_applied';

        $this->notifications->notify((int) $vendor->user_id, $key, $this->notificationVars($penalty), $this->notificationOptions($penalty));
    }

    /**
     * @return array<string, scalar|null>
     */
    private function notificationVars(VendorPenalty $penalty): array
    {
        $order = $penalty->order_id ? Order::find($penalty->order_id) : null;

        return [
            'amount' => $this->rupees((string) $penalty->amount),
            'reason_label' => VendorPenaltyRule::REASON_LABELS[$penalty->reason] ?? Str::headline($penalty->reason),
            'order_number' => $order?->order_number ?? '',
            'order_suffix' => $order ? ' for order #'.$order->order_number : '',
            'penalty_number' => $penalty->penalty_number,
            'waived_reason' => (string) ($penalty->waived_reason ?? ''),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function notificationOptions(VendorPenalty $penalty): array
    {
        return [
            'reference' => ['vendor_penalty', $penalty->id],
            'data' => ['screen' => 'penalties', 'penalty_id' => $penalty->id, 'order_id' => $penalty->order_id],
        ];
    }

    private function outletFor(Order $order): Restaurant|Store|null
    {
        if ($order->restaurant_id) {
            return Restaurant::find($order->restaurant_id);
        }

        if ($order->store_id) {
            return Store::find($order->store_id);
        }

        $vendor = $order->vendor;

        if (! $vendor) {
            return null;
        }

        return $this->serviceOf($order) === OrderServiceTypeResolver::GROCERY
            ? $vendor->stores()->orderBy('id')->first()
            : $vendor->restaurants()->orderBy('id')->first();
    }

    /**
     * Whether the outlet's schedule includes the moment. An order with no
     * known outlet is treated as inside hours.
     */
    private function outletWithinHours(Order $order, CarbonInterface $moment): bool
    {
        $outlet = $this->outletFor($order);

        if ($outlet === null) {
            return true;
        }

        return $this->orderRules->isWithinOperatingHours($outlet, $moment);
    }

    private function serviceOf(Order $order): ?string
    {
        try {
            return $this->serviceTypeResolver->resolve($order);
        } catch (\Throwable) {
            return in_array($order->order_type, ['food', 'grocery'], true) ? $order->order_type : null;
        }
    }

    private function vendorService(Vendor $vendor): ?string
    {
        return match ($vendor->vendor_type) {
            'restaurant', 'food' => 'food',
            'grocery', 'store' => 'grocery',
            default => null,
        };
    }

    /**
     * Order value a percent rule is applied to: the merchandise subtotal,
     * falling back to the order total.
     */
    private function baseAmount(Order $order): Money
    {
        $subtotal = Money::fromMajor((string) ($order->subtotal ?? 0));

        return $subtotal->isPositive() ? $subtotal : Money::fromMajor((string) ($order->total_amount ?? 0));
    }

    private function penaltyNumber(): string
    {
        return 'PEN_'.now()->format('YmdHis').'_'.strtoupper(Str::random(6));
    }

    private function rupees(string $amount): string
    {
        $value = Money::fromMajor($amount)->major();

        return str_ends_with($value, '.00') ? substr($value, 0, -3) : $value;
    }

    private function min(Money $a, Money $b): Money
    {
        return $a->compareTo($b) <= 0 ? $a : $b;
    }
}
