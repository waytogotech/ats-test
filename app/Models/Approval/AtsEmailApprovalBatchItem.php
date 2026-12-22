<?php

namespace App\Models\Approval;

use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsEmailApprovalBatchItem extends Model
{
    protected $table = 'ats_email_approval_batch_items';

    protected $fillable = [
        'batch_id',
        'candidate_pipeline_mapping_id',
        'candidate_id',
        'candidate_source',
        'external_candidate_id',
        'cv_approval_id',
        'sourced_by',
        'resume_url',
        'tracker_snapshot',
        'approved_count',
        'rejected_count',
        'pending_count',
        'status',
        'completed_by',
        'completed_at',
        'remarks',
    ];

    protected $attributes = [
        'approved_count' => 0,
        'rejected_count' => 0,
        'pending_count' => 0,
        'status' => 'pending',
    ];

    protected $casts = [
        'batch_id' => 'integer',
        'candidate_pipeline_mapping_id' => 'integer',
        'candidate_id' => 'integer',
        'external_candidate_id' => 'integer',
        'cv_approval_id' => 'integer',
        'sourced_by' => 'integer',
        'tracker_snapshot' => 'array',
        'approved_count' => 'integer',
        'rejected_count' => 'integer',
        'pending_count' => 'integer',
        'completed_by' => 'integer',
        'completed_at' => 'datetime',
    ];

    protected $appends = [
        'is_email_approval_completed',
    ];

    public function getIsEmailApprovalCompletedAttribute(): bool
    {
        return $this->status === 'completed';
    }

    public function batch()
    {
        return $this->belongsTo(
            AtsEmailApprovalBatch::class,
            'batch_id'
        );
    }

    public function pipelineMapping()
    {
        return $this->belongsTo(
            CandidatePipelineMapping::class,
            'candidate_pipeline_mapping_id'
        );
    }

    public function responses()
    {
        return $this->hasMany(
            AtsEmailApprovalBatchResponse::class,
            'batch_item_id'
        );
    }

    public function sourcedBy()
    {
        return $this->belongsTo(
            User::class,
            'sourced_by'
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