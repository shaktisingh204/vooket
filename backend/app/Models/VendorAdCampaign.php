<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * R4-4: a single sponsored surface a vendor is funding — a search boost,
 * a homepage card, or a category spotlight. Needs an admin approval
 * (`approved_at`) before it can flip to `active`.
 */
class VendorAdCampaign extends Model
{
    use HasFactory;

    public const TYPE_SEARCH_BOOST = 'search_boost';

    public const TYPE_HOMEPAGE_CARD = 'homepage_card';

    public const TYPE_CATEGORY_SPOTLIGHT = 'category_spotlight';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'vendor_id', 'outlet_id', 'type', 'budget', 'cpm', 'cpc',
        'starts_at', 'ends_at', 'status', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'budget' => 'decimal:2',
            'cpm' => 'decimal:2',
            'cpc' => 'decimal:2',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function impressions(): HasMany
    {
        return $this->hasMany(VendorAdImpression::class, 'campaign_id');
    }

    public function isRunning(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->starts_at?->isPast()
            && $this->ends_at?->isFuture();
    }
}
