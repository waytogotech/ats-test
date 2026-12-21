<?php

namespace App\Models\Job;

use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Common\Status;
use App\Models\Pipeline\Pipeline;
use App\Models\Pipeline\PipelineStage;
use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsJobApplication extends Model
{
    protected $table = 'ats_job_applications';

    protected $fillable = [
        'organization_id',
        'company_id',
        'candidate_source',
        'candidate_id',
        'external_candidate_id',
        'candidate_reference_id',
        'job_source',
        'job_id',
        'external_job_id',
        'job_owner_id',
        'sourced_by',
        'cv_approval_id',
        'approved_by',
        'approved_at',
        'candidate_pipeline_mapping_id',
        'pipeline_id',
        'pipeline_stage_id',
        'application_status_id',
        'applied_at',
        'status_updated_at',
    ];

    protected $casts = [
        'approved_at' => 'datetime',
        'applied_at' => 'datetime',
        'status_updated_at' => 'datetime',
    ];

    public function candidate()
    {
        return $this->belongsTo(Candidate::class, 'candidate_id');
    }

    public function job()
    {
        return $this->belongsTo(JobBasicDetail::class, 'job_id');
    }

    public function jobOwner()
    {
        return $this->belongsTo(User::class, 'job_owner_id');
    }

    public function sourcedBy()
    {
        return $this->belongsTo(User::class, 'sourced_by');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function cvApproval()
    {
        return $this->belongsTo(
            AtsCandidateCvApproval::class,
            'cv_approval_id'
        );
    }

    public function pipelineMapping()
    {
        return $this->belongsTo(
            CandidatePipelineMapping::class,
            'candidate_pipeline_mapping_id'
        );
    }

    public function pipeline()
    {
        return $this->belongsTo(Pipeline::class, 'pipeline_id');
    }

    public function pipelineStage()
    {
        return $this->belongsTo(
            PipelineStage::class,
            'pipeline_stage_id'
        );
    }

    public function applicationStatus()
    {
        return $this->belongsTo(
            Status::class,
            'application_status_id'
        );
    }
}
