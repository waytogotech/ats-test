<?php

namespace App\Models\AtsCommon;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AtsCorphiveUserSyncState extends Model
{
    use HasFactory;

    protected $table = 'ats_corphive_user_sync_states';

    protected $fillable = [
        'organization_id',
        'last_processed_user_id',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'last_processed_user_id' => 'integer',
    ];
}