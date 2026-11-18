<?php

namespace App\Services;

use App\Models\Address;
use App\Models\PushToken;
use App\Models\SavedPlace;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Self-service account deletion: removes or anonymises personal data while
 * keeping orders, rides, payments, wallet and journal rows (which reference
 * the user id) for financial and tax records.
 */
class AccountDeletionService
{
    public function delete(User $user, ?string $reason = null): void
    {
        DB::transaction(function () use ($user, $reason) {
            $user->tokens()->delete();

            UserDevice::where('user_id', $user->id)->delete();
            PushToken::where('user_id', $user->id)->delete();
            Address::where('user_id', $user->id)->delete();
            SavedPlace::where('user_id', $user->id)->delete();

            $user->forceFill([
                'name' => 'Deleted User',
                'email' => null,
                'phone' => null,
                'password' => Str::random(64),
                'google_sub' => null,
                'google_linked_at' => null,
                'avatar' => null,
                'fcm_token' => null,
                'device_id' => null,
                'last_login_ip' => null,
                'remember_token' => null,
                'pending_email' => null,
                'pending_email_code' => null,
                'pending_email_expires_at' => null,
                'notification_preferences' => null,
                'privacy_settings' => null,
                'is_active' => false,
                'banned_at' => now(),
                'ban_reason' => 'Account deleted by user',
                'deletion_reason' => $reason !== null ? mb_substr($reason, 0, 500) : null,
                'anonymized_at' => now(),
            ])->save();

            $user->delete();
        });
    }
}
