<?php

namespace App\Models\Candidates;

use App\Models\Interview\AtsInterview;
use App\Models\Candidates\AtsCandidateActivity;
use App\Models\Job\JobBasicDetail;
use App\Models\Pipeline\Pipeline;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Offer\AtsOffer;
use App\Models\Job\AtsJobApplication;

class CandidatePipelineMapping extends Model
{
    use HasFactory;

    protected $table = 'ats_candidate_pipeline_mappings';

    protected $fillable = [
        'candidate_id',
        'candidate_source',
        'external_candidate_id',
        'job_id',
        'job_source',
        'external_job_id',
        'pipeline_id',
        'pipeline_stage_id',
        'stage',
        'status',
        'created_by',
        'recruitment_status',
'is_process_completed',
'process_completed_at',
'recruitment_status_updated_by',
'recruitment_status_updated_at',
'recruitment_remarks',
    ];

    protected $casts = [
        'candidate_id' => 'integer',
        'external_candidate_id' => 'integer',
        'job_id' => 'integer',
        'external_job_id' => 'integer',
        'pipeline_id' => 'integer',
        'pipeline_stage_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function candidate()
    {
        return $this->belongsTo(Candidate::class, 'candidate_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
    public function atsApplication()
{
    return $this->hasOne(
        AtsJobApplication::class,
        'candidate_pipeline_mapping_id'
    );
}
    public function recruitmentStatusUpdatedBy()
{
    return $this->belongsTo(
        User::class,
        'recruitment_status_updated_by',
        'id'
    );
}

    public function job()
    {
        return $this->belongsTo(JobBasicDetail::class, 'job_id');
    }

    public function pipeline()
    {
        return $this->belongsTo(Pipeline::class, 'pipeline_id');
    }

    public function pipelineStage()
    {
        return $this->belongsTo(PipelineStage::class, 'pipeline_stage_id');
    }

    public function interviews()
    {
        return $this->hasMany(AtsInterview::class, 'candidate_pipeline_mapping_id');
    }


    public function activities()
    {
        return $this->hasMany(AtsCandidateActivity::class, 'candidate_pipeline_mapping_id')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');
    }


    public function latestActivity()
    {
        return $this->hasOne(AtsCandidateActivity::class, 'candidate_pipeline_mapping_id')
            ->latestOfMany('occurred_at');
    }

    public function offers()
{
    return $this->hasMany(
        AtsOffer::class,
        'candidate_pipeline_mapping_id'
    );
}

public function latestOffer()
{
    return $this->hasOne(
        AtsOffer::class,
        'candidate_pipeline_mapping_id'
    )->latestOfMany();
}
}
