<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\VoicePromptAudio;
use App\Services\Notifications\NotificationTemplateCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin-facing CRUD for {@see VoicePromptAudio}. Shakti's R4-6 ask: let an
 * admin upload a few alternative voice clips per event so the vendor or
 * delivery-partner app can offer 2-3 options the user picks from.
 *
 * Uploads support multiple files in one request so an admin can select the
 * whole set in one go.
 */
class VoicePromptAudioController extends BaseController
{
    /**
     * Accept at most this many files in a single upload request. Guards
     * against an admin accidentally bulk-uploading a folder.
     */
    private const MAX_FILES_PER_UPLOAD = 10;

    public function index(Request $request): JsonResponse
    {
        $audios = VoicePromptAudio::query()
            ->when($request->filled('event'), fn ($q) => $q->where('event', $request->string('event')))
            ->when($request->filled('audience'), fn ($q) => $q->where('audience', $request->string('audience')))
            ->when($request->filled('locale'), fn ($q) => $q->where('locale', $request->string('locale')))
            ->when(! $request->boolean('include_inactive'), fn ($q) => $q->where('is_active', true))
            ->orderBy('event')
            ->orderBy('audience')
            ->orderBy('sort_order')
            ->get();

        return $this->success([
            'audios' => $audios,
            'audiences' => VoicePromptAudio::audiences(),
            // admin-web renders a dropdown of the canonical notification keys
            // an admin may upload audio for.
            'available_events' => NotificationTemplateCatalog::keys(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'event' => ['required', 'string', Rule::in(NotificationTemplateCatalog::keys())],
            'audience' => 'required|string|in:'.implode(',', VoicePromptAudio::audiences()),
            'locale' => 'nullable|string|max:8',
            'label' => 'required|string|max:120',
            'files' => 'required|array|min:1|max:'.self::MAX_FILES_PER_UPLOAD,
            'files.*' => 'required|file|mimetypes:audio/mpeg,audio/mp3,audio/mp4,audio/wav,audio/x-wav,audio/ogg,audio/webm,audio/aac,audio/x-m4a|max:4096',
            'sort_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $created = [];

        foreach ($request->file('files') as $index => $file) {
            $path = $file->store('voice-prompts', 'public');
            $suffix = count($request->file('files')) > 1 ? ' #'.($index + 1) : '';

            $created[] = VoicePromptAudio::create([
                'event' => $data['event'],
                'audience' => $data['audience'],
                'locale' => $data['locale'] ?? null,
                'label' => $data['label'].$suffix,
                'audio_url' => $this->audioUrl($path),
                'sort_order' => ($data['sort_order'] ?? 0) + $index,
                'is_active' => $data['is_active'] ?? true,
                'uploaded_by' => $request->user()?->id,
            ]);
        }

        return $this->success(['audios' => $created], count($created).' audio(s) uploaded', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $audio = VoicePromptAudio::find($id);

        if (! $audio) {
            return $this->error('Voice prompt not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'event' => ['sometimes', 'string', Rule::in(NotificationTemplateCatalog::keys())],
            'audience' => 'sometimes|string|in:'.implode(',', VoicePromptAudio::audiences()),
            'locale' => 'sometimes|nullable|string|max:8',
            'label' => 'sometimes|string|max:120',
            'sort_order' => 'sometimes|integer|min:0',
            'is_active' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $audio->update($validator->validated());

        return $this->success(['audio' => $audio->fresh()], 'Voice prompt updated');
    }

    public function destroy(int $id): JsonResponse
    {
        $audio = VoicePromptAudio::find($id);

        if (! $audio) {
            return $this->error('Voice prompt not found', null, 404);
        }

        $this->deleteStoredFile($audio->audio_url);
        $audio->delete();

        return $this->success(null, 'Voice prompt deleted');
    }

    private function audioUrl(string $path): string
    {
        return rtrim(config('app.url'), '/').'/storage/'.$path;
    }

    /**
     * Best-effort cleanup of the file on disk. A missing or renamed file is
     * not an error — the row is still deleted.
     */
    private function deleteStoredFile(string $url): void
    {
        $prefix = rtrim(config('app.url'), '/').'/storage/';

        if (! str_starts_with($url, $prefix)) {
            return;
        }

        $relative = substr($url, strlen($prefix));

        if ($relative === '') {
            return;
        }

        Storage::disk('public')->delete($relative);
    }
}
