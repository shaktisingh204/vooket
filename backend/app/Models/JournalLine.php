<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class JournalLine extends Model
{
    use HasFactory;

    /**
     * Posted journal records are immutable: corrections are booked as
     * reversing entries (JournalService::reverseEntry), never by editing or
     * deleting history.
     */
    use WriteOnceRecord;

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
