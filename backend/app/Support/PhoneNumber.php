<?php

namespace App\Support;

/**
 * Normalises phone numbers to E.164 (e.g. +919876543210) for SMS providers.
 *
 * Accounts keep storing the national number in `users.phone`; only the
 * outbound SMS address is normalised so the country code is never dropped.
 */
final class PhoneNumber
{
    public static function toE164(string $phone, ?string $countryCode = null): string
    {
        $raw = trim($phone);
        $digits = (string) preg_replace('/\D+/', '', $raw);

        $cc = (string) preg_replace('/\D+/', '', (string) ($countryCode ?: config('auth.otp.default_country_code', '+91')));
        if ($cc === '') {
            $cc = '91';
        }

        if ($digits === '') {
            return '';
        }

        // Already international: "+<cc><number>" or "00<cc><number>".
        if (str_starts_with($raw, '+')) {
            return '+'.$digits;
        }
        if (str_starts_with($digits, '00')) {
            return '+'.substr($digits, 2);
        }

        // Strip a national trunk prefix (e.g. 09876543210).
        $national = ltrim($digits, '0');

        // A national number that already carries the country code (e.g. 919876543210).
        if (strlen($national) > 10 && str_starts_with($national, $cc)) {
            return '+'.$national;
        }

        return '+'.$cc.$national;
    }

    /**
     * E.164 without the leading "+", as MSG91 expects for `mobile(s)`.
     */
    public static function toProviderDigits(string $phone, ?string $countryCode = null): string
    {
        return ltrim(self::toE164($phone, $countryCode), '+');
    }
}
