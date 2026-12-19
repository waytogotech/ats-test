<?php

namespace App\Models\Job;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AtsJobMergeItem extends Model
{
    protected $table = 'ats_job_merge_items';

    protected $fillable = [
        'merge_group_id', 'job_source', 'job_id', 'external_job_id',
        'job_key', 'owner_ats_user_id', 'owner_external_recruiter_id',
        'is_primary', 'match_score',
    ];

    protected $casts = ['is_primary' => 'boolean', 'match_score' => 'decimal:2'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(AtsJobMergeGroup::class, 'merge_group_id');
    }
}
