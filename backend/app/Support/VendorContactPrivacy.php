<?php

namespace App\Support;

/**
 * Customers never get a restaurant / store / vendor phone number.
 *
 * Every customer-facing API payload (outlet listings and details, search, AI
 * recommendations, order detail, invoices, reviews...) shows a masked number
 * such as "+9180xxxxxx78" instead, so a customer cannot call an outlet
 * directly. Admin, vendor and fleet (delivery partner / driver) API surfaces
 * keep the full number: they need it to operate the order.
 *
 * Masking is applied at serialization time only (see
 * App\Models\Concerns\MasksPhoneForCustomers), so `$outlet->phone` inside the
 * application, queued jobs and console commands is always the real number.
 */
final class VendorContactPrivacy
{
    /**
     * API surfaces that keep the full outlet number. Each one is guarded by
     * its own role middleware (admin, vendor, delivery partner, driver), or
     * belongs to the vendor / partner account flows.
     *
     * @var list<string>
     */
    public const FULL_NUMBER_SURFACES = [
        'api/v1/admin',
        'api/v1/admin/*',
        'api/v1/vendor',
        'api/v1/vendor/*',
        'api/v1/partner',
        'api/v1/partner/*',
        'api/v1/delivery-partner',
        'api/v1/delivery-partner/*',
        'api/v1/driver',
        'api/v1/driver/*',
        'api/v1/auth/vendor/*',
        'api/v1/auth/partner/*',
        'api/v1/webhooks/*',
    ];

    /** Leading and trailing digits left visible in a masked number. */
    private const VISIBLE_DIGITS = 2;

    /**
     * Whether outlet numbers must be masked in the response being built: any
     * API request outside the admin / vendor / fleet surfaces. Console
     * commands and queued jobs (no API request) are never masked.
     */
    public static function appliesToCurrentRequest(): bool
    {
        if (! app()->bound('request')) {
            return false;
        }

        $request = app('request');

        if (! $request->is('api/*')) {
            return false;
        }

        return ! $request->is(...self::FULL_NUMBER_SURFACES);
    }

    /**
     * "+918012345678" / "8012345678" / "08012345678" -> "+9180xxxxxx78":
     * the country code, the first two and the last two digits of the national
     * number stay visible; every other digit becomes "x". A number too short
     * to keep any digit private is masked completely.
     */
    public static function mask(?string $phone, ?string $countryCode = null): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return $phone;
        }

        $countryCode = PhoneNumber::normaliseCountryCode($countryCode);
        $national = PhoneNumber::national($phone, $countryCode);

        $length = strlen($national);

        if ($length === 0) {
            return null;
        }

        if ($length <= self::VISIBLE_DIGITS * 2) {
            return $countryCode.str_repeat('x', $length);
        }

        return $countryCode
            .substr($national, 0, self::VISIBLE_DIGITS)
            .str_repeat('x', $length - self::VISIBLE_DIGITS * 2)
            .substr($national, -self::VISIBLE_DIGITS);
    }
}
