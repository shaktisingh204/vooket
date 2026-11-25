<?php

namespace App\Models;

use App\Services\Food\RestaurantOpeningSchedule;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Cart extends Model
{
    use HasFactory;

    /**
     * "Tomorrow, 7:30 PM" for a food cart booked into a later slot.
     */
    protected $appends = ['scheduled_for_label'];

    protected $fillable = [
        'user_id',
        'session_id',
        'cart_type',
        'vendor_id',
        'address_id',
        'delivery_mode',
        'scheduled_for',
        'subtotal',
        'discount',
        'gold_discount',
        'rank_discount',
        'tax',
        'delivery_fee',
        'delivery_gst_percent',
        'delivery_gst_amount',
        'packaging_fee',
        'handling_fee',
        'extra_distance_fee',
        'weather_surcharge',
        'pricing_quote',
        'total',
        'coupon_code',
        'items_count',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'gold_discount' => 'decimal:2',
            'rank_discount' => 'decimal:2',
            'tax' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'delivery_gst_amount' => 'decimal:2',
            'packaging_fee' => 'decimal:2',
            'handling_fee' => 'decimal:2',
            'extra_distance_fee' => 'decimal:2',
            'weather_surcharge' => 'decimal:2',
            'pricing_quote' => 'array',
            'total' => 'decimal:2',
            'expires_at' => 'datetime',
            'scheduled_for' => 'datetime',
        ];
    }

    public function getScheduledForLabelAttribute(): ?string
    {
        $value = $this->scheduled_for;

        return $value === null ? null : app(RestaurantOpeningSchedule::class)->slotLabel($value);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function items()
    {
        return $this->hasMany(CartItem::class);
    }
}
