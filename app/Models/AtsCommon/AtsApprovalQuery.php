<?php

namespace App\Models\AtsCommon;

use App\Models\User;
use App\Models\Candidates\Candidate;
use App\Models\Job\JobBasicDetail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class AtsApprovalQuery extends Model
{
    use HasFactory;

    protected $table = 'ats_approval_queries';

    public const TYPE_JOB = 'job';

    public const TYPE_CV = 'cv';

    public const STATUS_OPEN = 'Open';

    public const STATUS_IN_PROGRESS = 'In Progress';

    public const STATUS_CLOSED = 'Closed';

    protected $fillable = [
        'organization_id',
        'query_number',
        'approval_type',
        'approval_id',

        'job_source',
        'job_id',
        'external_job_id',

        'candidate_source',
        'candidate_id',
        'external_candidate_id',

        'requested_by',
        'raised_by',
        'tagged_user_ids',

        'subject',
        'note',
        'conversation',
        'status',

        'last_replied_by',
        'last_replied_at',

        'closed_by',
        'closed_at',
        'closing_note',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'approval_id' => 'integer',

        'job_id' => 'integer',
        'external_job_id' => 'integer',

        'candidate_id' => 'integer',
        'external_candidate_id' => 'integer',

        'requested_by' => 'integer',
        'raised_by' => 'integer',

        'tagged_user_ids' => 'array',
        'conversation' => 'array',

        'last_replied_by' => 'integer',
        'last_replied_at' => 'datetime',

        'closed_by' => 'integer',
        'closed_at' => 'datetime',

        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function requester()
    {
        return $this->belongsTo(
            User::class,
            'requested_by'
        );
    }

    public function raiser()
    {
        return $this->belongsTo(
            User::class,
            'raised_by'
        );
    }

    public function closer()
    {
        return $this->belongsTo(
            User::class,
            'closed_by'
        );
    }

    public function lastReplier()
    {
        return $this->belongsTo(
            User::class,
            'last_replied_by'
        );
    }

    public function job()
    {
        return $this->belongsTo(
            JobBasicDetail::class,
            'job_id'
        );
    }

    public function candidate()
    {
        return $this->belongsTo(
            Candidate::class,
            'candidate_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Query Scopes
    |--------------------------------------------------------------------------
    */

    public function scopeActive($query)
    {
        return $query->whereIn('status', [
            self::STATUS_OPEN,
            self::STATUS_IN_PROGRESS,
        ]);
    }

    public function scopeClosed($query)
    {
        return $query->where(
            'status',
            self::STATUS_CLOSED
        );
    }

    public function scopeForOrganization(
        $query,
        int $organizationId
    ) {
        return $query->where(
            'organization_id',
            $organizationId
        );
    }

    public function scopeForJobApproval($query)
    {
        return $query->where(
            'approval_type',
            self::TYPE_JOB
        );
    }

    public function scopeForCvApproval($query)
    {
        return $query->where(
            'approval_type',
            self::TYPE_CV
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Status Helpers
    |--------------------------------------------------------------------------
    */

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    public function isActive(): bool
    {
        return in_array(
            $this->status,
            [
                self::STATUS_OPEN,
                self::STATUS_IN_PROGRESS,
            ],
            true
        );
    }
}