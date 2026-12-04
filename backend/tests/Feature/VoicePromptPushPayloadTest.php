<?php

namespace Tests\Feature;

use App\Models\PushToken;
use App\Models\Role;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R4-6 voice prompts: the push payload carries the canonical lifecycle key as
 * `data.event`, and admin voice-prompt uploads validate against that same
 * canonical key list (NotificationTemplateCatalog::keys()).
 */
class VoicePromptPushPayloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_push_payload_carries_data_event_matching_the_dispatcher_key(): void
    {
        // The mobile push payload always carries `data.event` so the
        // voice-prompt handler on each app can look up the clip to play.
        // Expo takes the ['data' => ...] key straight through in its message
        // body, so a POST to exp.host exposes it for assertion.
        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok']]])]);

        $user = User::factory()->create();
        PushToken::create([
            'user_id' => $user->id,
            'token' => 'ExponentPushToken[case1]',
            'platform' => 'android',
            'provider' => 'expo',
            'app_id' => 'customer_app',
        ]);

        app(NotificationDispatcher::class)->deliver(
            $user->id,
            'order.placed',
            ['order_number' => 'ORD_1'],
            ['reference' => ['order', 7]],
        );

        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'exp.host')) {
                return false;
            }
            $message = $r->data()[0] ?? [];
            $data = $message['data'] ?? [];

            return ($data['event'] ?? null) === 'order.placed'
                && (int) ($data['order_id'] ?? 0) === 7;
        });
    }

    public function test_admin_rejects_unknown_voice_prompt_event(): void
    {
        Storage::fake('public');
        $this->asAdmin();

        $this->postJson('/api/v1/admin/voice-prompts', [
            'event' => 'order.unknown',
            'audience' => 'vendor',
            'label' => 'bad',
            'files' => [UploadedFile::fake()->create('a.mp3', 100, 'audio/mpeg')],
        ])->assertStatus(422);
    }

    public function test_admin_accepts_renamed_canonical_event(): void
    {
        Storage::fake('public');
        $this->asAdmin();

        $this->postJson('/api/v1/admin/voice-prompts', [
            'event' => 'order.prepared',
            'audience' => 'vendor',
            'label' => 'prep ding',
            'files' => [UploadedFile::fake()->create('a.mp3', 100, 'audio/mpeg')],
        ])->assertCreated();
    }

    private function asAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $role = Role::firstOrCreate(
            ['slug' => 'super_admin'],
            ['name' => 'Super admin', 'description' => 'Super admin', 'is_system' => true],
        );
        $admin->roles()->syncWithoutDetaching([$role->id]);
        Sanctum::actingAs($admin);

        return $admin;
    }
}
