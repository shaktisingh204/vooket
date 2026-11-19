<?php

namespace App\Services;

use App\Models\DeliveryPartnerEarning;
use App\Models\DriverEarning;
use App\Models\Payout;
use App\Models\Settlement;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Settlement lifecycle: links a paid payout to the settlements it pays.
 *
 * Vendors accrue one `processing` settlement per day as orders are delivered
 * (CommissionService). When the admin marks a vendor payout paid, its amount
 * is applied to those settlements oldest first: each fully covered settlement
 * becomes `paid`, a partly covered one keeps its running `amount_paid`.
 *
 * Drivers and delivery partners accrue earning rows rather than settlements,
 * so marking their payout paid generates the settlement record: a `paid`
 * settlement itemising the earnings the payout covered (oldest first), which
 * are then marked paid themselves.
 *
 * Every application is recorded in `settlement_payouts`, which is also what
 * makes a replay a no-op.
 */
class SettlementService
{
    public const STATUS_PROCESSING = 'processing';

    public const STATUS_PAID = 'paid';

    /** Payout statuses that still hold money back from the balance. */
    public const IN_FLIGHT_PAYOUT_STATUSES = ['PENDING', 'PROCESSING'];

    /**
     * Apply a payout that was just marked paid to the settlements it covers.
     *
     * Must run inside the caller's transaction, after the payout row is locked
     * and moved to SUCCESS, so the allocation commits or rolls back with the
     * status change.
     *
     * `$legacy` is set only when linking a payout that was paid before this
     * lifecycle existed: such driver payouts already flagged their earnings via
     * `meta.settled_by_payout_id`, so those are itemised instead of the still
     * unpaid ones.
     *
     * @return list<array{settlement_id: int, settlement_number: string, amount: string, status: string}>
     */
    public function recordPayout(Payout $payout, ?User $actor = null, bool $legacy = false): array
    {
        if ($payout->status !== 'SUCCESS') {
            return [];
        }

        if ($payout->linkedSettlements()->exists()) {
            return $this->allocationsOf($payout);
        }

        match (true) {
            $payout->party_type === 'vendor' && $payout->vendor_id !== null => $this->applyToVendorSettlements($payout),
            $payout->party_type === 'driver' && $payout->driver_id !== null => $this->settleDriverEarnings($payout, $actor, $legacy),
            $payout->party_type === 'delivery_partner' && $payout->delivery_partner_id !== null => $this->settlePartnerEarnings($payout, $actor),
            default => null,
        };

        return $this->allocationsOf($payout);
    }

    /**
     * Unpaid remainder of a vendor's open settlements, less any overpayment on
     * settlements that are already closed.
     *
     * A refund that lands after its settlement was paid (RefundService debits
     * the settlement's `net_payable`) leaves that settlement paid beyond what
     * it now owes. Before settlements closed, that refund reduced the open due
     * directly; netting the overpayment here keeps it recovered from the next
     * payout instead of silently lost.
     */
    public function vendorOutstanding(int $vendorId, bool $lock = false): Money
    {
        $query = Settlement::where('vendor_id', $vendorId)
            ->where(fn ($q) => $q->where('status', self::STATUS_PROCESSING)
                ->orWhereColumn('amount_paid', '>', 'net_payable'));

        $rows = $lock
            ? $query->lockForUpdate()->get(['status', 'net_payable', 'amount_paid'])
            : $query->get(['status', 'net_payable', 'amount_paid']);

        return $rows->reduce(
            fn (Money $carry, Settlement $settlement) => $carry
                ->add(Money::fromMajor((string) $settlement->net_payable))
                ->sub(Money::fromMajor((string) $settlement->amount_paid)),
            Money::zero(),
        );
    }

