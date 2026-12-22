<?php

namespace App\Models\Job;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsJobInternalRecruiterResponsibility extends Model
{
    protected $table =
        'ats_job_internal_recruiter_responsibilities';

    protected $fillable = [
        'job_basic_detail_id',
        'user_id',
        'job_approval',
        'sourcing',
        'cv_approval',
        'email_approval',
    ];

    protected $casts = [
        'job_basic_detail_id' =>
            'integer',

        'user_id' =>
            'integer',

        'job_approval' =>
            'boolean',

        'sourcing' =>
            'boolean',

        'cv_approval' =>
            'boolean',

        'email_approval' =>
            'boolean',
    ];

    // Filter ATS jobs for email approval sending, not manual HR decisions.
    public static function restrictEmailApprovalJobs($query, User $user)
    {
        $query->whereHas('atsRecruiter', function ($owner) use ($user) {
            $owner->where('organization_id', $user->organization_id);
        });

        if (! $user->hasRole('super-admin')) {
            $query->where(function ($job) use ($user) {
                $job->where('recruiter_id', $user->id)
                    ->orWhereHas('internalRecruiterResponsibilities', function ($responsibility) use ($user) {
                        $responsibility->where('user_id', $user->id)
                            ->where('email_approval', true);
                    });
            });
        }

        return $query;
    }

    public static function canSendEmailApproval(User $user, int $jobId): bool
    {
        return static::restrictEmailApprovalJobs(
            JobBasicDetail::query()->whereKey($jobId),
            $user
        )->exists();
    }

    public function job()
    {
        return $this->belongsTo(
            JobBasicDetail::class,
            'job_basic_detail_id'
        );
    }

    public function user()
    {
        return $this->belongsTo(
            User::class,
            'user_id'
        );
    }
}
