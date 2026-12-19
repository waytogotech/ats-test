<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GoogleCalendarCredential extends Model
{
    use HasFactory;

    protected $table = 'google_calendar_credentials';

    protected $fillable = [
        'user_id',
        'access_token',
        'refresh_token',
        'token_type',
        'scope',
        'expires_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
    ];
}