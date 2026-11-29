<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Order;
use App\Support\Money;

/**
 * Deducts a configurable share of every vendor payout to recover the Razorpay
 * / UPI fee the platform paid on the vendor's behalf (R4-2a).
 *
 * The amount is computed on the order's gross vendor revenue (subtotal minus
 * customer discount) so it scales with the order value rather than the
 * gateway's fixed-minimum quirk. Scope is one of:
 *  - `online_only` (default) — only orders paid through a gateway are charged;
 *  - `all`                   — COD too, so admin collects the recovery from
 *                              every payout uniformly.
 *
 * Wallet-paid orders are treated as prepaid and never charged. A zero or
 * missing percent setting disables the feature.
 */
class PaymentGatewayRecoveryService
{
    public const SETTING_GROUP = 'payouts';

    public const SETTING_PERCENT = 'pg_recovery_percent';

    public const SETTING_APPLIES_TO = 'pg_recovery_applies_to';

    public const APPLIES_ONLINE_ONLY = 'online_only';

    public const APPLIES_ALL = 'all';

    /**
     * The PG recovery deduction for `$order`, or `null` when the feature is
     * disabled or the order is not in scope.
     *
     * @return array{amount: float, percent: float, applies_to: string, reason: string}|null
     */
    public function compute(Order $order, float $grossAmount): ?array
    {
        if ($grossAmount <= 0) {
            return null;
        }

        $percent = $this->percent();

        if ($percent <= 0) {
            return null;
        }

        $appliesTo = $this->appliesTo();

        if (! $this->inScope($order, $appliesTo)) {
            return null;
        }

        $amount = Money::fromMajor($grossAmount)->percent((string) $percent)->major();

        return [
            'amount' => (float) $amount,
            'percent' => $percent,
            'applies_to' => $appliesTo,
            'reason' => 'pg_recovery',
        ];
    }

    private function inScope(Order $order, string $appliesTo): bool
    {
        $method = (string) ($order->payment_method ?? '');

        if ($method === 'wallet') {
            return false;
        }

        if ($appliesTo === self::APPLIES_ALL) {
            return true;
        }

        return $method === 'online';
    }

    private function percent(): float
    {
        $value = AppSetting::query()
            ->where('group', self::SETTING_GROUP)
            ->where('key', self::SETTING_PERCENT)
            ->value('value');

        return max(0.0, (float) ($value ?? 0));
    }

    private function appliesTo(): string
    {
        $value = AppSetting::query()
            ->where('group', self::SETTING_GROUP)
            ->where('key', self::SETTING_APPLIES_TO)
            ->value('value');

        return $value === self::APPLIES_ALL ? self::APPLIES_ALL : self::APPLIES_ONLINE_ONLY;
    }
}
