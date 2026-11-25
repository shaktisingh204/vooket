<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One "bring Vooket to my area" vote. A voter (signed-in customer or guest
 * device) votes at most once per area; see the create migration.
 */
class ServiceAreaVote extends Model
{
    public const UPDATED_AT = null;

    public const SERVICES = ['food', 'grocery', 'ride', 'all'];

    protected $fillable = [
        'user_id',
        'device_hash',
        'ip_hash',
        'voter_key',
        'area_key',
        'area_label',
        'latitude',
        'longitude',
        'pincode',
        'locality',
        'district',
        'state',
        'service',
    ];

    protected $hidden = ['device_hash', 'ip_hash', 'voter_key'];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
