<?php

namespace App\Services\Geography;

use App\Models\District;
use App\Models\Zone;

/**
 * Validation for a State -> District -> Zone pick submitted by an admin or a
 * vendor form. Each level is optional on its own, but the levels that are sent
 * must agree with each other (the zone must sit in the district, and the
 * district in the state).
 */
class GeographySelection
{
    /**
     * @return array<string, string>
     */
    public static function rules(bool $zoneRequired = false): array
    {
        return [
            'state_id' => 'sometimes|nullable|integer|exists:states,id',
            'district_id' => 'sometimes|nullable|integer|exists:districts,id',
            'zone_id' => ($zoneRequired ? 'required' : 'sometimes|nullable').'|integer|exists:zones,id',
        ];
    }

    /**
     * Field errors when the submitted levels contradict each other, or null.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, list<string>>|null
     */
    public static function mismatchErrors(array $data): ?array
    {
        $stateId = isset($data['state_id']) ? (int) $data['state_id'] : null;
        $districtId = isset($data['district_id']) ? (int) $data['district_id'] : null;
        $zoneId = isset($data['zone_id']) ? (int) $data['zone_id'] : null;

        if ($districtId && $stateId) {
            $districtState = District::query()->whereKey($districtId)->value('state_id');

            if ($districtState !== null && (int) $districtState !== $stateId) {
                return ['district_id' => ['The selected district is not in the selected state.']];
            }
        }

        if ($zoneId) {
            $zone = Zone::query()->find($zoneId, ['id', 'state_id', 'district_id']);

            if ($zone && $districtId && $zone->district_id && (int) $zone->district_id !== $districtId) {
                return ['zone_id' => ['The selected zone is not in the selected district.']];
            }

            if ($zone && $stateId && $zone->state_id && (int) $zone->state_id !== $stateId) {
                return ['zone_id' => ['The selected zone is not in the selected state.']];
            }
        }

        return null;
    }

    /**
     * Field errors when a vendor picks a zone it cannot trade in: the zone
     * must be active and offer the vendor's service (food for a restaurant,
     * grocery for a store). Null when the pick is fine or no zone was sent.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, list<string>>|null
     */
    public static function vendorZoneErrors(array $data, ?string $vendorType): ?array
    {
        $zoneId = isset($data['zone_id']) ? (int) $data['zone_id'] : null;
        if (! $zoneId) {
            return null;
        }

        $zone = Zone::query()->find($zoneId, ['id', 'is_active', 'food_enabled', 'grocery_enabled']);
        if (! $zone || ! $zone->is_active) {
            return ['zone_id' => ['The selected zone is not active.']];
        }

        $serviceEnabled = $vendorType === 'grocery' ? $zone->grocery_enabled : $zone->food_enabled;
        if (! $serviceEnabled) {
            return ['zone_id' => ['The selected zone does not offer '.($vendorType === 'grocery' ? 'grocery' : 'food').' delivery.']];
        }

        return null;
    }

    /**
     * Only the geography keys that were submitted.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, int|null>
     */
    public static function only(array $data): array
    {
        return array_intersect_key($data, array_flip(['state_id', 'district_id', 'zone_id']));
    }
}
