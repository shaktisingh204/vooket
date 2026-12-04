<?php

namespace App\Http\Controllers\API;

use App\Models\Translation;
use App\Services\LocalizationService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * R4-10: persist the user's preferred UI locale. Set by the four frontend
 * apps when the person flips the language in settings; subsequent requests
 * read it via {@see LocalizationService::resolveLocale()}.
 */
class ProfileLocaleController extends BaseController
{
    public function update(Request $request): Response
    {
        $validator = Validator::make($request->all(), [
            'locale' => 'required|in:'.implode(',', Translation::SUPPORTED_LOCALES),
        ]);
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $user = $request->user();
        $locale = $validator->validated()['locale'];

        // `preferred_locale` is not in User::$fillable, so we set it directly
        // instead of going through mass assignment.
        $user->preferred_locale = $locale;
        $user->save();

        return response()->noContent();
    }
}
