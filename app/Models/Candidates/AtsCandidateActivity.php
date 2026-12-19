<?php

namespace App\Models\Candidates;

use App\Models\Pipeline\Pipeline;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsCandidateActivity extends Model
{
    protected $table = 'ats_candidate_activities';

    protected $fillable = [
        'organization_id',
        'candidate_pipeline_mapping_id',

        'candidate_id',
        'candidate_source',
        'external_candidate_id',

        'job_id',
        'job_source',
        'external_job_id',

        'pipeline_id',
        'pipeline_stage_id',

        'from_stage_id',
        'to_stage_id',

        'activity_type',
        'title',
        'description',

        'subject_type',
        'subject_id',

        'metadata',

        'actor_id',

        'occurred_at',
    ];

    protected $casts = [
        'metadata' => 'array',

        'occurred_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function mapping()
    {
        return $this->belongsTo(
            CandidatePipelineMapping::class,
            'candidate_pipeline_mapping_id'
        );
    }

    public function pipeline()
    {
        return $this->belongsTo(
            Pipeline::class,
            'pipeline_id'
        );
    }

    public function pipelineStage()
    {
        return $this->belongsTo(
            PipelineStage::class,
            'pipeline_stage_id'
        );
    }

    public function fromStage()
    {
        return $this->belongsTo(
            PipelineStage::class,
            'from_stage_id'
        );
    }

    public function toStage()
    {
        return $this->belongsTo(
            PipelineStage::class,
            'to_stage_id'
        );
    }

    public function actor()
    {
        return $this->belongsTo(
            User::class,
            'actor_id'
        );
    }
}
