<?php

namespace App\Support;

/**
 * One definition of a usable Indian bank account for manual payouts.
 *
 * Used when bank details are saved and again when a payout is requested, so
 * a payout is never queued against a half-typed account or a malformed IFSC
 * that the finance team would only discover when the transfer bounces.
 */
class BankDetails
{
    /** RBI IFSC shape: 4 bank letters, a literal 0, then 6 branch characters. */
    public const IFSC_PATTERN = '/^[A-Z]{4}0[A-Z0-9]{6}$/';

    /** Indian bank account numbers are 9 to 18 digits. */
    public const ACCOUNT_NUMBER_PATTERN = '/^[0-9]{9,18}$/';

    /**
     * UTR / bank reference: NEFT (16), IMPS (12) and RTGS (22) references are
     * all alphanumeric. A little slack either side covers bank-specific forms.
     */
    public const UTR_PATTERN = '/^[A-Z0-9]{10,30}$/';

    /**
     * Validation rules for saving payout bank details.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'bank_account_name' => ['required', 'string', 'min:2', 'max:255'],
            'bank_account_number' => ['required', 'string', 'regex:'.self::ACCOUNT_NUMBER_PATTERN],
            'bank_ifsc' => ['required', 'string', 'regex:'.self::IFSC_PATTERN],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'bank_account_number.regex' => 'Enter a valid bank account number (9 to 18 digits).',
            'bank_ifsc.regex' => 'Enter a valid 11-character IFSC (e.g. HDFC0001234).',
        ];
    }

    /**
     * Canonical form of submitted details: spaces removed from the account
     * number and the IFSC upper-cased, so "hdfc 0001234" and "HDFC0001234"
     * are treated the same. Only keys that were submitted are returned.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        $normalized = [];

        if (array_key_exists('bank_account_number', $input) && is_string($input['bank_account_number'])) {
            $normalized['bank_account_number'] = preg_replace('/[\s-]+/', '', $input['bank_account_number']);
        }

        if (array_key_exists('bank_ifsc', $input) && is_string($input['bank_ifsc'])) {
            $normalized['bank_ifsc'] = strtoupper(preg_replace('/\s+/', '', $input['bank_ifsc']));
        }

        if (array_key_exists('bank_account_name', $input) && is_string($input['bank_account_name'])) {
            $normalized['bank_account_name'] = trim($input['bank_account_name']);
        }

        return $normalized;
    }

    /**
     * Why the stored details on a vendor, driver or partner cannot receive a
     * payout, or null when they can.
     */
    public static function problem(?string $accountNumber, ?string $ifsc): ?string
    {
        $accountNumber = $accountNumber === null ? '' : preg_replace('/[\s-]+/', '', $accountNumber);
        $ifsc = $ifsc === null ? '' : strtoupper(preg_replace('/\s+/', '', $ifsc));

        if ($accountNumber === '' || $ifsc === '') {
            return 'Add bank details before requesting a withdrawal';
        }

        if (! preg_match(self::ACCOUNT_NUMBER_PATTERN, $accountNumber)) {
            return 'Your saved bank account number is not valid. Update your bank details before requesting a withdrawal.';
        }

        if (! preg_match(self::IFSC_PATTERN, $ifsc)) {
            return 'Your saved IFSC is not valid. Update your bank details before requesting a withdrawal.';
        }

        return null;
    }

    /**
     * Canonical UTR: upper-cased with spaces and dashes removed.
     */
    public static function normalizeUtr(?string $utr): ?string
    {
        if ($utr === null) {
            return null;
        }

        $clean = strtoupper(preg_replace('/[\s-]+/', '', $utr));

        return $clean === '' ? null : $clean;
    }
}
