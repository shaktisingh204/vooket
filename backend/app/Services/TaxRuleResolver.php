<?php

namespace App\Services;

use App\Models\TaxRule;

/**
 * Resolves the admin-configured default tax rate (admin /tax-rules) for a
 * service.
 *
 * An active percentage rule for the exact service wins over an `all` rule;
 * among equals the most recently created rule wins. A more specific rate
 * always takes precedence where callers have one: a product's own tax_rate
 * for order items and a fare rule's own tax_rate for rides. Fixed-amount
 * rules are not applied to pricing.
 */
class TaxRuleResolver
{
    public const SERVICES = ['food', 'grocery', 'ride'];

    public function percentFor(string $service, string $countryCode = 'IN'): ?float
    {
        if (! in_array($service, self::SERVICES, true)) {
            return null;
        }

        $rule = TaxRule::query()
            ->where('is_active', true)
            ->where('type', 'percentage')
            ->where('country_code', strtoupper($countryCode))
            ->whereIn('service', [$service, 'all'])
            ->orderByRaw('CASE WHEN service = ? THEN 0 ELSE 1 END', [$service])
            ->latest('id')
            ->first();

        return $rule ? (float) $rule->rate : null;
    }

    /**
     * The rate to apply: the caller's own rate when it is set (> 0), else the
     * service's tax rule, else 0.
     */
    public function effectivePercent(float $ownRate, string $service, string $countryCode = 'IN'): float
    {
        if ($ownRate > 0) {
            return $ownRate;
        }

        return $this->percentFor($service, $countryCode) ?? 0.0;
    }
}
