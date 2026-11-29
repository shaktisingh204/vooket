<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorAdImpression extends Model
{
    use HasFactory;

    public const EVENT_IMPRESSION = 'impression';

    public const EVENT_CLICK = 'click';

    public const EVENT_ORDER = 'order';

    protected $fillable = ['campaign_id', 'surface', 'user_id', 'event', 'order_id', 'cost', 'occurred_at'];

    protected function casts(): array
    {
        return [
            'cost' => 'decimal:4',
            'occurred_at' => 'datetime',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(VendorAdCampaign::class, 'campaign_id');
    }
}
