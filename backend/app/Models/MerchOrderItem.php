<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MerchOrderItem extends Model
{
    use HasFactory;

    protected $fillable = ['merch_order_id', 'merch_product_id', 'quantity', 'unit_price', 'line_total'];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(MerchOrder::class, 'merch_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(MerchProduct::class, 'merch_product_id');
    }
}
