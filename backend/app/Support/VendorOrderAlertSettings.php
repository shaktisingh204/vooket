<?php

namespace App\Support;

use App\Models\AppSetting;

/**
 * How long the vendor panel and the vendor app ring for a new order that is
 * still waiting to be accepted, rejected or acknowledged.
 *
 * The admin setting `vendor_new_order_ring_minutes` (Settings > vendor) wins;
 * without it the `orders.new_order_ring_minutes` config default (5) applies.
 * The value is always clamped to a sane range so a typo can never make a
 * store ring for hours or not at all.
 */
final class VendorOrderAlertSettings
{
    public const RING_MINUTES_KEY = 'vendor_new_order_ring_minutes';

    public const MIN_RING_MINUTES = 1;

    public const MAX_RING_MINUTES = 30;

    public static function ringMinutes(): int
    {
        $configured = AppSetting::where('key', self::RING_MINUTES_KEY)->value('value');

        $minutes = is_numeric($configured)
            ? (int) $configured
            : (int) config('orders.new_order_ring_minutes', 5);

        return max(self::MIN_RING_MINUTES, min(self::MAX_RING_MINUTES, $minutes));
    }
}
