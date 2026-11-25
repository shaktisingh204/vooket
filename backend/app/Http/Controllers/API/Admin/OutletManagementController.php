<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorReferral;
use App\Services\AuditService;
use App\Services\Geography\GeographySelection;
use App\Services\VendorReferralService;
use App\Services\WalletService;
use App\Services\WeeklyOperatingHours;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin create / edit for restaurants (food outlets) and grocery stores.
 *
 * Creating an outlet either attaches it to an existing vendor of the matching
 * type (`vendor_id`) or onboards a brand-new, pre-approved vendor account in
 * the same request (`vendor.*`). Every outlet carries its State -> District ->
 * Zone; the levels sent must agree. Dark stores are platform-run and are
 * created on the Dark stores page only, never through this form.
 */
class OutletManagementController extends BaseController
{
    /**
     * Relations returned with a saved outlet: who runs it and where it is.
     *
     * @var list<string>
     */
    private const OUTLET_RELATIONS = ['vendor', 'zone:id,name', 'district:id,name', 'state:id,name'];

    public function __construct(
        private WalletService $walletService,
        private AuditService $auditService,
        private VendorReferralService $referralService,
    ) {}

    public function storeRestaurant(Request $request): JsonResponse
    {
        return $this->storeOutlet($request, 'restaurant');
    }

    public function storeStore(Request $request): JsonResponse
    {
        return $this->storeOutlet($request, 'grocery');
    }

    public function updateRestaurant(Request $request, int $id): JsonResponse
    {
        $restaurant = Restaurant::find($id);

        if (! $restaurant) {
            return $this->error('Restaurant not found', null, 404);
        }

        return $this->updateOutlet($request, $restaurant, 'restaurant');
    }

    public function updateStore(Request $request, int $id): JsonResponse
    {
        $store = Store::find($id);

        if (! $store) {
            return $this->error('Store not found', null, 404);
        }

        return $this->updateOutlet($request, $store, 'grocery');
    }

    /**
     * @return array<string, mixed>
     */
    private function outletRules(string $vendorType, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        $rules = GeographySelection::rules() + [
            'name' => "{$required}|string|max:255",
            'description' => 'sometimes|nullable|string|max:2000',
            'address' => 'sometimes|nullable|string|max:500',
            'latitude' => 'sometimes|nullable|numeric|between:-90,90',
            'longitude' => 'sometimes|nullable|numeric|between:-180,180',
            'phone' => 'sometimes|nullable|string|max:20',
            'opens_at' => 'sometimes|nullable|date_format:H:i',
            'closes_at' => 'sometimes|nullable|date_format:H:i',
            'is_open' => 'sometimes|boolean',
            'is_featured' => 'sometimes|boolean',
            'min_order_amount' => 'sometimes|nullable|numeric|min:0',
            'delivery_fee' => 'sometimes|nullable|numeric|min:0',
            'order_type' => 'sometimes|in:delivery,pickup,both',
        ];

        if ($vendorType === 'restaurant') {
            $rules += [
                'cuisine_type' => 'sometimes|nullable|string|max:255',
                'avg_prep_time_min' => 'sometimes|nullable|integer|min:1|max:240',
                'is_veg' => 'sometimes|boolean',
                // Printed on the customer restaurant page; spaces are stripped first.
                'fssai_license_number' => ['sometimes', 'nullable', 'regex:/^\d{14}$/'],
            ];
        } else {
            $rules += [
                'store_type' => ['sometimes', 'nullable', 'string', 'max:50', Rule::notIn([Store::TYPE_DARK_STORE])],
            ];
        }

        return $rules;
    }

    /**
     * The request body with the FSSAI licence number's spaces removed, so
     * "2202 5010 0024 29" validates as the 14 digits it is.
     *
     * @return array<string, mixed>
     */
    private function outletInput(Request $request): array
    {
        $input = $request->all();

        if (isset($input['fssai_license_number']) && is_string($input['fssai_license_number'])) {
            $input['fssai_license_number'] = preg_replace('/\s+/', '', $input['fssai_license_number']) ?: null;
        }

        return $input;
    }

