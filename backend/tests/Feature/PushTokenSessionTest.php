<?php

namespace Tests\Feature;

use App\Models\PushToken;
use App\Models\User;
use App\Services\Notifications\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * A push token is bound to the session that registered it: once that session
 * ends server-side (logout, revoke-all, expiry beyond the refresh grace) the
 * device stops receiving the account's pushes, even if the app never called
 * DELETE /push-tokens (e.g. the session ended through a 401).
 */
class PushTokenSessionTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE = 'ExponentPushToken[session-device]';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok']]])]);
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function registerDevice(): array
    {
        $user = User::factory()->create();
        $bearer = $user->createToken('customer_app', ['*'], now()->addDays(30))->plainTextToken;

        $this->withToken($bearer)->postJson('/api/v1/push-tokens', [
            'token' => self::DEVICE,
            'platform' => 'android',
            'provider' => 'expo',
            'app_id' => 'customer_app',
        ])->assertOk();
        $this->app['auth']->forgetGuards();

        return [$user, $bearer];
    }

    private function pushTo(User $user): int
    {
        return app(PushNotificationService::class)->sendToUser($user->id, 'Order delivered', 'Enjoy');
    }

    public function test_registration_binds_the_token_to_the_current_session(): void
    {
        [$user, $bearer] = $this->registerDevice();

        $pat = PersonalAccessToken::findToken($bearer);
        $this->assertSame($pat->id, (int) PushToken::where('token', self::DEVICE)->value('personal_access_token_id'));
        $this->assertSame(1, $this->pushTo($user));
    }

    public function test_revoking_the_session_stops_pushes_to_the_device(): void
    {
        [$user] = $this->registerDevice();

        // e.g. password reset / revoke-all sessions from another device.
        $user->tokens()->delete();

        $this->assertSame(0, $this->pushTo($user));
        Http::assertNothingSent();
    }

    public function test_logout_without_unregistering_stops_pushes(): void
    {
        [$user, $bearer] = $this->registerDevice();

        $this->withToken($bearer)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame(0, $this->pushTo($user));
    }

    public function test_session_past_the_refresh_grace_window_stops_pushes(): void
    {
        [$user, $bearer] = $this->registerDevice();

        $minutes = (int) config('sanctum.expiration') + (int) config('sanctum.refresh_grace_minutes') + 1;
        PersonalAccessToken::findToken($bearer)->forceFill(['created_at' => now()->subMinutes($minutes)])->save();

        $this->assertSame(0, $this->pushTo($user));
    }

    public function test_token_refresh_keeps_the_device_bound_to_the_new_session(): void
    {
        [$user, $bearer] = $this->registerDevice();

        $newBearer = $this->withToken($bearer)->postJson('/api/v1/auth/refresh')
            ->assertOk()
            ->json('data.token');

        $newPat = PersonalAccessToken::findToken($newBearer);
        $this->assertSame($newPat->id, (int) PushToken::where('token', self::DEVICE)->value('personal_access_token_id'));
        $this->assertSame(1, $this->pushTo($user));
    }
}
