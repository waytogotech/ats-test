<?php

namespace App\Models\WorkManage;

use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\Candidates\Candidate;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class WorkManageTaskCandidate extends Model
{
    protected $table = 'ats_work_manage_task_candidates';

   protected $fillable = [
    'work_manage_task_id',
    'organization_id',
    'job_key',
    'candidate_key',
    'candidate_source',
    'candidate_id',
    'external_candidate_id',
    'calling_status',
    'reminder_at',
    'cv_approval_id',
    'notes',
    'candidate_ownership_days',
    'task_edit_days',
    'ownership_expires_at',
    'edit_expires_at',
    'created_by',
    'updated_by',
];

    protected $casts = [
    'work_manage_task_id' => 'integer',
    'organization_id' => 'integer',
    'candidate_id' => 'integer',
    'external_candidate_id' => 'integer',
    'cv_approval_id' => 'integer',
    'reminder_at' => 'datetime',
    'candidate_ownership_days' => 'integer',
    'task_edit_days' => 'integer',
    'ownership_expires_at' => 'datetime',
    'edit_expires_at' => 'datetime',
    'created_by' => 'integer',
    'updated_by' => 'integer',
];
    public function task()
    {
        return $this->belongsTo(
            WorkManageTask::class,
            'work_manage_task_id'
        );
    }

    public function candidate()
    {
        return $this->belongsTo(
            Candidate::class,
            'candidate_id'
        );
    }

    public function cvApproval()
    {
        return $this->belongsTo(
            AtsCandidateCvApproval::class,
            'cv_approval_id'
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