    /**
     * Amount of a party's paid payouts that is not matched to any settlement:
     * payouts paid before settlements were linked, or a payout larger than the
     * settlements open when it was paid. It still counts as money already
     * settled, so it comes off the due figure.
     */
    public function unallocatedPaid(string $partyType, int $subjectId): Money
    {
        $column = $this->subjectColumn($partyType);

        $paid = Money::fromMajor((string) Payout::where($column, $subjectId)
            ->where('party_type', $partyType)
            ->where('status', 'SUCCESS')
            ->sum('amount'));

        $allocated = Money::fromMajor((string) DB::table('settlement_payouts')
            ->join('payouts', 'payouts.id', '=', 'settlement_payouts.payout_id')
            ->where("payouts.{$column}", $subjectId)
            ->where('payouts.party_type', $partyType)
            ->where('payouts.status', 'SUCCESS')
            ->sum('settlement_payouts.amount'));

        $unallocated = $paid->sub($allocated);

        return $unallocated->isNegative() ? Money::zero() : $unallocated;
    }

    /**
     * What the vendor is still owed from settlements: the unpaid remainder of
     * open settlements less any paid payout that is not linked to one. Never
     * negative.
     */
    public function vendorDue(int $vendorId): Money
    {
        $due = $this->vendorOutstanding($vendorId)->sub($this->unallocatedPaid('vendor', $vendorId));

        return $due->isNegative() ? Money::zero() : $due;
    }

    /**
     * Settled totals for a vendor, driver or delivery partner.
     *
     * @return array{total_settled: float, pending_payouts: float, paid_payouts_count: int, settlements_paid_count: int, last_settled_at: string|null, last_settled_amount: float|null, last_utr: string|null}
     */
    public function summary(string $partyType, int $subjectId): array
    {
        $column = $this->subjectColumn($partyType);

        $payouts = Payout::where($column, $subjectId)->where('party_type', $partyType);

        $last = (clone $payouts)->where('status', 'SUCCESS')
            ->orderByDesc('processed_at')
            ->orderByDesc('id')
            ->first(['id', 'amount', 'utr', 'processed_at']);

        return [
            'total_settled' => round((float) (clone $payouts)->where('status', 'SUCCESS')->sum('amount'), 2),
            'pending_payouts' => round((float) (clone $payouts)->whereIn('status', self::IN_FLIGHT_PAYOUT_STATUSES)->sum('amount'), 2),
            'paid_payouts_count' => (clone $payouts)->where('status', 'SUCCESS')->count(),
            'settlements_paid_count' => Settlement::where($column, $subjectId)->where('status', self::STATUS_PAID)->count(),
            'last_settled_at' => $last?->processed_at?->toIso8601String(),
            'last_settled_amount' => $last ? (float) $last->amount : null,
            'last_utr' => $last?->utr,
        ];
    }

    /**
     * Settlements a pending vendor payout would close if it were paid now,
     * oldest first. Read-only; used to show the admin what they are paying.
     *
     * @return list<array{id: int, settlement_number: string, period_start: string|null, period_end: string|null, net_payable: string, amount_paid: string, outstanding: string, would_apply: string}>
     */
    public function previewVendorAllocation(Payout $payout): array
    {
        if ($payout->party_type !== 'vendor' || $payout->vendor_id === null || $payout->status === 'SUCCESS') {
            return [];
        }

        $remaining = Money::fromMajor((string) $payout->amount);
        $preview = [];

        foreach ($this->openVendorSettlements($payout->vendor_id, lock: false) as $settlement) {
            if ($remaining->paise() <= 0) {
                break;
            }

            $outstanding = $this->outstandingOf($settlement);

            if ($outstanding->paise() <= 0) {
                continue;
            }

            $apply = $this->min($remaining, $outstanding);
            $remaining = $remaining->sub($apply);

            $preview[] = [
                'id' => $settlement->id,
                'settlement_number' => $settlement->settlement_number,
                'period_start' => $settlement->period_start?->toDateString(),
                'period_end' => $settlement->period_end?->toDateString(),
                'net_payable' => (string) $settlement->net_payable,
                'amount_paid' => (string) $settlement->amount_paid,
                'outstanding' => $outstanding->major(),
                'would_apply' => $apply->major(),
            ];
        }

        return $preview;
    }

