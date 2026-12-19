<?php

namespace App\Models\Job;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AtsJobMergeEvent extends Model
{
    public $timestamps = false;

    protected $table = 'ats_job_merge_events';

    protected $fillable = [
        'merge_group_id', 'actor_ats_user_id', 'actor_external_recruiter_id',
        'action', 'old_status', 'new_status', 'metadata', 'created_at',
    ];

    protected $casts = ['metadata' => 'array', 'created_at' => 'datetime'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(AtsJobMergeGroup::class, 'merge_group_id');
    }
}
