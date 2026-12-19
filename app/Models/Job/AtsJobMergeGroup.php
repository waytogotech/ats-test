<?php

namespace App\Models\Job;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AtsJobMergeGroup extends Model
{
    protected $table = 'ats_job_merge_groups';

    protected $fillable = [
        'organization_id', 'requested_by', 'status', 'required_approvals',
        'approved_approvals', 'activated_at', 'rejected_at', 'cancelled_at',
        'inactivated_at', 'request_remarks',
    ];

    protected $casts = [
        'activated_at' => 'datetime', 'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime', 'inactivated_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(AtsJobMergeItem::class, 'merge_group_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(AtsJobMergeApproval::class, 'merge_group_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AtsJobMergeEvent::class, 'merge_group_id');
    }
}
