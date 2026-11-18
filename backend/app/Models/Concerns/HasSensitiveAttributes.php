<?php

namespace App\Models\Concerns;

/**
 * KYC, bank and document attributes that must never leave the API unless a
 * caller has a legitimate need for them (the owning partner/vendor or an
 * admin reviewing the account).
 *
 * The using model lists the attributes in `SENSITIVE_ATTRIBUTES` and puts the
 * same list in `$hidden`, so every default serialization (relations included,
 * e.g. `ride.driver` or `order.deliveryPartner`) drops them. Owner and admin
 * endpoints opt back in explicitly with `revealSensitive()`.
 */
trait HasSensitiveAttributes
{
    /**
     * Make the sensitive attributes visible on this instance only.
     */
    public function revealSensitive(): static
    {
        return $this->makeVisible(static::SENSITIVE_ATTRIBUTES);
    }
}
