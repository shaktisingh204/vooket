<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PushToken extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'personal_access_token_id',
        'token',
        'platform',
        'provider',
        'app_id',
        'device_id',
        'device_type',
        'language',
        'meta',
        'last_used_at',
        'disabled_at',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'last_used_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public const PROVIDER_FCM = 'fcm';

    public const PROVIDER_EXPO = 'expo';

    /**
     * Infer the push service from the token shape when the client did not say.
     */
    public static function inferProvider(string $token): string
    {
        return preg_match('/^Expo(nent)?PushToken\[/', $token) === 1
            ? self::PROVIDER_EXPO
            : self::PROVIDER_FCM;
    }

    public function scopeActive($query)
    {
        return $query->whereNull('disabled_at');
    }

    /**
     * Active tokens whose registering session is still alive. A token tied to
     * a Sanctum access token stops receiving pushes once that access token is
     * deleted (logout, rotation, revoke-all, password reset) or can no longer
     * be refreshed (mirrors AuthService::refreshToken: past expires_at, or
     * older than expiration + refresh grace). Tokens registered without a
     * bearer token (legacy rows, cookie sessions) are not session-bound.
     */
    public function scopeDeliverable($query)
    {
        $expiration = config('sanctum.expiration');
        $grace = (int) config('sanctum.refresh_grace_minutes', 0);

        return $query->active()->where(function ($q) use ($expiration, $grace) {
            $q->whereNull('personal_access_token_id')
                ->orWhereExists(function ($sub) use ($expiration, $grace) {
                    $sub->selectRaw('1')
                        ->from('personal_access_tokens')
                        ->whereColumn('personal_access_tokens.id', 'push_tokens.personal_access_token_id')
                        ->where(function ($e) {
                            $e->whereNull('personal_access_tokens.expires_at')
                                ->orWhere('personal_access_tokens.expires_at', '>', now());
                        });
                    if ($expiration) {
                        $sub->where('personal_access_tokens.created_at', '>', now()->subMinutes((int) $expiration + $grace));
                    }
                });
        });
    }
}
