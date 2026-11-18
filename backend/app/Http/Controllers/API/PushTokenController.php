<?php

namespace App\Http\Controllers\API;

use App\Models\PushToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class PushTokenController extends BaseController
{
    public const APP_IDS = [
        'customer_web', 'customer_app',
        'vendor_web', 'vendor_app',
        'partner_web', 'partner_app',
        'driver_app', 'admin_web',
    ];

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['required', 'string', 'in:android,ios,web'],
            'provider' => ['nullable', 'string', 'in:expo,fcm'],
            'app_id' => ['nullable', 'string', 'in:'.implode(',', self::APP_IDS)],
            'device_id' => ['nullable', 'string', 'max:191'],
            'device_type' => ['nullable', 'string', 'max:50'],
            'language' => ['nullable', 'string', 'max:10'],
            'meta' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $user = $request->user();
        $userId = $user->id;
        $token = (string) $request->input('token');
        $provider = $request->input('provider') ?: PushToken::inferProvider($token);
        $appId = $request->input('app_id') ?: $this->defaultAppId($user, $request->input('platform'));

        // Remove any existing token with same value (could belong to another user if token reused)
        PushToken::where('token', $request->input('token'))->delete();

        $pushToken = PushToken::updateOrCreate(
            [
                'user_id' => $userId,
                'token' => $request->input('token'),
            ],
            [
                'platform' => $request->input('platform'),
                'provider' => $provider,
                'app_id' => $appId,
                'device_id' => $request->input('device_id'),
                'device_type' => $request->input('device_type'),
                'language' => $request->input('language'),
                'meta' => $request->input('meta'),
                'last_used_at' => now(),
                'disabled_at' => null,
            ]
        );

        return $this->success($pushToken, 'Push token registered.');
    }

    public function destroy(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => ['required', 'string', 'max:512'],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        PushToken::where('user_id', $request->user()->id)
            ->where('token', $request->input('token'))
            ->update(['disabled_at' => now()]);

        return $this->success(null, 'Push token revoked.');
    }

    /**
     * Pick an app_id from the caller's role when the client did not send one.
     */
    private function defaultAppId($user, ?string $platform): string
    {
        $web = $platform === 'web';
        $type = (string) ($user->user_type ?? 'customer');

        return match (true) {
            in_array($type, ['vendor', 'dark_store_staff'], true) => $web ? 'vendor_web' : 'vendor_app',
            $type === 'delivery_partner' => $web ? 'partner_web' : 'partner_app',
            $type === 'driver' => $web ? 'partner_web' : 'driver_app',
            in_array($type, ['admin', 'super_admin'], true) => 'admin_web',
            default => $web ? 'customer_web' : 'customer_app',
        };
    }
}
