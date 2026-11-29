<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * R4-4: one tier of the vendor subscription catalog. `features` is a
 * free-form map consumed by the vendor-web `Grow` surface.
 */
class VendorSubscriptionPlan extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'slug', 'monthly_price', 'annual_price', 'features', 'is_active'];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'annual_price' => 'decimal:2',
            'features' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(VendorSubscription::class, 'plan_id');
    }
}
