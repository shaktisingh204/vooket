<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    use HasFactory;

    /**
     * The audit trail is append-only: entries are never edited or deleted.
     */
    use WriteOnceRecord;

    protected $fillable = [
        'user_id',
        'role',
        'ip_address',
        'user_agent',
        'action',
        'entity_type',
        'entity_id',
        'old_values',
        'new_values',
        'description',
        'level',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public $timestamps = false;

    /**
     * Stamp entries with the application clock (UTC) rather than relying on
     * the column's database default, whose session timezone may differ.
     * Staff activity and reports bucket audit entries by working day.
     */
    protected static function booted(): void
    {
        static::creating(function (AuditLog $log): void {
            $log->created_at ??= now();
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
