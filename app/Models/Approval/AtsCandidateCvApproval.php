<?php

namespace App\Models\Approval;

use App\Models\Candidates\Candidate;
use App\Models\Job\JobBasicDetail;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsCandidateCvApproval extends Model
{
    protected $table =
        'ats_candidate_cv_approvals';

    protected $fillable = [
        'organization_id',

        'candidate_source',
        'candidate_id',
        'external_candidate_id',

        'job_source',
        'job_id',
        'external_job_id',

        'status',
        'approval_source',

        'requested_by',
        'requested_at',

        'reviewed_by',
        'reviewed_at',

        'remarks',
        'rejection_reason',
        'candidate_ownership_days',
'ownership_expires_at',
    ];

    protected $casts = [
        'organization_id' =>
            'integer',

        'candidate_id' =>
            'integer',

        'external_candidate_id' =>
            'integer',

        'job_id' =>
            'integer',

        'external_job_id' =>
            'integer',

        'requested_by' =>
            'integer',

        'reviewed_by' =>
            'integer',

        'requested_at' =>
            'datetime',

        'reviewed_at' =>
            'datetime',
            'candidate_ownership_days' => 'integer',
'ownership_expires_at' => 'datetime',
    ];

    public function candidate()
    {
        return $this->belongsTo(
            Candidate::class,
            'candidate_id'
        );
    }

    public function job()
    {
        return $this->belongsTo(
            JobBasicDetail::class,
            'job_id'
        );
    }

    public function requester()
    {
        return $this->belongsTo(
            User::class,
            'requested_by'
        );
    }

      public function approvalQueries()
{
    return $this->hasMany(
        \App\Models\AtsCommon\AtsApprovalQuery::class,
        'approval_id',
        'id'
    )->where('approval_type', 'cv');
}

    public function reviewer()
    {
        return $this->belongsTo(
            User::class,
            'reviewed_by'
        );
    }
}
