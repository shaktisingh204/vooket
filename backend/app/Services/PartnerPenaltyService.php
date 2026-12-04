<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\DeliveryPartner;
use App\Models\DeliveryPartnerEarning;
use App\Models\DispatchLog;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\Order;
use App\Models\PartnerPenalty;
use App\Models\PartnerPenaltyReason;
use App\Models\Payout;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Delivery partner and ride driver penalties.
 *
 * Reasons are admin-managed (PartnerPenaltyReason). An admin charges a
 * penalty by hand from the partner's detail page or the Partner penalties
 * page; reasons with a reliable app signal can also be charged automatically
 * once the admin switches automatic penalties on (off by default).
 *
 * Money: partners and drivers are paid from their wallet (earnings are
 * credited to it; a payout debits it when marked paid). A penalty is
 * recovered as wallet debits (`PENALTY`, referencing the penalty), never more
 * than the wallet's spendable balance less payouts already requested, so a
 * payout in flight can always be paid. What cannot be recovered yet carries
 * forward and is recovered as new earnings arrive (DeliveryService /
 * RideService) or at the settlement run. The whole applied amount also comes
 * off the withdrawable balance at once (WithdrawalService), so penalty money
 * is never paid out. A waiver never edits the amount: whatever was recovered
 * is credited back (`PENALTY_REVERSAL`).
 */
class PartnerPenaltyService
{
    public const SETTING_GROUP = 'partner_penalties';

    public const SETTING_AUTO = 'auto_penalties_enabled';

    /** R4-9d: how many same-day cancellations a partner is allowed before a cap penalty fires. */
    public const SETTING_DAILY_CANCEL_CAP = 'daily_cancel_cap';

    public const DEFAULT_DAILY_CANCEL_CAP = 3;

    public const WALLET_DEBIT_TYPE = 'PENALTY';

    public const WALLET_CREDIT_TYPE = 'PENALTY_REVERSAL';

    public const TRIGGER_ADMIN = 'admin';

    public function __construct(
        private WalletService $walletService,
        private AuditService $auditService,
        private NotificationDispatcher $notifications,
    ) {}

