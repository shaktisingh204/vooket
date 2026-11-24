<?php

namespace App\Models;

use App\Models\Concerns\RecordsAuditTrail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Administrative district inside a State. Zones belong to a district, which
 * gives admin lists and vendor onboarding a State -> District -> Zone picker.
 *
 * @property int $id
 * @property int $state_id
 * @property string $name
 * @property string|null $code
 * @property bool $is_active
 */
class District extends Model
{
    use HasFactory, RecordsAuditTrail;

    protected $fillable = [
        'state_id',
        'name',
        'code',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    public function zones(): HasMany
    {
        return $this->hasMany(Zone::class);
    }
}
