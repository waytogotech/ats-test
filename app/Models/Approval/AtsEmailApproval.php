<?php

namespace App\Models\Approval;

use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Pipeline\Pipeline;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsEmailApproval extends Model
{
    protected $table = 'ats_email_approvals';

    protected $fillable = [
        'organization_id',
        'candidate_pipeline_mapping_id',
        'pipeline_id',
        'pipeline_stage_id',
        'required_approval_count',
        'approval_condition_note',
        'validity_days',
        'email_subject',
        'email_message',
        'status',
        'created_by',
        'completed_by',
        'completed_at',
        'remarks',
    ];

    protected $attributes = [
        'required_approval_count' => 0,
        'validity_days' => 7,
        'status' => 'pending',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'candidate_pipeline_mapping_id' => 'integer',
        'pipeline_id' => 'integer',
        'pipeline_stage_id' => 'integer',
        'required_approval_count' => 'integer',
        'validity_days' => 'integer',
        'created_by' => 'integer',
        'completed_by' => 'integer',
        'completed_at' => 'datetime',
    ];

    public function pipelineMapping()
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

    public function recipients()
    {
        return $this->hasMany(
            AtsEmailApprovalRecipient::class,
            'email_approval_id'
        );
    }

    public function creator()
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }

    public function completedBy()
    {
        return $this->belongsTo(
            User::class,
            'completed_by'
        );
    }
}
