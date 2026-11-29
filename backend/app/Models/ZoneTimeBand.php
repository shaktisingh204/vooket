<?php

namespace App\Models;

use App\Models\Concerns\RecordsAuditTrail;
use App\Services\Maps\ZoneService;
use App\Services\Maps\ZoneTimeBandService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One time-of-day band that narrows a zone's delivery radius and the
 * accepted payment methods for a service. Rows are evaluated by
 * {@see ZoneTimeBandService}: the highest-priority
 * active row covering the current weekday + wall-clock time wins; when
 * nothing is in force, the zone's baseline rules apply.
 *
 * @property int $id
 * @property int $zone_id
 * @property string $service
 * @property int|null $day_of_week
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property float $radius_km
 * @property bool $cod_enabled
 * @property bool $online_enabled
 * @property string|null $label
 * @property int $priority
 * @property bool $is_active
 */
class ZoneTimeBand extends Model
{
    use HasFactory, RecordsAuditTrail;

    /** @var list<string> */
    public const SERVICES = [
        ZoneService::SERVICE_FOOD,
        ZoneService::SERVICE_GROCERY,
        ZoneService::SERVICE_RIDE,
    ];

    protected $fillable = [
        'zone_id',
        'service',
        'day_of_week',
        'starts_at',
        'ends_at',
        'radius_km',
        'cod_enabled',
        'online_enabled',
        'label',
        'priority',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /** @var list<string> */
    protected array $auditExclude = ['updated_by'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime:H:i:s',
            'ends_at' => 'datetime:H:i:s',
            'radius_km' => 'decimal:2',
            'day_of_week' => 'integer',
            'priority' => 'integer',
            'cod_enabled' => 'boolean',
            'online_enabled' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function auditTrailName(): string
    {
        return 'zone_time_band';
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    /**
     * Active bands for a zone + service, ordered by priority (highest first)
     * then by start time so the earliest tie-breaker is deterministic.
     *
     * @param  Builder<self>  $query
     */
    public function scopeForZoneService(Builder $query, int $zoneId, string $service): void
    {
        $query->where('zone_id', $zoneId)
            ->where('service', $service)
            ->where('is_active', true)
            ->orderByDesc('priority')
            ->orderBy('starts_at');
    }

    /**
     * True when this band covers the given weekday + wall-clock time. A
     * band with `day_of_week = null` covers every day; a band whose
     * `starts_at` > `ends_at` wraps past midnight.
     */
    public function coversMoment(int $weekday, string $wallClockHis): bool
    {
        if ($this->day_of_week !== null && (int) $this->day_of_week !== $weekday) {
            return false;
        }

        $start = $this->starts_at?->format('H:i:s');
        $end = $this->ends_at?->format('H:i:s');

        if ($start === null || $end === null) {
            return false;
        }

        if ($start <= $end) {
            return $wallClockHis >= $start && $wallClockHis < $end;
        }

        // Wraps past midnight: either after start today, or before end.
        return $wallClockHis >= $start || $wallClockHis < $end;
    }
}
