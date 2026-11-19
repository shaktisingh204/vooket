<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Commission extends Model
{
    use HasFactory;

    /**
     * The recorded commission (gross, rate, amount, net, party, source) is
     * write-once. Refunds book CommissionReversal rows instead of editing it;
     * `status` is the only lifecycle marker that may move afterwards.
     */
    use WriteOnceRecord;

    public const STATUS_REVERSED = 'reversed';

    public const STATUS_PARTIALLY_REVERSED = 'partially_reversed';

    protected $fillable = [
        'commission_number',
        'service',
        'party_type',
        'vendor_id',
        'driver_id',
        'delivery_partner_id',
        'source_type',
        'source_id',
        'gross_amount',
        'commission_amount',
        'commission_rate',
        'commission_type',
        'net_amount',
        'status',
        'breakdown',
    ];

    protected function casts(): array
    {
        return [
            'gross_amount' => 'decimal:2',
            'commission_amount' => 'decimal:2',
            'commission_rate' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'breakdown' => 'array',
        ];
    }

    /**
     * @return list<string>
     */
    public function writeOnceLifecycleColumns(): array
    {
        return ['status'];
    }

    /**
     * A fully reversed commission is final, and the reversal labels must be
     * backed by reversal entries so the label can never disagree with them.
     */
    protected function writeOnceLifecycleViolation(): ?string
    {
        if (strtolower((string) $this->getRawOriginal('status')) === self::STATUS_REVERSED) {
            return 'a reversed commission is final';
        }

        $target = strtolower((string) $this->status);
        $reversedPaise = (int) round($this->reversedTotal() * 100);
        $commissionPaise = (int) round((float) $this->commission_amount * 100);

        if ($target === self::STATUS_REVERSED && $reversedPaise < $commissionPaise) {
            return 'a commission is only reversed once reversal entries cover its full amount';
        }

        if ($target === self::STATUS_PARTIALLY_REVERSED && $reversedPaise <= 0) {
            return 'a commission is only partially reversed once a reversal entry exists';
        }

        return null;
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(CommissionReversal::class);
    }

    /**
     * Sum of the reversal entries booked against this commission.
     */
    public function reversedTotal(): float
    {
        return round((float) $this->reversals()->sum('amount'), 2);
    }

    /**
     * Commission still earned after reversals.
     */
    public function netCommission(): float
    {
        return round(max(0.0, (float) $this->commission_amount - $this->reversedTotal()), 2);
    }

    /**
     * SQL expression for a commission row's net amount (commission minus its
     * reversal entries), for aggregate queries over the commissions table.
     */
    public static function netAmountSql(string $table = 'commissions'): string
    {
        return "({$table}.commission_amount - COALESCE((SELECT SUM(commission_reversals.amount) FROM commission_reversals WHERE commission_reversals.commission_id = {$table}.id), 0))";
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function deliveryPartner()
    {
        return $this->belongsTo(DeliveryPartner::class);
    }
}
