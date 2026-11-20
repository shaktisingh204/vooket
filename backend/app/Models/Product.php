<?php

namespace App\Models;

use App\Casts\MediaUrlCast;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'vendor_id',
        'store_id',
        'restaurant_id',
        'category_id',
        'vendor_category_id',
        'brand_id',
        'type',
        'product_type',
        'name',
        'slug',
        'description',
        'sku',
        'barcode',
        'price',
        'vendor_price',
        'markup_rate',
        'markup_capped_at_mrp',
        'compare_at_price',
        'cost_price',
        'unit_type',
        'unit_value',
        'unit_label',
        'image',
        'images',
        'is_veg',
        'is_featured',
        'is_active',
        'is_available',
        'manual_available',
        'in_stock',
        'min_order_qty',
        'max_order_qty',
        'nutrition_info',
        'ingredients',
        'tax_category',
        'tax_rate',
        'preparation_time_min',
        'expiry_date',
        'meta',
    ];

    /**
     * The vendor's own price and the platform markup are never shown to
     * customers; vendor and admin endpoints opt in with
     * PlatformMarkupService::exposeVendorPricing().
     *
     * @var list<string>
     */
    protected $hidden = [
        'vendor_price',
        'markup_rate',
        'markup_capped_at_mrp',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'vendor_price' => 'decimal:2',
            'markup_rate' => 'decimal:2',
            'markup_capped_at_mrp' => 'boolean',
            'compare_at_price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'unit_value' => 'decimal:3',
            'images' => 'array',
            'image' => MediaUrlCast::class,
            'is_veg' => 'boolean',
            'is_featured' => 'boolean',
            'is_active' => 'boolean',
            'is_available' => 'boolean',
            'manual_available' => 'boolean',
            'in_stock' => 'boolean',
            'nutrition_info' => 'array',
            'ingredients' => 'array',
            'tax_rate' => 'decimal:2',
            'expiry_date' => 'date',
            'meta' => 'array',
        ];
    }

    /**
     * is_available is the effective, customer-facing flag: the manual
     * vendor/admin toggle (manual_available) AND the stock flag (in_stock,
     * maintained by InventoryService). A direct write to is_available is
     * treated as the manual toggle, so selling out never clobbers the
     * vendor's own choice and restocking never overrides it either.
     */
    protected static function booted(): void
    {
        static::saving(function (Product $product): void {
            if ($product->isDirty('is_available') && ! $product->isDirty('manual_available')) {
                $product->manual_available = (bool) $product->is_available;
            }

            $product->is_available = (bool) ($product->manual_available ?? true)
                && (bool) ($product->in_stock ?? true);
        });
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function vendorCategory()
    {
        return $this->belongsTo(VendorCategory::class);
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function variationOptions()
    {
        return $this->hasMany(VariationOption::class);
    }

    public function addons()
    {
        return $this->belongsToMany(Addon::class, 'product_addons');
    }

    public function scopeWithOptionGroups($query)
    {
        return $query->with([
            'variationOptions' => fn ($q) => $q
                ->orderBy('sort_order')
                ->with(['values' => fn ($v) => $v->orderBy('sort_order')]),
        ]);
    }

    public function inventory()
    {
        return $this->hasOne(Inventory::class)->whereNull('product_variant_id');
    }

    public function reviews()
    {
        return $this->morphMany(Review::class, 'reviewable');
    }
}
