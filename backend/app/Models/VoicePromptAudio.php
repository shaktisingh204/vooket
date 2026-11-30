<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * R4-6 audio: a single pre-recorded voice prompt that the vendor/partner app
 * can play on a lifecycle event (new order, ready, picked up, etc.). Several
 * rows can share an (event, audience) pair so an admin can upload a few
 * alternatives and the app can let its user pick which one they want to hear.
 */
class VoicePromptAudio extends Model
{
    // Str::plural('audio') is 'audio' (uncountable), so Eloquent picks
    // 'voice_prompt_audio' by default; pin the table name to match the
    // migration.
    protected $table = 'voice_prompt_audios';

    public const AUDIENCE_ALL = 'all';

    public const AUDIENCE_VENDOR = 'vendor';

    public const AUDIENCE_DELIVERY_PARTNER = 'delivery_partner';

    public const AUDIENCE_CUSTOMER = 'customer';

    public const AUDIENCE_DRIVER = 'driver';

    protected $fillable = [
        'event', 'audience', 'locale', 'label', 'audio_url', 'duration_ms',
        'sort_order', 'is_active', 'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'duration_ms' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Audiences the UI and controller validate against. Mirrors the role
     * strings {@see NotificationTemplateCatalog} uses so a clip can be paired
     * with the push notification sent to the same role.
     */
    public static function audiences(): array
    {
        return [
            self::AUDIENCE_ALL,
            self::AUDIENCE_VENDOR,
            self::AUDIENCE_DELIVERY_PARTNER,
            self::AUDIENCE_CUSTOMER,
            self::AUDIENCE_DRIVER,
        ];
    }
}
