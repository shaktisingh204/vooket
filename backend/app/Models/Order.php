<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'order_number',
        'idempotency_key',
        'idempotency_fingerprint',
        'user_id',
        'vendor_id',
        'restaurant_id',
        'store_id',
        'order_type',
        'status',
        'payment_status',
        'payment_method',
        'address_id',
        'pickup_zone_id',
        'drop_zone_id',
        'delivery_address_snapshot',
        'subtotal',
        'discount_amount',
        'tax_amount',
        'delivery_fee',
        'delivery_gst_percent',
        'delivery_gst_amount',
        'packaging_fee',
        'handling_fee',
        'extra_distance_fee',
        'weather_surcharge',
        'platform_fee',
        'total_amount',
        'wallet_used',
        'coupon_discount',
        'coupon_code',
        'gold_discount',
        'rank_discount',
        'customer_membership_id',
        'tip_amount',
        'round_off',
        'delivery_partner_id',
        'preparation_time_min',
        'timing_type',
        'scheduled_at',
        'scheduled_release_at',
        'delivery_slot_id',
        'slot_released_at',
        'confirmed_at',
        'preparing_at',
        'picking_at',
        'packing_at',
        'packed_at',
        'ready_at',
        'partner_assigned_at',
        'picked_up_at',
        'out_for_delivery_at',
        'arrived_at',
        'delivered_at',
        'delivery_payment_collected_at',
        'delivery_payment_collected_via',
        'delivery_payment_settled_at',
        'delivery_otp_verified_at',
        'delivery_otp_resend_count',
        'cancelled_at',
        'cancel_reason',
        'cancelled_by_type',
        'cancelled_by',
        'customer_note',
        'substitution_preference',
        'original_subtotal',
        'original_delivery_fee',
        'original_total',
        'commission_fee',
        'net_vendor_payout',
        'vendor_payout_status',
        'vendor_payout_at',
        'partner_payout',
        'partner_payout_status',
        'partner_payout_at',
        'refund_amount',
        'refund_status',
        'refunded_at',
        'delivered_via',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'delivery_address_snapshot' => 'array',
            'discount_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'delivery_gst_amount' => 'decimal:2',
            'packaging_fee' => 'decimal:2',
            'handling_fee' => 'decimal:2',
            'extra_distance_fee' => 'decimal:2',
            'weather_surcharge' => 'decimal:2',
            'platform_fee' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'wallet_used' => 'decimal:2',
            'coupon_discount' => 'decimal:2',
            'gold_discount' => 'decimal:2',
            'rank_discount' => 'decimal:2',
            'tip_amount' => 'decimal:2',
            'round_off' => 'decimal:2',
            'scheduled_at' => 'datetime',
            'scheduled_release_at' => 'datetime',
            'slot_released_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'preparing_at' => 'datetime',
            'picking_at' => 'datetime',
            'packing_at' => 'datetime',
            'packed_at' => 'datetime',
            'ready_at' => 'datetime',
            'partner_assigned_at' => 'datetime',
            'picked_up_at' => 'datetime',
            'out_for_delivery_at' => 'datetime',
            'arrived_at' => 'datetime',
            'delivered_at' => 'datetime',
            'delivery_payment_collected_at' => 'datetime',
            'delivery_payment_settled_at' => 'datetime',
            'delivery_otp_verified_at' => 'datetime',
            'delivery_otp_resend_count' => 'integer',
            'cancelled_at' => 'datetime',
            'commission_fee' => 'decimal:2',
            'net_vendor_payout' => 'decimal:2',
            'partner_payout' => 'decimal:2',
            'vendor_payout_at' => 'datetime',
            'partner_payout_at' => 'datetime',
            'refund_amount' => 'decimal:2',
            'refunded_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    /**
     * The grocery delivery slot this order was booked into, if any.
     */
    public function deliverySlot(): BelongsTo
    {
        return $this->belongsTo(DeliverySlot::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function statusHistory()
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    public function deliveryPartner()
    {
        return $this->belongsTo(DeliveryPartner::class);
    }

    public function address()
    {
        return $this->belongsTo(Address::class);
    }

    public function pickupZone()
    {
        return $this->belongsTo(Zone::class, 'pickup_zone_id');
    }

    public function dropZone()
    {
        return $this->belongsTo(Zone::class, 'drop_zone_id');
    }

    public function dispatchLogs()
    {
        return $this->hasMany(DispatchLog::class);
    }

    public function payments(): MorphMany
    {
        return $this->morphMany(Payment::class, 'payable');
    }

    public function refunds(): MorphMany
    {
        return $this->morphMany(Refund::class, 'refundable');
    }

    public function deliveryPartnerEarnings(): HasMany
    {
        return $this->hasMany(DeliveryPartnerEarning::class);
    }

    public function settlementItems(): HasMany
    {
        return $this->hasMany(SettlementItem::class, 'source_id')
            ->where('source_type', 'order');
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class, 'reference_id')
            ->whereIn('reference_type', ['order', self::class]);
    }

    /**
     * Fields of `meta.delivery_pricing` that are safe to show a customer.
     *
     * The Admin-funded delivery cost and the raw setting keys/values are
     * commercial internals, so they are stripped from every customer-facing
     * response while remaining on the order for settlement and audit.
     *
     * @var array<int, string>
     */
    private const CUSTOMER_PRICING_FIELDS = [
        'delivery_mode',
        'scheduled_delivery_type',
        'distance_km',
        'customer_delivery_fee',
        'delivery_gst_percent',
        'delivery_gst_amount',
        'packaging_charge',
        'handling_fee',
        'extra_distance_km',
        'extra_distance_fee',
        'weather_surcharge',
        'weather_mode',
        'weather_surcharge_gst_included',
        'weather_surcharge_gst_amount',
    ];

    /**
     * Whether the order's delivery GST also covers its weather surcharge
     * (admin option Settings > Pricing options, frozen at checkout).
     */
    public function deliveryGstCoversWeatherSurcharge(): bool
    {
        $snapshot = $this->meta['delivery_pricing'] ?? null;

        return is_array($snapshot) && ($snapshot['weather_surcharge_gst_included'] ?? false) === true;
    }

    /**
     * Replace the in-memory pricing snapshot with its customer-safe subset.
     *
     * Deliberately mutates only the loaded model, never the database, so the
     * full snapshot still drives partner earnings and settlement. Call it on the
     * model instance just before returning it from a customer endpoint.
     */
    public function hideInternalPricingSnapshot(): self
    {
        $meta = $this->meta;
        $snapshot = is_array($meta['delivery_pricing'] ?? null) ? $meta['delivery_pricing'] : null;

        if ($snapshot === null) {
            return $this;
        }

        $meta['delivery_pricing'] = array_intersect_key($snapshot, array_flip(self::CUSTOMER_PRICING_FIELDS));
        $this->setAttribute('meta', $meta);

        return $this;
    }

    /**
     * Payment methods that must be settled online before the order may reach
     * the vendor or dispatch. A wallet order must be covered in full by the
     * balance at checkout (OrderService rejects a short wallet).
     */
    public const PREPAID_PAYMENT_METHODS = ['online', 'wallet'];

    /**
     * Payment states in which a prepaid order counts as paid.
     */
    public const SETTLED_PAYMENT_STATUSES = ['paid', 'PAID', 'refunded', 'REFUNDED', 'partially_refunded', 'PARTIALLY_REFUNDED'];

    /**
     * True while an online/wallet order still waits for its payment to succeed.
     * Such orders must not be shown to the vendor nor dispatched.
     */
    public function isAwaitingOnlinePayment(): bool
    {
        return in_array(strtolower((string) $this->payment_method), self::PREPAID_PAYMENT_METHODS, true)
            && ! in_array((string) $this->payment_status, self::SETTLED_PAYMENT_STATUSES, true);
    }

    /**
     * True while a food order booked for a later slot is still held back
     * from the vendor (SCHEDULED, before `scheduled_release_at`).
     */
    public function isHeldForSchedule(): bool
    {
        return $this->order_type === 'food' && strtoupper((string) $this->status) === 'SCHEDULED';
    }

    /**
     * Limit to orders a vendor may see: cash orders, and prepaid orders whose
     * payment has succeeded. A scheduled food order stays hidden until it is
     * released into the vendor's queue.
     */
    public function scopeVisibleToVendor($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('payment_method')
                ->orWhereNotIn('payment_method', self::PREPAID_PAYMENT_METHODS)
                ->orWhereIn('payment_status', self::SETTLED_PAYMENT_STATUSES);
        })->where(function ($q) {
            $q->where('status', '<>', 'SCHEDULED')
                ->orWhere('order_type', '<>', 'food');
        });
    }
}
