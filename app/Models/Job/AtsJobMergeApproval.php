<?php

namespace App\Models\Job;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AtsJobMergeApproval extends Model
{
    protected $table = 'ats_job_merge_approvals';

    protected $fillable = [
        'merge_group_id', 'approver_ats_user_id', 'approver_external_recruiter_id',
        'approver_key', 'status', 'remarks', 'decided_at',
    ];

    protected $casts = ['decided_at' => 'datetime'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(AtsJobMergeGroup::class, 'merge_group_id');
    }
}
