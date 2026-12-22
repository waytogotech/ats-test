<?php

namespace App\Models\Approval;

use App\Models\Pipeline\Pipeline;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsEmailApprovalBatch extends Model
{
    protected $table = 'ats_email_approval_batches';

    protected $fillable = [
        'organization_id',
        'company_id',
        'job_id',
        'job_source',
        'external_job_id',
        'pipeline_id',
        'pipeline_stage_id',
        'required_approval_count',
        'validity_days',
        'approval_condition_note',
        'email_subject',
        'email_message',
        'selected_fields',
        'job_snapshot',
        'status',
        'created_by',
        'sent_at',
        'completed_at',
    ];

    protected $attributes = [
        'required_approval_count' => 1,
        'validity_days' => 7,
        'status' => 'pending',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'company_id' => 'integer',
        'job_id' => 'integer',
        'external_job_id' => 'integer',
        'pipeline_id' => 'integer',
        'pipeline_stage_id' => 'integer',
        'required_approval_count' => 'integer',
        'validity_days' => 'integer',
        'selected_fields' => 'array',
        'job_snapshot' => 'array',
        'created_by' => 'integer',
        'sent_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(
            AtsEmailApprovalBatchItem::class,
            'batch_id'
        );
    }

    public function recipients()
    {
        return $this->hasMany(
            AtsEmailApprovalBatchRecipient::class,
            'batch_id'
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

    public function creator()
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }
}