    /**
     * Link every paid payout that predates settlement linking. Safe to re-run:
     * a payout that already has links is skipped.
     *
     * @return int Number of payouts linked.
     */
    public function linkUnlinkedPaidPayouts(): int
    {
        $linked = 0;

        Payout::where('status', 'SUCCESS')
            ->whereIn('party_type', ['vendor', 'driver', 'delivery_partner'])
            ->whereDoesntHave('linkedSettlements')
            ->orderBy('processed_at')
            ->orderBy('id')
            ->each(function (Payout $payout) use (&$linked) {
                DB::transaction(function () use ($payout, &$linked) {
                    $locked = Payout::whereKey($payout->id)->lockForUpdate()->first();

                    if ($locked && $this->recordPayout($locked, legacy: true) !== []) {
                        $linked++;
                    }
                });
            });

        return $linked;
    }

    private function applyToVendorSettlements(Payout $payout): void
    {
        $remaining = Money::fromMajor((string) $payout->amount);
        $paidAt = $payout->processed_at ?? now();

        foreach ($this->openVendorSettlements($payout->vendor_id, lock: true) as $settlement) {
            if ($remaining->paise() <= 0) {
                break;
            }

            $outstanding = $this->outstandingOf($settlement);

            if ($outstanding->paise() <= 0) {
                continue;
            }

            $apply = $this->min($remaining, $outstanding);
            $remaining = $remaining->sub($apply);

            // amount_paid is derived from the payout links, never edited.
            $settlement->payouts()->attach($payout->id, ['amount' => $apply->major()]);
            $settlement->recalculateTotals();

            if (Money::fromMajor((string) $settlement->amount_paid)->compareTo(Money::fromMajor((string) $settlement->net_payable)) >= 0) {
                $settlement->transitionStatus(
                    self::STATUS_PAID,
                    ['paid_at' => $paidAt, 'payout_id' => $payout->id],
                    reason: 'Paid by payout '.$payout->payout_number,
                    actorId: $payout->paid_by,
                    context: ['payout_id' => $payout->id],
                );
            }
        }
    }

