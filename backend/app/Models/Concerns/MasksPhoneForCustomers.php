<?php

namespace App\Models\Concerns;

use App\Support\VendorContactPrivacy;

/**
 * Restaurant, store and vendor rows serialize a masked `phone`
 * ("+9180xxxxxx78") in customer-facing API responses, relations included
 * (e.g. `order.restaurant`, `store.vendor`). Admin, vendor and fleet API
 * surfaces keep the full number; see App\Support\VendorContactPrivacy.
 *
 * Only serialization changes: reading `$model->phone` in application code is
 * never masked.
 */
trait MasksPhoneForCustomers
{
    /**
     * @return array<string, mixed>
     */
    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();

        if (array_key_exists('phone', $attributes) && VendorContactPrivacy::appliesToCurrentRequest()) {
            $attributes['phone'] = VendorContactPrivacy::mask(
                is_string($attributes['phone']) ? $attributes['phone'] : null
            );
        }

        return $attributes;
    }
}
