<?php

namespace App\Models;

use App\Services\OrderRerouteService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A canonical dish grouping used by {@see OrderRerouteService}:
 * the mapping that recognises "Chicken Biryani" at one restaurant and
 * another as the same dish so an order rejected by one can flow to the
 * other. Admin curated; seeded by product name + category + veg flag.
 *
 * @property int $id
 * @property string $name
 * @property ?int $category_id
 * @property string $veg_type
 */
class CanonicalDish extends Model
{
    use HasFactory;

    public const VEG = 'veg';

    public const NON_VEG = 'non_veg';

    public const EGG = 'egg';

    /** @var list<string> */
    public const VEG_TYPES = [self::VEG, self::NON_VEG, self::EGG];

    protected $fillable = ['name', 'category_id', 'veg_type', 'description'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
