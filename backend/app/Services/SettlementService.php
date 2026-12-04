<?php

namespace App\Services;

use App\Models\DeliveryPartnerEarning;
use App\Models\DriverEarning;
use App\Models\Payout;
use App\Models\Settlement;
use App\Models\SettlementItem;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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
 * Vendor settlements follow the configured settlement cycle (SettlementCycle:
 * one per day or per week).
 *
 * Drivers and delivery partners accrue earning rows rather than settlements.
 * When a settlement period closes, `settlements:generate` itemises their
 * still-unpaid earnings on a `processing` settlement each. Marking their
 * payout paid pays those open settlements first (oldest first) and puts the
 * rest (earnings from the still-open period, or unitemised wallet balance) on
 * a `paid` settlement generated for the payout. The earnings covered are
 * marked paid themselves.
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

        // Onboarding-fee EMI: one installment per vendor payout, deducted from
        // the amount applied this cycle. No-op when the vendor is on prepay,
        // not yet committed, or already clear.
        $vendor = $payout->vendor;
        if ($vendor !== null) {
            $applied = max(0.0, (float) $payout->amount - $remaining->major());
            app(VendorOnboardingFeeService::class)
                ->collectInstallmentFromPayout($vendor, (int) $payout->id, $applied);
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
            applyToStatements: ! $legacy,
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
            applyToStatements: true,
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
        bool $applyToStatements,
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

        // Earnings already itemised on an open (unpaid) settlement generated
        // at the close of their period are paid through that settlement.
        [$statements, $statementOf] = $applyToStatements
            ? $this->openEarningStatements($payout, $sourceType)
            : [collect(), []];

        /** @var array<int, Money> $statementAllocations */
        $statementAllocations = [];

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

            $markPaid($earning, $paidSoFar, $fullyPaid);

            // Paid through its open settlement, which already carries the
            // earning's gross and commission.
            if (isset($statementOf[$earning->id])) {
                $statementId = $statementOf[$earning->id];
                $statementAllocations[$statementId] = ($statementAllocations[$statementId] ?? Money::zero())->add($apply);

                continue;
            }

            // Gross and commission follow the share of the earning this payout
            // covers, so a split earning is not counted twice across payouts.
            $share = $earned->paise() > 0 ? $apply->paise() / $earned->paise() : 0;
            $gross = $gross->add(Money::fromPaise((int) round(Money::fromMajor($grossOf($earning))->paise() * $share)));
            $commission = $commission->add(Money::fromPaise((int) round(Money::fromMajor($commissionOf($earning))->paise() * $share)));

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
        $statementTotal = Money::zero();

        foreach ($statements as $statement) {
            $applied = $statementAllocations[$statement->id] ?? null;

            if ($applied === null || $applied->paise() <= 0) {
                continue;
            }

            $statementTotal = $statementTotal->add($applied);
            $statement->payouts()->attach($payout->id, ['amount' => $applied->major()]);
            $statement->recalculateTotals();

            if (Money::fromMajor((string) $statement->amount_paid)->compareTo(Money::fromMajor((string) $statement->net_payable)) >= 0) {
                $statement->transitionStatus(
                    self::STATUS_PAID,
                    ['paid_at' => $paidAt, 'payout_id' => $payout->id],
                    reason: 'Paid by payout '.$payout->payout_number,
                    actorId: $actor?->id ?? $payout->paid_by,
                    context: ['payout_id' => $payout->id],
                );
            }
        }

        // What is left of the payout after the open settlements: the current
        // period's earnings plus any unitemised balance.
        $newSettlementAmount = $payoutAmount->sub($statementTotal);

        if ($newSettlementAmount->paise() <= 0) {
            return;
        }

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
            'net_payable' => $newSettlementAmount->major(),
            'amount_paid' => $newSettlementAmount->major(),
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
                'earnings_total' => $newSettlementAmount->sub($remaining)->major(),
                'unitemised_amount' => $remaining->major(),
                'paid_to_open_settlements' => $statementTotal->major(),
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

        $settlement->payouts()->attach($payout->id, ['amount' => $newSettlementAmount->major()]);
    }

    /**
     * Generate the unpaid settlement records of drivers and delivery partners
     * for a settlement period that has closed (`settlements:generate`).
     *
     * Each party with earnings up to the period end that are not yet on an
     * open settlement gets one `processing` settlement itemising what is
     * still unpaid of each earning. Earnings from before the period that were
     * never settled (a missed run, or earnings from before the cycle existed)
     * are carried into it, so nothing is dropped. Re-running for the same
     * period is a no-op: those earnings are already itemised.
     *
     * A payout marked paid later pays these settlements first, oldest first
     * (generateEarningsSettlement).
     *
     * @param  array{type: string, start: CarbonInterface, end: CarbonInterface}  $period
     * @return array{driver: int, delivery_partner: int}
     */
    public function generateEarningStatements(array $period): array
    {
        $cutoff = CarbonImmutable::instance($period['end'])->endOfDay();
        $created = ['driver' => 0, 'delivery_partner' => 0];

        foreach (['driver', 'delivery_partner'] as $partyType) {
            $spec = $this->earningSpec($partyType);

            $subjectIds = ($spec['query'])()
                ->where('created_at', '<=', $cutoff)
                ->whereNotExists($this->openStatementItemFor($partyType, $spec['source_type'], $spec['table']))
                ->distinct()
                ->orderBy($spec['column'])
                ->pluck($spec['column']);

            foreach ($subjectIds as $subjectId) {
                if ($subjectId !== null && $this->generateStatementFor($partyType, (int) $subjectId, $period, $cutoff)) {
                    $created[$partyType]++;
                }
            }
        }

        return $created;
    }

    /**
     * Earnings of drivers or delivery partners that are not on any open
     * settlement yet: what has accrued in the current period (or is waiting
     * for the next generation run).
     *
     * @return array{amount: string, count: int}
     */
    public function unsettledEarnings(string $partyType): array
    {
        $spec = $this->earningSpec($partyType);
        $total = Money::zero();
        $count = 0;

        $rows = ($spec['query'])()
            ->whereNotExists($this->openStatementItemFor($partyType, $spec['source_type'], $spec['table']))
            ->select(['id', $spec['amount_column'], 'meta'])
            ->cursor();

        foreach ($rows as $earning) {
            $outstanding = $this->earningOutstanding((string) $earning->{$spec['amount_column']}, $earning->meta);

            if ($outstanding->paise() > 0) {
                $total = $total->add($outstanding);
                $count++;
            }
        }

        return ['amount' => $total->major(), 'count' => $count];
    }

    /**
     * @param  array{type: string, start: CarbonInterface, end: CarbonInterface}  $period
     */
    private function generateStatementFor(string $partyType, int $subjectId, array $period, CarbonImmutable $cutoff): bool
    {
        $spec = $this->earningSpec($partyType);

        return DB::transaction(function () use ($partyType, $subjectId, $period, $cutoff, $spec) {
            $earnings = ($spec['query'])()
                ->where($spec['column'], $subjectId)
                ->where('created_at', '<=', $cutoff)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($earnings->isEmpty()) {
                return false;
            }

            $alreadyOpen = SettlementItem::where('source_type', $spec['source_type'])
                ->whereIn('source_id', $earnings->pluck('id'))
                ->whereHas('settlement', fn ($query) => $query
                    ->where('party_type', $partyType)
                    ->where('status', self::STATUS_PROCESSING))
                ->pluck('source_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $net = Money::zero();
            $gross = Money::zero();
            $commission = Money::zero();
            $items = [];
            $periodStart = CarbonImmutable::instance($period['start'])->startOfDay();

            foreach ($earnings as $earning) {
                if (in_array((int) $earning->id, $alreadyOpen, true)) {
                    continue;
                }

                $earned = Money::fromMajor((string) $earning->{$spec['amount_column']});
                $outstanding = $this->earningOutstanding((string) $earning->{$spec['amount_column']}, $earning->meta);

                if ($outstanding->paise() <= 0) {
                    continue;
                }

                $share = $earned->paise() > 0 ? $outstanding->paise() / $earned->paise() : 0;
                $itemGross = Money::fromPaise((int) round(Money::fromMajor(($spec['gross'])($earning))->paise() * $share));
                $itemCommission = Money::fromPaise((int) round(Money::fromMajor(($spec['commission'])($earning))->paise() * $share));

                $net = $net->add($outstanding);
                $gross = $gross->add($itemGross);
                $commission = $commission->add($itemCommission);

                $earnedOn = CarbonImmutable::parse($earning->created_at)->startOfDay();
                $periodStart = $earnedOn->lt($periodStart) ? $earnedOn : $periodStart;

                $isPartlyPaid = $outstanding->compareTo($earned) < 0;
                $items[] = [
                    'source_type' => $spec['source_type'],
                    'source_id' => $earning->id,
                    'amount' => $outstanding->major(),
                    'direction' => 'credit',
                    'description' => ($spec['describe'])($earning).($isPartlyPaid ? ' (unpaid remainder)' : ''),
                    'meta' => ($spec['item_meta'])($earning) + [
                        'earning_amount' => $earned->major(),
                        'gross' => $itemGross->major(),
                        'commission' => $itemCommission->major(),
                    ],
                ];
            }

            if ($items === []) {
                return false;
            }

            $settlement = Settlement::create([
                'settlement_number' => 'STL_'.now()->format('YmdHis').'_'.strtoupper(Str::random(6)),
                'party_type' => $partyType,
                $spec['column'] => $subjectId,
                'gross_earnings' => $gross->major(),
                'total_commission' => $commission->major(),
                'net_payable' => $net->major(),
                'amount_paid' => '0.00',
                'status' => self::STATUS_PROCESSING,
                'period_start' => $periodStart->toDateString(),
                'period_end' => CarbonImmutable::instance($period['end'])->toDateString(),
                'period_type' => $period['type'],
                'breakdown' => [
                    'earnings_count' => count($items),
                    'cycle_period_start' => CarbonImmutable::instance($period['start'])->toDateString(),
                ],
                'notes' => 'Generated at the close of the '.$period['type'].' settlement period',
            ]);

            foreach ($items as $item) {
                $settlement->settlementItems()->create($item);
            }

            return true;
        });
    }

    /**
     * Open (unpaid) earning settlements of the payout's party, oldest first,
     * and which settlement each earning is itemised on.
     *
     * @return array{0: Collection<int, Settlement>, 1: array<int, int>}
     */
    private function openEarningStatements(Payout $payout, string $sourceType): array
    {
        $column = $this->subjectColumn($payout->party_type);

        $statements = Settlement::where($column, $payout->{$column})
            ->where('party_type', $payout->party_type)
            ->where('status', self::STATUS_PROCESSING)
            ->orderBy('period_start')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($statements->isEmpty()) {
            return [$statements, []];
        }

        $statementOf = SettlementItem::whereIn('settlement_id', $statements->pluck('id'))
            ->where('source_type', $sourceType)
            ->orderBy('id')
            ->get(['settlement_id', 'source_id'])
            ->mapWithKeys(fn (SettlementItem $item) => [(int) $item->source_id => (int) $item->settlement_id])
            ->all();

        return [$statements, $statementOf];
    }

    /**
     * Correlated sub-query: the earning row is itemised on an open settlement.
     */
    private function openStatementItemFor(string $partyType, string $sourceType, string $table): \Closure
    {
        return fn ($query) => $query->select(DB::raw(1))
            ->from('settlement_items')
            ->join('settlements', 'settlements.id', '=', 'settlement_items.settlement_id')
            ->where('settlement_items.source_type', $sourceType)
            ->whereColumn('settlement_items.source_id', "{$table}.id")
            ->where('settlements.party_type', $partyType)
            ->where('settlements.status', self::STATUS_PROCESSING);
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    private function earningOutstanding(string $amount, ?array $meta): Money
    {
        $outstanding = Money::fromMajor($amount)->sub(Money::fromMajor((string) (($meta ?? [])['paid_amount'] ?? '0')));

        return $outstanding->isNegative() ? Money::zero() : $outstanding;
    }

    /**
     * How each party's unpaid earning rows are read.
     *
     * @return array{query: \Closure, table: string, column: string, source_type: string, amount_column: string, gross: \Closure, commission: \Closure, describe: \Closure, item_meta: \Closure}
     */
    private function earningSpec(string $partyType): array
    {
        return match ($partyType) {
            'driver' => [
                'query' => fn () => DriverEarning::query()->where('status', DriverEarning::STATUS_PENDING),
                'table' => 'driver_earnings',
                'column' => 'driver_id',
                'source_type' => 'driver_earning',
                'amount_column' => 'earning_amount',
                'gross' => fn (DriverEarning $earning) => (string) $earning->trip_fare,
                'commission' => fn (DriverEarning $earning) => (string) $earning->commission_amount,
                'describe' => fn (DriverEarning $earning) => 'Ride earning #'.$earning->ride_id,
                'item_meta' => fn (DriverEarning $earning) => ['ride_id' => $earning->ride_id],
            ],
            'delivery_partner' => [
                'query' => fn () => DeliveryPartnerEarning::query()->whereNotIn('status', ['reversed', 'paid']),
                'table' => 'delivery_partner_earnings',
                'column' => 'delivery_partner_id',
                'source_type' => 'delivery_partner_earning',
                'amount_column' => 'amount',
                'gross' => fn (DeliveryPartnerEarning $earning) => (string) $earning->amount,
                'commission' => fn () => '0',
                'describe' => fn (DeliveryPartnerEarning $earning) => 'Delivery earning '.($earning->earning_number ?? '#'.$earning->id),
                'item_meta' => fn (DeliveryPartnerEarning $earning) => ['order_id' => $earning->order_id],
            ],
            default => throw new \InvalidArgumentException('Unknown earning party: '.$partyType),
        };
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
