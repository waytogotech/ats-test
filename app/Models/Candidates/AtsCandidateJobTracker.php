<?php

namespace App\Models\Candidates;

use App\Models\Company\AtsCompany;
use App\Models\Job\JobBasicDetail;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsCandidateJobTracker extends Model
{
    protected $table = 'ats_candidate_job_trackers';

    protected $fillable = [
        'organization_id',
        'company_id',

        'job_source',
        'job_id',
        'external_job_id',

        'candidate_source',
        'candidate_id',
        'external_candidate_id',
        'candidate_key',

        'tracker_values',
        'manual_values',

        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'company_id' => 'integer',

        'job_id' => 'integer',
        'external_job_id' => 'integer',

        'candidate_id' => 'integer',
        'external_candidate_id' => 'integer',

        'tracker_values' => 'array',
        'manual_values' => 'array',

        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function company()
    {
        return $this->belongsTo(
            AtsCompany::class,
            'company_id'
        );
    }

    public function job()
    {
        return $this->belongsTo(
            JobBasicDetail::class,
            'job_id'
        );
    }

    public function candidate()
    {
        return $this->belongsTo(
            Candidate::class,
            'candidate_id'
        );
    }

    public function creator()
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }

    public function updater()
    {
        return $this->belongsTo(
            User::class,
            'updated_by'
        );
    }
}
