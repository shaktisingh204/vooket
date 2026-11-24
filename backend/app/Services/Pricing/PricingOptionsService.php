<?php

namespace App\Services\Pricing;

use App\Models\AppSetting;

/**
 * Admin-chosen pricing options (Settings > Pricing options).
 *
 * Each option is one `app_settings` row in group `pricing_options`. The
 * defaults are the behaviour the platform had before the option existed, so
 * nothing changes until an admin flips one:
 *
 *  - Delivery GST on the weather surcharge: OFF. When ON, the weather
 *    surcharge joins the base delivery fee and the extra distance charge in
 *    the delivery GST base (cart quote, order and printed bill alike).
 *  - Gold discount order: BEFORE the coupon, on the full item total. When
 *    set to AFTER, the Gold % is taken on the item total left after the
 *    coupon.
 */
class PricingOptionsService
{
    public const GROUP = 'pricing_options';

    public const WEATHER_GST_KEY = 'delivery_gst_on_weather_surcharge';

    public const GOLD_ORDER_KEY = 'gold_discount_applies';

    public const GOLD_BEFORE_COUPON = 'before_coupon';

    public const GOLD_AFTER_COUPON = 'after_coupon';

    /** @var list<string> */
    public const GOLD_ORDER_OPTIONS = [self::GOLD_BEFORE_COUPON, self::GOLD_AFTER_COUPON];

    /**
     * Whether delivery GST is also charged on the weather surcharge.
     */
    public function weatherSurchargeHasDeliveryGst(): bool
    {
        $value = $this->value(self::WEATHER_GST_KEY);

        return $value !== null && filter_var($value, FILTER_VALIDATE_BOOL);
    }

    /**
     * Where the Gold % is taken: `before_coupon` (full item total) or
     * `after_coupon` (item total left after the coupon).
     */
    public function goldDiscountApplies(): string
    {
        $value = $this->value(self::GOLD_ORDER_KEY);

        return $value === self::GOLD_AFTER_COUPON ? self::GOLD_AFTER_COUPON : self::GOLD_BEFORE_COUPON;
    }

    /**
     * Delivery GST for a bill. The base is always the delivery charges (base
     * fee + extra distance charge); the weather surcharge joins it only when
     * the admin option is on. `on_delivery_charges` is the part Gold free
     * delivery may waive; the weather part is never waived. Whole rupees,
     * like every customer bill line.
     *
     * @return array{amount: float, on_delivery_charges: float, on_weather_surcharge: float, weather_surcharge_included: bool}
     */
    public function deliveryGst(float $deliveryCharges, float $weatherSurcharge, float $gstPercent): array
    {
        $included = $weatherSurcharge > 0 && $this->weatherSurchargeHasDeliveryGst();

        $onDeliveryCharges = PlatformMarkupService::roundCustomerAmount($deliveryCharges * $gstPercent / 100);
        $amount = $included
            ? PlatformMarkupService::roundCustomerAmount(($deliveryCharges + $weatherSurcharge) * $gstPercent / 100)
            : $onDeliveryCharges;

        return [
            'amount' => $amount,
            'on_delivery_charges' => $onDeliveryCharges,
            'on_weather_surcharge' => round(max(0.0, $amount - $onDeliveryCharges), 2),
            'weather_surcharge_included' => $included,
        ];
    }

    private function value(string $key): ?string
    {
        $value = AppSetting::query()->where('key', $key)->value('value');

        return $value === null ? null : (string) $value;
    }
}
