<?php

namespace App\Models\AtsCommon;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AtsUserCorphiveMapping extends Model
{
    use HasFactory;

    protected $table = 'ats_user_corphive_mappings';

    protected $fillable = [
        'organization_id',
        'ats_user_id',
        'corphive_user_id',
        'corphive_email',
        'corphive_mobile',
        'lookup_status',
        'lookup_message',
        'last_checked_at',
        'is_active',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'ats_user_id' => 'integer',
        'corphive_user_id' => 'integer',
        'last_checked_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function atsUser()
    {
        return $this->belongsTo(
            User::class,
            'ats_user_id'
        );
    }
}