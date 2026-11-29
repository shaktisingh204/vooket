<?php

namespace App\Models;

use App\Services\MerchService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * R4-3: a single SKU in the Vooket-run merch catalog. `is_first_time_free`
 * marks a SKU (e.g. the branded tape) whose first purchase per buyer is a
 * complimentary order — checked in {@see MerchService}.
 */
class MerchProduct extends Model
{
    use HasFactory;

    public const PARTY_ALL = 'all';

    public const PARTY_VENDOR = 'vendor';

    public const PARTY_DELIVERY_PARTNER = 'delivery_partner';

    public const PARTY_DRIVER = 'driver';

    protected $fillable = [
        'sku', 'name', 'image_url', 'description', 'price', 'stock',
        'is_first_time_free', 'for_party', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'stock' => 'integer',
            'is_first_time_free' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function isAvailableTo(string $party): bool
    {
        return $this->is_active
            && ($this->for_party === self::PARTY_ALL || $this->for_party === $party)
            && $this->stock > 0;
    }
}
