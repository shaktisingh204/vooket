<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Admin\TranslationController;
use App\Models\Translation;
use App\Services\LocalizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * R4-10: read-only endpoint the four frontend apps hit on sign-in to pull
 * every string for the user's locale in one shot, grouped by namespace.
 * Writes stay in {@see TranslationController}.
 */
class PublicTranslationController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'locale' => 'required|in:'.implode(',', Translation::SUPPORTED_LOCALES),
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors()->toArray(), 422);
        }

        $locale = $validator->validated()['locale'];

        return $this->success(LocalizationService::publicPayload($locale));
    }
}