    /**
     * @return array<string, string>
     */
    private function outletMessages(): array
    {
        return ['fssai_license_number.regex' => 'The FSSAI licence number must be exactly 14 digits.'];
    }

    private function storeOutlet(Request $request, string $vendorType): JsonResponse
    {
        $validator = Validator::make($this->outletInput($request), $this->outletRules($vendorType, true) + [
            'vendor_id' => 'required_without:vendor|nullable|integer|exists:vendors,id',
            'vendor' => 'required_without:vendor_id|array',
            'vendor.business_name' => 'required_with:vendor|string|max:255',
            'vendor.owner_name' => 'required_with:vendor|string|max:255',
            'vendor.email' => 'required_with:vendor|email|max:255|unique:users,email',
            'vendor.phone' => 'required_with:vendor|string|max:20|unique:users,phone',
            'vendor.password' => 'required_with:vendor|string|min:8|max:255',
            'vendor.commission_rate' => 'sometimes|nullable|numeric|min:0|max:100',
            // Who referred this new vendor (vendor / delivery partner / rider code).
            'vendor.referral_code' => 'sometimes|nullable|string|max:20',
        ], $this->outletMessages());

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();

        if ($mismatch = GeographySelection::mismatchErrors($data)) {
            return $this->error('Validation failed', $mismatch, 422);
        }

        if (! empty($data['vendor_id'])) {
            $vendor = Vendor::find($data['vendor_id']);

            if ($vendor->vendor_type !== $vendorType) {
                return $this->error('Validation failed', [
                    'vendor_id' => ["The selected vendor is not a {$vendorType} vendor."],
                ], 422);
            }
        }

        $referralCode = empty($data['vendor_id']) ? trim((string) ($data['vendor']['referral_code'] ?? '')) : '';

        if ($referralCode !== '') {
            try {
                $this->referralService->resolveReferrer($referralCode, [
                    'phone' => $data['vendor']['phone'] ?? null,
                    'email' => $data['vendor']['email'] ?? null,
                ]);
            } catch (ValidationException $e) {
                return $this->error('Validation failed', ['vendor.referral_code' => $e->errors()['referral_code'] ?? [$e->getMessage()]], 422);
            }
        }

        try {
            $outlet = $this->createOutletInTransaction($data, $vendorType, $referralCode, $request);
        } catch (ValidationException $e) {
            // A referral the full checks refuse (e.g. a self-referral) rolls the new vendor back.
            return $this->error('Validation failed', ['vendor.referral_code' => $e->errors()['referral_code'] ?? [$e->getMessage()]], 422);
        }

        $this->auditService->log(
            'outlet_created',
            $outlet::class,
            $outlet->id,
            [],
            ['name' => $outlet->name, 'vendor_id' => $outlet->vendor_id],
            class_basename($outlet).' created by admin',
        );

        return $this->success($outlet->fresh(self::OUTLET_RELATIONS), class_basename($outlet).' created', 201);
    }

    /**
     * Create the vendor (when new), its referral and the outlet atomically.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException when the referral is refused
     */
    private function createOutletInTransaction(array $data, string $vendorType, string $referralCode, Request $request): Restaurant|Store
    {
        return DB::transaction(function () use ($data, $vendorType, $referralCode, $request) {
            $vendor = ! empty($data['vendor_id'])
                ? Vendor::findOrFail($data['vendor_id'])
                : $this->createVendor($data['vendor'], $data, $vendorType);

            if ($referralCode !== '') {
                $this->referralService->record($vendor, $referralCode, VendorReferral::SOURCE_ADMIN, $request->user());
            }

            $attributes = collect($data)->except(['vendor_id', 'vendor'])->all();
            $attributes['slug'] = $this->uniqueSlug($attributes['name'], $vendorType);
            $attributes['is_open'] = $attributes['is_open'] ?? false;
            $attributes['order_type'] = $attributes['order_type'] ?? 'both';

            if ($vendorType === 'restaurant') {
                // A new outlet of a vendor with a KYC licence starts with it.
                if (! array_key_exists('fssai_license_number', $attributes)) {
                    $attributes['fssai_license_number'] = Restaurant::normaliseFssai($vendor->fssai_number);
                }

                return $vendor->restaurants()->create($attributes);
            }

            $attributes['store_type'] = $attributes['store_type'] ?? 'supermarket';

            return $vendor->stores()->create($attributes);
        });
    }

