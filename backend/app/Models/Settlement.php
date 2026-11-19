<?php

namespace App\Models;

use App\Models\Concerns\GuardsFinancialRecord;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Settlement extends Model
{
    use GuardsFinancialRecord;
    use HasFactory;

    protected $fillable = [
        'settlement_number',
        'party_type',
        'vendor_id',
        'driver_id',
        'delivery_partner_id',
        'gross_earnings',
        'total_commission',
        'total_incentives',
        'total_bonuses',
        'total_adjustments',
        'total_refunds',
        'net_payable',
        'amount_paid',
        'status',
        'period_start',
        'period_end',
        'period_type',
        'approved_at',
        'approved_by',
        'paid_at',
        'payout_id',
        'breakdown',
        'notes',
    ];

    public const ITEM_ORDER_ADJUSTMENT = 'order_adjustment';

    /** Debit line recovering a vendor penalty (VendorPenaltyService). */
    public const ITEM_VENDOR_PENALTY = 'vendor_penalty';

    /** Credit line giving a waived vendor penalty back. */
    public const ITEM_VENDOR_PENALTY_REVERSAL = 'vendor_penalty_reversal';

    /**
     * Totals fixed when the settlement is created. The running totals in
     * derivedAmountColumns() are never edited directly either: they are
     * recomputed from the settlement's immutable items and payout links by
     * recalculateTotals().
     */
    public function writeOnceAmountColumns(): array
    {
        return [
            'gross_earnings',
            'total_commission',
            'total_incentives',
            'total_bonuses',
            'total_adjustments',
            'total_refunds',
            'net_payable',
            'amount_paid',
        ];
    }

    public function derivedAmountColumns(): array
    {
        return ['gross_earnings', 'total_commission', 'total_refunds', 'net_payable', 'amount_paid'];
    }

    /**
     * An open settlement is paid by payouts or wiped out by refunds; a paid
     * one can still be reversed by a later refund. REVERSED is final.
     */
    public function statusTransitions(): array
    {
        return [
            'PROCESSING' => ['PAID', 'REVERSED'],
            'PENDING' => ['PROCESSING', 'PAID', 'REVERSED'],
            'APPROVED' => ['PAID', 'REVERSED'],
            'PAID' => ['REVERSED'],
        ];
    }

    /**
     * Recompute the running totals from the settlement's items and the
     * payouts applied to it. Items are write-once, so the totals are always a
     * pure function of the ledger:
     *
     * - net payable: credit items less debit items;
     * - refunds: debit items other than order adjustments and penalties;
     * - gross and commission (vendor settlements): the order items' recorded
     *   gross/commission plus the deltas booked by order adjustments;
     * - amount paid: the sum applied by linked payouts.
     */
    public function recalculateTotals(): bool
    {
        $net = Money::zero();
        $refunds = Money::zero();
        $gross = Money::zero();
        $commission = Money::zero();

        $items = $this->settlementItems()->orderBy('id')->get();
        $hasItems = $items->isNotEmpty();

        foreach ($items as $item) {
            $amount = Money::fromMajor((string) $item->amount);
            $meta = $item->meta ?? [];
            $isAdjustment = $item->source_type === self::ITEM_ORDER_ADJUSTMENT;
            $isPenalty = in_array($item->source_type, [self::ITEM_VENDOR_PENALTY, self::ITEM_VENDOR_PENALTY_REVERSAL], true);

            if (strtolower((string) $item->direction) === 'debit') {
                $net = $net->sub($amount);

                if (! $isAdjustment && ! $isPenalty) {
                    $refunds = $refunds->add($amount);
                }
            } else {
                $net = $net->add($amount);
            }

            if ($isAdjustment) {
                $gross = $gross->add(Money::fromMajor((string) ($meta['gross_delta'] ?? '0')));
                $commission = $commission->add(Money::fromMajor((string) ($meta['commission_delta'] ?? '0')));
            } elseif (strtolower((string) $item->direction) !== 'debit') {
                $gross = $gross->add(Money::fromMajor((string) ($meta['gross'] ?? '0')));
                $commission = $commission->add(Money::fromMajor((string) ($meta['commission'] ?? '0')));
            }
        }

        $paid = Money::fromMajor((string) DB::table('settlement_payouts')
            ->where('settlement_id', $this->id)
            ->sum('amount'));

        $totals = ['amount_paid' => $paid->major()];

        // A settlement with no items (imported or created whole) keeps the
        // totals it was created with; only its payout links are re-derived.
        if ($hasItems) {
            $totals['total_refunds'] = $refunds->major();
            $totals['net_payable'] = $net->major();
        }

        // Driver and partner settlements are generated whole when their payout
        // is paid; their gross and commission come from the earning rows and
        // are not re-derived.
        if ($hasItems && $this->party_type === 'vendor') {
            $totals['gross_earnings'] = $gross->major();
            $totals['total_commission'] = $commission->major();
        }

        $this->fill($totals);

        if (! $this->isDirty()) {
            return true;
        }

        return $this->saveDerivedAmounts();
    }

    protected function casts(): array
    {
        return [
            'gross_earnings' => 'decimal:2',
            'total_commission' => 'decimal:2',
            'total_incentives' => 'decimal:2',
            'total_bonuses' => 'decimal:2',
            'total_adjustments' => 'decimal:2',
            'total_refunds' => 'decimal:2',
            'net_payable' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'period_start' => 'date',
            'period_end' => 'date',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
            'breakdown' => 'array',
        ];
    }

    public function settlementItems()
    {
        return $this->hasMany(SettlementItem::class);
    }

    public function payout()
    {
        return $this->belongsTo(Payout::class);
    }

    /**
     * Every payout that paid part or all of this settlement, with the amount
     * each one applied in `pivot.amount`.
     */
    public function payouts()
    {
        return $this->belongsToMany(Payout::class, 'settlement_payouts')
            ->withPivot('amount')
            ->withTimestamps();
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function deliveryPartner()
    {
        return $this->belongsTo(DeliveryPartner::class);
    }
}
