<?php

namespace App\Support;

use Closure;

/**
 * Phone number canonicalisation.
 *
 * Accounts store the canonical national number in `users.phone` (digits only,
 * no trunk "0", no country prefix) together with `users.country_code`, so one
 * handset maps to exactly one value under the unique index. The outbound SMS
 * address is always built from that canonical number and an allow-listed
 * country code, so a caller can never redirect an OTP to another country.
 */
final class PhoneNumber
{
    /**
     * Normalise a dialling code to "+<digits>", falling back to the default.
     */
    public static function normaliseCountryCode(?string $countryCode = null): string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $countryCode);

        if ($digits === '') {
            $digits = (string) preg_replace('/\D+/', '', (string) config('auth.otp.default_country_code', '+91'));
        }

        return '+'.($digits !== '' ? $digits : '91');
    }

    /**
     * Country codes the platform accepts for phone sign-in / verification.
     *
     * @return list<string>
     */
    public static function allowedCountryCodes(): array
    {
        $configured = config('auth.otp.allowed_country_codes');

        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }

        if (! is_array($configured) || $configured === []) {
            $configured = [config('auth.otp.default_country_code', '+91')];
        }

        return array_values(array_unique(array_map(
            fn ($code) => self::normaliseCountryCode((string) $code),
            array_filter($configured, fn ($code) => trim((string) $code) !== ''),
        )));
    }

    public static function isAllowedCountryCode(?string $countryCode): bool
    {
        return in_array(self::normaliseCountryCode($countryCode), self::allowedCountryCodes(), true);
    }

    /**
     * Validation rules for an optional `country_code` input.
     *
     * @return array<int, mixed>
     */
    public static function countryCodeRules(): array
    {
        return [
            'sometimes',
            'nullable',
            'string',
            'max:5',
            function (string $attribute, mixed $value, Closure $fail) {
                if ($value !== null && $value !== '' && ! self::isAllowedCountryCode((string) $value)) {
                    $fail('This country code is not supported.');
                }
            },
        ];
    }

    /**
     * Canonical national number: digits only, without "00"/trunk zeros and
     * without a leading country prefix (919876543210 -> 9876543210).
     */
    public static function national(?string $phone, ?string $countryCode = null): string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $phone);
        $cc = substr(self::normaliseCountryCode($countryCode), 1);

        // "00<cc>..." international prefix and national trunk zeros.
        $digits = ltrim($digits, '0');

        // A number that already carries the country code (e.g. 919876543210).
        if (strlen($digits) > 10 && str_starts_with($digits, $cc)) {
            $digits = substr($digits, strlen($cc));
        }

        return $digits;
    }

    public static function toE164(string $phone, ?string $countryCode = null): string
    {
        $raw = trim($phone);

        if (str_starts_with($raw, '+')) {
            $digits = (string) preg_replace('/\D+/', '', $raw);

            return $digits === '' ? '' : '+'.$digits;
        }

        $national = self::national($raw, $countryCode);

        return $national === '' ? '' : self::normaliseCountryCode($countryCode).$national;
    }

    /**
     * E.164 without the leading "+", as MSG91 expects for `mobile(s)`.
     */
    public static function toProviderDigits(string $phone, ?string $countryCode = null): string
    {
        return ltrim(self::toE164($phone, $countryCode), '+');
    }
}