    private function updateOutlet(Request $request, Restaurant|Store $outlet, string $vendorType): JsonResponse
    {
        $validator = Validator::make($this->outletInput($request), $this->outletRules($vendorType, false), $this->outletMessages());

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();

        if ($mismatch = GeographySelection::mismatchErrors($data)) {
            return $this->error('Validation failed', $mismatch, 422);
        }

        // Ordering and customers read the saved weekly schedule when there
        // is one, so a changed single window must be written into it too
        // (an unchanged window leaves a per-day schedule alone).
        $window = array_intersect_key($data, array_flip(['opens_at', 'closes_at']));
        $data = array_diff_key($data, $window) + WeeklyOperatingHours::legacyWindowUpdate($outlet, $window);

        $old = $outlet->only(array_keys($data));
        $outlet->update($data);

        // A vendor's only outlet carries the business name: mirror an admin
        // rename onto the vendor row so the vendor app/web profile shows the
        // same name customers see (and a later profile save does not revert it).
        if (array_key_exists('name', $data) && $data['name'] !== ($old['name'] ?? null) && $outlet->vendor) {
            $vendor = $outlet->vendor;
            if ($vendor->restaurants()->count() + $vendor->stores()->count() === 1) {
                $vendor->update(['business_name' => $data['name']]);
            }
        }

        $this->auditService->log(
            'outlet_updated',
            $outlet::class,
            $outlet->id,
            $old,
            $data,
            class_basename($outlet).' updated by admin',
        );

        return $this->success($outlet->fresh(self::OUTLET_RELATIONS), class_basename($outlet).' updated');
    }

    /**
     * @param  array<string, mixed>  $vendorData
     * @param  array<string, mixed>  $outletData
     */
    private function createVendor(array $vendorData, array $outletData, string $vendorType): Vendor
    {
        $user = User::create([
            'name' => $vendorData['owner_name'],
            'email' => $vendorData['email'],
            'phone' => $vendorData['phone'],
            'password' => Hash::make($vendorData['password']),
            'user_type' => 'vendor',
            'is_active' => true,
        ]);

        $role = Role::where('slug', 'vendor')->first();
        if ($role) {
            $user->roles()->attach($role->id);
        }

        $this->walletService->ensureWallet($user, 'vendor');

        return Vendor::create(array_filter([
            'user_id' => $user->id,
            'business_name' => $vendorData['business_name'],
            'vendor_type' => $vendorType,
            'owner_name' => $vendorData['owner_name'],
            'email' => $vendorData['email'],
            'phone' => $vendorData['phone'],
            'address' => $outletData['address'] ?? null,
            'latitude' => $outletData['latitude'] ?? null,
            'longitude' => $outletData['longitude'] ?? null,
            'zone_id' => $outletData['zone_id'] ?? null,
            'state_id' => $outletData['state_id'] ?? null,
            'district_id' => $outletData['district_id'] ?? null,
            'commission_rate' => $vendorData['commission_rate'] ?? null,
            'status' => 'approved',
            'approved_at' => now(),
            'is_active' => true,
        ], fn ($value) => $value !== null));
    }

    private function uniqueSlug(string $name, string $vendorType): string
    {
        $model = $vendorType === 'restaurant' ? Restaurant::class : Store::class;
        $base = Str::slug($name) ?: 'outlet';
        $slug = $base;
        $i = 2;

        while ($model::withTrashed()->where('slug', $slug)->exists()) {
            $slug = "{$base}-{$i}";
            $i++;
        }

        return $slug;
    }
}
