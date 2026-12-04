<?php

namespace App\Models;

use App\Casts\MediaUrlCast;
use App\Services\Food\ProductAvailabilityService;
use App\Services\Pricing\PlatformMarkupService;
use App\Support\MealTimes;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Values accepted by the products.unit_type column (a MySQL ENUM).
     *
     * @var list<string>
     */
    public const UNIT_TYPES = ['item', 'kg', 'g', 'l', 'ml', 'pack', 'dozen', 'piece'];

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
        'meal_times',
        'meal_times_inferred',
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
            'meal_times' => 'array',
            'meal_times_inferred' => 'boolean',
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

            $product->syncMealTimes();
        });
    }

    /**
     * Keep a food dish's meal tags usable by the time-of-day rail. Tags a
     * vendor or admin chose are kept (and marked as chosen); an empty list
     * means "work it out", so the meals are inferred from the dish name and
     * category and stored, and inferred tags follow a rename.
     */
    public function syncMealTimes(): void
    {
        if ($this->type !== 'food') {
            return;
        }

        $tags = MealTimes::normaliseTags($this->meal_times);
        $explicitChange = $this->isDirty('meal_times') && $tags !== [] && ! $this->isDirty('meal_times_inferred');

        if ($explicitChange) {
            $this->meal_times = $tags;
            $this->meal_times_inferred = false;

            return;
        }

        $renamed = $this->isDirty('name') || $this->isDirty('category_id');

        if ($tags === [] || ($this->meal_times_inferred && $renamed)) {
            $category = $this->category_id ? Category::query()->whereKey($this->category_id)->value('name') : null;
            $inferred = MealTimes::infer((string) $this->name, $category);

            $this->meal_times = $inferred === [] ? null : $inferred;
            $this->meal_times_inferred = true;
        }
    }

    /**
     * The "original price" a customer sees struck through, in the same
     * currency scale as the price they pay.
     *
     * A grocery MRP is a legal maximum printed on the pack and is shown as
     * entered. A food item's compare-at price is the vendor's own
     * pre-discount price, entered on the vendor scale; when the item is
     * marked up (customer price = vendor price + markup) the original price
     * is marked up with the same rate and rounding, so the strike-through
     * stays above the price paid and the discount the vendor gave is kept.
     * Without that, a vendor price of 100 with an original price of 110
     * would be sold at 120 next to a struck "110".
     */
    public function customerCompareAtPrice(): ?string
    {
        $compare = $this->getAttributeFromArray('compare_at_price');

        if ($compare === null || $compare === '' || ! is_numeric($compare)) {
            return null;
        }

        $rate = $this->getAttributeFromArray('markup_rate');

        if ($this->type === 'grocery' || $rate === null || $rate === '' || ! is_numeric($rate)) {
            return Money::fromMajor($compare)->major();
        }

        return Money::fromPaise(PlatformMarkupService::customerPaise(
            Money::fromMajor($compare)->paise(),
            PlatformMarkupService::normaliseRate($rate)
        ))->major();
    }

    /**
     * Customer responses carry the customer-scale compare-at price (see
     * customerCompareAtPrice). Vendor and admin responses, which opt in to
     * the vendor-price fields with PlatformMarkupService::exposeVendorPricing,
     * keep the value as the vendor entered it so their forms round-trip.
     *
     * @return array<string, mixed>
     */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();

        if (array_key_exists('compare_at_price', $attributes) && in_array('vendor_price', $this->getHidden(), true)) {
            $attributes['compare_at_price'] = $this->customerCompareAtPrice();
        }

        return $attributes;
    }

    /**
     * Whether coupons may discount this item. Vendors exclude an item by
     * saving `coupon_eligible = false` (stored in meta); every other item,
     * including all items created before the flag existed, is eligible.
     */
    public function isCouponEligible(): bool
    {
        $meta = is_array($this->meta) ? $this->meta : [];

        if (! array_key_exists('coupon_eligible', $meta) || $meta['coupon_eligible'] === null) {
            return true;
        }

        return filter_var($meta['coupon_eligible'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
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

    /**
     * Scheduled availability windows (weekly recurrence, date range, one-off)
     * that further restrict when this product is sold. A product with no
     * windows falls through to its `is_available` flag.
     */
    public function availabilityWindows()
    {
        return $this->hasMany(ProductAvailabilityWindow::class);
    }

    /**
     * Clamp a product listing to items that are available *right now* given
     * their scheduled availability windows (R4-5). A product with no active
     * window stays in the result; a product with at least one active window
     * only stays when `now` is covered by one of them.
     *
     * The time-of-day / weekday / date logic is delegated to
     * {@see ProductAvailabilityService::applyCoverageFilter}
     * so the scope and the per-product evaluator agree.
     */
    public function scopeAvailableNow($query)
    {
        return $query->where(function ($q) {
            $q->whereDoesntHave('availabilityWindows', fn ($w) => $w->where('is_active', true))
                ->orWhereHas('availabilityWindows', function ($w) {
                    app(ProductAvailabilityService::class)->applyCoverageFilter($w, now());
                });
        });
    }
}
