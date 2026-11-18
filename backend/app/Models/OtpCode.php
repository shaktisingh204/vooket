<?php

namespace App\Models;

use App\Casts\EncryptedOtp;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OtpCode extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'phone',
        'destination',
        'email',
        'otp',
        'purpose',
        'token',
        'attempts',
        'expires_at',
        'used_at',
    ];

    /**
     * OTP material is never serialised into API responses or logs.
     *
     * @var list<string>
     */
    protected $hidden = [
        'otp',
        'token',
    ];

    protected function casts(): array
    {
        return [
            'otp' => EncryptedOtp::class,
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }
}
