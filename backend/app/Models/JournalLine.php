<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class JournalLine extends Model
{
    use HasFactory;

    protected $fillable = [
        'journal_entry_id',
        'account',
        'party_type',
        'party_id',
        'direction',
        'amount',
        'currency',
        'memo',
        'meta',
    ];

    /**
     * Posted journal records are immutable: corrections are booked as
     * reversing entries (JournalService::reverseEntry), never by editing or
     * deleting history.
     */
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('Journal line records are immutable; post a reversing entry instead.');
        });

        static::deleting(function (): void {
            throw new \LogicException('Journal line records are immutable; post a reversing entry instead.');
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'meta' => 'array',
        ];
    }

    public function journalEntry()
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
