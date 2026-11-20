<?php

namespace App\Http\Controllers\API;

use App\Exceptions\PhoneVerificationException;
use App\Exceptions\VehicleRegistrationConflictException;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\FleetReferral;
use App\Models\Role;
use App\Models\User;
use App\Services\AuthService;
use App\Services\DriverVehicleService;
use App\Services\FleetReferralService;
use App\Services\WalletService;
use App\Support\PhoneNumber;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PartnerAuthController extends BaseController
{
    public function __construct(
        private WalletService $walletService,
        private FleetReferralService $fleetReferrals,
    ) {}

    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'role' => 'required|in:driver,delivery_partner',
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'phone' => 'required|digits_between:7,15',
            'password' => 'required|string|min:8',
            'country_code' => PhoneNumber::countryCodeRules(),
            'otp' => (AuthService::registrationRequiresPhoneOtp() ? 'required' : 'sometimes|nullable').'|digits:6',
            'otp_token' => (AuthService::registrationRequiresPhoneOtp() ? 'required' : 'sometimes|nullable').'|string|max:128',
            // Vehicle / licence / KYC
            'vehicle_type_id' => 'required_if:role,driver|exists:vehicle_types,id|nullable',
            'vehicle_type' => 'required_if:role,delivery_partner|in:car,bike,scooter,bicycle|nullable',
            'service_type' => 'required_if:role,delivery_partner|in:food,grocery|nullable',
            // A delivery partner can serve several verticals (food AND grocery).
            'service_types' => 'sometimes|nullable|array|min:1',
            'service_types.*' => 'in:food,grocery',
            'zone_id' => 'required_if:role,delivery_partner|exists:zones,id|nullable',
            'vehicle_number' => 'required|string|max:20',
            'vehicle_model' => 'sometimes|nullable|string|max:100',
            'vehicle_color' => 'sometimes|nullable|string|max:50',
            'license_number' => 'required|string|max:50',
            'license_expiry' => 'required|date|after:today',
            'aadhar_number' => 'required|string|max:20',
            'pan_number' => 'sometimes|nullable|string|max:20',
            // Bank details (optional at signup, editable later)
            'bank_account_name' => 'sometimes|nullable|string|max:255',
            'bank_account_number' => 'sometimes|nullable|string|max:40',
            'bank_ifsc' => 'sometimes|nullable|string|max:20',
            'bank_name' => 'sometimes|nullable|string|max:100',
            // Code of the approved delivery partner / rider who referred them.
            'referral_code' => 'sometimes|nullable|string|max:20',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $data = $validator->validated();
            $roleSlug = $data['role'];
            $referralCode = trim((string) ($data['referral_code'] ?? ''));

            // One canonical spelling per handset, in a supported country.
            $data['country_code'] = PhoneNumber::normaliseCountryCode($data['country_code'] ?? null);
            $data['phone'] = PhoneNumber::national($data['phone'], $data['country_code']);

            // Never reuse or modify an existing account (by email OR phone).
            AuthService::assertCredentialsAvailable($data['phone'], $data['email']);

            // Reject a bad referral code before any account is created.
            if ($referralCode !== '') {
                try {
                    $this->fleetReferrals->resolveReferrer($referralCode, $roleSlug, [
                        'phone' => $data['phone'],
                        'email' => $data['email'],
                        'aadhar_number' => $data['aadhar_number'] ?? null,
                        'license_number' => $data['license_number'] ?? null,
                        'vehicle_number' => $data['vehicle_number'] ?? null,
                    ]);
                } catch (ValidationException $e) {
                    return $this->error('Validation failed', $e->errors(), 422);
                }
            }

            // Prove control of the phone before creating the account.
            app(AuthService::class)->assertPhoneVerified($data['phone'], $data['otp'] ?? null, $data['otp_token'] ?? null, $data['country_code']);

            $user = DB::transaction(function () use ($data, $roleSlug, $referralCode) {
                $user = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'country_code' => $data['country_code'],
                    'password' => $data['password'],
                    'referral_code' => $this->generateReferralCode(),
                    'user_type' => $roleSlug,
                    'is_active' => true,
                ]);

                $role = Role::where('slug', $roleSlug)->first();
                if ($role) {
                    $user->roles()->attach($role->id);
                }

                $this->walletService->ensureWallet($user, $roleSlug);
                $this->walletService->ensureWallet($user, 'platform');

                $this->createProfile($user, $data, $roleSlug);

                if ($referralCode !== '') {
                    $profile = $roleSlug === 'driver'
                        ? Driver::where('user_id', $user->id)->firstOrFail()
                        : DeliveryPartner::where('user_id', $user->id)->firstOrFail();
                    $this->fleetReferrals->record($profile, $referralCode, FleetReferral::SOURCE_REGISTRATION);
                }

                return $user;
            });

            $user->refresh();

            return $this->success(
                [
                    'user' => $user->load('roles'),
                    'profile' => $roleSlug === 'driver'
                        ? Driver::where('user_id', $user->id)->first()
                        : DeliveryPartner::where('user_id', $user->id)->first(),
                ],
                'Application submitted. We will review your profile shortly.',
                201
            );
        } catch (PhoneVerificationException $e) {
            return $this->error($this->safeMessage($e), ['otp' => [$this->safeMessage($e)]], 422);
        } catch (ValidationException $e) {
            // The referral could not be recorded (e.g. the referrer was
            // deactivated meanwhile): nothing was created.
            return $this->error('Validation failed', $e->errors(), 422);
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
        $validator = Validator::make($request->all(), [
            'vehicle_type_id' => 'sometimes|exists:vehicle_types,id',
            'vehicle_type' => 'sometimes|in:car,bike,scooter,bicycle',
            'service_type' => 'sometimes|in:food,grocery',
            'service_types' => 'sometimes|array|min:1',
            'service_types.*' => 'in:food,grocery',
            // Which profile to resubmit when the account holds both fleet roles.
            'role' => 'sometimes|in:driver,delivery_partner',
            'vehicle_number' => 'sometimes|string|max:20',
            'vehicle_model' => 'sometimes|nullable|string|max:100',
            'vehicle_color' => 'sometimes|nullable|string|max:50',
            'license_number' => 'sometimes|string|max:50',
            'license_expiry' => 'sometimes|date|after:today',
            'aadhar_number' => 'sometimes|string|max:20',
            'pan_number' => 'sometimes|nullable|string|max:20',
            'bank_account_name' => 'sometimes|nullable|string|max:255',
            'bank_account_number' => 'sometimes|nullable|string|max:40',
            'bank_ifsc' => 'sometimes|nullable|string|max:20',
            'bank_name' => 'sometimes|nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $user = $request->user();
        $profile = match ($request->input('role')) {
            'driver' => Driver::where('user_id', $user->id)->first(),
            'delivery_partner' => DeliveryPartner::where('user_id', $user->id)->first(),
            default => $this->profileFor($user),
        };

        if (! $profile) {
            return $this->error('No partner profile found for this account', null, 404);
        }

        // Only an application still under review or one that was rejected can
        // be (re)submitted; approved or suspended accounts must never be able
        // to reset themselves to "pending".
        if (! in_array($profile->status, ['pending', 'rejected'], true)) {
            return $this->error('Your application cannot be resubmitted in its current state.', null, 422);
        }

        $data = $validator->validated();
        unset($data['role']);
        if ($profile instanceof Driver) {
            unset($data['service_type'], $data['service_types']);
        }
        $vehicles = app(DriverVehicleService::class);

        if ($profile instanceof Driver && array_key_exists('vehicle_number', $data)
            && $vehicles->registrationTakenByAnotherDriver($profile, $data['vehicle_number'])) {
            return $this->error('Validation failed', ['vehicle_number' => ['This vehicle number is already registered to another driver.']], 422);
        }

        try {
            DB::transaction(function () use ($profile, $data, $vehicles) {
                $profile->update(array_merge($data, [
                    'status' => 'pending',
                    'rejection_reason' => null,
                    'reviewed_at' => null,
                ]));

                if ($profile instanceof Driver) {
                    $vehicles->syncFromDriver($profile, failOnConflict: true);
                }
            });
        } catch (VehicleRegistrationConflictException $e) {
            return $this->error('Validation failed', ['vehicle_number' => [$e->getMessage()]], 422);
        }

        return $this->success($profile->fresh(), 'Application resubmitted for review');
    }

    private function createProfile(User $user, array $data, string $roleSlug): void
    {
        $fields = [
            'user_id' => $user->id,
            'status' => 'pending',
            'vehicle_number' => $data['vehicle_number'] ?? null,
            'vehicle_model' => $data['vehicle_model'] ?? null,
            'vehicle_color' => $data['vehicle_color'] ?? null,
            'license_number' => $data['license_number'] ?? null,
            'license_expiry' => $data['license_expiry'] ?? null,
            'aadhar_number' => $data['aadhar_number'] ?? null,
            'bank_account_name' => $data['bank_account_name'] ?? null,
            'bank_account_number' => $data['bank_account_number'] ?? null,
            'bank_ifsc' => $data['bank_ifsc'] ?? null,
            'bank_name' => $data['bank_name'] ?? null,
            'is_online' => false,
            'is_busy' => false,
        ];

        if ($roleSlug === 'driver') {
            $driver = Driver::create(
                array_merge($fields, [
                    'vehicle_type_id' => $data['vehicle_type_id'] ?? null,
                    'pan_number' => $data['pan_number'] ?? null,
                    'is_verified' => false,
                ])
            );

            app(DriverVehicleService::class)->syncFromDriver($driver);
        } else {
            DeliveryPartner::create(
                array_merge($fields, [
                    'vehicle_type' => $data['vehicle_type'] ?? 'bike',
                    'service_type' => $data['service_types'][0] ?? $data['service_type'] ?? 'food',
                    'service_types' => array_values(array_unique($data['service_types'] ?? [$data['service_type'] ?? 'food'])),
                    'current_zone_id' => $data['zone_id'] ?? null,
                ])
            );
        }
    }

    private function profileFor(User $user): Driver|DeliveryPartner|null
    {
        return Driver::where('user_id', $user->id)->first()
            ?? DeliveryPartner::where('user_id', $user->id)->first();
    }

    private function generateReferralCode(): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while (User::where('referral_code', $code)->exists());

        return $code;
    }
}
