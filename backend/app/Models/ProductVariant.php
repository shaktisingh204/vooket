<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProductVariant extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id',
        'name',
        'sku',
        'barcode',
        'price',
        'vendor_price',
        'compare_at_price',
        'cost_price',
        'color',
        'size',
        'weight',
        'image',
        'is_active',
        'in_stock',
        'attributes',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'vendor_price',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'vendor_price' => 'decimal:2',
            'compare_at_price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'is_active' => 'boolean',
            'in_stock' => 'boolean',
            'attributes' => 'array',
        ];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
