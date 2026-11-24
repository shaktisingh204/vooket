<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VehicleDocument extends Model
{
    use HasFactory;

    /**
     * Storage-internal path of a private file. Never serialized: files are
     * opened through the authenticated /kyc-documents route by document id.
     *
     * @var list<string>
     */
    protected $hidden = ['file_path'];

    protected $fillable = [
        'driver_id',
        'vehicle_id',
        'type',
        'file_path',
        'filename',
        'expiry_date',
        'status',
        'rejection_reason',
        'reviewed_at',
        'reviewed_by',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'reviewed_at' => 'datetime',
        ];
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }
}
