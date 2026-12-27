<?php

namespace App\Models\Job;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsJobInternalRecruiterResponsibility extends Model
{
    protected $table =
        'ats_job_internal_recruiter_responsibilities';

    protected $fillable = [
        'job_basic_detail_id',
        'user_id',
        'job_approval',
        'sourcing',
        'cv_approval',
    ];

    protected $casts = [
        'job_basic_detail_id' =>
            'integer',

        'user_id' =>
            'integer',

        'job_approval' =>
            'boolean',

        'sourcing' =>
            'boolean',

        'cv_approval' =>
            'boolean',
    ];

    public function job()
    {
        return $this->belongsTo(
            JobBasicDetail::class,
            'job_basic_detail_id'
        );
    }

    public function user()
    {
        return $this->belongsTo(
            User::class,
            'user_id'
        );
    }
}