    private function settleDriverEarnings(Payout $payout, ?User $actor, bool $legacy = false): void
    {
        $earnings = DriverEarning::where('driver_id', $payout->driver_id)
            ->when(
                $legacy,
                fn ($query) => $query->where('meta->settled_by_payout_id', $payout->id),
                fn ($query) => $query->where('status', DriverEarning::STATUS_PENDING),
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->generateEarningsSettlement(
            $payout,
            $actor,
            $earnings,
            sourceType: 'driver_earning',
            amountOf: fn (DriverEarning $earning) => (string) $earning->earning_amount,
            grossOf: fn (DriverEarning $earning) => (string) $earning->trip_fare,
            commissionOf: fn (DriverEarning $earning) => (string) $earning->commission_amount,
            describe: fn (DriverEarning $earning) => 'Ride earning #'.$earning->ride_id,
            itemMeta: fn (DriverEarning $earning) => ['ride_id' => $earning->ride_id],
            markPaid: function (DriverEarning $earning, Money $paidSoFar, bool $fullyPaid) use ($payout) {
                $meta = $earning->meta ?? [];
                $meta['paid_amount'] = $paidSoFar->major();
                $meta['payout_ids'] = array_values(array_unique([...($meta['payout_ids'] ?? []), $payout->id]));

                $updates = ['meta' => $meta];

                if ($fullyPaid) {
                    $meta['settled_by_payout_id'] = $payout->id;
                    $meta['settled_at'] = now()->toIso8601String();
                    $updates = ['meta' => $meta, 'status' => DriverEarning::STATUS_PAID];
                }

                $earning->update($updates);
            },
        );
    }

    private function settlePartnerEarnings(Payout $payout, ?User $actor): void
    {
        $earnings = DeliveryPartnerEarning::where('delivery_partner_id', $payout->delivery_partner_id)
            ->whereNotIn('status', ['reversed', 'paid'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->generateEarningsSettlement(
            $payout,
            $actor,
            $earnings,
            sourceType: 'delivery_partner_earning',
            amountOf: fn (DeliveryPartnerEarning $earning) => (string) $earning->amount,
            grossOf: fn (DeliveryPartnerEarning $earning) => (string) $earning->amount,
            commissionOf: fn () => '0',
            describe: fn (DeliveryPartnerEarning $earning) => 'Delivery earning '.($earning->earning_number ?? '#'.$earning->id),
            itemMeta: fn (DeliveryPartnerEarning $earning) => ['order_id' => $earning->order_id],
            markPaid: function (DeliveryPartnerEarning $earning, Money $paidSoFar, bool $fullyPaid) use ($payout) {
                $meta = $earning->meta ?? [];
                $meta['paid_amount'] = $paidSoFar->major();
                $meta['payout_ids'] = array_values(array_unique([...($meta['payout_ids'] ?? []), $payout->id]));

                $updates = ['meta' => $meta];

                if ($fullyPaid) {
                    $updates += ['status' => 'paid', 'paid_at' => now(), 'payout_id' => $payout->id];
                }

                $earning->update($updates);
            },
        );
    }

    /**
     * Build the paid settlement record for a driver or partner payout from the
     * earnings it covers, oldest first. A partly covered earning keeps its paid
     * share in `meta.paid_amount` and is finished by the next payout. Any part
     * of the payout not backed by an earning row (bonuses or adjustments
     * credited straight to the wallet) is shown as an adjustment so the
     * settlement always totals the amount actually transferred.
     *
     * @param  Collection<int, DriverEarning|DeliveryPartnerEarning>  $earnings
     */
    private function generateEarningsSettlement(
        Payout $payout,
        ?User $actor,
        Collection $earnings,
        string $sourceType,
        \Closure $amountOf,
        \Closure $grossOf,
        \Closure $commissionOf,
        \Closure $describe,
        \Closure $itemMeta,
        \Closure $markPaid,
    ): void {
        $payoutAmount = Money::fromMajor((string) $payout->amount);
        $remaining = $payoutAmount;
        $gross = Money::zero();
        $commission = Money::zero();
        $items = [];
        $periodStart = null;
        $periodEnd = null;

        foreach ($earnings as $earning) {
            if ($remaining->paise() <= 0) {
                break;
            }

            $earned = Money::fromMajor($amountOf($earning));
            $alreadyPaid = Money::fromMajor((string) (($earning->meta ?? [])['paid_amount'] ?? '0'));
            $outstanding = $earned->sub($alreadyPaid);

            if ($outstanding->paise() <= 0) {
                $markPaid($earning, $alreadyPaid, true);

                continue;
            }

            $apply = $this->min($remaining, $outstanding);
            $remaining = $remaining->sub($apply);
            $paidSoFar = $alreadyPaid->add($apply);
            $fullyPaid = $paidSoFar->compareTo($earned) >= 0;

            // Gross and commission follow the share of the earning this payout
            // covers, so a split earning is not counted twice across payouts.
            $share = $earned->paise() > 0 ? $apply->paise() / $earned->paise() : 0;
            $gross = $gross->add(Money::fromPaise((int) round(Money::fromMajor($grossOf($earning))->paise() * $share)));
            $commission = $commission->add(Money::fromPaise((int) round(Money::fromMajor($commissionOf($earning))->paise() * $share)));

            $markPaid($earning, $paidSoFar, $fullyPaid);

            $earnedAt = Carbon::parse($earning->created_at);
            $periodStart = $periodStart === null || $earnedAt->lt($periodStart) ? $earnedAt : $periodStart;
            $periodEnd = $periodEnd === null || $earnedAt->gt($periodEnd) ? $earnedAt : $periodEnd;

            $items[] = [
                'source_type' => $sourceType,
                'source_id' => $earning->id,
                'amount' => $apply->major(),
                'direction' => 'credit',
                'description' => $describe($earning).($fullyPaid ? '' : ' (part payment)'),
                'meta' => $itemMeta($earning) + [
                    'earning_amount' => $earned->major(),
                    'paid_to_date' => $paidSoFar->major(),
                    'fully_paid' => $fullyPaid,
                ],
            ];
        }

        $paidAt = $payout->processed_at ?? now();
        $periodStart ??= Carbon::parse($payout->created_at ?? $paidAt);
        $periodEnd ??= Carbon::parse($paidAt);

        $settlement = Settlement::create([
            'settlement_number' => 'STL_'.now()->format('YmdHis').'_'.strtoupper(Str::random(6)),
            'party_type' => $payout->party_type,
            'driver_id' => $payout->driver_id,
            'delivery_partner_id' => $payout->delivery_partner_id,
            'gross_earnings' => $gross->major(),
            'total_commission' => $commission->major(),
            'total_adjustments' => $remaining->major(),
            'net_payable' => $payoutAmount->major(),
            'amount_paid' => $payoutAmount->major(),
            'status' => self::STATUS_PAID,
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'period_type' => 'payout',
            'approved_at' => $paidAt,
            'approved_by' => $actor?->id,
            'paid_at' => $paidAt,
            'payout_id' => $payout->id,
            'breakdown' => [
                'earnings_count' => count($items),
                'earnings_total' => $payoutAmount->sub($remaining)->major(),
                'unitemised_amount' => $remaining->major(),
            ],
            'notes' => 'Generated when payout '.$payout->payout_number.' was marked paid',
        ]);

        if ($remaining->paise() > 0) {
            $items[] = [
                'source_type' => 'adjustment',
                'source_id' => $payout->id,
                'amount' => $remaining->major(),
                'direction' => 'credit',
                'description' => 'Wallet balance paid out beyond itemised earnings',
                'meta' => ['payout_id' => $payout->id],
            ];
        }

        foreach ($items as $item) {
            $settlement->settlementItems()->create($item);
        }

        $settlement->payouts()->attach($payout->id, ['amount' => $payoutAmount->major()]);
    }

    /**
     * @return Collection<int, Settlement>
     */
    private function openVendorSettlements(int $vendorId, bool $lock): Collection
    {
        $query = Settlement::where('vendor_id', $vendorId)
            ->where('status', self::STATUS_PROCESSING)
            ->orderBy('period_start')
            ->orderBy('id');

        return $lock ? $query->lockForUpdate()->get() : $query->get();
    }

    /**
     * @return list<array{settlement_id: int, settlement_number: string, amount: string, status: string}>
     */
    private function allocationsOf(Payout $payout): array
    {
        return $payout->linkedSettlements()
            ->orderBy('settlements.period_start')
            ->orderBy('settlements.id')
            ->get()
            ->map(fn (Settlement $settlement) => [
                'settlement_id' => $settlement->id,
                'settlement_number' => $settlement->settlement_number,
                'amount' => Money::fromMajor((string) $settlement->pivot->amount)->major(),
                'status' => $settlement->status,
            ])
            ->values()
            ->all();
    }

    private function outstandingOf(Settlement $settlement): Money
    {
        return Money::fromMajor((string) $settlement->net_payable)
            ->sub(Money::fromMajor((string) $settlement->amount_paid));
    }

    private function min(Money $a, Money $b): Money
    {
        return $a->compareTo($b) <= 0 ? $a : $b;
    }

    private function subjectColumn(string $partyType): string
    {
        return match ($partyType) {
            'vendor' => 'vendor_id',
            'driver' => 'driver_id',
            'delivery_partner' => 'delivery_partner_id',
            default => throw new \InvalidArgumentException('Unknown settlement party: '.$partyType),
        };
    }
}
