<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserActivityEvent extends Model
{
    public const UPDATED_AT = null;

    public const TYPES = ['view', 'search', 'add_to_cart', 'order'];

    public const ENTITY_TYPES = ['product', 'restaurant', 'store', 'category', 'query', 'order'];

    protected $fillable = [
        'user_id',
        'type',
        'entity_type',
        'entity_id',
        'vertical',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
