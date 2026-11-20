<?php

namespace App\Models;

use Database\Factories\StaffDepartmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A department / section of the admin staff (Operations, Support, Finance,
 * ...). Admins manage the list; staff and tasks point at it.
 */
class StaffDepartment extends Model
{
    /** @use HasFactory<StaffDepartmentFactory> */
    use HasFactory;

    protected $fillable = ['name', 'slug', 'description', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<StaffProfile, $this>
     */
    public function profiles(): HasMany
    {
        return $this->hasMany(StaffProfile::class, 'department_id');
    }

    /**
     * @return HasMany<StaffTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(StaffTask::class, 'department_id');
    }
}
