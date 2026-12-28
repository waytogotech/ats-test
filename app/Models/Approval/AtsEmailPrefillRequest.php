<?php

namespace App\Models\Approval;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsEmailPrefillRequest extends Model
{
    protected $table = 'ats_email_prefill_requests';

    protected $fillable = [
        'organization_id',
        'company_id',
        'job_id',
        'job_source',
        'external_job_id',
        'pipeline_id',
        'pipeline_stage_id',
        'selected_fields',
        'requested_by',
        'requested_at',
        'status',
        'email_approval_batch_id',
        'submitted_by',
        'submitted_at',
    ];

    protected $attributes = [
        'status' => 'open',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'company_id' => 'integer',
        'job_id' => 'integer',
        'external_job_id' => 'integer',
        'pipeline_id' => 'integer',
        'pipeline_stage_id' => 'integer',
        'selected_fields' => 'array',
        'requested_by' => 'integer',
        'requested_at' => 'datetime',
        'email_approval_batch_id' => 'integer',
        'submitted_by' => 'integer',
        'submitted_at' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(
            AtsEmailPrefillRequestItem::class,
            'request_id'
        );
    }

    public function requester()
    {
        return $this->belongsTo(
            User::class,
            'requested_by'
        );
    }

    public function submitter()
    {
        return $this->belongsTo(
            User::class,
            'submitted_by'
        );
    }

    public function emailApprovalBatch()
    {
        return $this->belongsTo(
            AtsEmailApprovalBatch::class,
            'email_approval_batch_id'
        );
    }
}