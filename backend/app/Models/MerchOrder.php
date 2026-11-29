<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MerchOrder extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_SHIPPED = 'shipped';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'order_number', 'buyer_type', 'buyer_id', 'buyer_user_id',
        'shipping_name', 'shipping_phone', 'shipping_address', 'shipping_city', 'shipping_pincode',
        'subtotal', 'shipping_fee', 'total',
        'payment_reference', 'status',
        'courier_tracking_id', 'courier_name',
        'shipped_at', 'delivered_at', 'is_complimentary',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'shipping_fee' => 'decimal:2',
            'total' => 'decimal:2',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'is_complimentary' => 'boolean',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(MerchOrderItem::class);
    }

    public function buyerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_user_id');
    }
}
