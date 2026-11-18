<?php

namespace Tests\Feature\Notifications;

use App\Infrastructure\Providers\Otp\Msg91OtpProvider;
use App\Infrastructure\Providers\Push\FirebasePushProvider;
use App\Jobs\SyncOtpRequest;
use App\Models\PushToken;
use App\Models\User;
use App\Services\Notifications\FcmV1Sender;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\PushChannels;
use App\Services\Notifications\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PushProvidersTest extends TestCase
{
    use RefreshDatabase;

    public function test_expo_tokens_are_sent_through_exp_host_and_dead_tokens_disabled(): void
    {
        Http::fake([
            'exp.host/*' => Http::response(['data' => [
                ['status' => 'ok', 'id' => 'ticket-1'],
                ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']],
            ]]),
        ]);

        $user = User::factory()->create();
        $this->token($user, 'ExponentPushToken[live]', 'expo');
        $this->token($user, 'ExponentPushToken[dead]', 'expo');

        $sent = app(PushNotificationService::class)->sendToUser($user->id, 'Hi', 'There', ['event' => 'order.placed', 'order_id' => 5]);

        $this->assertSame(2, $sent);
        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return str_contains($request->url(), 'exp.host/--/api/v2/push/send')
                && $body[0]['to'] === 'ExponentPushToken[live]'
                && $body[0]['title'] === 'Hi'
                && $body[0]['data']['order_id'] === 5;
        });
        $this->assertNull(PushToken::where('token', 'ExponentPushToken[live]')->first()->disabled_at);
        $this->assertNotNull(PushToken::where('token', 'ExponentPushToken[dead]')->first()->disabled_at);
    }

    public function test_disabled_tokens_and_other_users_tokens_are_never_pushed(): void
    {
        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok']]])]);

        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->token($user, 'ExponentPushToken[off]', 'expo', disabled: true);
        $this->token($other, 'ExponentPushToken[other]', 'expo');

        $this->assertSame(0, app(PushNotificationService::class)->sendToUser($user->id, 'Hi', 'There'));
        Http::assertNothingSent();
    }

    public function test_dispatcher_writes_inbox_and_pushes_to_expo_device(): void
    {
        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok']]])]);
        $user = User::factory()->create();
        $this->token($user, 'ExponentPushToken[abc]', 'expo');

        app(NotificationDispatcher::class)->notify($user->id, 'order.delivered', ['order_number' => 'ORD_1'], ['reference' => ['order', 1]]);

        $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'title' => 'Order delivered', 'reference_type' => 'order', 'reference_id' => 1]);
        Http::assertSent(fn (Request $r) => $r->data()[0]['title'] === 'Order delivered'
            && str_contains($r->data()[0]['body'], 'ORD_1'));
    }

    public function test_fcm_v1_uses_service_account_oauth_and_caches_the_access_token(): void
    {
        $this->configureServiceAccount();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/demo/messages/1']),
        ]);

        $sender = new FcmV1Sender;
        $this->assertSame(1, $sender->send(['fcm-token-1'], 'Hello', 'World', ['order_id' => 9, 'nested' => ['a' => 1]]));
        $this->assertSame(1, $sender->send(['fcm-token-2'], 'Hello', 'Again'));

        Http::assertSentCount(3); // one OAuth exchange, two sends
        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'fcm.googleapis.com/v1/projects/demo-project/messages:send')) {
                return false;
            }

            return $r->hasHeader('Authorization', 'Bearer ya29.test')
                && $r->data()['message']['token'] === 'fcm-token-1'
                && $r->data()['message']['data']['order_id'] === '9'
                && $r->data()['message']['data']['nested'] === '{"a":1}';
        });
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth2.googleapis.com/token')
            && $r->data()['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
            && substr_count($r->data()['assertion'], '.') === 2);
    }

    public function test_fcm_unregistered_token_is_disabled(): void
    {
        $this->configureServiceAccount();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404),
        ]);
        $user = User::factory()->create();
        $this->token($user, 'stale-fcm', 'fcm');

        $provider = new FirebasePushProvider(['service' => 'push', 'credentials' => []]);
        $this->assertFalse($provider->sendPush(['stale-fcm'], 'T', 'B'));
        $this->assertNotNull(PushToken::where('token', 'stale-fcm')->first()->disabled_at);
    }

    public function test_fcm_without_credentials_sends_nothing(): void
    {
        config(['notifications.fcm.service_account' => null]);
        Http::fake();

        $provider = new FirebasePushProvider(['service' => 'push', 'credentials' => []]);

        $this->assertFalse($provider->sendPush(['tok'], 'T', 'B'));
        $this->assertFalse($provider->testConnection()['success']);
        Http::assertNothingSent();
    }

    public function test_push_token_registration_infers_provider_and_rejects_bad_input(): void
    {
        $user = User::factory()->create(['user_type' => 'driver']);

        $this->postJson('/api/v1/push-tokens', ['token' => 'x', 'platform' => 'ios'])->assertUnauthorized();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/push-tokens', ['token' => 'ExponentPushToken[drv]', 'platform' => 'android'])
            ->assertOk();
        $this->assertDatabaseHas('push_tokens', ['token' => 'ExponentPushToken[drv]', 'provider' => 'expo', 'app_id' => 'driver_app']);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/push-tokens', ['token' => 'fcm-1', 'platform' => 'android', 'provider' => 'fcm', 'app_id' => 'partner_app'])
            ->assertOk();
        $this->assertDatabaseHas('push_tokens', ['token' => 'fcm-1', 'provider' => 'fcm', 'app_id' => 'partner_app']);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/push-tokens', ['token' => 'y', 'platform' => 'ios', 'provider' => 'apns'])
            ->assertStatus(422);
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/push-tokens', ['token' => 'y', 'platform' => 'symbian'])
            ->assertStatus(422);
    }

    public function test_each_expo_app_can_register_with_the_app_id_it_sends(): void
    {
        $cases = [
            // [user_type, app_id the app sends, app_id stored]
            ['customer', 'customer_app', 'customer_app'],
            ['vendor', 'vendor_app', 'vendor_app'],
            ['delivery_partner', 'delivery_app', 'partner_app'],
            ['driver', 'delivery_app', 'driver_app'],
        ];

        foreach ($cases as $i => [$userType, $sent, $stored]) {
            $user = User::factory()->create(['user_type' => $userType]);
            $token = "ExponentPushToken[app{$i}]";

            $this->actingAs($user, 'sanctum')
                ->postJson('/api/v1/push-tokens', ['token' => $token, 'platform' => 'android', 'provider' => 'expo', 'app_id' => $sent])
                ->assertOk();

            $this->assertDatabaseHas('push_tokens', ['user_id' => $user->id, 'token' => $token, 'app_id' => $stored]);
        }
    }

    public function test_offer_and_new_order_pushes_use_the_apps_max_priority_channels(): void
    {
        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok']]])]);

        $partner = User::factory()->create(['user_type' => 'delivery_partner']);
        $this->token($partner, 'ExponentPushToken[partner]', 'expo', appId: 'partner_app');
        $vendor = User::factory()->create(['user_type' => 'vendor']);
        $this->token($vendor, 'ExponentPushToken[vendor]', 'expo', appId: 'vendor_app');
        $customer = User::factory()->create();
        $this->token($customer, 'ExponentPushToken[customer]', 'expo');

        $service = app(PushNotificationService::class);
        $service->sendToUser($partner->id, 'New delivery request', 'Go', ['event' => 'partner.offer_new']);
        $service->sendToUser($partner->id, 'Delivery completed', 'Done', ['event' => 'partner.delivery_completed']);
        $service->sendToUser($vendor->id, 'New order', 'Accept', ['event' => 'vendor.order_new']);
        $service->sendToUser($customer->id, 'Order placed', 'Yay', ['event' => 'order.placed']);

        $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0]->data()[0]);
        $byKey = fn (string $token, string $event) => $sent->first(fn ($m) => $m['to'] === $token && $m['data']['event'] === $event);

        $this->assertSame('offers', $byKey('ExponentPushToken[partner]', 'partner.offer_new')['channelId']);
        $this->assertSame('offer.wav', $byKey('ExponentPushToken[partner]', 'partner.offer_new')['sound']);
        $this->assertSame('default', $byKey('ExponentPushToken[partner]', 'partner.delivery_completed')['channelId']);
        $this->assertSame('new-orders', $byKey('ExponentPushToken[vendor]', 'vendor.order_new')['channelId']);
        $this->assertSame('new_order.wav', $byKey('ExponentPushToken[vendor]', 'vendor.order_new')['sound']);
        $this->assertSame('default', $byKey('ExponentPushToken[customer]', 'order.placed')['channelId']);
        $sent->each(fn ($m) => $this->assertArrayNotHasKey(PushChannels::DATA_CHANNEL_KEY, $m['data']));
    }

    public function test_fcm_message_carries_the_selected_android_channel(): void
    {
        $this->configureServiceAccount();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/demo/messages/1']),
        ]);

        (new FcmV1Sender)->send(['fcm-token'], 'New order', 'Accept', PushChannels::tag(['event' => 'vendor.order_new'], 'new-orders', 'new_order.wav'));

        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'fcm.googleapis.com')) {
                return false;
            }
            $message = $r->data()['message'];

            return $message['android']['notification']['channel_id'] === 'new-orders'
                && $message['android']['notification']['sound'] === 'new_order'
                && $message['apns']['payload']['aps']['sound'] === 'new_order.wav'
                && ! array_key_exists(PushChannels::DATA_CHANNEL_KEY, $message['data']);
        });
    }

    public function test_msg91_sms_needs_a_flow_id_and_sends_named_variables(): void
    {
        Queue::fake();

        $unconfigured = new Msg91OtpProvider(['service' => 'otp', 'credentials' => ['sender_id' => 'VOOKET']]);
        $this->assertFalse($unconfigured->send('9876543210', 'Your OTP is 482913', ['flow' => 'delivery_otp_flow_id', 'variables' => ['otp' => '482913']]));
        Queue::assertNothingPushed();

        $configured = new Msg91OtpProvider(['service' => 'otp', 'credentials' => ['sender_id' => 'VOOKET', 'delivery_otp_flow_id' => 'flow-123']]);
        $this->assertTrue($configured->send('9876543210', 'Your OTP is 482913', ['flow' => 'delivery_otp_flow_id', 'variables' => ['otp' => '482913', 'order_number' => 'ORD_1']]));

        Queue::assertPushed(SyncOtpRequest::class, fn (SyncOtpRequest $job) => $job->http['json']['flow_id'] === 'flow-123'
            && $job->http['json']['otp'] === '482913'
            && $job->http['json']['order_number'] === 'ORD_1'
            && str_contains($job->http['url'], '/api/v5/flow/'));
    }

    public function test_user_cannot_revoke_someone_elses_token(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $this->token($owner, 'owner-token', 'fcm');

        $this->actingAs($attacker, 'sanctum')
            ->deleteJson('/api/v1/push-tokens', ['token' => 'owner-token'])
            ->assertOk();

        $this->assertNull(PushToken::where('token', 'owner-token')->first()->disabled_at);
    }

    private function token(User $user, string $token, string $provider, bool $disabled = false, string $appId = 'customer_app'): PushToken
    {
        return PushToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'platform' => 'android',
            'provider' => $provider,
            'app_id' => $appId,
            'disabled_at' => $disabled ? now() : null,
        ]);
    }

    private function configureServiceAccount(): void
    {
        Cache::flush();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);

        config(['notifications.fcm.service_account' => json_encode([
            'type' => 'service_account',
            'project_id' => 'demo-project',
            'client_email' => 'push@demo-project.iam.gserviceaccount.com',
            'private_key' => $pem,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ])]);
    }
}
