<?php

namespace App\Services;

use App\Exceptions\AccountAlreadyExistsException;
use App\Exceptions\AccountNotRegisteredException;
use App\Exceptions\GoogleTokenException;
use App\Exceptions\OtpCooldownException;
use App\Exceptions\PhoneVerificationException;
use App\Exceptions\TokenRefreshException;
use App\Infrastructure\Interfaces\SmsProviderInterface;
use App\Models\OtpCode;
use App\Models\PushToken;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Dispatch\PartnerPresenceService;
use App\Support\PhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    /**
     * Safe, generic message used whenever a registration collides with an
     * existing account. Never reveals which identifier matched.
     */
    public const ACCOUNT_ALREADY_EXISTS_MESSAGE = 'An account already exists with these credentials. Please sign in or contact support.';

    public function __construct(
        private SmsProviderInterface $smsProvider,
        private WalletService $walletService,
        private CustomerReferralService $customerReferrals,
    ) {}

    public function sendOtp(string $phone, string $countryCode = '+91', string $purpose = 'login'): array
    {
        $countryCode = self::assertSupportedCountryCode($countryCode);
        $phone = PhoneNumber::national($phone, $countryCode);
        $destination = $countryCode.$phone;

        $cooldown = (int) config('auth.otp.resend_cooldown_seconds', 60);
        $ttlMinutes = (int) config('auth.otp.ttl_minutes', 10);

        $recent = OtpCode::where('phone', $phone)
            ->where('purpose', $purpose)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if ($recent && $cooldown > 0 && abs($recent->created_at->diffInSeconds(now())) < $cooldown) {
            throw new OtpCooldownException('Please wait before requesting a new OTP.');
        }

        $otp = (string) random_int(100000, 999999);
        $token = Str::random(64);

        OtpCode::where('phone', $phone)->where('purpose', $purpose)->delete();

        OtpCode::create([
            'phone' => $phone,
            // The OTP may only be redeemed for the exact number it was sent to.
            'destination' => $destination,
            'otp' => bcrypt($otp),
            'purpose' => $purpose,
            'token' => $token,
            'expires_at' => now()->addMinutes($ttlMinutes),
        ]);

        $this->smsProvider->sendOtp($destination, $otp);

        return [
            'token' => $token,
            'expires_at' => now()->addMinutes($ttlMinutes)->toISOString(),
        ];
    }

    /**
     * Roles that may sign in with a phone OTP besides customers. A role login
     * only ever signs into an existing account holding that role.
     *
     * @var array<string, list<string>>
     */
    public const OTP_LOGIN_ROLES = [
        'delivery_partner' => ['delivery_partner'],
        'driver' => ['driver'],
        'vendor' => ['vendor', 'dark_store_staff'],
    ];

    public function verifyOtp(string $phone, string $otp, string $token, string $countryCode = '+91', ?string $role = null): array
    {
        $countryCode = self::assertSupportedCountryCode($countryCode);
        $phone = PhoneNumber::national($phone, $countryCode);
        $destination = $countryCode.$phone;

        $maxAttempts = (int) config('auth.otp.max_attempts', 5);
        $failure = null;
        $notRegistered = false;

        $result = DB::transaction(function () use ($phone, $destination, $otp, $token, $countryCode, $maxAttempts, $role, &$failure, &$notRegistered) {
            $record = OtpCode::lockForUpdate()
                ->where('phone', $phone)
                ->where('destination', $destination)
                ->where('token', $token)
                ->where('purpose', 'login')
                ->where('expires_at', '>', now())
                ->whereNull('used_at')
                ->first();

            if (! $record || ! $record->expires_at->isFuture()) {
                $failure = 'Invalid or expired OTP';

                return null;
            }

            if ($record->attempts >= $maxAttempts) {
                $record->delete();
                $failure = 'Invalid or expired OTP';

                return null;
            }

            if (! password_verify($otp, $record->otp)) {
                $record->increment('attempts');

                if ($record->attempts >= $maxAttempts) {
                    $record->delete();
                    $failure = 'Too many attempts. Please request a new OTP.';
                } else {
                    $failure = 'Invalid OTP';
                }

                return null;
            }

            // A failed verification must persist (attempts counter / invalidation)
            // even though verifyOtp reports the error to the caller, so the
            // increment and delete above run inside this committed transaction.

            if ($role !== null) {
                $user = $this->findUserWithRole($phone, $role);

                if (! $user) {
                    $notRegistered = true;

                    return null;
                }
            } else {
                $user = User::withTrashed()->where('phone', $phone)->first();
            }

            // The account's number must be the one the OTP was delivered to,
            // including the country, never just the same national digits.
            if ($user && PhoneNumber::normaliseCountryCode($user->country_code) !== $countryCode) {
                $failure = 'Invalid or expired OTP';

                return null;
            }

            if ($user && ($user->trashed() || ! $user->isActive())) {
                $failure = 'Account is not active';

                return null;
            }

            if (! $user) {
                $user = $this->createUserWithPhone($phone, $countryCode);
            }

            $record->update([
                'attempts' => $record->attempts + 1,
                'used_at' => now(),
            ]);

            $user->update([
                'phone_verified_at' => $user->phone_verified_at ?? now(),
                'is_verified' => true,
            ]);

            return $this->createSession($user);
        });

        if ($notRegistered) {
            throw new AccountNotRegisteredException('This phone number is not registered for this app. Please sign up first.');
        }

        if ($failure) {
            throw new \Exception($failure);
        }

        return $result;
    }

    /**
     * Find the existing account with this phone that holds the requested role.
     */
    private function findUserWithRole(string $phone, string $role): ?User
    {
        $slugs = self::OTP_LOGIN_ROLES[$role] ?? [];

        if ($slugs === []) {
            return null;
        }

        return User::withTrashed()
            ->where('phone', $phone)
            ->where(function ($query) use ($slugs) {
                $query->whereIn('user_type', $slugs)
                    ->orWhereHas('roles', fn ($roles) => $roles->whereIn('slug', $slugs));
            })
            ->first();
    }

    /**
     * Normalise a country code and reject any outside the configured allowlist,
     * so an OTP can never be routed to a number in an unsupported country.
     *
     * @throws PhoneVerificationException
     */
    public static function assertSupportedCountryCode(?string $countryCode): string
    {
        if (! PhoneNumber::isAllowedCountryCode($countryCode)) {
            throw new PhoneVerificationException('This country code is not supported.');
        }

        return PhoneNumber::normaliseCountryCode($countryCode);
    }

    /**
     * Whether registrations must prove control of the phone with an OTP.
     */
    public static function registrationRequiresPhoneOtp(): bool
    {
        return (bool) config('auth.registration.require_phone_otp', true);
    }

    /**
     * Consume an OTP proving the registrant controls the phone. Runs in its own
     * transaction so failed attempts persist even when registration aborts.
     * Accepts OTPs requested with the `verify` (registration) or `login` purpose.
     *
     * @throws PhoneVerificationException
     */
    public function assertPhoneVerified(string $phone, ?string $otp, ?string $token, ?string $countryCode = null): void
    {
        if (! self::registrationRequiresPhoneOtp()) {
            return;
        }

        $countryCode = self::assertSupportedCountryCode($countryCode);
        $phone = PhoneNumber::national($phone, $countryCode);
        $destination = $countryCode.$phone;

        if (! $otp || ! $token) {
            throw new PhoneVerificationException('Please verify your phone number with the OTP we sent.');
        }

        $maxAttempts = (int) config('auth.otp.max_attempts', 5);
        $failure = null;

        DB::transaction(function () use ($phone, $destination, $otp, $token, $maxAttempts, &$failure) {
            $record = OtpCode::lockForUpdate()
                ->where('phone', $phone)
                ->where('destination', $destination)
                ->where('token', $token)
                ->whereIn('purpose', ['verify', 'login'])
                ->where('expires_at', '>', now())
                ->whereNull('used_at')
                ->first();

            if (! $record || $record->attempts >= $maxAttempts) {
                $record?->delete();
                $failure = 'Invalid or expired OTP';

                return;
            }

            if (! password_verify($otp, $record->otp)) {
                $record->increment('attempts');

                if ($record->attempts >= $maxAttempts) {
                    $record->delete();
                }

                $failure = 'Invalid OTP';

                return;
            }

            $record->update(['attempts' => $record->attempts + 1, 'used_at' => now()]);
        });

        if ($failure) {
            throw new PhoneVerificationException($failure);
        }
    }

    public function register(array $data): array
    {
        if (empty($data['phone']) || empty($data['name'])) {
            throw new \Exception('Phone and name are required');
        }

        $data['country_code'] = self::assertSupportedCountryCode($data['country_code'] ?? null);
        $data['phone'] = PhoneNumber::national((string) $data['phone'], $data['country_code']);

        $this->assertCredentialsAvailable($data['phone'], $data['email'] ?? null);

        // An unknown referral code is reported before the OTP is used up.
        $this->customerReferrals->assertCodeUsableAtSignup($data['referral_code'] ?? null);

        // Verified outside the account transaction so failed attempts persist.
        $this->assertPhoneVerified($data['phone'], $data['otp'] ?? null, $data['otp_token'] ?? null, $data['country_code']);

        return DB::transaction(function () use ($data) {
            $this->assertCredentialsAvailable($data['phone'], $data['email'] ?? null);

            $user = User::create([
                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,
                'password' => $data['password'] ?? null,
                'auth_provider' => 'password',
                'country_code' => $data['country_code'],
                'referral_code' => $this->generateReferralCode(),
                'user_type' => 'customer',
                'is_active' => true,
                'phone_verified_at' => self::registrationRequiresPhoneOtp() ? now() : null,
                'is_verified' => self::registrationRequiresPhoneOtp(),
            ]);

            if (! empty($data['device_id'])) {
                $user->forceFill(['signup_device_id' => substr((string) $data['device_id'], 0, 100)])->save();
            }

            $this->walletService->ensureWallet($user, 'customer');
            $this->walletService->ensureWallet($user, 'platform');

            if (! empty($data['referral_code'])) {
                $this->customerReferrals->recordAtSignup($user, $data['referral_code'], $data['device_id'] ?? null, $data['ip'] ?? null);
            }

            return $this->createSession($user);
        });
    }

    /**
     * Reject a registration when either the phone or the email already belongs
     * to an account, including soft-deleted accounts. Never returns whether a
     * specific identifier is taken.
     */
    public static function assertCredentialsAvailable(string $phone, ?string $email = null, ?string $countryCode = null): void
    {
        $phone = PhoneNumber::national($phone, $countryCode);
        $phoneExists = User::withTrashed()->where('phone', $phone)->exists();
        $emailExists = ! empty($email) && User::withTrashed()->where('email', $email)->exists();

        if ($phoneExists || $emailExists) {
            throw new AccountAlreadyExistsException(self::ACCOUNT_ALREADY_EXISTS_MESSAGE);
        }
    }

    /**
     * Find or create a customer from verified Google ID token claims, then
     * issue the same Sanctum session as every other customer login.
     *
     * Linking rules, in order:
     *  1. A stored Google `sub` is the strongest match — log that user in.
     *  2. Otherwise an account holding the same email is linked rather than
     *     duplicated, but only when Google asserts the email is verified and
     *     only for customer accounts. An unverified Google email never links
     *     and never takes over an existing account.
     *  3. Otherwise a new customer is created.
     *
     * @param  array{sub:string,email:string,email_verified:bool,name:?string,picture:?string}  $claims
     */
    public function loginWithGoogleClaims(array $claims): array
    {
        return DB::transaction(function () use ($claims) {
            $sub = (string) $claims['sub'];
            $email = strtolower((string) $claims['email']);
            $emailVerified = (bool) $claims['email_verified'];

            $linked = User::where('google_sub', $sub)->first();

            if ($linked) {
                $this->assertGoogleAccountUsable($linked);

                return $this->createSession($linked);
            }

            $existing = User::withTrashed()->where('email', $email)->first();

            if ($existing) {
                return $this->linkGoogleToExistingAccount($existing, $claims);
            }

            if (! $emailVerified) {
                throw new GoogleTokenException('Google has not verified this email address. Please use your password to sign in.');
            }

            return $this->createSession($this->createUserWithGoogle($claims));
        });
    }

    /**
     * Attach a verified Google identity to an account that already exists,
     * refusing every case where the link could hand over someone else's
     * account or a non-customer account.
     *
     * @param  array{sub:string,email:string,email_verified:bool,name:?string,picture:?string}  $claims
     */
    private function linkGoogleToExistingAccount(User $existing, array $claims): array
    {
        $emailVerified = (bool) $claims['email_verified'];

        if (! $emailVerified) {
            throw new GoogleTokenException(
                'An account already exists with this email. Please sign in with your password to continue.'
            );
        }

        if ($existing->trashed() || ! $existing->isActive()) {
            throw new GoogleTokenException(
                'An account with this email is not active. Please sign in with your password or contact support.'
            );
        }

        if ($existing->user_type !== 'customer') {
            throw new GoogleTokenException(
                'This email is already in use by a non-customer account. Google sign-in is only available for customer accounts.'
            );
        }

        // The local address was never proven to belong to this account holder
        // (e.g. typed at registration or an unconfirmed change), so a Google
        // identity for it must not be attached to the account.
        if (! $existing->email_verified_at) {
            throw new GoogleTokenException(
                'An account already exists with this email but the email is not verified. Please sign in with your phone or password to continue.'
            );
        }

        if ($existing->google_sub && $existing->google_sub !== $claims['sub']) {
            throw new GoogleTokenException(
                'A different Google account is already linked to this profile. Please sign in with your password to continue.'
            );
        }

        $existing->update([
            'google_sub' => $claims['sub'],
            'google_linked_at' => $existing->google_linked_at ?? now(),
            'email_verified_at' => $existing->email_verified_at ?? now(),
            'is_verified' => true,
        ]);

        return $this->createSession($existing);
    }

    /**
     * Create a customer from verified Google claims. Google does not supply a
     * phone number, so the account starts without one and can be completed
     * later from the profile screen.
     *
     * @param  array{sub:string,email:string,email_verified:bool,name:?string,picture:?string}  $claims
     */
    private function createUserWithGoogle(array $claims): User
    {
        $email = strtolower((string) $claims['email']);
        $name = $claims['name'] ?: strstr($email, '@', true) ?: 'Customer';

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'phone' => null,
            'google_sub' => $claims['sub'],
            'auth_provider' => 'google',
            'google_linked_at' => now(),
            'avatar' => $this->safeAvatarUrl($claims['picture'] ?? null),
            'referral_code' => $this->generateReferralCode(),
            'user_type' => 'customer',
            'is_active' => true,
            'is_verified' => true,
            'email_verified_at' => now(),
        ]);

        $this->walletService->ensureWallet($user, 'customer');
        $this->walletService->ensureWallet($user, 'platform');

        return $user;
    }

    /**
     * Only accept an https avatar URL supplied by Google.
     */
    private function safeAvatarUrl(?string $picture): ?string
    {
        if (! is_string($picture) || $picture === '' || mb_strlen($picture) > 2048) {
            return null;
        }

        $scheme = strtolower((string) parse_url($picture, PHP_URL_SCHEME));

        return $scheme === 'https' ? $picture : null;
    }

    private function assertGoogleAccountUsable(User $user): void
    {
        if ($user->trashed() || ! $user->isActive()) {
            throw new GoogleTokenException('Account is not active');
        }

        if ($user->user_type !== 'customer') {
            throw new GoogleTokenException('Google sign-in is only available for customer accounts.');
        }
    }

    public function loginWithEmail(string $email, string $password): array
    {
        $user = User::where('email', $email)->first();

        if (! $user || ! password_verify($password, $user->password)) {
            throw new \Exception('Invalid credentials');
        }

        if (! $user->isActive()) {
            throw new \Exception('Account is not active');
        }

        return $this->createSession($user);
    }

    public function loginByPhone(string $phone, string $password, string $countryCode = '+91'): array
    {
        $countryCode = PhoneNumber::normaliseCountryCode($countryCode);
        $user = User::where('phone', PhoneNumber::national($phone, $countryCode))->first();

        if ($user && PhoneNumber::normaliseCountryCode($user->country_code) !== $countryCode) {
            $user = null;
        }

        if (! $user || ! password_verify($password, $user->password)) {
            throw new \Exception('Invalid credentials');
        }

        if (! $user->isActive()) {
            throw new \Exception('Account is not active');
        }

        return $this->createSession($user);
    }

    public function createSession(User $user): array
    {
        $user->update([
            'last_login_at' => now(),
            'last_login_ip' => request()->ip(),
        ]);

        $token = $user->createToken('auth_'.Str::random(8))->plainTextToken;

        $this->walletService->ensureWallet($user, 'customer');

        return [
            'user' => $user->load('roles'),
            'token' => $token,
            'expires_at' => $this->tokenExpiresAt()?->toISOString(),
        ];
    }

    private function tokenExpiresAt(): ?Carbon
    {
        $expiration = config('sanctum.expiration');

        return $expiration ? now()->addMinutes((int) $expiration) : null;
    }

    /**
     * Rotate an access token. The presented token may already be past the
     * Sanctum expiration, but only within the refresh grace window, and is
     * revoked as the new one is issued (single use).
     *
     * @return array{user: User, token: string, expires_at: ?string}
     *
     * @throws TokenRefreshException
     */
    public function refreshToken(?string $plainTextToken): array
    {
        $invalid = 'Session expired. Please sign in again.';

        if (! $plainTextToken) {
            throw new TokenRefreshException($invalid);
        }

        return DB::transaction(function () use ($plainTextToken, $invalid) {
            $found = PersonalAccessToken::findToken($plainTextToken);
            $accessToken = $found ? PersonalAccessToken::lockForUpdate()->find($found->getKey()) : null;

            if (! $accessToken) {
                throw new TokenRefreshException($invalid);
            }

            $user = $accessToken->tokenable;

            if (! $user instanceof User || $user->trashed() || ! $user->isActive()) {
                $accessToken->delete();

                throw new TokenRefreshException($invalid);
            }

            if ($accessToken->expires_at && $accessToken->expires_at->isPast()) {
                throw new TokenRefreshException($invalid);
            }

            $expiration = config('sanctum.expiration');
            $grace = (int) config('sanctum.refresh_grace_minutes', 0);

            if ($expiration && $accessToken->created_at->lte(now()->subMinutes((int) $expiration + $grace))) {
                throw new TokenRefreshException($invalid);
            }

            $newToken = $user->createToken(
                $accessToken->name,
                $accessToken->abilities ?? ['*'],
                $accessToken->expires_at,
            );

            // Keep the device's push registration bound to the live session.
            PushToken::query()
                ->where('personal_access_token_id', $accessToken->getKey())
                ->update(['personal_access_token_id' => $newToken->accessToken->getKey()]);

            $accessToken->delete();

            return [
                'user' => $user->load('roles'),
                'token' => $newToken->plainTextToken,
                'expires_at' => ($accessToken->expires_at ?? $this->tokenExpiresAt())?->toISOString(),
            ];
        });
    }

    public function logout(User $user, ?string $deviceId = null): void
    {
        // A partner or driver who signs out can no longer answer offers: take
        // them offline so dispatch moves on instead of waiting out timeouts.
        try {
            app(PartnerPresenceService::class)->goOffline($user);
        } catch (\Throwable $e) {
            report($e);
        }

        if ($deviceId) {
            $user->devices()->where('device_token', $deviceId)->delete();

            return;
        }

        // Revoke ONLY the access token used for the current request. Never
        // delete a different token (previously the token id was compared
        // against auth()->id(), which erased the wrong row).
        $user->currentAccessToken()?->delete();
    }

    public function registerDevice(User $user, array $data): UserDevice
    {
        return UserDevice::updateOrCreate(
            ['user_id' => $user->id, 'device_token' => $data['device_token']],
            [
                'device_type' => $data['device_type'] ?? 'web',
                'device_name' => $data['device_name'] ?? null,
                'platform' => $data['platform'] ?? null,
                'app_version' => $data['app_version'] ?? null,
                'is_active' => true,
                'last_seen_at' => now(),
            ]
        );
    }

    private function createUserWithPhone(string $phone, string $countryCode = '+91', ?string $name = null): User
    {
        return User::create([
            'name' => $name ?? 'User '.substr($phone, -4),
            'phone' => $phone,
            'auth_provider' => 'otp',
            'country_code' => PhoneNumber::normaliseCountryCode($countryCode),
            'referral_code' => $this->generateReferralCode(),
            'user_type' => 'customer',
            'is_active' => true,
        ]);
    }

    private function generateReferralCode(): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while (User::where('referral_code', $code)->exists());

        return $code;
    }
}
