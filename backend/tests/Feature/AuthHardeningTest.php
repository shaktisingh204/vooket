<?php

namespace Tests\Feature;

use App\Infrastructure\Interfaces\SmsProviderInterface;
use App\Models\OtpCode;
use App\Models\Role;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\EmailChangeVerificationNotification;
use App\Providers\AppServiceProvider;
use App\Services\WalletService;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const OTP = '123456';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['customer', 'driver', 'delivery_partner', 'vendor', 'dark_store_staff'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
        }
    }

    // ---------------------------------------------------------------- token expiry / refresh

    public function test_tokens_expire_after_the_configured_lifetime(): void
    {
        config(['sanctum.expiration' => 60]);
        $user = $this->customer('9000001001');
        $token = $user->createToken('auth')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/profile')->assertOk();

        $this->travel(61)->minutes();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/profile')->assertStatus(401);
    }

    public function test_refresh_rotates_an_expired_token_within_the_grace_window(): void
    {
        config(['sanctum.expiration' => 60, 'sanctum.refresh_grace_minutes' => 120]);
        $user = $this->customer('9000001002');
        $old = $user->createToken('auth')->plainTextToken;

        $this->travel(90)->minutes();

        $res = $this->withToken($old)->postJson('/api/v1/auth/refresh');

        $res->assertOk()->assertJsonPath('data.user.id', $user->id);
        $new = $res->json('data.token');
        $this->assertNotSame($old, $new);
        $this->assertNull(PersonalAccessToken::findToken($old), 'The refreshed token must be revoked.');

        $this->app['auth']->forgetGuards();
        $this->withToken($new)->getJson('/api/v1/profile')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($old)->postJson('/api/v1/auth/refresh')->assertStatus(401);
    }

    public function test_refresh_rejects_tokens_past_the_grace_window_and_unknown_tokens(): void
    {
        config(['sanctum.expiration' => 60, 'sanctum.refresh_grace_minutes' => 60]);
        $user = $this->customer('9000001003');
        $old = $user->createToken('auth')->plainTextToken;

        $this->travel(121)->minutes();

        $this->withToken($old)->postJson('/api/v1/auth/refresh')->assertStatus(401);
        $this->withToken('1|not-a-real-token')->postJson('/api/v1/auth/refresh')->assertStatus(401);
        $this->postJson('/api/v1/auth/refresh')->assertStatus(401);
    }

    public function test_refresh_is_refused_for_a_deactivated_account(): void
    {
        $user = $this->customer('9000001004');
        $token = $user->createToken('auth')->plainTextToken;
        $user->update(['is_active' => false]);

        $this->withToken($token)->postJson('/api/v1/auth/refresh')->assertStatus(401);
    }

    // ---------------------------------------------------------------- registration requires OTP

    public function test_customer_registration_requires_a_valid_phone_otp(): void
    {
        config(['auth.registration.require_phone_otp' => true]);

        $this->postJson('/api/v1/auth/register', $this->customerPayload('9000001101'))
            ->assertStatus(422)->assertJsonValidationErrors(['otp', 'otp_token']);

        $this->createOtp('9000001101', 'verify', 'reg-token');

        $this->postJson('/api/v1/auth/register', $this->customerPayload('9000001101', [
            'otp' => '654321', 'otp_token' => 'reg-token',
        ]))->assertStatus(422);

        $this->assertSame(0, User::where('phone', '9000001101')->count());
        $this->assertSame(1, OtpCode::where('token', 'reg-token')->value('attempts'), 'A failed attempt must persist.');
    }

    public function test_customer_registration_succeeds_with_a_verified_otp_and_consumes_it(): void
    {
        config(['auth.registration.require_phone_otp' => true]);
        $this->createOtp('9000001102', 'verify', 'reg-token-ok');

        $res = $this->postJson('/api/v1/auth/register', $this->customerPayload('9000001102', [
            'otp' => self::OTP, 'otp_token' => 'reg-token-ok',
        ]));

        $res->assertCreated();
        $this->assertNotNull(User::where('phone', '9000001102')->value('phone_verified_at'));
        $this->assertNotNull(OtpCode::where('token', 'reg-token-ok')->value('used_at'));
    }

    public function test_an_otp_for_another_phone_cannot_register_a_victims_number(): void
    {
        config(['auth.registration.require_phone_otp' => true]);
        $this->createOtp('9000001103', 'verify', 'attacker-token');

        $this->postJson('/api/v1/auth/register', $this->customerPayload('9000001199', [
            'otp' => self::OTP, 'otp_token' => 'attacker-token',
        ]))->assertStatus(422);

        $this->assertSame(0, User::where('phone', '9000001199')->count());
    }

    public function test_public_config_publishes_the_registration_otp_switch_and_the_server_enforces_it(): void
    {
        config(['auth.registration.require_phone_otp' => true]);

        $this->getJson('/api/v1/app-config')->assertOk()
            ->assertJsonPath('data.otp.registration_required', true);

        // A client that ignores the switch still cannot skip the OTP.
        $this->postJson('/api/v1/auth/register', $this->customerPayload('9000001106'))
            ->assertStatus(422)->assertJsonValidationErrors(['otp', 'otp_token']);
        $this->assertSame(0, User::where('phone', '9000001106')->count());

        config(['auth.registration.require_phone_otp' => false]);

        $this->getJson('/api/v1/app-config')->assertOk()
            ->assertJsonPath('data.otp.registration_required', false);

        // Demo mode: sign-up without an OTP works, but the phone is not
        // marked verified because nothing proved it.
        $this->postJson('/api/v1/auth/register', $this->customerPayload('9000001106'))->assertCreated();
        $user = User::where('phone', '9000001106')->firstOrFail();
        $this->assertNull($user->phone_verified_at);
        $this->assertFalse((bool) $user->is_verified);
    }

    public function test_registration_otp_is_required_when_the_switch_is_unset(): void
    {
        config(['auth.registration' => []]);

        $this->getJson('/api/v1/app-config')->assertOk()
            ->assertJsonPath('data.otp.registration_required', true);
        $this->postJson('/api/v1/auth/register', $this->customerPayload('9000001107'))
            ->assertStatus(422)->assertJsonValidationErrors(['otp', 'otp_token']);
    }

    public function test_partner_and_vendor_registration_require_a_phone_otp(): void
    {
        config(['auth.registration.require_phone_otp' => true]);

        $this->postJson('/api/v1/auth/partner/register', ['role' => 'driver', 'phone' => '9000001104'])
            ->assertStatus(422)->assertJsonValidationErrors(['otp', 'otp_token']);

        $this->postJson('/api/v1/auth/vendor/register', ['vendor_type' => 'grocery', 'phone' => '9000001105'])
            ->assertStatus(422)->assertJsonValidationErrors(['otp', 'otp_token']);
    }

    // ---------------------------------------------------------------- email change

    public function test_email_change_stays_pending_until_the_code_is_confirmed(): void
    {
        Notification::fake();
        $user = $this->customer('9000001201', ['email' => 'old@example.com', 'email_verified_at' => now()]);

        $res = $this->actingAs($user)->putJson('/api/v1/profile', ['email' => 'New@Example.com']);

        $res->assertOk()->assertJsonPath('data.email_verification_required', true);
        $user->refresh();
        $this->assertSame('old@example.com', $user->email);
        $this->assertSame('new@example.com', $user->pending_email);
        $this->assertArrayNotHasKey('pending_email_code', $res->json('data'));

        $code = null;
        Notification::assertSentOnDemand(EmailChangeVerificationNotification::class, function ($notification, $channels, $notifiable) use (&$code) {
            $code = $notification->code;

            return $notifiable->routes['mail'] === 'new@example.com';
        });

        $this->actingAs($user)->postJson('/api/v1/profile/email/verify', ['code' => $code])->assertOk();

        $user->refresh();
        $this->assertSame('new@example.com', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->pending_email);
    }

    public function test_wrong_or_expired_email_change_code_is_rejected(): void
    {
        $user = $this->customer('9000001202', ['email' => 'old2@example.com']);
        $user->forceFill([
            'pending_email' => 'target@example.com',
            'pending_email_code' => Hash::make('111111'),
            'pending_email_expires_at' => now()->addMinutes(30),
        ])->save();

        $this->actingAs($user)->postJson('/api/v1/profile/email/verify', ['code' => '222222'])->assertStatus(422);

        $this->travel(31)->minutes();
        $this->actingAs($user)->postJson('/api/v1/profile/email/verify', ['code' => '111111'])->assertStatus(422);

        $this->assertSame('old2@example.com', $user->fresh()->email);
    }

    // ---------------------------------------------------------------- E.164

    public function test_otp_sms_is_addressed_in_e164_with_the_default_country_code(): void
    {
        $sent = [];
        $this->app->instance(SmsProviderInterface::class, new class($sent) implements SmsProviderInterface
        {
            public function __construct(public array &$sent) {}

            public function send(string $phoneNumber, string $message, array $options = []): bool
            {
                return true;
            }

            public function sendOtp(string $phoneNumber, string $otp): bool
            {
                $this->sent[] = $phoneNumber;

                return true;
            }
        });

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210'])->assertOk();

        $this->assertSame(['+919876543210'], $sent);
    }

    public function test_phone_number_normalisation(): void
    {
        $this->assertSame('+919876543210', PhoneNumber::toE164('9876543210'));
        $this->assertSame('+919876543210', PhoneNumber::toE164('09876543210'));
        $this->assertSame('+919876543210', PhoneNumber::toE164('919876543210'));
        $this->assertSame('+919876543210', PhoneNumber::toE164('+91 98765 43210'));
        $this->assertSame('+14155550123', PhoneNumber::toE164('4155550123', '+1'));
        $this->assertSame('919876543210', PhoneNumber::toProviderDigits('9876543210'));
    }

    // ---------------------------------------------------------------- throttles

    public function test_otp_send_is_capped_per_phone_across_ips(): void
    {
        config(['auth.otp.resend_cooldown_seconds' => 0]);
        $this->app['config']->set('auth.otp.throttle.send_per_phone', ['max' => 2, 'decay_minutes' => 60]);
        $this->refreshRateLimiters();

        foreach (['10.0.0.1', '10.0.0.2'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/v1/auth/otp/send', ['phone' => '9000001301'])->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])
            ->postJson('/api/v1/auth/otp/send', ['phone' => '9000001301'])->assertStatus(429);
    }

    public function test_geocode_proxy_is_throttled(): void
    {
        $this->app['config']->set('auth.rate_limits.geocode', ['max' => 1, 'decay_minutes' => 1]);
        $this->refreshRateLimiters();

        $this->getJson('/api/v1/geocode/search');
        $this->getJson('/api/v1/geocode/search')->assertStatus(429);
    }

    // ---------------------------------------------------------------- role-aware OTP login (C9)

    public function test_driver_can_log_in_with_role_scoped_otp(): void
    {
        $driver = $this->customer('9000001401', ['user_type' => 'driver']);
        $driver->roles()->attach(Role::where('slug', 'driver')->value('id'));
        $this->createOtp('9000001401', 'login', 'driver-token');

        $res = $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '9000001401', 'otp' => self::OTP, 'token' => 'driver-token', 'role' => 'driver',
        ]);

        $res->assertOk()->assertJsonPath('data.user.id', $driver->id);
    }

    public function test_role_scoped_otp_login_never_creates_an_account_or_crosses_roles(): void
    {
        $this->createOtp('9000001402', 'login', 'nobody-token');

        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '9000001402', 'otp' => self::OTP, 'token' => 'nobody-token', 'role' => 'delivery_partner',
        ])->assertStatus(404);
        $this->assertSame(0, User::where('phone', '9000001402')->count());

        $this->customer('9000001403');
        $this->createOtp('9000001403', 'login', 'customer-token');

        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '9000001403', 'otp' => self::OTP, 'token' => 'customer-token', 'role' => 'vendor',
        ])->assertStatus(404);

        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '9000001403', 'otp' => self::OTP, 'token' => 'customer-token', 'role' => 'super_admin',
        ])->assertStatus(422);
    }

    // ---------------------------------------------------------------- account deletion (C1)

    public function test_account_deletion_anonymises_pii_revokes_tokens_and_keeps_financial_records(): void
    {
        $user = $this->customer('9000001501', ['email' => 'gone@example.com']);
        $wallet = app(WalletService::class)->ensureWallet($user, 'customer');
        $token = $user->createToken('auth')->plainTextToken;

        $this->withToken($token)->deleteJson('/api/v1/profile', ['reason' => 'No longer needed'])->assertOk();

        $deleted = User::withTrashed()->find($user->id);
        $this->assertTrue($deleted->trashed());
        $this->assertNull($deleted->email);
        $this->assertNull($deleted->phone);
        $this->assertSame('Deleted User', $deleted->name);
        $this->assertSame('No longer needed', $deleted->deletion_reason);
        $this->assertNotNull($deleted->anonymized_at);
        $this->assertSame(0, $deleted->tokens()->count());
        $this->assertTrue(Wallet::whereKey($wallet->id)->where('user_id', $user->id)->exists());

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/profile')->assertStatus(401);

        // The phone can register a fresh account afterwards.
        $this->postJson('/api/v1/auth/register', $this->customerPayload('9000001501'))->assertCreated();
    }

    public function test_account_deletion_requires_authentication(): void
    {
        $this->deleteJson('/api/v1/profile')->assertStatus(401);
    }

    // ---------------------------------------------------------------- helpers

    private function customer(string $phone, array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Test User',
            'phone' => $phone,
            'password' => Hash::make('secret123'),
            'user_type' => 'customer',
            'is_active' => true,
        ], $attributes));
    }

    private function customerPayload(string $phone, array $overrides = []): array
    {
        return array_merge([
            'name' => 'New Customer',
            'phone' => $phone,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ], $overrides);
    }

    private function createOtp(string $phone, string $purpose, string $token): OtpCode
    {
        return OtpCode::create([
            'phone' => $phone,
            'destination' => '+91'.$phone,
            'otp' => bcrypt(self::OTP),
            'purpose' => $purpose,
            'token' => $token,
            'expires_at' => now()->addMinutes(10),
        ]);
    }

    private function refreshRateLimiters(): void
    {
        (new \ReflectionMethod(AppServiceProvider::class, 'configureAuthRateLimiters'))
            ->invoke(new AppServiceProvider($this->app));
    }
}
