<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Commission;
use App\Models\CommissionRule;
use App\Models\Order;
use App\Models\Settlement;
use App\Models\SettlementItem;
use App\Services\Dispatch\OrderServiceTypeResolver;
use App\Services\Pricing\PlatformMarkupService;
use App\Support\Money;
use App\Support\SettlementCycle;
use Illuminate\Support\Facades\DB;

/**
 * Server-authoritative commission calculation for orders.
 *
 * Resolution order (first match wins):
 *   1. an active `commission_rules` row scoped to the order's service,
 *      active today, ordered by priority (highest first);
 *   2. the owning vendor's `commission_rate` override;
 *   3. the platform defaults in `app_settings` (group "commission",
 *      key "{food|grocery}_commission");
 *   4. nothing configured -> rate 0, no commission row is recorded.
 *
 * All math uses integer-paise Money. The commission is finalized only when
 * an order is delivered, exactly once, guarded by the
 * `commissions_source_once_unique` constraint.
 */
class CommissionService
{
    public function __construct(
        private OrderServiceTypeResolver $serviceTypeResolver,
        private WalletService $walletService,
        private JournalService $journalService,
        private PaymentGatewayRecoveryService $pgRecovery,
    ) {}

    /**
     * Compute the commission resolution for a delivered order.
     *
     * @return array{
     *     service: string, rate: float, commission_amount: float,
     *     gross_amount: float, net_amount: float, source: string, configured: bool,
     *     breakdown: array<string, mixed>
     * }
     */
    public function calculateForOrder(Order $order): array
    {
        $order = $order->fresh() ?? $order;
        $service = $this->serviceTypeResolver->resolve($order);

        /**
         * Confirmed commercial rule:
         *   commission base = eligible merchandise subtotal after applicable
         *   (coupon) discounts. Product prices are tax-inclusive, so the
         *   extracted tax is part of the subtotal and is never added again.
         *   Delivery fees, delivery GST, packaging/handling fees, platform
         *   fees and tips are never part of the commission base.
         */
        $gross = Money::fromPaise(0)
            ->add(Money::fromMajor($order->subtotal ?? 0))
            ->sub(Money::fromMajor($order->discount_amount ?? 0));

        $markup = app(PlatformMarkupService::class)->orderMarkupTotals($order);

        if ($markup !== null) {
            return $this->markupResolution($order, $service, $gross, $markup);
        }

        return $this->configuredResolution($order, $service, $gross);
    }

    /**
     * Commission for an order with markup-priced lines.
     *
     *  - Markup-priced lines: the vendor is owed their vendor price; the
     *    markup (customer price - vendor price) is the platform's revenue.
     *  - Legacy-priced lines on the same order keep the configured
     *    commission model (rule -> vendor rate -> platform default).
     *  - Coupon discount is split across the two groups in proportion to
     *    their customer value. On the markup group the platform bears it out
     *    of the markup first; only a discount larger than the markup reduces
     *    the vendor's share (the same vendor co-funding the legacy model
     *    applies, where the commission base is taken after discounts).
     *  - `pricing.markup_stack_commission` on: the configured commission is
     *    also charged on the vendor's share of the markup-priced lines.
     *
     * @param  array{customer_paise: int, vendor_paise: int, markup_paise: int, lines: int}  $markup
     * @return array{
     *     service: string, rate: float, commission_amount: float,
     *     gross_amount: float, net_amount: float, source: string, configured: bool,
     *     breakdown: array<string, mixed>
     * }
     */
    private function markupResolution(Order $order, string $service, Money $gross, array $markup): array
    {
        $subtotalPaise = Money::fromMajor($order->subtotal ?? 0)->paise();
        $discountPaise = max(0, Money::fromMajor($order->discount_amount ?? 0)->paise());
        $markupCustomer = min($markup['customer_paise'], max(0, $subtotalPaise));
        $legacySubtotal = max(0, $subtotalPaise - $markupCustomer);

        $markupDiscount = $legacySubtotal === 0 || $subtotalPaise <= 0
            ? $discountPaise
            : intdiv($discountPaise * $markupCustomer, $subtotalPaise);
        $markupDiscount = min($markupDiscount, $markupCustomer);
        $legacyDiscount = min($discountPaise - $markupDiscount, $legacySubtotal);

        $platformMarkup = $markup['markup_paise'] - $markupDiscount;
        $vendorShortfall = 0;
        if ($platformMarkup < 0) {
            $vendorShortfall = -$platformMarkup;
            $platformMarkup = 0;
        }
        $vendorMarkupShare = max(0, $markup['vendor_paise'] - $vendorShortfall);

        $stacked = app(PlatformMarkupService::class)->stacksCommission();
        $configuredBase = ($legacySubtotal - $legacyDiscount) + ($stacked ? $vendorMarkupShare : 0);

        $configured = $configuredBase > 0
            ? $this->configuredResolution($order, $service, Money::fromPaise($configuredBase))
            : null;
        $configuredCommission = (int) ($configured['breakdown']['commission_paise'] ?? 0);

        $commission = Money::fromPaise($platformMarkup + $configuredCommission);
        $effectiveRate = $gross->paise() > 0 ? round($commission->paise() * 100 / $gross->paise(), 2) : 0.0;

        $result = $this->resolution(
            $order,
            $service,
            $effectiveRate,
            $commission,
            $gross,
            'markup',
            'percentage',
            true,
            $configured['breakdown']['rule_id'] ?? null,
        );

        $result['breakdown'] = array_merge($result['breakdown'], [
            'pricing_model' => 'vendor_price_markup',
            'markup_lines' => $markup['lines'],
            'markup_customer_paise' => $markup['customer_paise'],
            'markup_vendor_paise' => $markup['vendor_paise'],
            'markup_paise' => $markup['markup_paise'],
            'markup_discount_paise' => $markupDiscount,
            'platform_markup_paise' => $platformMarkup,
            'vendor_discount_share_paise' => $vendorShortfall,
            'legacy_subtotal_paise' => $legacySubtotal,
            'legacy_discount_paise' => $legacyDiscount,
            'commission_stacked_on_markup' => $stacked,
            'configured_commission_paise' => $configuredCommission,
            'configured_rate' => $configured['rate'] ?? null,
            'configured_source' => $configured['source'] ?? null,
            'coupon_borne_by' => 'platform_markup_first',
        ]);

        return $result;
    }

