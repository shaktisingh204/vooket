<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Translation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

/**
 * R4-10: admin CRUD over the translations table. Writing invalidates
 * the LocalizationService resolve-cache for the affected key.
 */
class TranslationController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $query = Translation::query()->orderBy('namespace')->orderBy('key')->orderBy('locale');
        foreach (['namespace', 'key', 'locale'] as $f) {
            if ($v = $request->string($f)->toString()) {
                $query->where($f, $v);
            }
        }

        return $this->success([
            'translations' => $query->paginate((int) $request->integer('per_page', 50)),
            'locales' => Translation::SUPPORTED_LOCALES,
        ]);
    }

    public function upsert(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'namespace' => 'required|string|max:60',
            'key' => 'required|string|max:160',
            'locale' => 'required|in:'.implode(',', Translation::SUPPORTED_LOCALES),
            'title' => 'nullable|string|max:255',
            'body' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors()->toArray(), 422);
        }
        $data = $validator->validated();

        $row = Translation::updateOrCreate(
            ['namespace' => $data['namespace'], 'key' => $data['key'], 'locale' => $data['locale']],
            ['title' => $data['title'] ?? null, 'body' => $data['body'] ?? null],
        );

        foreach (Translation::SUPPORTED_LOCALES as $loc) {
            Cache::forget("i18n:{$data['namespace']}:{$data['key']}:{$loc}");
        }

        return $this->success(['translation' => $row]);
    }

    public function destroy(int $translation): JsonResponse
    {
        $row = Translation::find($translation);
        if (! $row) {
            return $this->error('Translation not found', null, 404);
        }
        $row->delete();
        foreach (Translation::SUPPORTED_LOCALES as $loc) {
            Cache::forget("i18n:{$row->namespace}:{$row->key}:{$loc}");
        }

        return $this->success(null, 'Translation removed');
    }
}
