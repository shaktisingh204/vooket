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
}
