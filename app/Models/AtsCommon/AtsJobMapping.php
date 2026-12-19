<?php

namespace App\Models\AtsCommon;

use App\Models\User;
use App\Models\Job\JobBasicDetail;
use Illuminate\Database\Eloquent\Model;

class AtsJobMapping extends Model
{
    protected $table = 'ats_job_mappings';

    protected $fillable = [
        'organization_id',
        'ats_job_id',
        'external_job_id',
        'external_platform',
        'published_by',
        'external_recruiter_id',
        'sync_status',
        'sync_error',
        'published_at',
    ];

    protected $casts = [
        'published_at' => 'datetime',
    ];

    public function organization()
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function job()
    {
        return $this->belongsTo(JobBasicDetail::class, 'ats_job_id');
    }

    public function publisher()
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