    /**
     * Reasons in display order.
     *
     * @return Collection<int, PartnerPenaltyReason>
     */
    public function reasons(bool $enabledOnly = false): Collection
    {
        return PartnerPenaltyReason::query()
            ->when($enabledOnly, fn ($query) => $query->where('is_enabled', true))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public function autoPenaltiesEnabled(): bool
    {
        $value = AppSetting::where('group', self::SETTING_GROUP)->where('key', self::SETTING_AUTO)->value('value');

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function setAutoPenaltiesEnabled(bool $enabled, User $actor): void
    {
        $before = $this->autoPenaltiesEnabled();

        AppSetting::updateOrCreate(
            ['group' => self::SETTING_GROUP, 'key' => self::SETTING_AUTO],
            [
                'label' => 'Automatic partner penalties',
                'value' => $enabled ? '1' : '0',
                'type' => 'boolean',
                'is_public' => false,
            ],
        );

        if ($before !== $enabled) {
            $this->auditService->log(
                action: 'partner_penalty.auto_switch',
                entityType: AppSetting::class,
                entityId: null,
                oldValues: ['enabled' => $before],
                newValues: ['enabled' => $enabled],
                description: 'Automatic partner penalties switched '.($enabled ? 'on' : 'off'),
                actor: $actor,
            );
        }
    }

    /**
     * Admin charges a penalty by hand. With no amount, the reason's default
     * applies (a percent reason needs a linked order / ride to measure).
     */
    public function chargeManually(
        string $partyType,
        DeliveryPartner|Driver $subject,
        PartnerPenaltyReason $reason,
        ?Money $amount,
        string $description,
        ?int $orderId,
        ?int $rideId,
        User $admin,
    ): PartnerPenalty {
        $this->assertParty($partyType, $subject);

        if (! $reason->appliesToParty($partyType)) {
            throw new RuntimeException('This reason does not apply to '.($partyType === PartnerPenalty::PARTY_DRIVER ? 'riders' : 'delivery partners'));
        }

        if ($reason->requires_note && mb_strlen(trim($description)) < 3) {
            throw new RuntimeException('Describe the issue for this reason');
        }

        $description = trim($description) !== '' ? trim($description) : $reason->label;

        $penalty = DB::transaction(function () use ($partyType, $subject, $reason, $amount, $description, $orderId, $rideId, $admin) {
            $this->lockSubject($partyType, $subject->id);

            $order = $orderId !== null ? $this->linkableOrder($partyType, $subject, $orderId) : null;
            $ride = $rideId !== null ? $this->linkableRide($partyType, $subject, $rideId) : null;
            $base = $this->baseAmount($subject, $order, $ride);

            $charged = $amount ?? $this->computeAmount($reason, $base);

            if (! $charged->isPositive()) {
                throw new RuntimeException($reason->charge_type === 'percent' && $base === null
                    ? 'Link an order or ride, or enter the amount'
                    : 'Enter the penalty amount');
            }

            $penalty = PartnerPenalty::create([
                'penalty_number' => $this->penaltyNumber(),
                'party_type' => $partyType,
                'delivery_partner_id' => $partyType === PartnerPenalty::PARTY_DELIVERY_PARTNER ? $subject->id : null,
                'driver_id' => $partyType === PartnerPenalty::PARTY_DRIVER ? $subject->id : null,
                'user_id' => $subject->user_id,
                'zone_id' => $this->zoneOf($subject, $order, $ride),
                'reason_id' => $reason->id,
                'reason_code' => $reason->code,
                'reason_label' => $reason->label,
                'order_id' => $order?->id,
                'ride_id' => $ride?->id,
                'event_key' => null,
                'trigger' => self::TRIGGER_ADMIN,
                'description' => $description,
                'amount' => $charged->major(),
                'base_amount' => $base?->major(),
                'rule_snapshot' => $this->snapshot($reason, $amount === null ? 'default' : 'admin'),
                'status' => PartnerPenalty::STATUS_APPLIED,
                'source' => PartnerPenalty::SOURCE_ADMIN,
                'created_by' => $admin->id,
            ]);

            $this->auditService->log(
                action: 'partner_penalty.charged',
                entityType: PartnerPenalty::class,
                entityId: $penalty->id,
                newValues: ['reason' => $reason->code, 'amount' => $charged->major(), 'order_id' => $order?->id, 'ride_id' => $ride?->id, 'source' => PartnerPenalty::SOURCE_ADMIN],
                description: "Penalty {$penalty->penalty_number} of ₹{$charged->major()} charged to {$this->subjectName($subject)} by admin",
                meta: ['party_type' => $partyType, 'subject_id' => $subject->id],
                actor: $admin,
            );

            $this->recoverOutstanding($partyType, $subject->id);
            $this->notify($penalty, 'penalty_applied');

            return $penalty;
        });

        return $penalty->fresh();
    }

    /**
     * A driver released a ride they had accepted (RideService). Charged only
     * when automatic penalties are on and the reason is set to auto-apply.
     */
    public function chargeForRideRelease(Ride $ride, Driver $driver, ?string $assignedAt): ?PartnerPenalty
    {
        // One charge per assignment: the same driver re-accepting and
        // releasing the ride again is a new event.
        $assignment = $assignedAt !== null ? (string) strtotime($assignedAt) : 'na';

        $penalty = $this->chargeAutomatically(
            PartnerPenaltyReason::TRIGGER_REJECTED_AFTER_ACCEPT,
            PartnerPenalty::PARTY_DRIVER,
            $driver,
            "ride_release:{$ride->id}:{$driver->id}:{$assignment}",
            null,
            $ride,
            "Ride #{$ride->ride_number} released after accepting".($ride->cancel_reason ? " ({$ride->cancel_reason})" : ''),
        );

        // R4-9d: fire the daily-cap penalty if this release pushed the
        // partner's same-day count above the admin-set threshold.
        $this->evaluateDailyCancelCap(PartnerPenalty::PARTY_DRIVER, $driver);

        return $penalty;
    }

    /**
     * R4-9d: once the partner has crossed the configured cap for same-day
     * cancellations, fire the `daily_cancel_cap` auto-rule (one charge per
     * party per day).
     */
    public function evaluateDailyCancelCap(string $partyType, DeliveryPartner|Driver $subject): ?PartnerPenalty
    {
        $cap = $this->dailyCancelCap();

        if ($cap <= 0) {
            return null;
        }

        $today = now()->timezone(config('app.timezone', 'Asia/Kolkata'))->toDateString();

        $cancelCount = PartnerPenalty::query()
            ->where('party_type', $partyType)
            ->where($partyType === PartnerPenalty::PARTY_DRIVER ? 'driver_id' : 'delivery_partner_id', $subject->id)
            ->whereIn('trigger', [
                PartnerPenaltyReason::TRIGGER_REJECTED_AFTER_ACCEPT,
                PartnerPenaltyReason::TRIGGER_OFFLINE_WITH_ACTIVE_ORDER,
            ])
            ->whereDate('created_at', $today)
            ->count();

        // R4-9d: the cap penalty fires on the (cap + 1)th same-day cancel,
        // i.e. once the count has strictly exceeded the admin-set cap —
        // "on the 4th" cancellation when the cap is 3.
        if ($cancelCount <= $cap) {
            return null;
        }

        return $this->chargeAutomatically(
            PartnerPenaltyReason::TRIGGER_DAILY_CANCEL_CAP,
            $partyType,
            $subject,
            "daily_cancel_cap:{$partyType}:{$subject->id}:{$today}",
            null,
            null,
            "Daily cancellation cap exceeded ({$cancelCount} cancels on {$today})",
        );
    }

    private function dailyCancelCap(): int
    {
        $value = AppSetting::query()
            ->where('group', self::SETTING_GROUP)
            ->where('key', self::SETTING_DAILY_CANCEL_CAP)
            ->value('value');

        return (int) ($value ?? self::DEFAULT_DAILY_CANCEL_CAP);
    }

    /**
     * Rule-based charge for a trigger, once per event key. Never throws: an
     * automatic penalty must never break the action that fired it.
     */
    public function chargeAutomatically(
        string $trigger,
        string $partyType,
        DeliveryPartner|Driver $subject,
        string $eventKey,
        ?Order $order,
        ?Ride $ride,
        string $description,
    ): ?PartnerPenalty {
        try {
            if (! $this->autoPenaltiesEnabled()) {
                return null;
            }

            $reason = PartnerPenaltyReason::where('auto_trigger', $trigger)
                ->where('is_enabled', true)
                ->where('auto_apply', true)
                ->orderBy('sort_order')
                ->get()
                ->first(fn (PartnerPenaltyReason $reason) => $reason->appliesToParty($partyType));

            if (! $reason) {
                return null;
            }

            return DB::transaction(function () use ($trigger, $partyType, $subject, $eventKey, $order, $ride, $description, $reason) {
                $this->lockSubject($partyType, $subject->id);

                if (PartnerPenalty::where('event_key', $eventKey)->exists()) {
                    return null;
                }

                $base = $this->baseAmount($subject, $order, $ride);
                $amount = $this->computeAmount($reason, $base);

                if (! $amount->isPositive()) {
                    return null;
                }

                $penalty = PartnerPenalty::create([
                    'penalty_number' => $this->penaltyNumber(),
                    'party_type' => $partyType,
                    'delivery_partner_id' => $partyType === PartnerPenalty::PARTY_DELIVERY_PARTNER ? $subject->id : null,
                    'driver_id' => $partyType === PartnerPenalty::PARTY_DRIVER ? $subject->id : null,
                    'user_id' => $subject->user_id,
                    'zone_id' => $this->zoneOf($subject, $order, $ride),
                    'reason_id' => $reason->id,
                    'reason_code' => $reason->code,
                    'reason_label' => $reason->label,
                    'order_id' => $order?->id,
                    'ride_id' => $ride?->id,
                    'event_key' => $eventKey,
                    'trigger' => $trigger,
                    'description' => $description,
                    'amount' => $amount->major(),
                    'base_amount' => $base?->major(),
                    'rule_snapshot' => $this->snapshot($reason, 'auto'),
                    'status' => PartnerPenalty::STATUS_APPLIED,
                    'source' => PartnerPenalty::SOURCE_AUTO,
                    'created_by' => null,
                ]);

                $this->auditService->log(
                    action: 'partner_penalty.charged',
                    entityType: PartnerPenalty::class,
                    entityId: $penalty->id,
                    newValues: ['reason' => $reason->code, 'amount' => $amount->major(), 'order_id' => $order?->id, 'ride_id' => $ride?->id, 'trigger' => $trigger],
                    description: "Penalty {$penalty->penalty_number} of ₹{$amount->major()} charged to {$this->subjectName($subject)} ({$trigger})",
                    meta: ['party_type' => $partyType, 'subject_id' => $subject->id],
                );

                $this->recoverOutstanding($partyType, $subject->id);
                $this->notify($penalty, 'penalty_applied');

                return $penalty;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Waive (or reverse) an applied penalty. The amount stays as recorded;
     * every recovered rupee is credited back to the wallet and the part not
     * yet recovered stops being collected.
     */
    public function waive(PartnerPenalty $penalty, User $actor, string $reason, string $status = PartnerPenalty::STATUS_WAIVED): PartnerPenalty
    {
        if (! in_array($status, [PartnerPenalty::STATUS_WAIVED, PartnerPenalty::STATUS_REVERSED], true)) {
            throw new RuntimeException('A penalty can only be waived or reversed');
        }

        return DB::transaction(function () use ($penalty, $actor, $reason, $status) {
            $this->lockSubject($penalty->party_type, $this->subjectId($penalty));
            $locked = PartnerPenalty::whereKey($penalty->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PartnerPenalty::STATUS_APPLIED) {
                throw new RuntimeException("This penalty is already {$locked->status}");
            }

            $recovered = $this->recoveredAmount($locked);

            $locked->update([
                'status' => $status,
                'waived_by' => $actor->id,
                'waived_reason' => $reason,
                'waived_at' => now(),
            ]);

            $user = $locked->user_id ? User::find($locked->user_id) : null;

            if ($recovered->isPositive() && $user) {
                $this->walletService->credit(
                    $user,
                    $locked->walletType(),
                    $recovered->major(),
                    self::WALLET_CREDIT_TYPE,
                    PartnerPenalty::class,
                    $locked->id,
                    'Penalty '.$locked->penalty_number.' '.$status,
                    'partner-penalty:'.$locked->id.':reversal',
                    ['penalty_id' => $locked->id],
                );
            }

            $this->auditService->log(
                action: 'partner_penalty.'.$status,
                entityType: PartnerPenalty::class,
                entityId: $locked->id,
                oldValues: ['status' => PartnerPenalty::STATUS_APPLIED],
                newValues: ['status' => $status, 'waived_reason' => $reason, 'credited_back' => $recovered->major()],
                description: "Penalty {$locked->penalty_number} {$status}",
                meta: ['party_type' => $locked->party_type, 'subject_id' => $this->subjectId($locked), 'amount' => (string) $locked->amount],
                actor: $actor,
            );

            $this->notify($locked, 'penalty_waived');

            return $locked->fresh();
        });
    }

    /**
     * Recover what the party's applied penalties still owe from the wallet,
     * oldest penalty first. Never takes more than the wallet's spendable
     * balance less payouts already requested (they debit the wallet when
     * paid), so nothing goes negative; the rest carries forward.
     */
    public function recoverOutstanding(string $partyType, int $subjectId): Money
    {
        if (! $this->unrecovered($partyType, $subjectId)->exists()) {
            return Money::zero();
        }

        return DB::transaction(function () use ($partyType, $subjectId) {
            $subject = $this->lockSubject($partyType, $subjectId);

            if (! $subject || ! $subject->user) {
                return Money::zero();
            }

            $walletType = $partyType === PartnerPenalty::PARTY_DRIVER ? 'driver' : 'delivery_partner';
            $column = $partyType === PartnerPenalty::PARTY_DRIVER ? 'driver_id' : 'delivery_partner_id';

            $inFlight = Money::fromMajor((string) Payout::where($column, $subjectId)
                ->where('party_type', $partyType)
                ->whereIn('status', SettlementService::IN_FLIGHT_PAYOUT_STATUSES)
                ->sum('amount'));

            $capacity = $this->walletService->availableForUpdate($subject->user, $walletType)->sub($inFlight);
            $recovered = Money::zero();

            if (! $capacity->isPositive()) {
                return $recovered;
            }

            $penalties = $this->unrecovered($partyType, $subjectId)->orderBy('id')->lockForUpdate()->get();

            foreach ($penalties as $penalty) {
                if (! $capacity->isPositive()) {
                    break;
                }

                $owed = $this->outstandingAmount($penalty);

                if (! $owed->isPositive()) {
                    continue;
                }

                $take = $owed->compareTo($capacity) <= 0 ? $owed : $capacity;
                $part = WalletTransaction::where('reference_type', PartnerPenalty::class)
                    ->where('reference_id', $penalty->id)
                    ->where('type', self::WALLET_DEBIT_TYPE)
                    ->count() + 1;

                $this->walletService->debit(
                    $subject->user,
                    $walletType,
                    $take->major(),
                    self::WALLET_DEBIT_TYPE,
                    PartnerPenalty::class,
                    $penalty->id,
                    'Penalty '.$penalty->penalty_number.' ('.$penalty->reason_label.')',
                    'partner-penalty:'.$penalty->id.':recover:'.$part,
                    ['penalty_id' => $penalty->id, 'part_recovery' => $take->compareTo($owed) < 0],
                );

                $capacity = $capacity->sub($take);
                $recovered = $recovered->add($take);
            }

            return $recovered;
        });
    }

    /**
     * Recovery that must never break the caller (runs after an earning
     * commits): only reports a failure.
     */
    public function recoverOutstandingSafely(string $partyType, int $subjectId): void
    {
        try {
            $this->recoverOutstanding($partyType, $subjectId);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Recover outstanding penalties for every partner and driver that has
     * any (settlement run). Returns the number of parties recovered from.
     */
    public function recoverAllOutstanding(): int
    {
        $count = 0;

        foreach ([PartnerPenalty::PARTY_DELIVERY_PARTNER => 'delivery_partner_id', PartnerPenalty::PARTY_DRIVER => 'driver_id'] as $partyType => $column) {
            $ids = PartnerPenalty::where('party_type', $partyType)
                ->where('status', PartnerPenalty::STATUS_APPLIED)
                ->distinct()
                ->pluck($column);

            foreach ($ids as $id) {
                try {
                    if ($id !== null && $this->recoverOutstanding($partyType, (int) $id)->isPositive()) {
                        $count++;
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return $count;
    }

    /**
     * Total of the party's applied penalties: it is withheld from the
     * withdrawable balance at once, recovered or not.
     */
    public function appliedTotal(string $partyType, int $subjectId): Money
    {
        $column = $partyType === PartnerPenalty::PARTY_DRIVER ? 'driver_id' : 'delivery_partner_id';

        return Money::fromMajor((string) PartnerPenalty::where('party_type', $partyType)
            ->where($column, $subjectId)
            ->where('status', PartnerPenalty::STATUS_APPLIED)
            ->sum('amount'));
    }

    public function recoveredAmount(PartnerPenalty $penalty): Money
    {
        return Money::fromMajor((string) WalletTransaction::where('reference_type', PartnerPenalty::class)
            ->where('reference_id', $penalty->id)
            ->where('type', self::WALLET_DEBIT_TYPE)
            ->where('direction', 'debit')
            ->sum('amount'));
    }

    /**
     * What an applied penalty still has to recover. Zero once waived.
     */
    public function outstandingAmount(PartnerPenalty $penalty): Money
    {
        if ($penalty->status !== PartnerPenalty::STATUS_APPLIED) {
            return Money::zero();
        }

        $outstanding = Money::fromMajor((string) $penalty->amount)->sub($this->recoveredAmount($penalty));

        return $outstanding->isNegative() ? Money::zero() : $outstanding;
    }

    /**
     * Penalty figures for the given rows: applied and waived, by reason.
     *
     * @param  Builder<PartnerPenalty>  $query
     * @return array{total_count: int, total_amount: float, waived_count: int, waived_amount: float, by_reason: list<array{reason: string, label: string, count: int, amount: float, waived_count: int, waived_amount: float}>}
     */
    public function summarize(Builder $query): array
    {
        $rows = (clone $query)
            ->reorder()
            ->select('reason_code', 'status', DB::raw('MAX(reason_label) as label'), DB::raw('COUNT(*) as penalty_count'), DB::raw('SUM(amount) as penalty_amount'))
            ->groupBy('reason_code', 'status')
            ->get();

        $byReason = [];
        $total = Money::zero();
        $waived = Money::zero();
        $count = 0;
        $waivedCount = 0;

        foreach ($rows as $row) {
            $code = (string) $row->reason_code;
            $byReason[$code] ??= ['reason' => $code, 'label' => (string) $row->label, 'count' => 0, 'amount' => Money::zero(), 'waived_count' => 0, 'waived_amount' => Money::zero()];
            $amount = Money::fromMajor((string) ($row->penalty_amount ?? 0));

            if ($row->status === PartnerPenalty::STATUS_APPLIED) {
                $byReason[$code]['count'] += (int) $row->penalty_count;
                $byReason[$code]['amount'] = $byReason[$code]['amount']->add($amount);
                $total = $total->add($amount);
                $count += (int) $row->penalty_count;
            } else {
                $byReason[$code]['waived_count'] += (int) $row->penalty_count;
                $byReason[$code]['waived_amount'] = $byReason[$code]['waived_amount']->add($amount);
                $waived = $waived->add($amount);
                $waivedCount += (int) $row->penalty_count;
            }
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
     * Penalty a reason charges on a job earning: fixed rupees, or a
     * percentage clamped to the reason's min and max.
     */
    public function computeAmount(PartnerPenaltyReason $reason, ?Money $base): Money
    {
        $amount = $reason->charge_type === 'percent'
            ? ($base !== null && $base->isPositive() ? $base->percent((string) $reason->amount) : Money::zero())
            : Money::fromMajor((string) $reason->amount);

        if (! $amount->isPositive() && $reason->charge_type === 'percent' && ($base === null || ! $base->isPositive())) {
            return Money::zero();
        }

        if ($reason->min_amount !== null && Money::fromMajor((string) $reason->min_amount)->isPositive() && $amount->compareTo(Money::fromMajor((string) $reason->min_amount)) < 0) {
            $amount = Money::fromMajor((string) $reason->min_amount);
        }

        if ($reason->max_amount !== null && Money::fromMajor((string) $reason->max_amount)->isPositive() && $amount->compareTo(Money::fromMajor((string) $reason->max_amount)) > 0) {
            $amount = Money::fromMajor((string) $reason->max_amount);
        }

        return $amount->isNegative() ? Money::zero() : $amount;
    }

    /**
     * A plain sentence describing the reason's default charge.
     */
    public function describeReason(PartnerPenaltyReason $reason): string
    {
        if (! $reason->is_enabled) {
            return "{$reason->label}: switched off.";
        }

        $amount = Money::fromMajor((string) $reason->amount);

        if (! $amount->isPositive()) {
            return "{$reason->label}: the admin decides the amount for each case.";
        }

        if ($reason->charge_type === 'percent') {
            $bounds = array_filter([
                $reason->min_amount !== null && (float) $reason->min_amount > 0 ? 'min ₹'.$this->rupees((string) $reason->min_amount) : null,
                $reason->max_amount !== null && (float) $reason->max_amount > 0 ? 'max ₹'.$this->rupees((string) $reason->max_amount) : null,
            ]);

            return "{$reason->label}: ".$this->rupees((string) $reason->amount).'% of the job earning'.($bounds !== [] ? ' ('.implode(', ', $bounds).')' : '').'.';
        }

        return "{$reason->label}: ₹".$this->rupees((string) $reason->amount).' per case.';
    }

    public function subjectId(PartnerPenalty $penalty): int
    {
        return (int) ($penalty->party_type === PartnerPenalty::PARTY_DRIVER ? $penalty->driver_id : $penalty->delivery_partner_id);
    }

    /**
     * @return Builder<PartnerPenalty>
     */
    private function unrecovered(string $partyType, int $subjectId): Builder
    {
        $column = $partyType === PartnerPenalty::PARTY_DRIVER ? 'driver_id' : 'delivery_partner_id';

        return PartnerPenalty::query()
            ->where('party_type', $partyType)
            ->where($column, $subjectId)
            ->where('status', PartnerPenalty::STATUS_APPLIED)
            ->where('amount', '>', 0)
            ->whereRaw(
                'partner_penalties.amount > (SELECT COALESCE(SUM(wallet_transactions.amount), 0) FROM wallet_transactions WHERE wallet_transactions.reference_type = ? AND wallet_transactions.reference_id = partner_penalties.id AND wallet_transactions.type = ? AND wallet_transactions.direction = ?)',
                [PartnerPenalty::class, self::WALLET_DEBIT_TYPE, 'debit'],
            );
    }

    private function lockSubject(string $partyType, int $subjectId): DeliveryPartner|Driver|null
    {
        return $partyType === PartnerPenalty::PARTY_DRIVER
            ? Driver::whereKey($subjectId)->lockForUpdate()->first()
            : DeliveryPartner::whereKey($subjectId)->lockForUpdate()->first();
    }

    private function assertParty(string $partyType, DeliveryPartner|Driver $subject): void
    {
        $expected = $partyType === PartnerPenalty::PARTY_DRIVER ? Driver::class : DeliveryPartner::class;

        if (! $subject instanceof $expected) {
            throw new RuntimeException('Unknown penalty party');
        }
    }

    /**
     * An order the partner was offered, assigned or paid for.
     */
    private function linkableOrder(string $partyType, DeliveryPartner|Driver $subject, int $orderId): Order
    {
        $order = Order::find($orderId);

        $linked = $order !== null && $partyType === PartnerPenalty::PARTY_DELIVERY_PARTNER && (
            (int) $order->delivery_partner_id === (int) $subject->id
            || DeliveryPartnerEarning::where('order_id', $order->id)->where('delivery_partner_id', $subject->id)->exists()
            || DispatchLog::where('order_id', $order->id)
                ->where('candidate_type', DispatchLog::CANDIDATE_TYPE_DELIVERY_PARTNER)
                ->where('candidate_id', $subject->id)
                ->exists()
        );

        if (! $linked) {
            throw new RuntimeException('The order was not handled by this delivery partner');
        }

        return $order;
    }

    /**
     * A ride the driver was offered, assigned or paid for.
     */
    private function linkableRide(string $partyType, DeliveryPartner|Driver $subject, int $rideId): Ride
    {
        $ride = Ride::find($rideId);

        $linked = $ride !== null && $partyType === PartnerPenalty::PARTY_DRIVER && (
            (int) $ride->driver_id === (int) $subject->id
            || DriverEarning::where('ride_id', $ride->id)->where('driver_id', $subject->id)->exists()
            || RideRequest::where('ride_id', $ride->id)->where('driver_id', $subject->id)->exists()
        );

        if (! $linked) {
            throw new RuntimeException('The ride was not handled by this rider');
        }

        return $ride;
    }

    /**
     * The job earning a percent reason is measured on: the partner's earning
     * for the order (else its delivery fee) or the driver's earning for the
     * ride (else its fare). Null without a linked job.
     */
    private function baseAmount(DeliveryPartner|Driver $subject, ?Order $order, ?Ride $ride): ?Money
    {
        if ($order !== null) {
            $earned = DeliveryPartnerEarning::where('order_id', $order->id)->where('delivery_partner_id', $subject->id)->value('amount');

            return Money::fromMajor((string) ($earned ?? $order->delivery_fee ?? 0));
        }

        if ($ride !== null) {
            $earned = DriverEarning::where('ride_id', $ride->id)->where('driver_id', $subject->id)->value('earning_amount');

            return Money::fromMajor((string) ($earned ?? $ride->final_fare ?? $ride->estimated_fare ?? 0));
        }

        return null;
    }

    private function zoneOf(DeliveryPartner|Driver $subject, ?Order $order, ?Ride $ride): ?int
    {
        $zone = $order?->pickup_zone_id ?? $ride?->pickup_zone_id ?? $subject->current_zone_id;

        return $zone !== null ? (int) $zone : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(PartnerPenaltyReason $reason, string $mode): array
    {
        return [
            'reason_id' => $reason->id,
            'charge_type' => $reason->charge_type,
            'amount' => (string) $reason->amount,
            'min_amount' => $reason->min_amount !== null ? (string) $reason->min_amount : null,
            'max_amount' => $reason->max_amount !== null ? (string) $reason->max_amount : null,
            'mode' => $mode,
        ];
    }

    /**
     * Push + inbox to the partner / driver. Audience prefix `partner.` or
     * `driver.` matches the existing fleet notifications.
     */
    private function notify(PartnerPenalty $penalty, string $event): void
    {
        if (! $penalty->user_id || ! Money::fromMajor((string) $penalty->amount)->isPositive()) {
            return;
        }

        $prefix = $penalty->party_type === PartnerPenalty::PARTY_DRIVER ? 'driver' : 'partner';
        $job = $penalty->order_id
            ? ' for order #'.(Order::whereKey($penalty->order_id)->value('order_number') ?? $penalty->order_id)
            : ($penalty->ride_id ? ' for ride #'.(Ride::whereKey($penalty->ride_id)->value('ride_number') ?? $penalty->ride_id) : '');

        $this->notifications->notify((int) $penalty->user_id, "{$prefix}.{$event}", [
            'amount' => $this->rupees((string) $penalty->amount),
            'reason_label' => $penalty->reason_label,
            'job_suffix' => $job,
            'penalty_number' => $penalty->penalty_number,
            'waived_reason' => (string) ($penalty->waived_reason ?? ''),
        ], [
            'reference' => ['partner_penalty', $penalty->id],
            'data' => [
                'screen' => 'penalties',
                'penalty_id' => $penalty->id,
                'order_id' => $penalty->order_id,
                'ride_id' => $penalty->ride_id,
                'audience' => $penalty->party_type,
            ],
        ]);
    }

    private function subjectName(DeliveryPartner|Driver $subject): string
    {
        return (string) ($subject->user?->name ?? ('#'.$subject->id));
    }

    private function penaltyNumber(): string
    {
        return 'PPN_'.now()->format('YmdHis').'_'.strtoupper(Str::random(6));
    }

    private function rupees(string $amount): string
    {
        $value = Money::fromMajor($amount)->major();

        return str_ends_with($value, '.00') ? substr($value, 0, -3) : $value;
    }
}
