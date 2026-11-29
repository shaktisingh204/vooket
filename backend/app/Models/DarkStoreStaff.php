<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DarkStoreStaff extends Model
{
    use HasFactory;

    public const ROLE_OPERATOR = 'operator';

    public const ROLE_PICKER = 'picker';

    public const ROLE_PACKER = 'packer';

    protected $table = 'dark_store_staff';

    protected $fillable = ['dark_store_id', 'user_id', 'role', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function darkStore(): BelongsTo
    {
        return $this->belongsTo(DarkStore::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
