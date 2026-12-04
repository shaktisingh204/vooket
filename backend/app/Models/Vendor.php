<?php

namespace App\Models;

use App\Casts\MediaUrlCast;
use App\Models\Concerns\HasSensitiveAttributes;
use App\Models\Concerns\HasServiceGeography;
use App\Models\Concerns\MasksPhoneForCustomers;
use App\Support\MediaUrl;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Vendor extends Model
{
    use HasFactory, HasSensitiveAttributes, HasServiceGeography, MasksPhoneForCustomers;

    /**
     * Tax, KYC, bank and document data. Hidden from every default
     * serialization (customers see vendors through outlets and orders); the
     * vendor's own panel and admin endpoints call revealSensitive().
     *
     * @var list<string>
     */
    public const SENSITIVE_ATTRIBUTES = [
        'gst_number',
        'pan_number',
        'fssai_number',
        'bank_account_name',
        'bank_account_number',
        'bank_ifsc',
        'bank_name',
        'documents',
        'kyc_data',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = self::SENSITIVE_ATTRIBUTES;

    protected $fillable = [
        'user_id',
        'business_name',
        'vendor_type',
        'owner_name',
        'email',
        'phone',
        'gst_number',
        'pan_number',
        'fssai_number',
        'bank_account_name',
        'bank_account_number',
        'bank_ifsc',
        'bank_name',
        'logo',
        'cover_image',
        'status',
        'rejection_reason',
        'approved_at',
        'commission_rate',
        'latitude',
        'longitude',
        'address',
        'zone_id',
        'state_id',
        'district_id',
        'documents',
        'kyc_data',
        'is_active',
        'is_dark_store',
        'onboarding_fee_total',
        'onboarding_fee_mode',
        'onboarding_fee_emi_months',
        'onboarding_fee_per_installment',
        'onboarding_fee_paid',
        'onboarding_fee_status',
        'onboarding_fee_chosen_at',
        'onboarding_fee_completed_at',
    ];

    public const FEE_STATUS_PENDING = 'pending';

    public const FEE_STATUS_PREPAID = 'prepaid';

    public const FEE_STATUS_EMI_ACTIVE = 'emi_active';

    public const FEE_STATUS_COMPLETED = 'completed';

    public const FEE_MODE_PREPAY = 'prepay';

    public const FEE_MODE_EMI = 'emi';

    protected function casts(): array
    {
        return [
            'pan_number' => 'encrypted',
            'logo' => MediaUrlCast::class,
            'cover_image' => MediaUrlCast::class,
            'bank_account_number' => 'encrypted',
            'bank_ifsc' => 'encrypted',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'commission_rate' => 'decimal:2',
            'price_markup_rate' => 'decimal:2',
            'approved_at' => 'datetime',
            'documents' => 'array',
            'kyc_data' => 'array',
            'is_active' => 'boolean',
            'is_dark_store' => 'boolean',
            'onboarding_fee_total' => 'decimal:2',
            'onboarding_fee_per_installment' => 'decimal:2',
            'onboarding_fee_paid' => 'decimal:2',
            'onboarding_fee_chosen_at' => 'datetime',
            'onboarding_fee_completed_at' => 'datetime',
        ];
    }

    public function feeInvoices()
    {
        return $this->hasMany(VendorFeeInvoice::class);
    }

    public function onboardingFeeOutstanding(): float
    {
        return max(0.0, (float) $this->onboarding_fee_total - (float) $this->onboarding_fee_paid);
    }

    public function hasActiveEmiPlan(): bool
    {
        return $this->onboarding_fee_status === self::FEE_STATUS_EMI_ACTIVE
            && $this->onboardingFeeOutstanding() > 0.0;
    }

    /**
     * Keep the vendor's outlets in the same State/District/Zone as the vendor
     * whenever the vendor's location changes.
     */
    protected static function booted(): void
    {
        static::updated(function (Vendor $vendor): void {
            if ($vendor->wasChanged('fssai_number')) {
                $vendor->syncOutletFssai($vendor->getOriginal('fssai_number'));
            }

            if (! $vendor->wasChanged(['zone_id', 'state_id', 'district_id'])) {
                return;
            }

            $vendor->restaurants()->update($vendor->geographyAttributes());
            $vendor->stores()->update($vendor->geographyAttributes());
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function zone()
    {
        return $this->belongsTo(Zone::class);
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function vendorDocuments()
    {
        return $this->hasMany(VendorDocument::class);
    }

    /**
     * Opening-hours and bank-account changes waiting for (or decided by) an admin.
     */
    public function changeRequests()
    {
        return $this->hasMany(VendorChangeRequest::class);
    }

    public function restaurants()
    {
        return $this->hasMany(Restaurant::class);
    }

    public function stores()
    {
        return $this->hasMany(Store::class);
    }

    /**
     * Additional login accounts (e.g. dark store staff) operating this vendor.
     */
    public function staff()
    {
        return $this->belongsToMany(User::class, 'vendor_users')
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Copy a changed KYC FSSAI number onto the restaurants that still show
     * the previous one (or none): a single-outlet vendor stays in step, while
     * an outlet given its own licence by an admin keeps it. A number that is
     * not a valid 14-digit licence is never copied.
     */
    public function syncOutletFssai(?string $previous): void
    {
        $licence = Restaurant::normaliseFssai($this->fssai_number);

        if ($licence === null) {
            return;
        }

        $previousLicence = Restaurant::normaliseFssai($previous);

        $this->restaurants()
            ->where(function ($query) use ($previousLicence) {
                $query->whereNull('fssai_license_number')->orWhere('fssai_license_number', '');
                if ($previousLicence !== null) {
                    $query->orWhere('fssai_license_number', $previousLicence);
                }
            })
            ->update(['fssai_license_number' => $licence]);
    }

    public function ensureOutlet(): Restaurant|Store|null
    {
        if ($this->vendor_type === 'restaurant') {
            if ($this->restaurants()->exists()) {
                return $this->restaurants()->first();
            }

            return $this->restaurants()->create([
                'name' => $this->business_name,
                'slug' => $this->uniqueSlug($this->business_name, 'outlet', Restaurant::class),
                'address' => $this->address,
                'phone' => $this->phone,
                'fssai_license_number' => Restaurant::normaliseFssai($this->fssai_number),
                'logo' => $this->getRawOriginal('logo'),
                'cover_image' => $this->getRawOriginal('cover_image'),
                'latitude' => $this->latitude,
                'longitude' => $this->longitude,
                'is_open' => false,
                'order_type' => 'both',
                ...$this->geographyAttributes(),
            ]);
        }

        if ($this->vendor_type === 'grocery') {
            if ($this->stores()->exists()) {
                return $this->stores()->first();
            }

            return $this->stores()->create([
                'name' => $this->business_name,
                'slug' => $this->uniqueSlug($this->business_name, 'outlet', Store::class),
                'store_type' => 'supermarket',
                'address' => $this->address,
                'phone' => $this->phone,
                'logo' => $this->getRawOriginal('logo'),
                'cover_image' => $this->getRawOriginal('cover_image'),
                'latitude' => $this->latitude,
                'longitude' => $this->longitude,
                'is_open' => false,
                'order_type' => 'both',
                'supports_instant_delivery' => true,
                'supports_scheduled_delivery' => true,
                ...$this->geographyAttributes(),
            ]);
        }

        return null;
    }

    /**
     * Copies a changed business name, logo or cover image onto the
     * customer-facing outlet rows (restaurants.name/logo/cover_image and
     * stores.*). Customers only ever read the outlet row, and an outlet's own
     * value wins over the vendor's, so without this a change saved from the
     * vendor app or vendor web never reaches the customer app.
     *
     * A vendor with a single outlet always gets it updated (that outlet *is*
     * the business). A vendor with several outlets only gets the outlets that
     * still carried the previous value, so an admin-given branch name or image
     * is not overwritten.
     *
     * @param  array<string, string|null>  $before  raw business_name/logo/cover_image values before the update
     */
    public function syncOutletBranding(array $before): void
    {
        $outlets = $this->restaurants()->get()->concat($this->stores()->get());
        if ($outlets->isEmpty()) {
            return;
        }

        $single = $outlets->count() === 1;
        $fields = ['business_name' => 'name', 'logo' => 'logo', 'cover_image' => 'cover_image'];

        foreach ($outlets as $outlet) {
            $changes = [];
            foreach ($fields as $vendorField => $outletField) {
                if (! array_key_exists($vendorField, $before)) {
                    continue;
                }

                $old = $before[$vendorField];
                $new = $this->getRawOriginal($vendorField);
                if (self::sameBrandingValue($old, $new) || ($vendorField === 'business_name' && blank($new))) {
                    continue;
                }

                if ($single || self::sameBrandingValue($outlet->getRawOriginal($outletField), $old)) {
                    $changes[$outletField] = $new;
                }
            }

            if ($changes !== []) {
                $outlet->update($changes);
            }
        }
    }

    /**
     * Blank values are equal, and a stored `/storage/x` path equals the
     * absolute URL the panels send back after reading it.
     */
    private static function sameBrandingValue(?string $a, ?string $b): bool
    {
        $a = blank($a) ? null : MediaUrl::resolve(trim($a));
        $b = blank($b) ? null : MediaUrl::resolve(trim($b));

        return $a === $b;
    }

    private function uniqueSlug(string $name, string $prefix, string $model): string
    {
        $base = Str::slug($name) ?: sprintf('%s-%d', $prefix, $this->id);
        $slug = $base;
        $i = 2;

        while (DB::table((new $model)->getTable())->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