    /**
     * Commission from the configured rules on a commission base.
     *
     * @return array{
     *     service: string, rate: float, commission_amount: float,
     *     gross_amount: float, net_amount: float, source: string, configured: bool,
     *     breakdown: array<string, mixed>
     * }
     */
    private function configuredResolution(Order $order, string $service, Money $gross): array
    {
        $base = $gross;
        $rate = 0.0;
        $source = 'app_settings';
        $type = 'percentage';
        $configured = false;
        $ruleId = null;

        $rule = CommissionRule::query()
            ->where('service', $service)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', today()))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', today()))
            ->where(fn ($q) => $q->whereNull('vendor_id')->orWhere('vendor_id', $order->vendor_id))
            ->where(fn ($q) => $q->whereNull('applicable_to')->orWhere('applicable_to', 'vendor'))
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->first();

        if ($rule) {
            $ruleId = $rule->id;
            $source = 'rule';

            if ($rule->type === 'fixed') {
                $type = 'fixed';
                $configured = true;
                $rate = (float) ($rule->fixed_amount ?? 0);
                $commission = Money::fromMajor($rule->fixed_amount ?? 0);
                if ($commission->compareTo($base) > 0) {
                    $commission = $base;
                }
                $effectiveGross = $base;

                return $this->resolution($order, $service, $rate, $commission, $effectiveGross, $source, $type, $configured, $ruleId);
            }

            $type = 'percentage';
            $rate = (float) ($rule->percentage_rate ?? 0);

            if ($rule->min_amount !== null && $gross->compareTo(Money::fromMajor($rule->min_amount)) < 0) {
                return $this->resolution($order, $service, $rate, Money::zero(), $gross, $source, $type, true, $ruleId);
            }

            $configured = true;
            $commission = $rate > 0 ? $gross->percent((string) $rate) : Money::zero();

            // `max_amount` caps the platform's commission, never the order
            // base: the vendor keeps everything above the cap.
            if ($rule->max_amount !== null && $commission->compareTo(Money::fromMajor($rule->max_amount)) > 0) {
                $commission = Money::fromMajor($rule->max_amount);
            }

            return $this->resolution($order, $service, $rate, $commission, $gross, $source, $type, $configured, $ruleId);
        } else {
            $vendor = $order->vendor;
            if ($vendor && $vendor->commission_rate !== null) {
                $source = 'vendor';
                $rate = (float) $vendor->commission_rate;
                $configured = true;
            } else {
                $settingValue = AppSetting::where('group', 'commission')
                    ->where('key', $service.'_commission')
                    ->value('value');

                if ($settingValue !== null) {
                    $source = 'app_settings';
                    $rate = (float) $settingValue;
                    $configured = true;
                }
            }
        }

        $commission = $configured && $rate > 0 ? $base->percent((string) $rate) : Money::zero();

        return $this->resolution($order, $service, $rate, $commission, $base, $source, $type, $configured, $ruleId);
    }

    /**
     * Persist the commission on a delivered order and stamp the order's
     * payout fields. Safe to call more than once: the commissions row is
     * guarded by the unique (party_type, source_type, source_id) constraint
     * and order fields are only set, never accumulated.
     *
     * @return array{
     *     service: string, rate: float, commission_amount: float,
     *     gross_amount: float, net_amount: float, source: string, configured: bool,
     *     breakdown: array<string, mixed>
     * }
     */
    public function finalizeForOrder(Order $order, ?int $userId = null): array
    {
        $result = $this->calculateForOrder($order);
        $order = $order->fresh() ?? $order;

        // R4-2a: withhold the configured percentage of the vendor's gross so
        // the Razorpay / UPI fee we pay on their behalf is recovered.
        $pgRecovery = $this->pgRecovery->compute($order, (float) $result['gross_amount']);

        if ($pgRecovery !== null && $pgRecovery['amount'] > 0) {
            $result['pg_recovery_amount'] = $pgRecovery['amount'];
            $result['pg_recovery_percent'] = $pgRecovery['percent'];
            $result['net_amount'] = max(0.0, (float) $result['net_amount'] - $pgRecovery['amount']);
            $result['breakdown']['pg_recovery'] = $pgRecovery;
        }

        $order->update([
            'commission_fee' => $result['commission_amount'],
            'net_vendor_payout' => $result['net_amount'],
            'vendor_payout_status' => 'pending',
        ]);

        if ($result['configured'] && $result['commission_amount'] > 0) {
            Commission::firstOrCreate(
                [
                    'party_type' => 'vendor',
                    'source_type' => 'order',
                    'source_id' => $order->id,
                    'service' => $result['service'],
                ],
                [
                    'commission_number' => 'CMM_'.date('YmdHis').'_'.strtoupper(substr(md5(microtime(true)), 0, 6)),
                    'service' => $result['service'],
                    'party_type' => 'vendor',
                    'vendor_id' => $order->vendor_id,
                    'source_type' => 'order',
                    'source_id' => $order->id,
                    'gross_amount' => $result['gross_amount'],
                    'commission_amount' => $result['commission_amount'],
                    'commission_rate' => $result['rate'],
                    'commission_type' => ($result['breakdown']['rule_type'] ?? 'percentage') === 'fixed' ? 'fixed' : 'percentage',
                    'net_amount' => $result['net_amount'],
                    'status' => 'calculated',
                    'breakdown' => array_merge($result['breakdown'], ['source' => $result['source'], 'recorded_by' => $userId]),
                ]
            );
        }

        $this->finalizeVendorSettlement($order, $result);

        $this->postCommissionJournal($order, $result);

        if (($result['pg_recovery_amount'] ?? 0) > 0) {
            $this->postPaymentGatewayRecoveryJournal($order, $result);
        }

        return $result;
    }

    /**
     * Separate ledger entry for the PG recovery line so finance can reconcile
     * what was withheld from vendors versus what Razorpay actually charged.
     */
    private function postPaymentGatewayRecoveryJournal(Order $order, array $result): void
    {
        $amount = (float) ($result['pg_recovery_amount'] ?? 0);

        if ($amount <= 0) {
            return;
        }

        $this->journalService->post(
            sourceType: Order::class,
            sourceId: $order->id,
            entryType: 'pg_recovery_withheld',
            lines: [
                ['account' => 'order_revenue_clearing', 'direction' => 'debit', 'amount' => $amount, 'memo' => 'PG recovery for order #'.$order->order_number],
                ['account' => 'platform_pg_recovery', 'direction' => 'credit', 'amount' => $amount, 'party_type' => 'platform', 'memo' => 'PG recovery for order #'.$order->order_number],
            ],
            idempotencyKey: 'pg-recovery:order:'.$order->id,
            description: 'Payment gateway recovery on order #'.$order->order_number,
            meta: [
                'percent' => $result['pg_recovery_percent'] ?? null,
                'applies_to' => $result['breakdown']['pg_recovery']['applies_to'] ?? null,
                'payment_method' => $order->payment_method,
            ]
        );
    }

    /**
     * Book the platform's commission income: the commission part of the
     * order revenue stops being clearing liability and becomes revenue.
     * The vendor's net share is booked by its own wallet credit
     * (Dr order revenue clearing, Cr vendor wallet), so together the two
     * postings release the whole captured amount.
     */
    private function postCommissionJournal(Order $order, array $result): void
    {
        if (($result['commission_amount'] ?? 0) <= 0) {
            return;
        }

        $this->journalService->post(
            sourceType: Order::class,
            sourceId: $order->id,
            entryType: 'commission_accrued',
            lines: [
                ['account' => 'order_revenue_clearing', 'direction' => 'debit', 'amount' => $result['commission_amount'], 'memo' => 'Commission for order #'.$order->order_number],
                ['account' => 'platform_revenue', 'direction' => 'credit', 'amount' => $result['commission_amount'], 'party_type' => 'platform', 'memo' => 'Commission for order #'.$order->order_number],
            ],
            idempotencyKey: 'commission:accrued:order:'.$order->id,
            description: 'Platform commission for order #'.$order->order_number,
            meta: [
                'rate' => $result['rate'],
                'service' => $result['service'],
                'gross_amount' => $result['gross_amount'],
                'net_vendor_payout' => $result['net_amount'],
                'source' => $result['source'],
            ]
        );
    }

    /**
     * Credit the vendor's net payout into a processing settlement so it shows
     * up as due settlement and is immediately requestable as a payout.
     *
     * Idempotent per order: the settlement_item row is keyed on
     * (source_type=order, source_id=order.id). Net/gross/commission columns
     * are recomputed from the settlement's items, never accumulated, so re-
     * finalizing an order can't double-credit the vendor.
     */
    protected function finalizeVendorSettlement(Order $order, array $result): void
    {
        if (($result['net_amount'] ?? 0) <= 0) {
            return;
        }

        $settledOn = $order->delivered_at ?? $order->updated_at ?? now();
        $vendor = $order->vendor;

        if ($vendor && $vendor->user_id) {
            $this->walletService->credit(
                $vendor->user,
                'vendor',
                $result['net_amount'],
                type: 'SETTLEMENT',
                referenceType: 'order',
                referenceId: $order->id,
                description: 'Net vendor earnings for order '.$order->order_number,
                idempotencyKey: 'vendor-settle:order:'.$order->id,
                meta: [
                    'order_number' => $order->order_number,
                    'gross' => $result['gross_amount'],
                    'commission' => $result['commission_amount'],
                    'net' => $result['net_amount'],
                ],
            );
        }

        // Once the order's settlement has been paid (or closed) it leaves the
        // open `processing` set, so re-finalizing must not credit the order
        // again into a fresh settlement for the same day.
        $alreadyClosed = SettlementItem::where('source_type', 'order')
            ->where('source_id', $order->id)
            ->whereHas('settlement', fn ($query) => $query->where('status', '!=', 'processing'))
            ->exists();

        if ($alreadyClosed) {
            return;
        }

        $partyType = 'vendor';

        // Settlement items are write-once. The order's first finalization books
        // its line; a re-finalization that resolves a different amount books
        // only the difference as an adjustment line in the same settlement.
        $orderLine = SettlementItem::where('source_type', 'order')
            ->where('source_id', $order->id)
            ->whereHas('settlement', fn ($query) => $query->where('status', 'processing'))
            ->orderBy('id')
            ->first();

        if (! $orderLine) {
            // One open settlement per vendor per settlement period (daily or
            // weekly, see SettlementCycle). period_* are DATE columns, so
            // match them by date: comparing against a 23:59:59 timestamp
            // never matches on MySQL and opened one per order.
            $period = SettlementCycle::periodFor($settledOn);
            $periodStart = $period['start']->toDateString();
            $periodEnd = $period['end']->toDateString();
            $settlement = Settlement::where('party_type', $partyType)
                ->where('vendor_id', $order->vendor_id)
                ->where('status', 'processing')
                ->where('period_type', $period['type'])
                ->whereDate('period_start', $periodStart)
                ->whereDate('period_end', $periodEnd)
                ->orderBy('id')
                ->first()
                ?? Settlement::create([
                    'party_type' => $partyType,
                    'vendor_id' => $order->vendor_id,
                    'status' => 'processing',
                    'period_type' => $period['type'],
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'settlement_number' => 'STL_'.date('YmdHis').'_'.strtoupper(substr(md5(microtime(true)), 0, 6)),
                    'gross_earnings' => 0,
                    'total_commission' => 0,
                    'net_payable' => 0,
                ]);

            SettlementItem::create([
                'settlement_id' => $settlement->id,
                'source_type' => 'order',
                'source_id' => $order->id,
                'amount' => $result['net_amount'],
                'direction' => 'credit',
                'description' => 'Net payout for order '.$order->order_number,
                'meta' => [
                    'order_number' => $order->order_number,
                    'gross' => $result['gross_amount'],
                    'commission' => $result['commission_amount'],
                    'net' => $result['net_amount'],
                ],
            ]);
        } else {
            $settlement = $orderLine->settlement;
            $this->bookSettlementAdjustment($settlement, $order, $orderLine, $result);
        }

        $settlement->recalculateTotals();

        // New earnings: recover any vendor penalty carried forward from a
        // settlement that could not cover it. After the delivery commits, so
        // the recovery (vendor -> settlement -> wallet locks) can never
        // deadlock with, or roll back, the delivery itself.
        $vendorId = (int) $order->vendor_id;
        DB::afterCommit(fn () => app(VendorPenaltyService::class)->recoverOutstandingSafely($vendorId));
    }

    /**
     * Book the difference between what an order's settlement lines already
     * record and its newly resolved figures as one adjustment line. Nothing
     * is booked when the figures are unchanged.
     *
     * @param  array{gross_amount: float, commission_amount: float, net_amount: float}  $result
     */
    private function bookSettlementAdjustment(Settlement $settlement, Order $order, SettlementItem $orderLine, array $result): void
    {
        $recordedGross = Money::fromMajor((string) ($orderLine->meta['gross'] ?? '0'));
        $recordedCommission = Money::fromMajor((string) ($orderLine->meta['commission'] ?? '0'));
        $recordedNet = Money::fromMajor((string) $orderLine->amount);

        $adjustments = SettlementItem::where('settlement_id', $settlement->id)
            ->where('source_type', Settlement::ITEM_ORDER_ADJUSTMENT)
            ->where('source_id', $order->id)
            ->get();

        foreach ($adjustments as $adjustment) {
            $meta = $adjustment->meta ?? [];
            $recordedGross = $recordedGross->add(Money::fromMajor((string) ($meta['gross_delta'] ?? '0')));
            $recordedCommission = $recordedCommission->add(Money::fromMajor((string) ($meta['commission_delta'] ?? '0')));
            $recordedNet = $recordedNet->add(Money::fromMajor((string) ($meta['net_delta'] ?? '0')));
        }

        $grossDelta = Money::fromMajor((string) $result['gross_amount'])->sub($recordedGross);
        $commissionDelta = Money::fromMajor((string) $result['commission_amount'])->sub($recordedCommission);
        $netDelta = Money::fromMajor((string) $result['net_amount'])->sub($recordedNet);

        if ($grossDelta->isZero() && $commissionDelta->isZero() && $netDelta->isZero()) {
            return;
        }

        SettlementItem::create([
            'settlement_id' => $settlement->id,
            'source_type' => Settlement::ITEM_ORDER_ADJUSTMENT,
            'source_id' => $order->id,
            'amount' => ($netDelta->isNegative() ? $netDelta->negate() : $netDelta)->major(),
            'direction' => $netDelta->isNegative() ? 'debit' : 'credit',
            'description' => 'Adjustment for order '.$order->order_number,
            'meta' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'adjusts_item_id' => $orderLine->id,
                'gross_delta' => $grossDelta->major(),
                'commission_delta' => $commissionDelta->major(),
                'net_delta' => $netDelta->major(),
            ],
        ]);
    }

    /**
     * @return array{
     *     service: string, rate: float, commission_amount: float,
     *     gross_amount: float, net_amount: float, source: string, configured: bool,
     *     breakdown: array<string, mixed>
     * }
     */
    private function resolution(
        Order $order,
        string $service,
        float $rate,
        Money $commission,
        Money $effectiveGross,
        string $source,
        string $type,
        bool $configured,
        ?int $ruleId
    ): array {
        $net = $effectiveGross->sub($commission);

        return [
            'service' => $service,
            'rate' => $rate,
            'commission_amount' => (float) $commission->major(),
            'gross_amount' => (float) $effectiveGross->major(),
            'net_amount' => (float) $net->major(),
            'source' => $source,
            'configured' => $configured,
            'breakdown' => [
                'rule_type' => $type,
                'rule_id' => $ruleId,
                'order_number' => $order->order_number,
                'subtotal' => $order->subtotal,
                'tax_amount' => $order->tax_amount,
                'tax_included_in_subtotal' => true,
                'tax_excluded_from_commission' => true,
                'tip_excluded_from_commission' => true,
                'discount_amount' => $order->discount_amount,
                'tip_amount' => $order->tip_amount,
                'delivery_fee' => $order->delivery_fee,
                'delivery_excluded_from_commission' => true,
                'gross_paise' => $effectiveGross->paise(),
                'commission_paise' => $commission->paise(),
            ],
        ];
    }
}
