<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Inventory extends Model
{
    use HasFactory;

    protected $fillable = [
        'vendor_id',
        'product_id',
        'product_variant_id',
        'quantity',
        'reserved_quantity',
        'low_stock_threshold',
        'track_inventory',
        'location',
    ];

    /**
     * @var list<string>
     */
    protected $appends = ['available_quantity'];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'reserved_quantity' => 'integer',
            'low_stock_threshold' => 'integer',
            'track_inventory' => 'boolean',
        ];
    }

    /**
     * Sellable stock: on-hand quantity minus what open orders have reserved.
     */
    protected function availableQuantity(): Attribute
    {
        return Attribute::get(fn (): int => max(0, (int) $this->quantity - (int) $this->reserved_quantity));
    }

    /**
     * Tracked stock whose sellable quantity (on hand minus reserved) is at or
     * below its low-stock threshold.
     */
    public function scopeLowStock(Builder $query): Builder
    {
        return $query->where('track_inventory', true)
            ->whereRaw('(quantity - COALESCE(reserved_quantity, 0)) <= low_stock_threshold');
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function productVariant()
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function inventoryTransactions()
    {
        return $this->hasMany(InventoryTransaction::class);
    }
}
