<?php

namespace App\Services;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\User;
use App\Models\VehicleDocument;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The "personal details" card the admin panel shows for a ride driver
 * (rider) or a delivery partner: name, mobile, display id, profile photo,
 * address, email and rating.
 *
 * The password is never part of it: only whether the account has one, so
 * the admin knows if "send reset link" / "set temporary password" applies.
 */
class PartnerPersonalDetailsService
{
    public const DRIVER_ID_PREFIX = 'RIDER-';

    public const DELIVERY_PARTNER_ID_PREFIX = 'DP-';

    /**
     * @return array{
     *     partner_code: string,
     *     name: ?string,
     *     mobile: ?string,
     *     email: ?string,
     *     profile_photo_url: ?string,
     *     address: ?string,
     *     city: ?string,
     *     state: ?string,
     *     pincode: ?string,
     *     full_address: ?string,
     *     rating: float,
     *     rating_count: int,
     *     has_password: bool,
     * }
     */
    public function forPartner(Driver|DeliveryPartner $partner): array
    {
        $user = $partner->relationLoaded('user') ? $partner->user : $partner->user()->first();
        $attributes = $partner->getAttributes();

        $addressParts = array_values(array_filter(
            [$attributes['address'] ?? null, $attributes['city'] ?? null, $attributes['state'] ?? null, $attributes['pincode'] ?? null],
            fn ($part) => filled($part),
        ));

        return [
            'partner_code' => self::code($partner),
            'name' => $user?->name,
            'mobile' => $this->mobile($user),
            'email' => $user?->email,
            'profile_photo_url' => $this->photoUrl($partner, $user),
            'address' => $attributes['address'] ?? null,
            'city' => $attributes['city'] ?? null,
            'state' => $attributes['state'] ?? null,
            'pincode' => $attributes['pincode'] ?? null,
            'full_address' => $addressParts === [] ? null : implode(', ', $addressParts),
            'rating' => round((float) ($attributes['rating'] ?? 0), 2),
            'rating_count' => (int) ($attributes['rating_count'] ?? 0),
            'has_password' => (bool) $user?->usesPasswordAuth(),
        ];
    }

    /**
     * Human-facing id shown on the admin panel, e.g. RIDER-000042 / DP-000042.
     */
    public static function code(Driver|DeliveryPartner $partner): string
    {
        $prefix = $partner instanceof Driver ? self::DRIVER_ID_PREFIX : self::DELIVERY_PARTNER_ID_PREFIX;

        return $prefix.str_pad((string) $partner->id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Numeric id behind a typed display code ("RIDER-000042", "rider-42",
     * "42"), or null when the search term is not an id.
     */
    public static function idFromSearch(string $search, string $prefix): ?int
    {
        $pattern = '/^(?:'.preg_quote(rtrim($prefix, '-'), '/').'-?)?0*(\d{1,10})$/i';

        return preg_match($pattern, trim($search), $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * Account avatar first, then the partner's public profile_photo KYC
     * upload. Private KYC files never produce a URL.
     */
    public function photoUrl(Driver|DeliveryPartner $partner, ?User $user = null): ?string
    {
        $avatar = $user?->avatar;

        if (filled($avatar)) {
            return Str::startsWith($avatar, ['http://', 'https://'])
                ? $avatar
                : Storage::disk(KycDocumentService::PUBLIC_DISK)->url($avatar);
        }

        $kycDocuments = app(KycDocumentService::class);

        if ($partner instanceof Driver) {
            // Lists eager-load the photos (see profilePhotoRelation()) to avoid a
            // query per row. A relation loaded elsewhere without file_path (the
            // driver's own profile endpoint) falls back to a query.
            $loaded = $partner->relationLoaded('vehicleDocuments')
                && $partner->vehicleDocuments->every(fn (VehicleDocument $document) => array_key_exists('file_path', $document->getAttributes()));

            $photo = $loaded
                ? $partner->vehicleDocuments->where('type', 'profile_photo')->where('status', '!=', 'rejected')->sortByDesc('id')->first()
                : self::profilePhotoQuery(VehicleDocument::where('driver_id', $partner->id))->first();

            return $photo ? $kycDocuments->publicUrl(['type' => $photo->type, 'file_path' => $photo->file_path]) : null;
        }

        foreach (array_reverse(array_values((array) ($partner->getAttributeValue('documents') ?? []))) as $document) {
            if (is_array($document) && ($document['status'] ?? null) !== 'rejected' && ($url = $kycDocuments->publicUrl($document)) !== null) {
                return $url;
            }
        }

        return null;
    }

    /**
     * Eager-load constraint for a driver list: only the usable profile photos.
     *
     * @return array<string, \Closure>
     */
    public static function profilePhotoRelation(): array
    {
        return ['vehicleDocuments' => fn ($query) => self::profilePhotoQuery($query)];
    }

    /**
     * @template TQuery of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Relations\Relation
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private static function profilePhotoQuery($query)
    {
        return $query->where('type', 'profile_photo')
            ->where('status', '!=', 'rejected')
            ->latest('id')
            ->select(['id', 'driver_id', 'type', 'file_path', 'status']);
    }

    private function mobile(?User $user): ?string
    {
        if (! $user || blank($user->phone)) {
            return null;
        }

        return trim(($user->country_code ?: '').' '.$user->phone);
    }
}
