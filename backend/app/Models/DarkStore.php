<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * R4-12: first-class dark-store entity. A dark store lives inside a zone
 * and carries its own operator roster + service area (polygon or radius),
 * so the dispatcher and the operator dashboard can treat it as a
 * sub-region rather than another `Vendor` row.
 */
class DarkStore extends Model
{
    use HasFactory;

    protected $fillable = [
        'vendor_id', 'zone_id', 'name', 'code', 'phone', 'address',
        'center_latitude', 'center_longitude', 'service_radius_km', 'polygon',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'center_latitude' => 'decimal:7',
            'center_longitude' => 'decimal:7',
            'service_radius_km' => 'decimal:2',
            'polygon' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function staff(): HasMany
    {
        return $this->hasMany(DarkStoreStaff::class);
    }
}
