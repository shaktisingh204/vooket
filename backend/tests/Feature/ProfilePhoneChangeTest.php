<?php

namespace Tests\Feature;

use App\Models\OtpCode;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfilePhoneChangeTest extends TestCase
{
    use RefreshDatabase;

    private function seedOtp(string $phone, string $otp = '123456', string $purpose = 'verify', string $token = 'phone-token'): OtpCode
    {
        return OtpCode::create([
            'phone' => $phone,
            'destination' => '+91'.$phone,
            'otp' => bcrypt($otp),
            'purpose' => $purpose,
            'token' => $token,
            'attempts' => 0,
            'expires_at' => now()->addMinutes(10),
        ]);
    }

    public function test_send_otp_issues_a_verify_token_for_a_free_number(): void
    {
        $user = User::factory()->create(['phone' => '9000000101']);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/profile/phone/otp', ['phone' => '9000000102', 'country_code' => '+91'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token', 'expires_at']]);

        $this->assertDatabaseHas('otp_codes', ['phone' => '9000000102', 'purpose' => 'verify']);
    }

    public function test_send_otp_rejects_a_number_owned_by_another_account(): void
    {
        User::factory()->create(['phone' => '9000000202']);
        $user = User::factory()->create(['phone' => '9000000201']);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/profile/phone/otp', ['phone' => '9000000202'])
            ->assertStatus(422);

        $this->assertDatabaseMissing('otp_codes', ['phone' => '9000000202']);
    }

    public function test_verified_otp_changes_the_phone(): void
    {
        $user = User::factory()->create(['phone' => '9000000301']);
        Sanctum::actingAs($user);
        $this->seedOtp('9000000302');

        $this->postJson('/api/v1/profile/phone', [
            'phone' => '9000000302',
            'country_code' => '+91',
            'otp' => '123456',
            'token' => 'phone-token',
        ])->assertOk()->assertJsonPath('data.phone', '9000000302');

        $user->refresh();
        $this->assertSame('9000000302', $user->phone);
        $this->assertNotNull($user->phone_verified_at);
        $this->assertNotNull(OtpCode::where('phone', '9000000302')->first()->used_at);
    }

    public function test_wrong_otp_does_not_change_the_phone(): void
    {
        $user = User::factory()->create(['phone' => '9000000401']);
        Sanctum::actingAs($user);
        $this->seedOtp('9000000402');

        $this->postJson('/api/v1/profile/phone', [
            'phone' => '9000000402',
            'otp' => '000000',
            'token' => 'phone-token',
        ])->assertStatus(422);

        $this->assertSame('9000000401', $user->fresh()->phone);
    }

    public function test_login_otp_cannot_be_used_to_change_phone(): void
    {
        $user = User::factory()->create(['phone' => '9000000501']);
        Sanctum::actingAs($user);
        $this->seedOtp('9000000502', purpose: 'login');

        $this->postJson('/api/v1/profile/phone', [
            'phone' => '9000000502',
            'otp' => '123456',
            'token' => 'phone-token',
        ])->assertStatus(422);

        $this->assertSame('9000000501', $user->fresh()->phone);
    }

    public function test_phone_change_requires_authentication(): void
    {
        $this->postJson('/api/v1/profile/phone', [
            'phone' => '9000000602',
            'otp' => '123456',
            'token' => 'phone-token',
        ])->assertUnauthorized();
    }

    public function test_reset_link_defaults_to_app_deep_link(): void
    {
        $user = User::factory()->create(['email' => 'deep@example.com']);

        $mail = (new ResetPasswordNotification('raw-token'))->toMail($user);

        $this->assertSame('superbasket://reset?token=raw-token&email=deep%40example.com', $mail->actionUrl);
    }

    public function test_reset_link_uses_configured_password_reset_url(): void
    {
        config(['frontend.password_reset_url' => 'https://app.example.com/reset?src=mail']);
        $user = User::factory()->create(['email' => 'cfg@example.com']);

        $mail = (new ResetPasswordNotification('raw-token'))->toMail($user);

        $this->assertSame('https://app.example.com/reset?src=mail&token=raw-token&email=cfg%40example.com', $mail->actionUrl);
    }
}
