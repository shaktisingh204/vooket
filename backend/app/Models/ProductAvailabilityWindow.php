<?php

namespace App\Models;

use App\Models\Concerns\RecordsAuditTrail;
use App\Services\Food\ProductAvailabilityService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One availability window for a {@see Product} — a weekly recurrence
 * (Sundays only), a date range (festival week) or a one-off opening. The
 * service {@see ProductAvailabilityService} evaluates the
 * active windows for a moment in time.
 *
 * @property int $id
 * @property int $product_id
 * @property string $type
 * @property array<int, int>|null $days_of_week
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property Carbon|null $starts_on
 * @property Carbon|null $ends_on
 * @property string|null $note
 * @property bool $is_active
 */
class ProductAvailabilityWindow extends Model
{
    use HasFactory, RecordsAuditTrail;

    public const TYPE_WEEKLY = 'weekly';

    public const TYPE_DATE_RANGE = 'date_range';

    public const TYPE_ONE_OFF = 'one_off';

    /** @var list<string> */
    public const TYPES = [self::TYPE_WEEKLY, self::TYPE_DATE_RANGE, self::TYPE_ONE_OFF];

    protected $fillable = [
        'product_id',
        'type',
        'days_of_week',
        'starts_at',
        'ends_at',
        'starts_on',
        'ends_on',
        'note',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /** @var list<string> */
    protected array $auditExclude = ['updated_by'];

    protected function casts(): array
    {
        return [
            'days_of_week' => 'array',
            'starts_at' => 'datetime:H:i:s',
            'ends_at' => 'datetime:H:i:s',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'is_active' => 'boolean',
        ];
    }

    public function auditTrailName(): string
    {
        return 'product_availability_window';
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
