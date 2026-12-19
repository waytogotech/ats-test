<?php

namespace App\Models\Corphive;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AtsCorphiveJob extends Model
{
    use HasFactory;

    protected $table = 'ats_corphive_jobs';

    protected $fillable = [
        'organization_id',
        'ats_user_id',
        'corphive_user_id',
        'corphive_job_id',
        'job_title',
        'corphive_status',
        'sync_status',
        'last_sync_error',
        'last_synced_at',
        'job_payload',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'ats_user_id' => 'integer',
        'corphive_user_id' => 'integer',
        'corphive_job_id' => 'integer',
        'corphive_status' => 'integer',
        'last_synced_at' => 'datetime',
        'job_payload' => 'array',
    ];

    public function atsUser()
    {
        return $this->belongsTo(
            User::class,
            'ats_user_id'
        );
    }
}