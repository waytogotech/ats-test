<?php

namespace App\Models\AtsCommon;

use Illuminate\Database\Eloquent\Model;

class AtsOtpVerification extends Model
{
    protected $fillable = [
        'email',
        'mobile_country_code',
        'mobile_number',
        'type',
        'otp',
        'purpose',
        'expires_at',
        'verified_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'verified_at' => 'datetime',
    ];
}
