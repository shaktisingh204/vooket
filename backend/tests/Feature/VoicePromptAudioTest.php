<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\VoicePromptAudio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VoicePromptAudioTest extends TestCase
{
    use RefreshDatabase;

    public function test_uploads_multiple_clips_in_one_request(): void
    {
        Storage::fake('public');
        $this->asAdmin();

        $resp = $this->postJson('/api/v1/admin/voice-prompts', [
            'event' => 'order.placed',
            'audience' => VoicePromptAudio::AUDIENCE_VENDOR,
            'label' => 'New order chime',
            'files' => [
                UploadedFile::fake()->create('a.mp3', 100, 'audio/mpeg'),
                UploadedFile::fake()->create('b.mp3', 100, 'audio/mpeg'),
                UploadedFile::fake()->create('c.mp3', 100, 'audio/mpeg'),
            ],
        ])->assertCreated();

        $resp->assertJsonCount(3, 'data.audios');
        $this->assertSame(3, VoicePromptAudio::count());
        $this->assertSame(['New order chime #1', 'New order chime #2', 'New order chime #3'],
            VoicePromptAudio::orderBy('sort_order')->pluck('label')->all());
    }

    public function test_public_index_returns_only_active_clips_for_an_event(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        VoicePromptAudio::create([
            'event' => 'order.placed', 'audience' => 'vendor', 'label' => 'ok',
            'audio_url' => 'https://x/y.mp3', 'is_active' => true,
        ]);
        VoicePromptAudio::create([
            'event' => 'order.placed', 'audience' => 'vendor', 'label' => 'off',
            'audio_url' => 'https://x/z.mp3', 'is_active' => false,
        ]);

        $resp = $this->getJson('/api/v1/voice-prompts?event=order.placed&audience=vendor')->assertOk();
        $resp->assertJsonCount(1, 'data.audios');
        $resp->assertJsonPath('data.audios.0.label', 'ok');
    }

    public function test_rejects_non_audio_file(): void
    {
        Storage::fake('public');
        $this->asAdmin();

        $this->postJson('/api/v1/admin/voice-prompts', [
            'event' => 'order.placed',
            'audience' => 'vendor',
            'label' => 'bad',
            'files' => [UploadedFile::fake()->create('a.exe', 100, 'application/octet-stream')],
        ])->assertStatus(422);
    }

    public function test_delete_removes_row(): void
    {
        Storage::fake('public');
        $this->asAdmin();

        $audio = VoicePromptAudio::create([
            'event' => 'order.placed', 'audience' => 'vendor', 'label' => 'x',
            'audio_url' => rtrim(config('app.url'), '/').'/storage/voice-prompts/x.mp3',
            'is_active' => true,
        ]);

        $this->deleteJson("/api/v1/admin/voice-prompts/{$audio->id}")->assertOk();
        $this->assertDatabaseMissing('voice_prompt_audios', ['id' => $audio->id]);
    }

    private function asAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super admin', 'description' => 'Super admin', 'is_system' => true]);
        $admin->roles()->syncWithoutDetaching([$role->id]);

        Sanctum::actingAs($admin);

        return $admin;
    }
}
