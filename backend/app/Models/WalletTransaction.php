<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WalletTransaction extends Model
{
    use HasFactory;

    /**
     * Wallet movements are write-once: amount, balances, direction, party and
     * reference never change after insert, and rows are never deleted. A
     * wrong movement is corrected by a new ADJUSTMENT / REVERSAL row.
     */
    use WriteOnceRecord;

    /**
     * A withdrawal reservation is written as `pending` and settles exactly
     * once into one of these states.
     */
    public const TERMINAL_STATUSES = ['completed', 'reversed', 'failed'];

    /**
     * The only columns a pending reservation may set when it settles.
     *
     * @return list<string>
     */
    public function writeOnceLifecycleColumns(): array
    {
        return ['status', 'reversed_at', 'meta'];
    }

    protected function writeOnceLifecycleViolation(): ?string
    {
        $from = (string) $this->getRawOriginal('status');

        if ($from !== 'pending') {
            return "a {$from} wallet transaction is final";
        }

        if (! in_array($this->status, self::TERMINAL_STATUSES, true)) {
            return 'a pending wallet transaction may only settle to '.implode(', ', self::TERMINAL_STATUSES);
        }

        return null;
    }

    protected $fillable = [
        'transaction_id',
        'wallet_id',
        'user_id',
        'type',
        'service',
        'amount',
        'balance_before',
        'balance_after',
        'currency',
        'direction',
        'status',
        'reference_type',
        'reference_id',
        'description',
        'meta',
        'idempotency_key',
        'reversed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'balance_before' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'meta' => 'array',
            'reversed_at' => 'datetime',
        ];
    }

    public function wallet()
    {
        return $this->belongsTo(Wallet::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
