<?php

namespace App\Support;

use App\Models\AppSetting;

/**
 * Cash handling policy for COD orders and cash rides.
 *
 * When `cash_float_required` is false (the default) a delivery partner or
 * driver does NOT need to pre-fund their wallet with the cash amount: the
 * cash they collect is booked as a payable they owe the platform, which may
 * take their wallet negative down to `cash_negative_balance_limit`. Later
 * earnings and top-ups net the liability off. When true, the legacy
 * behaviour applies and settlement stays pending until the wallet covers
 * the full amount.
 *
 * Admin-editable AppSetting rows win over config/env defaults.
 */
class CashFloatPolicy
{
    public static function floatRequired(): bool
    {
        $value = AppSetting::where('key', 'cash_float_required')->value('value');

        if ($value === null || $value === '') {
            return (bool) config('integrations.wallet.cash.float_required', false);
        }

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    /** Maximum negative balance (payable) a partner/driver wallet may carry. */
    public static function negativeBalanceLimit(): Money
    {
        $value = AppSetting::where('key', 'cash_negative_balance_limit')->value('value');

        if ($value === null || $value === '' || ! is_numeric($value)) {
            $value = config('integrations.wallet.cash.negative_balance_limit', 5000);
        }

        return Money::fromMajor(max(0, (float) $value));
    }

    /**
     * Overdraft (in paise) a cash settlement debit may use: zero when the
     * float is required, otherwise the configured negative-balance limit.
     */
    public static function overdraftPaise(): int
    {
        return self::floatRequired() ? 0 : self::negativeBalanceLimit()->paise();
    }

    /** Cash owed to the platform for a wallet balance (0 when non-negative). */
    public static function payableFor(float|int|string|null $balance): float
    {
        $b = (float) ($balance ?? 0);

        return $b < 0 ? round(-$b, 2) : 0.0;
    }
}
