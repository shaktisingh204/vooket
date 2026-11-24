<?php

namespace App\Models;

use App\Models\Concerns\HasServiceGeography;
use App\Models\Concerns\MasksPhoneForCustomers;
use App\Services\OrderRulesService;
use App\Support\MediaUrl;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Store extends Model
{
    use HasFactory, HasServiceGeography, MasksPhoneForCustomers, SoftDeletes;

    /**
     * Store type of a platform-run dark store. Dark stores are created by an
     * admin on the Dark stores page (`is_dark_store`); no vendor or outlet
     * form may pick this type.
     */
    public const TYPE_DARK_STORE = 'dark_store';

    /**
     * @var list<string>
     */
    protected $appends = ['is_open_now'];

    protected $fillable = [
        'vendor_id',
        'name',
        'slug',
        'store_type',
        'description',
        'address',
        'latitude',
        'longitude',
        'zone_id',
        'state_id',
        'district_id',
        'phone',
        'logo',
        'cover_image',
        'opens_at',
        'closes_at',
        'is_open',
        'is_featured',
        'rating',
        'rating_count',
        'min_order_amount',
        'delivery_fee',
        'opening_hours',
        'holidays',
        'order_type',
        'supports_instant_delivery',
        'supports_scheduled_delivery',
        'substitution_policy',
        'meta',
        'is_dark_store',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'is_open' => 'boolean',
            'is_featured' => 'boolean',
            'rating' => 'decimal:2',
            'min_order_amount' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'opening_hours' => 'array',
            'holidays' => 'array',
            'supports_instant_delivery' => 'boolean',
            'supports_scheduled_delivery' => 'boolean',
            'meta' => 'array',
            'is_dark_store' => 'boolean',
        ];
    }

    /**
     * Whether the store is inside its operating hours right now, using the
     * same rule the cart and order placement enforce (weekly schedule from
     * PUT /vendor/hours, else the opens_at/closes_at window, else always).
     * The manual open/closed toggle is the separate `is_open` flag.
     */
    public function getIsOpenNowAttribute(): bool
    {
        return app(OrderRulesService::class)->isWithinOperatingHours($this);
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function zone()
    {
        return $this->belongsTo(Zone::class);
    }

    public function getLogoAttribute(): ?string
    {
        $value = $this->attributes['logo'] ?? null;

        return MediaUrl::resolve($value ?: $this->vendor?->logo);
    }

    public function getCoverImageAttribute(): ?string
    {
        $value = $this->attributes['cover_image'] ?? null;

        // Own cover, then the vendor's cover, and only then a logo.
        return MediaUrl::resolve($value ?: ($this->vendor?->cover_image ?: (($this->attributes['logo'] ?? null) ?: $this->vendor?->logo)));
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function reviews()
    {
        return $this->morphMany(Review::class, 'reviewable');
    }

    public function categories()
    {
        return $this->morphToMany(Category::class, 'categorizable');
    }

    public function vendorCategories()
    {
        return $this->hasMany(VendorCategory::class);
    }
}
