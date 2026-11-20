<?php

namespace App\Models;

use App\Models\Concerns\HasSensitiveAttributes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class DeliveryPartner extends Model
{
    use HasFactory, HasSensitiveAttributes, SoftDeletes;

    /**
     * KYC, bank and document data. Hidden from every default serialization
     * (customers and vendors see partners through orders); owner and admin
     * endpoints call revealSensitive().
     *
     * @var list<string>
     */
    public const SENSITIVE_ATTRIBUTES = [
        'license_number',
        'aadhar_number',
        'bank_account_name',
        'bank_account_number',
        'bank_ifsc',
        'bank_name',
        'documents',
        'kyc_data',
        // Home address: owner and admin only, never on ride/order payloads.
        'address',
        'city',
        'state',
        'pincode',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = self::SENSITIVE_ATTRIBUTES;

    protected $fillable = [
        'user_id',
        'address',
        'city',
        'state',
        'pincode',
        'status',
        'service_type',
        'service_types',
        'vehicle_type',
        'vehicle_number',
        'vehicle_model',
        'vehicle_color',
        'license_number',
        'license_expiry',
        'aadhar_number',
        'bank_account_name',
        'bank_account_number',
        'bank_ifsc',
        'bank_name',
        'latitude',
        'longitude',
        'current_zone_id',
        'heading',
        'speed',
        'accuracy',
        'last_location_at',
        'is_online',
        'is_busy',
        'active_batch_order_count',
        'rejection_reason',
        'reviewed_at',
        'documents',
        'kyc_data',
        'rating',
        'rating_count',
        'total_deliveries',
        'total_earnings',
        'accepted_orders',
        'rejected_orders',
    ];

    protected function casts(): array
    {
        return [
            'license_expiry' => 'date',
            'aadhar_number' => 'encrypted',
            'bank_account_number' => 'encrypted',
            'bank_ifsc' => 'encrypted',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'heading' => 'decimal:2',
            'speed' => 'decimal:2',
            'accuracy' => 'decimal:2',
            'last_location_at' => 'datetime',
            'is_online' => 'boolean',
            'is_busy' => 'boolean',
            'active_batch_order_count' => 'integer',
            'reviewed_at' => 'datetime',
            'service_types' => 'array',
            'documents' => 'array',
            'kyc_data' => 'array',
            'rating' => 'decimal:2',
            'total_earnings' => 'decimal:2',
        ];
    }

    public const SERVICES = ['food', 'grocery'];

    /**
     * Keep the legacy single `service_type` (primary vertical) and the
     * `service_types` set consistent whichever one a caller writes.
     */
    protected static function booted(): void
    {
        static::saving(function (DeliveryPartner $partner) {
            if ($partner->isDirty('service_types') && ! empty($partner->service_types)) {
                $types = array_values(array_unique(array_filter((array) $partner->service_types, fn ($t) => in_array($t, self::SERVICES, true))));
                $types = $types ?: [$partner->service_type ?: 'food'];
                $partner->service_types = $types;

                if (! in_array($partner->service_type, $types, true)) {
                    $partner->service_type = $types[0];
                }

                return;
            }

            if ($partner->isDirty('service_type') || empty($partner->service_types)) {
                $partner->service_types = [$partner->service_type ?: 'food'];
            }
        });
    }

    /**
     * All verticals this partner can be dispatched for.
     *
     * @return list<string>
     */
    public function serviceTypes(): array
    {
        $types = array_values(array_filter((array) ($this->service_types ?? [])));

        return $types ?: [(string) ($this->service_type ?: 'food')];
    }

    public function servesService(?string $service): bool
    {
        return $service !== null && in_array($service, $this->serviceTypes(), true);
    }

    /**
     * Partners able to serve the given vertical (primary or additional).
     */
    public function scopeServingService($query, string $service)
    {
        return $query->where(function ($q) use ($service) {
            $q->where('service_type', $service)
                ->orWhere('service_types', 'like', '%"'.$service.'"%');
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function currentZone()
    {
        return $this->belongsTo(Zone::class, 'current_zone_id');
    }

    public function reviews()
    {
        return $this->morphMany(Review::class, 'reviewable');
    }

    /**
     * The partner's current trip, if any. `active_flag` is 1 while open and
     * NULL once closed, so the unique index keeps this to at most one batch.
     */
    public function activeBatch()
    {
        return $this->hasOne(DeliveryBatch::class, 'delivery_partner_id')
            ->where('status', DeliveryBatch::STATUS_ACTIVE)
            ->latestOfMany('id');
    }

    public function deliveryBatches()
    {
        return $this->hasMany(DeliveryBatch::class, 'delivery_partner_id');
    }
}
