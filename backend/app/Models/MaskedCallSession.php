<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MaskedCallSession extends Model
{
    use HasFactory;

    public const STATUS_INITIATED = 'initiated';

    public const STATUS_CONNECTED = 'connected';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'order_id', 'ride_id', 'caller_user_id', 'callee_user_id',
        'provider', 'provider_session_id', 'proxy_number',
        'caller_number', 'callee_number',
        'started_at', 'ended_at', 'duration_seconds', 'status',
    ];

    /** Hide the real phone numbers from any serialized payload. */
    protected $hidden = ['caller_number', 'callee_number'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_seconds' => 'integer',
        ];
    }
}
