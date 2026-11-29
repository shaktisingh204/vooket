<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\IntegrationSetting;
use App\Models\PushToken;
use App\Models\User;
use App\Services\Notifications\PushNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Admin diagnostic (R4-6): send a test push to one user and report how
 * many tokens accepted it. The `provider_configured` flag tells admins
 * whether the push provider in {@see IntegrationManager} is actually
 * wired to real credentials — a failing send with it false usually means
 * the Firebase integration under Settings → Integrations hasn't been
 * filled in yet.
 */
class PushTestController extends BaseController
{
    public function __construct(protected PushNotificationService $push) {}

    public function send(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id',
            'title' => 'nullable|string|max:120',
            'body' => 'nullable|string|max:400',
        ])->validate();

        $user = User::find($data['user_id']);
        $title = $data['title'] ?? 'Vooket test notification';
        $body = $data['body'] ?? 'If you see this on your phone, push notifications are working.';

        $tokens = PushToken::query()
            ->where('user_id', $user->id)
            ->deliverable()
            ->get(['token', 'provider', 'app_id', 'last_used_at']);

        $sent = $this->push->sendToUser($user->id, $title, $body, [
            'event' => 'admin.push_test',
        ]);

        return $this->success([
            'user' => ['id' => $user->id, 'name' => $user->name, 'phone' => $user->phone],
            'tokens' => $tokens->map(fn ($t) => [
                'provider' => $t->provider,
                'app_id' => $t->app_id,
                'last_used_at' => $t->last_used_at,
            ]),
            'sent_to' => $sent,
            'provider_configured' => $this->isProviderConfigured(),
        ]);
    }

    private function isProviderConfigured(): bool
    {
        $svcAccount = config('notifications.fcm.service_account');
        if ($svcAccount) {
            return true;
        }

        return IntegrationSetting::query()
            ->where('service', 'push')
            ->where('is_active', true)
            ->exists();
    }
}
