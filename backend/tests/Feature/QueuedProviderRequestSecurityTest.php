<?php

namespace Tests\Feature;

use App\Jobs\SyncOtpRequest;
use App\Models\IntegrationSetting;
use App\Models\PushToken;
use App\Models\User;
use App\Services\Integration\IntegrationConfigResolver;
use App\Services\Integration\IntegrationManager;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Outbound provider jobs must not leave OTPs, recipients or provider
 * credentials readable in the jobs table, and must authenticate with the
 * credentials configured when the job runs.
 */
class QueuedProviderRequestSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '9000000451';

    private const OTP = '482913';

    private const ORIGINAL_AUTH_KEY = 'msg91-original-auth-key';

    private const ROTATED_AUTH_KEY = 'msg91-rotated-auth-key';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'integrations.mode' => 'test',
            'integrations.provider.otp' => 'msg91',
            'integrations.provider.push' => 'firebase',
            'queue.default' => 'database',
        ]);

        IntegrationSetting::create([
            'service' => 'otp',
            'provider' => 'msg91',
            'environment' => 'test',
            'is_enabled' => true,
            'credentials' => [
                'auth_key' => self::ORIGINAL_AUTH_KEY,
                'otp_template_id' => 'otp-template',
                'sender_id' => 'VOOKET',
            ],
        ]);

        app(IntegrationConfigResolver::class)->clear();
    }

    public function test_queued_otp_payload_is_encrypted_and_carries_no_otp_phone_or_auth_key(): void
    {
        app(IntegrationManager::class)->otp()->sendOtp(self::PHONE, self::OTP);

        $payload = DB::table('jobs')->value('payload');

        $this->assertNotNull($payload);
        $this->assertStringNotContainsString(self::OTP, $payload);
        $this->assertStringNotContainsString(self::PHONE, $payload);
        $this->assertStringNotContainsString(self::ORIGINAL_AUTH_KEY, $payload);

        $job = unserialize(Crypt::decrypt(json_decode($payload, true)['data']['command']));

        $this->assertInstanceOf(SyncOtpRequest::class, $job);
        $this->assertSame(self::OTP, $job->otp);
        $this->assertStringNotContainsString(self::ORIGINAL_AUTH_KEY, serialize($job));
    }

    public function test_otp_job_authenticates_with_the_auth_key_configured_when_it_runs(): void
    {
        Http::fake(['control.msg91.com/*' => Http::response(['type' => 'success'])]);

        app(IntegrationManager::class)->otp()->sendOtp(self::PHONE, self::OTP);

        $this->rotateOtpAuthKey();

        $this->artisan('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://control.msg91.com/api/v5/otp'
            && $request['authkey'] === self::ROTATED_AUTH_KEY
            && $request['otp'] === self::OTP
            && $request['mobile'] === '91'.self::PHONE);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_sms_flow_job_sends_the_auth_key_header_resolved_at_send_time(): void
    {
        Http::fake(['control.msg91.com/*' => Http::response(['type' => 'success'])]);

        app(IntegrationManager::class)->otp()->send(self::PHONE, 'Your order is on the way', ['flow_id' => 'flow-1']);

        $this->assertStringNotContainsString(self::ORIGINAL_AUTH_KEY, (string) DB::table('jobs')->value('payload'));

        $this->rotateOtpAuthKey();

        $this->artisan('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('authkey', self::ROTATED_AUTH_KEY)
            && ! array_key_exists('authkey', $request->data()));
    }

    public function test_push_job_payload_hides_the_service_account_and_device_token(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.queued', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/demo/messages/1']),
        ]);

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        config(['notifications.fcm.service_account' => null]);

        IntegrationSetting::create([
            'service' => 'push',
            'provider' => 'firebase',
            'environment' => 'test',
            'is_enabled' => true,
            'credentials' => [
                'project_id' => 'demo-project',
                'client_email' => 'push@demo-project.iam.gserviceaccount.com',
                'private_key' => $pem,
            ],
        ]);
        app(IntegrationConfigResolver::class)->clear('push');

        $user = User::factory()->create();
        PushToken::create([
            'user_id' => $user->id, 'token' => 'device-token-1', 'platform' => 'android',
            'provider' => 'fcm', 'app_id' => 'customer_app',
        ]);

        app(NotificationDispatcher::class)
            ->notify($user->id, 'order.ready', ['order_number' => 'ORD_1']);

        $payload = (string) DB::table('jobs')->value('payload');
        $this->assertNotSame('', $payload);
        $this->assertStringNotContainsString('PRIVATE KEY', $payload);
        $this->assertStringNotContainsString('device-token-1', $payload);

        $this->artisan('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'fcm.googleapis.com/v1/projects/demo-project/messages:send')
            && $request->hasHeader('Authorization', 'Bearer ya29.queued')
            && $request['message']['token'] === 'device-token-1');
    }

    private function rotateOtpAuthKey(): void
    {
        IntegrationSetting::where('service', 'otp')->firstOrFail()->update([
            'credentials' => [
                'auth_key' => self::ROTATED_AUTH_KEY,
                'otp_template_id' => 'otp-template',
                'sender_id' => 'VOOKET',
            ],
        ]);

        app(IntegrationConfigResolver::class)->clear('otp');
    }
}
