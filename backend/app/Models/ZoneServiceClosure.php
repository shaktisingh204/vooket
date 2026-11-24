<?php

namespace App\Models;

use App\Models\Concerns\RecordsAuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One temporary pause of a service (food, grocery, ride or all) inside a zone.
 *
 * The row is also the closure log: who closed it and when, the reason, the
 * planned reopen time (null = until further notice) and who reopened it, or
 * whether the scheduler reopened it automatically. Every create/update is
 * also written to the audit trail.
 *
 * @property int $id
 * @property int $zone_id
 * @property string $service
 * @property string $reason_code
 * @property string $reason_label
 * @property string|null $message
 * @property Carbon|null $closed_at
 * @property Carbon|null $reopens_at
 * @property Carbon|null $reopened_at
 * @property string|null $reopen_type
 * @property int|null $closed_by
 * @property int|null $reopened_by
 */
class ZoneServiceClosure extends Model
{
    use HasFactory, RecordsAuditTrail;

    public const SERVICE_ALL = 'all';

    public const REOPEN_MANUAL = 'manual';

    public const REOPEN_SCHEDULED = 'scheduled';

    protected $fillable = [
        'zone_id',
        'service',
        'reason_code',
        'reason_label',
        'message',
        'closed_at',
        'reopens_at',
        'reopened_at',
        'reopen_type',
        'closed_by',
        'reopened_by',
    ];

    protected function casts(): array
    {
        return [
            'closed_at' => 'datetime',
            'reopens_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    public function auditTrailName(): string
    {
        return 'zone_closure';
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function reopener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    /**
     * Pauses in force right now: not reopened, and either open-ended or with a
     * planned reopen time still in the future. A pause whose reopen time has
     * passed stops applying immediately, even before the scheduler stamps it.
     *
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('reopened_at')
            ->where(function (Builder $open) {
                $open->whereNull('reopens_at')->orWhere('reopens_at', '>', now());
            });
    }

    /**
     * Pauses that cover the given service (its own rows plus "all").
     *
     * @param  Builder<self>  $query
     */
    public function scopeCoveringService(Builder $query, string $service): void
    {
        $query->whereIn('service', [$service, self::SERVICE_ALL]);
    }

    public function isActive(): bool
    {
        return $this->reopened_at === null
            && ($this->reopens_at === null || $this->reopens_at->isFuture());
    }

    public function coversService(string $service): bool
    {
        return $this->service === self::SERVICE_ALL || $this->service === $service;
    }
}
