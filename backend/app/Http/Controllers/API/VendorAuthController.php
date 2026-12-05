<?php

namespace App\Http\Controllers\API;

use App\Exceptions\PhoneVerificationException;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorReferral;
use App\Services\AuthService;
use App\Services\Geography\GeographySelection;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\RestaurantOperatingHoursService;
use App\Services\VendorReferralService;
use App\Services\WalletService;
use App\Support\PhoneNumber;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VendorAuthController extends BaseController
{
    /** An FSSAI licence number is exactly 14 digits (spaces are stripped first). */
    private const FSSAI_RULE = 'regex:/^\d{14}$/';

    private const FSSAI_MESSAGES = ['fssai_number.regex' => 'The FSSAI licence number must be exactly 14 digits.'];

    public function __construct(
        private WalletService $walletService,
        private VendorReferralService $referralService,
        private NotificationDispatcher $notifications,
    ) {}

    public function register(Request $request)
    {
        $this->normaliseFssaiInput($request);

        $rules = [
            'vendor_type' => 'required|in:restaurant,grocery',
            'business_name' => 'required|string|max:255',
            'owner_name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'phone' => 'required|digits_between:7,15',
            'password' => 'required|string|min:8',
            'country_code' => PhoneNumber::countryCodeRules(),
            'otp' => (AuthService::registrationRequiresPhoneOtp() ? 'required' : 'sometimes|nullable').'|digits:6',
            'otp_token' => (AuthService::registrationRequiresPhoneOtp() ? 'required' : 'sometimes|nullable').'|string|max:128',
            'address' => 'sometimes|nullable|string|max:500',
            'gst_number' => 'sometimes|nullable|string|max:50',
            'pan_number' => 'sometimes|nullable|string|max:50',
            // Same 14-digit rule as profile editing: anything else would leave
            // the outlet without a licence (Restaurant::normaliseFssai).
            'fssai_number' => ['required_if:vendor_type,restaurant', 'nullable', 'string', self::FSSAI_RULE],
            'bank_account_name' => 'sometimes|nullable|string|max:255',
            'bank_account_number' => 'sometimes|nullable|string|max:50',
            'bank_ifsc' => 'sometimes|nullable|string|max:20',
            'bank_name' => 'sometimes|nullable|string|max:120',
            'latitude' => 'sometimes|nullable|numeric|between:-90,90',
            'longitude' => 'sometimes|nullable|numeric|between:-180,180',
            // Code of the vendor / delivery partner / rider who referred this business.
            'referral_code' => 'sometimes|nullable|string|max:20',
            ...GeographySelection::rules(),
        ];

        // Restaurant-only preparation time and operating hours. Required for
        // food registrations; rejected outright for grocery vendors so the
        // fields can never silently attach to a non-food business.
        foreach (RestaurantOperatingHoursService::rules(true) as $field => $fieldRules) {
            $fieldRules[0] = 'required_if:vendor_type,restaurant';
            $rules[$field] = array_merge($fieldRules, ['prohibited_unless:vendor_type,restaurant']);
        }

        $validator = Validator::make($request->all(), $rules, self::FSSAI_MESSAGES);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        if ($mismatch = GeographySelection::mismatchErrors($validator->validated())) {
            return $this->error('Validation failed', $mismatch, 422);
        }

        if ($zoneError = GeographySelection::vendorZoneErrors($validator->validated(), $validator->validated()['vendor_type'] ?? null)) {
            return $this->error('Validation failed', $zoneError, 422);
        }

        try {
            $data = $validator->validated();

            // One canonical spelling per handset, in a supported country.
            $data['country_code'] = PhoneNumber::normaliseCountryCode($data['country_code'] ?? null);
            $data['phone'] = PhoneNumber::national($data['phone'], $data['country_code']);

            // Never reuse or modify an existing account (by email OR phone).
            AuthService::assertCredentialsAvailable($data['phone'], $data['email']);

            // Reject a bad referral code before any account is created.
            $referralCode = trim((string) ($data['referral_code'] ?? ''));
            if ($referralCode !== '') {
                $this->referralService->resolveReferrer($referralCode, [
                    'phone' => $data['phone'],
                    'email' => $data['email'],
                    'pan_number' => $data['pan_number'] ?? null,
                    'gst_number' => $data['gst_number'] ?? null,
                ]);
            }

            // Prove control of the phone before creating the account.
            app(AuthService::class)->assertPhoneVerified($data['phone'], $data['otp'] ?? null, $data['otp_token'] ?? null, $data['country_code']);

            $user = DB::transaction(function () use ($data, $referralCode) {
                $user = User::create([
                    'name' => $data['owner_name'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'country_code' => $data['country_code'],
                    'password' => $data['password'],
                    'referral_code' => $this->generateReferralCode(),
                    'user_type' => 'vendor',
                    'is_active' => true,
                ]);

                $role = Role::where('slug', 'vendor')->first();
                if ($role) {
                    $user->roles()->attach($role->id);
                }

                $this->walletService->ensureWallet($user, 'vendor');
                $this->walletService->ensureWallet($user, 'platform');

                $vendor = Vendor::create([
                    'user_id' => $user->id,
                    'business_name' => $data['business_name'],
                    'vendor_type' => $data['vendor_type'],
                    'owner_name' => $data['owner_name'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'address' => $data['address'] ?? null,
                    'gst_number' => $data['gst_number'] ?? null,
                    'pan_number' => $data['pan_number'] ?? null,
                    'fssai_number' => $data['fssai_number'] ?? null,
                    'bank_account_name' => $data['bank_account_name'] ?? null,
                    'bank_account_number' => $data['bank_account_number'] ?? null,
                    'bank_ifsc' => $data['bank_ifsc'] ?? null,
                    'bank_name' => $data['bank_name'] ?? null,
                    'latitude' => $data['latitude'] ?? null,
                    'longitude' => $data['longitude'] ?? null,
                    ...GeographySelection::only($data),
                    'status' => 'pending',
                    'rejection_reason' => null,
                    'approved_at' => null,
                    // A pending vendor must not appear "active" anywhere —
                    // the approve action flips this back on once an admin has
                    // verified the application.
                    'is_active' => false,
                ]);

                // Create the food outlet up front (same shape the approval
                // flow's ensureOutlet() produces) so the restaurant's
                // preparation time and operating hours are persisted at
                // registration. ensureOutlet() stays idempotent, so approval
                // and later calls reuse this row instead of duplicating it.
                if ($vendor->vendor_type === 'restaurant') {
                    $vendor->ensureOutlet()?->update([
                        'avg_prep_time_min' => $data['avg_prep_time_min'],
                        'opens_at' => $data['opens_at'],
                        'closes_at' => $data['closes_at'],
                    ]);
                }

                if ($referralCode !== '') {
                    $this->referralService->record($vendor, $referralCode, VendorReferral::SOURCE_REGISTRATION);
                }

                return $user;
            });

            $user->refresh();

            // Tell platform admins someone just submitted a vendor file. A
            // transport failure must never roll back the registration itself.
            $vendor = Vendor::where('user_id', $user->id)->with('zone:id,name')->first();
            try {
                $this->notifications->notifyAdmins('admin.vendor_registered', [
                    'business_name' => (string) ($vendor?->business_name ?? 'A new vendor'),
                    'vendor_type' => (string) ($vendor?->vendor_type ?? 'vendor'),
                    'zone_suffix' => $vendor?->zone_id && $vendor?->zone ? ' in '.$vendor->zone->name : '',
                ], [
                    'reference' => $vendor ? ['vendor', $vendor->id] : null,
                    'data' => ['screen' => 'vendor-approvals'],
                ]);
            } catch (\Throwable $e) {
                Log::warning('admin notify failed on vendor register', ['vendor_id' => $vendor?->id, 'error' => $e->getMessage()]);
            }

            return $this->success(
                [
                    'user' => $user->load('roles'),
                    'profile' => $vendor,
                ],
                'Application submitted. We will review your business shortly.',
                201
            );
        } catch (ValidationException $e) {
            return $this->error('Validation failed', $e->errors(), 422);
        } catch (PhoneVerificationException $e) {
            return $this->error($this->safeMessage($e), ['otp' => [$this->safeMessage($e)]], 422);
        } catch (QueryException $e) {
            return $this->isUniqueViolation($e)
                ? $this->error(AuthService::ACCOUNT_ALREADY_EXISTS_MESSAGE, null, 422)
                : $this->authFailure($e, 400);
        } catch (\Exception $e) {
            return $this->authFailure($e, 400);
        }
    }

    public function reapply(Request $request)
    {
        $this->normaliseFssaiInput($request);

        $validator = Validator::make($request->all(), [
            'vendor_type' => 'sometimes|in:restaurant,grocery',
            'business_name' => 'sometimes|string|max:255',
            'owner_name' => 'sometimes|string|max:255',
            'address' => 'sometimes|nullable|string|max:500',
            'gst_number' => 'sometimes|nullable|string|max:50',
            'pan_number' => 'sometimes|nullable|string|max:50',
            'fssai_number' => ['sometimes', 'nullable', 'string', self::FSSAI_RULE],
            'bank_account_name' => 'sometimes|nullable|string|max:255',
            'bank_account_number' => 'sometimes|nullable|string|max:50',
            'bank_ifsc' => 'sometimes|nullable|string|max:20',
            'bank_name' => 'sometimes|nullable|string|max:120',
        ], self::FSSAI_MESSAGES);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $user = $request->user();
        $vendor = $user->vendor;

        if (! $vendor) {
            return $this->error('No vendor profile found for this account', null, 404);
        }

        // Only an application still under review or one that was rejected can
        // be (re)submitted. An approved or suspended vendor must never reset
        // itself to "pending" (which would also erase the suspension reason).
        if (! in_array($vendor->status, ['pending', 'rejected'], true)) {
            return $this->error('Your application cannot be resubmitted in its current state.', null, 422);
        }

        $wasRejected = $vendor->status === 'rejected';

        $vendor->update(array_merge($validator->validated(), [
            'status' => 'pending',
            'rejection_reason' => null,
            'approved_at' => null,
            // Stays inactive until an admin re-approves the resubmission —
            // same semantics as a fresh registration.
            'is_active' => false,
        ]));

        // A rejected application may have left the login deactivated; turn it
        // back on, but never lift an admin ban (banned_at) from a self-service
        // endpoint.
        if ($wasRejected && ! $user->is_active && $user->banned_at === null) {
            $user->update(['is_active' => true]);
        }

        // Ping admins again so a resubmission does not sit unnoticed.
        try {
            $this->notifications->notifyAdmins('admin.vendor_reapplied', [
                'business_name' => (string) $vendor->business_name,
                'vendor_type' => (string) $vendor->vendor_type,
            ], [
                'reference' => ['vendor', $vendor->id],
                'data' => ['screen' => 'vendor-approvals'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('admin notify failed on vendor reapply', ['vendor_id' => $vendor->id, 'error' => $e->getMessage()]);
        }

        return $this->success($vendor->fresh(), 'Application resubmitted for review');
    }

    /**
     * Strip spaces from a typed FSSAI number ("1234 5678 901234") so it is
     * validated and stored the way Restaurant::normaliseFssai() reads it.
     */
    private function normaliseFssaiInput(Request $request): void
    {
        $fssai = $request->input('fssai_number');

        if (is_string($fssai)) {
            $request->merge(['fssai_number' => preg_replace('/\s+/', '', $fssai) ?: null]);
        }
    }

    private function generateReferralCode(): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while (User::where('referral_code', $code)->exists());

        return $code;
    }
}
