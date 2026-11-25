<?php

namespace App\Http\Controllers\API\Vendor;

use App\Http\Controllers\API\BaseController;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\Vendor;
use App\Models\VendorChangeRequest;
use App\Services\Geography\GeographySelection;
use App\Services\Maps\ZoneClosureService;
use App\Services\Maps\ZoneService;
use App\Services\RestaurantOperatingHoursService;
use App\Services\VendorChangeRequestService;
use App\Services\WeeklyOperatingHours;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class VendorController extends BaseController
{
    public function __construct(
        protected ZoneService $zoneService,
        protected VendorChangeRequestService $changeRequests,
    ) {}

    /**
     * The admin pause affecting this vendor's own zone and vertical, if any,
     * for the "Temporarily closed by Vooket" banner. `closure` is null while
     * the vendor's service is open.
     */
    public function zoneClosure(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $closures = app(ZoneClosureService::class);
        $closure = $closures->activeClosureForVendor($vendor);

        return $this->success([
            'closure' => $closure !== null ? $closures->payload($closure) : null,
        ]);
    }

    /**
     * Whether profile changes to hours and geography need an admin review:
     * every vendor that is or was live (approved, suspended, or approved at
     * some point). Only an onboarding application (pending, or rejected
     * before ever going live) still writes them directly, since the admin
     * reviews the whole application anyway.
     */
    private function changesNeedReview(Vendor $vendor): bool
    {
        return in_array($vendor->status, ['approved', 'suspended'], true)
            || $vendor->approved_at !== null;
    }

    public function me(Request $request)
    {
        // loadMissing keeps the store bound by ResolveVendorContext for dark
        // store staff (they have no vendor row of their own).
        $user = $request->user()->load('roles')->loadMissing('vendor');

        $vendor = $user->vendor;
        $isOwner = $vendor && (int) $vendor->user_id === (int) $user->id;
        if ($vendor && $isOwner) {
            // The vendor's own panel shows and edits its tax, bank and KYC details.
            $vendor->revealSensitive();
            $this->withChangeRequests($vendor);
            $user->setAttribute('vendor', $vendor);
            $user->vendor->setAttribute('wallet', $user->wallet);
        }
        $isStaff = $vendor !== null && ! $isOwner;
        $user->setAttribute('is_vendor_staff', $isStaff);
        $user->setAttribute('is_dark_store_staff', $isStaff && (bool) $vendor->is_dark_store);

        // The outlet the panel operates and its open state, for owners and staff alike.
        $store = $vendor ? $this->outletSummary($vendor) : null;
        $isOpen = $store['is_open'] ?? false;
        if ($vendor) {
            $vendor->setAttribute('is_open', $isOpen);
            $vendor->setAttribute('store', $store);
        }
        $user->setAttribute('store', $store);
        $user->setAttribute('is_open', $isOpen);

        return $this->success($user);
    }

    /**
     * @return array{id: int, type: string, name: string|null, is_open: bool, is_dark_store: bool, opens_at: mixed, closes_at: mixed}|null
     */
    private function outletSummary(Vendor $vendor): ?array
    {
        $outlets = [...$vendor->stores()->get()->all(), ...$vendor->restaurants()->get()->all()];
        $outlet = $outlets[0] ?? null;

        if (! $outlet) {
            return null;
        }

        return [
            'id' => (int) $outlet->id,
            'type' => $outlet instanceof Store ? 'store' : 'restaurant',
            'name' => $outlet->name,
            'is_open' => collect($outlets)->contains(fn ($o) => (bool) $o->is_open),
            'is_dark_store' => (bool) ($outlet->is_dark_store ?? $vendor->is_dark_store),
            'opens_at' => $outlet->opens_at,
            'closes_at' => $outlet->closes_at,
        ];
    }

    public function updateProfile(Request $request)
    {
        $vendor = $request->user()->vendor;

        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $validator = Validator::make($request->all(), array_merge([
            'business_name' => 'sometimes|string|max:255',
            'owner_name' => 'sometimes|string|max:255',
            // Business contact details shown to admins/customers (the login
            // email/phone on the user account is not changed here).
            'email' => 'sometimes|email|max:255',
            'phone' => 'sometimes|digits_between:7,15',
            'address' => 'sometimes|string|max:500',
            'latitude' => 'sometimes|nullable|numeric|between:-90,90',
            'longitude' => 'sometimes|nullable|numeric|between:-180,180',
            'gst_number' => 'sometimes|string|max:50',
            'pan_number' => 'sometimes|string|max:50',
            'fssai_number' => 'sometimes|string|max:50',
            'bank_account_name' => 'sometimes|string|max:255',
            'bank_account_number' => 'sometimes|string|max:50',
            'bank_ifsc' => 'sometimes|string|max:20',
            'bank_name' => 'sometimes|string|max:120',
            'logo' => 'sometimes|nullable|string|max:500',
            'cover_image' => 'sometimes|nullable|string|max:500',
        ], GeographySelection::rules(), RestaurantOperatingHoursService::rules(false)));

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();

        // A changed FSSAI number must be a real 14-digit licence: it is
        // printed on the customer restaurant page. An unchanged legacy value
        // is still accepted so the rest of the profile can be saved.
        if (array_key_exists('fssai_number', $data)) {
            $fssai = trim((string) $data['fssai_number']);
            if ($fssai !== trim((string) $vendor->fssai_number)) {
                $licence = Restaurant::normaliseFssai($fssai);
                if ($licence === null) {
                    return $this->error('Validation failed', ['fssai_number' => ['The FSSAI licence number must be exactly 14 digits.']], 422);
                }
                $data['fssai_number'] = $licence;
            }
        }

        $reviewed = $this->changesNeedReview($vendor);

        if ($reviewed) {
            // An approved store's zone decides where customers see it and
            // which zone pause applies, so a live (or suspended, previously
            // live) vendor cannot re-pick its State / District / Zone here;
            // an admin moves it (Stores section). The map pin still
            // re-resolves the zone as before.
            $data = array_diff_key($data, array_flip(['state_id', 'district_id', 'zone_id']));
        } else {
            if ($mismatch = GeographySelection::mismatchErrors($data)) {
                return $this->error('Validation failed', $mismatch, 422);
            }

            if ($zoneError = GeographySelection::vendorZoneErrors($data, $vendor->vendor_type)) {
                return $this->error('Validation failed', $zoneError, 422);
            }
        }

        // Restaurant schedule fields live on the outlet, not the vendor row.
        $schedule = array_intersect_key($data, array_flip(RestaurantOperatingHoursService::fieldKeys()));
        $data = array_diff_key($data, $schedule);

        // Payout bank fields: the first account is saved, a change waits for an admin.
        $bank = array_intersect_key($data, array_flip(VendorChangeRequestService::BANK_FIELDS));
        $data = array_diff_key($data, $bank);
        $pendingApproval = [];

        if ($schedule !== [] && $vendor->vendor_type === 'restaurant') {
            if ($error = $this->scheduleConflictError($vendor, $schedule)) {
                return $error;
            }

            $outlet = $vendor->ensureOutlet();
            $window = array_intersect_key($schedule, array_flip(['opens_at', 'closes_at']));

            if ($outlet && ($prep = array_diff_key($schedule, $window)) !== []) {
                $outlet->update($prep);
            }

            if ($outlet && $window !== []) {
                if ($reviewed) {
                    // Customers already see (or saw, before a suspension)
                    // this restaurant: a new opening window becomes a change
                    // request like PUT /vendor/hours, so it cannot take
                    // effect on reinstatement without an admin review.
                    $hours = $this->windowHours($outlet, $window);
                    if ($hours !== null && $this->changeRequests->requestHours($vendor, $hours, $request->user())) {
                        $pendingApproval[] = 'opening hours';
                    }
                } else {
                    // Still in onboarding: nothing is customer-facing yet, and
                    // the admin reviews the whole application anyway. A saved
                    // weekly schedule follows a changed single window.
                    $outlet->update(WeeklyOperatingHours::legacyWindowUpdate($outlet, $window));
                }
            }
        }

        if ($bank !== [] && $this->changeRequests->bankDiffers($vendor, $bank)) {
            $result = $this->changeRequests->requestBankDetails($vendor, $bank, $request->user());
            if ($result['status'] === VendorChangeRequestService::BANK_PENDING) {
                $pendingApproval[] = 'bank account';
            }
        }

        foreach (['logo', 'cover_image'] as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $old = $vendor->{$field};
            if (empty($data[$field]) || $data[$field] !== $old) {
                $this->deleteStoredImage($old);
            }
        }

        $brandingBefore = [];
        foreach (['business_name', 'logo', 'cover_image'] as $field) {
            if (array_key_exists($field, $data)) {
                $brandingBefore[$field] = $vendor->getRawOriginal($field);
            }
        }

        $vendor->update($data);

        // Customers read the restaurant/store row, so the new name, logo and
        // cover have to land there too.
        $vendor->syncOutletBranding($brandingBefore);

        if (array_key_exists('phone', $data)) {
            $vendor->restaurants()->update(['phone' => $data['phone']]);
            $vendor->stores()->update(['phone' => $data['phone']]);
        }

        // The outlet address is what customers see on the store page; keep it
        // in step with the address saved from the vendor app's map picker.
        if (array_key_exists('address', $data)) {
            $outletAddress = mb_substr((string) $data['address'], 0, 255);
            $vendor->restaurants()->update(['address' => $outletAddress]);
            $vendor->stores()->update(['address' => $outletAddress]);
        }

        $this->syncOutletLocation($vendor, $data);

        $message = $pendingApproval === []
            ? 'Profile updated'
            : 'Profile updated. The new '.implode(' and ', $pendingApproval).' will apply after admin approval.';

        return $this->success($this->withChangeRequests($vendor->fresh()->revealSensitive()), $message);
    }

    /**
     * The full weekly schedule a single opens_at / closes_at edit leads to,
     * or null when it changes nothing.
     *
     * @param  array<string, mixed>  $window
     * @return list<array<string, mixed>>|null
     */
    private function windowHours(Restaurant $outlet, array $window): ?array
    {
        if (WeeklyOperatingHours::extract($outlet->opening_hours) !== null) {
            return WeeklyOperatingHours::legacyWindowUpdate($outlet, $window)['opening_hours'] ?? null;
        }

        $open = RestaurantOperatingHoursService::normalize($window['opens_at'] ?? $outlet->opens_at);
        $close = RestaurantOperatingHoursService::normalize($window['closes_at'] ?? $outlet->closes_at);
        $hours = WeeklyOperatingHours::uniform(
            $open ?? RestaurantOperatingHoursService::DEFAULT_OPENS_AT,
            $close ?? RestaurantOperatingHoursService::DEFAULT_CLOSES_AT,
        );

        return $hours === WeeklyOperatingHours::forOutlet($outlet) ? null : $hours;
    }

    /**
     * Adds the payout bank and opening-hours changes waiting for an admin to
     * the vendor's own profile payload. Payouts always use the approved
     * account shown in the bank_* fields.
     */
    private function withChangeRequests(Vendor $vendor): Vendor
    {
        $bank = $this->changeRequests->vendorSummary($vendor, VendorChangeRequest::TYPE_BANK_DETAILS);
        $hours = $this->changeRequests->vendorSummary($vendor, VendorChangeRequest::TYPE_OPENING_HOURS);

        $vendor->setAttribute('pending_bank_change', $bank['pending']);
        $vendor->setAttribute('last_rejected_bank_change', $bank['last_rejected']);
        $vendor->setAttribute('pending_hours_change', $hours['pending']);

        return $vendor;
    }

    /**
     * Payout bank details (vendor app "Bank details" form). Stricter than the
     * free-form profile update: every field is required together, the
     * account number must be re-entered, and the IFSC must be a real Indian
     * IFSC shape, so a payout is never queued against a half-typed account.
     */
    public function updateBankDetails(Request $request)
    {
        $vendor = $request->user()->vendor;

        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $request->merge([
            'bank_ifsc' => strtoupper(trim((string) $request->input('bank_ifsc', ''))),
            'bank_account_number' => preg_replace('/\s+/', '', (string) $request->input('bank_account_number', '')),
            'bank_account_number_confirmation' => preg_replace('/\s+/', '', (string) $request->input('bank_account_number_confirmation', '')),
        ]);

        $validator = Validator::make($request->all(), [
            'bank_account_name' => 'required|string|min:2|max:255',
            'bank_account_number' => 'required|digits_between:9,18|confirmed',
            'bank_ifsc' => ['required', 'string', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
            'bank_name' => 'required|string|max:120',
        ], [
            'bank_ifsc.regex' => 'Enter a valid 11-character IFSC (e.g. HDFC0001234).',
            'bank_account_number.confirmed' => 'The account numbers do not match.',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();

        // The first account is saved straight away; changing it later needs
        // an admin's approval, and payouts keep using the approved account.
        $result = $this->changeRequests->requestBankDetails($vendor, [
            'bank_account_name' => trim($data['bank_account_name']),
            'bank_account_number' => $data['bank_account_number'],
            'bank_ifsc' => $data['bank_ifsc'],
            'bank_name' => trim($data['bank_name']),
        ], $request->user());

        $message = match ($result['status']) {
            VendorChangeRequestService::BANK_PENDING => 'Change sent for admin approval. Payouts use your current account until it is approved.',
            VendorChangeRequestService::BANK_UNCHANGED => 'These are your current bank details',
            default => 'Bank details saved',
        };

        return $this->success($this->withChangeRequests($vendor->fresh()->revealSensitive()), $message);
    }

    /**
     * A single-sided schedule update (only opens_at or only closes_at) skips
     * the validator's `different:opens_at` rule, so compare it against the
     * value already stored on the outlet before accepting it.
     *
     * @param  array<string, mixed>  $schedule
     */
    protected function scheduleConflictError(Vendor $vendor, array $schedule): ?JsonResponse
    {
        if (isset($schedule['opens_at']) === isset($schedule['closes_at'])) {
            return null;
        }

        $outlet = $vendor->restaurants()->first();

        if (! $outlet) {
            return null;
        }

        $effectiveOpensAt = RestaurantOperatingHoursService::normalize($schedule['opens_at'] ?? $outlet->opens_at);
        $effectiveClosesAt = RestaurantOperatingHoursService::normalize($schedule['closes_at'] ?? $outlet->closes_at);

        if ($effectiveOpensAt === null || $effectiveClosesAt === null || $effectiveOpensAt !== $effectiveClosesAt) {
            return null;
        }

        return $this->error('Validation failed', [
            'opens_at' => ['Opening and closing times must be different.'],
            'closes_at' => ['Opening and closing times must be different.'],
        ], 422);
    }

    /**
     * Keep outlet (restaurant/store) pickup coordinates in sync with the
     * vendor's saved map location so dispatch ranking always has a pickup
     * point to rank partners against.
     *
     * @param  array<string, mixed>  $data
     */
    protected function syncOutletLocation(Vendor $vendor, array $data): void
    {
        if (! array_key_exists('latitude', $data) && ! array_key_exists('longitude', $data)) {
            return;
        }

        // A zone the vendor picked from State -> District -> Zone wins over
        // the zone guessed from the map pin.
        $zonePicked = ! empty($data['zone_id']);

        $latitude = $data['latitude'] ?? $vendor->latitude;
        $longitude = $data['longitude'] ?? $vendor->longitude;

        $vendor->restaurants()->update(['latitude' => $latitude, 'longitude' => $longitude]);
        $vendor->stores()->update(['latitude' => $latitude, 'longitude' => $longitude]);

        if ($latitude === null || $longitude === null || $zonePicked) {
            return;
        }

        $service = $vendor->vendor_type === 'grocery' ? ZoneService::SERVICE_GROCERY : ZoneService::SERVICE_FOOD;

        $vendor->update([
            'zone_id' => $this->zoneService->resolve((float) $latitude, (float) $longitude, $service)?->id,
        ]);
    }

    public function uploadImage(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'image' => 'required|image|mimes:jpeg,png,webp,gif|max:4096',
            'type' => 'required|in:logo,cover_image',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $path = $request->file('image')->store('vendor-images', 'public');
            $type = $validator->validated()['type'];

            return $this->success([$type => $this->imageUrl($path)], 'Image uploaded');
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    private function imageUrl(string $path): string
    {
        $url = rtrim(config('app.url'), '/').'/storage/';

        return $url.$path;
    }

    private function deleteStoredImage(?string $image): void
    {
        if (! $image) {
            return;
        }

        $base = rtrim(config('app.url'), '/').'/storage/';

        if (! Str::startsWith($image, $base)) {
            return;
        }

        $path = Str::after($image, $base);

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
