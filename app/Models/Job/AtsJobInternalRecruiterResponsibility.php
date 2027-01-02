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

    public static function restrictEmailApprovalJobs(
        $query,
        User $user
    ) {
        $organizationId = (int) ($user->organization_id ?? 0);

        if ($organizationId <= 0) {
            return $query->whereRaw('1 = 0');
        }

        // Restrict jobs to the logged-in user's organization.
        $query->whereHas('atsRecruiter', function ($recruiter) use ($organizationId) {
            $recruiter->where('organization_id', $organizationId);
        });

        $isSuperAdmin =
            (int) $user->id === 1
            || $user->hasRole('super-admin');

        if ($isSuperAdmin) {
            return $query;
        }

        return $query->where(function ($job) use ($user) {

            // Job creator can send email approval.
            $job->where('recruiter_id', $user->id)

                // Tagged recruiter must have email approval permission.
                ->orWhereHas(
                    'internalRecruiterResponsibilities',
                    function ($responsibility) use ($user) {

                        $responsibility
                            ->where('user_id', $user->id)
                            ->where('email_approval', true);
                    }
                );
        });
    }

    public static function canSendEmailApproval(
        User $user,
        int $jobId
    ): bool {
        return self::restrictEmailApprovalJobs(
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