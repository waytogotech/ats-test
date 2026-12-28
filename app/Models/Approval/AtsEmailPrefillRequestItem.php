<?php

namespace App\Models\Approval;

use App\Models\User;
use App\Models\Candidates\CandidatePipelineMapping;
use Illuminate\Database\Eloquent\Model;

class AtsEmailPrefillRequestItem extends Model
{
    protected $table = 'ats_email_prefill_request_items';

    protected $fillable = [
        'request_id',
        'candidate_pipeline_mapping_id',
        'sourced_by',
        'manual_values',
        'initial_missing_fields',
        'initial_resume_missing',
        'requested_at',
        'updated_by',
    ];

    protected $casts = [
        'request_id' => 'integer',
        'candidate_pipeline_mapping_id' => 'integer',
        'sourced_by' => 'integer',
        'manual_values' => 'array',
        'initial_missing_fields' => 'array',
        'initial_resume_missing' => 'boolean',
        'requested_at' => 'datetime',
        'updated_by' => 'integer',
    ];

    public function request()
    {
        return $this->belongsTo(
            AtsEmailPrefillRequest::class,
            'request_id'
        );
    }

    public function mapping()
    {
        return $this->belongsTo(
            CandidatePipelineMapping::class,
            'candidate_pipeline_mapping_id'
        );
    }

    public function sourcedBy()
    {
        return $this->belongsTo(
            User::class,
            'sourced_by'
        );
    }

    public function updatedBy()
    {
        return $this->belongsTo(
            User::class,
            'updated_by'
        );
    }
}