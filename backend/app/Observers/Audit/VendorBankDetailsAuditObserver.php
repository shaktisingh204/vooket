<?php

namespace App\Observers\Audit;

use App\Models\Vendor;
use App\Services\AuditService;

/**
 * Records every change to a vendor's payout bank details with who made it
 * and the before/after values, whichever screen or code path saved them
 * (vendor app profile, bank details form, admin edit, impersonation).
 *
 * The account number and IFSC are encrypted at rest, so the trail stores
 * them masked: enough to see that the account was swapped, never enough to
 * reuse it.
 */
class VendorBankDetailsAuditObserver
{
    /**
     * @var list<string>
     */
    public const FIELDS = ['bank_account_name', 'bank_account_number', 'bank_ifsc', 'bank_name'];

    public function __construct(private AuditService $audit) {}

    public function updated(Vendor $vendor): void
    {
        $changed = array_values(array_filter(self::FIELDS, fn (string $field) => $vendor->wasChanged($field)));

        if ($changed === []) {
            return;
        }

        $old = [];
        $new = [];

        foreach ($changed as $field) {
            $old[$field] = self::mask($field, $vendor->getOriginal($field));
            $new[$field] = self::mask($field, $vendor->getAttribute($field));
        }

        $this->audit->log(
            action: 'vendor.bank_details.updated',
            entityType: Vendor::class,
            entityId: $vendor->getKey(),
            oldValues: $old,
            newValues: $new,
            description: "Vendor [{$vendor->business_name}] payout bank details changed",
            level: 'warning',
            meta: ['fields' => $changed],
        );
    }

    /**
     * Account number: last four digits only. IFSC: the bank code (first four
     * characters) only. Names are kept as entered.
     */
    public static function mask(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;

        return match ($field) {
            'bank_account_number' => str_repeat('•', max(0, mb_strlen($value) - 4)).mb_substr($value, -4),
            'bank_ifsc' => mb_substr($value, 0, 4).str_repeat('•', max(0, mb_strlen($value) - 4)),
            default => $value,
        };
    }
}
