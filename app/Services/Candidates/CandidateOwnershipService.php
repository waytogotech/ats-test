<?php

namespace App\Services\Candidates;

use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\Job\JobBasicDetail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\WorkManage\WorkManageTaskCandidate;
use LogicException;

class CandidateOwnershipService
{
    // public function resolve(
    //     int $organizationId,
    //     int $jobId,
    //     string $candidateSource,
    //     int $candidateId,
    //     int $userId
    // ): array {

    //     if (DB::transactionLevel() === 0) {
    //         throw new LogicException(
    //             'Ownership validation requires a transaction.'
    //         );
    //     }

    //     if (! in_array($candidateSource, [
    //         'ats_candidate',
    //         'workassist_candidate'
    //     ], true)) {
    //         throw ValidationException::withMessages([
    //             'candidate_source' => [
    //                 'Invalid candidate source.'
    //             ],
    //         ]);
    //     }

    //     $field = $candidateSource === 'workassist_candidate'
    //         ? 'external_candidate_id'
    //         : 'candidate_id';

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Lock Particular Job
    //     |--------------------------------------------------------------------------
    //     */

    //     $job = JobBasicDetail::query()
    //         ->lockForUpdate()
    //         ->findOrFail($jobId);

    //     $job->loadMissing('companyDetail.company');

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Company Wise Ownership Days
    //     |--------------------------------------------------------------------------
    //     */

    //     $days = min(65535, max(1, (int) (
    //         $job->companyDetail?->company?->candidate_ownership_days ?? 7
    //     )));

    //     $now = Carbon::now('UTC');

    //     $active = [];

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Check Only CV Approval Ownership
    //     |--------------------------------------------------------------------------
    //     |
    //     | Candidate creator is not checked.
    //     | Candidate profile ownership is not checked.
    //     | Work Manage task ownership is not checked.
    //     |
    //     | Ownership applies to same candidate + same job only.
    //     |
    //     */

    //     $approvals = AtsCandidateCvApproval::query()
    //         ->where('organization_id', $organizationId)
    //         ->where('job_id', $jobId)
    //         ->where('candidate_source', $candidateSource)
    //         ->where($field, $candidateId)
    //         ->lockForUpdate()
    //         ->get();

    //     foreach ($approvals as $approval) {

    //         $approvalDays = (int) (
    //             $approval->candidate_ownership_days ?? $days
    //         );

    //         $expiry = $this->expiry(
    //             $approval->ownership_expires_at,
    //             $approval->created_at,
    //             $approvalDays
    //         );

    //         if ($expiry && $now->lessThan($expiry)) {

    //             $active[] = [
    //                 (int) $approval->requested_by,
    //                 $approvalDays,
    //                 $expiry
    //             ];
    //         }
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Block Other Users During Active CV Approval Ownership
    //     |--------------------------------------------------------------------------
    //     */

    //     foreach ($active as [$owner, $period, $expiry]) {

    //         if ($owner !== $userId) {

    //             throw ValidationException::withMessages([
    //                 $field => [
    //                     'Candidate is currently assigned to another user for this job. You can request after '
    //                     . $expiry->copy()
    //                         ->timezone('Asia/Kolkata')
    //                         ->format('d-m-Y h:i A')
    //                     . '.'
    //                 ],
    //             ]);
    //         }
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Preserve Existing Active Ownership
    //     |--------------------------------------------------------------------------
    //     */

    //     usort(
    //         $active,
    //         fn ($a, $b) =>
    //             $a[2]->timestamp <=> $b[2]->timestamp
    //     );

    //     if ($active) {

    //         return [
    //             'candidate_ownership_days' =>
    //                 $active[0][1],

    //             'ownership_expires_at' =>
    //                 $active[0][2]->copy()->utc(),
    //         ];
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Calculate New CV Approval Ownership
    //     |--------------------------------------------------------------------------
    //     */

    //     return [
    //         'candidate_ownership_days' => $days,

    //         'ownership_expires_at' => $now->copy()
    //             ->timezone('Asia/Kolkata')
    //             ->startOfDay()
    //             ->addDays($days)
    //             ->utc(),
    //     ];
    // }

    public function resolve(
    int $organizationId,
    int $jobId,
    string $candidateSource,
    int $candidateId,
    int $userId
): array {

    if (DB::transactionLevel() === 0) {
        throw new LogicException(
            'Ownership validation requires a transaction.'
        );
    }

    if (! in_array($candidateSource, [
        'ats_candidate',
        'workassist_candidate'
    ], true)) {
        throw ValidationException::withMessages([
            'candidate_source' => [
                'Invalid candidate source.'
            ],
        ]);
    }

    $field = $candidateSource === 'workassist_candidate'
        ? 'external_candidate_id'
        : 'candidate_id';

    /*
    |--------------------------------------------------------------------------
    | Lock Particular Job
    |--------------------------------------------------------------------------
    */

    $job = JobBasicDetail::query()
        ->lockForUpdate()
        ->findOrFail($jobId);

    $job->loadMissing('companyDetail.company');

    /*
    |--------------------------------------------------------------------------
    | Company Wise Ownership Days
    |--------------------------------------------------------------------------
    */

    $days = min(65535, max(1, (int) (
        $job->companyDetail?->company?->candidate_ownership_days ?? 7
    )));

    $now = Carbon::now('UTC');

   $active = [];

$hasExpiredTaskOwnership = false;
    /*
    |--------------------------------------------------------------------------
    | Check Work Manage Task Ownership
    |--------------------------------------------------------------------------
    |
    | Applicable to all calling statuses.
    | Ownership applies to same candidate + same job only.
    |
    */

    $taskEntries = WorkManageTaskCandidate::query()
        ->where('candidate_source', $candidateSource)
        ->where($field, $candidateId)
        ->whereHas('task', function ($query) use (
            $organizationId,
            $jobId
        ) {
            $query
                ->where('organization_id', $organizationId)
                ->where('job_id', $jobId);
        })
        ->lockForUpdate()
        ->get();

    $taskEntries->load('task');

  foreach ($taskEntries as $entry) {

    $task = $entry->task;

    if (! $task) {
        continue;
    }

    $taskDays = (int) (
        $entry->candidate_ownership_days ?? $days
    );

    $createdAt = $entry->created_at ?? $task->task_date;

    $expiry = $entry->ownership_expires_at
        ? Carbon::parse(
            $entry->ownership_expires_at,
            config('app.timezone')
        )->utc()
        : (
            $createdAt
                ? Carbon::parse(
                    $createdAt,
                    config('app.timezone')
                )
                    ->timezone('Asia/Kolkata')
                    ->startOfDay()
                    ->addDays($taskDays)
                    ->utc()
                : null
        );

    if (! $expiry) {
        continue;
    }

    if ($now->lessThan($expiry)) {

        $active[] = [
            (int) $task->user_id,
            $taskDays,
            $expiry
        ];

    } elseif ((int) $task->user_id === $userId) {

        $hasExpiredTaskOwnership = true;
    }
}

    /*
    |--------------------------------------------------------------------------
    | Check Existing CV Approval Ownership
    |--------------------------------------------------------------------------
    |
    | Candidate creator is not checked.
    | Candidate profile ownership is not checked.
    | Ownership applies to same candidate + same job only.
    |
    */

    $approvals = AtsCandidateCvApproval::query()
        ->where('organization_id', $organizationId)
        ->where('job_id', $jobId)
        ->where('candidate_source', $candidateSource)
        ->where($field, $candidateId)
        ->lockForUpdate()
        ->get();

    foreach ($approvals as $approval) {

        $approvalDays = (int) (
            $approval->candidate_ownership_days ?? $days
        );

        $expiry = $this->expiry(
            $approval->ownership_expires_at,
            $approval->created_at,
            $approvalDays
        );

        if ($expiry && $now->lessThan($expiry)) {

            $active[] = [
                (int) $approval->requested_by,
                $approvalDays,
                $expiry
            ];
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Block Other Users During Active Ownership
    |--------------------------------------------------------------------------
    */

    foreach ($active as [$owner, $period, $expiry]) {

        if ($owner !== $userId) {

            throw ValidationException::withMessages([
                $field => [
                    'Candidate is currently assigned to another user for this job. You can request after '
                    . $expiry->copy()
                        ->timezone('Asia/Kolkata')
                        ->format('d-m-Y h:i A')
                    . '.'
                ],
            ]);
        }
    }

/*
|--------------------------------------------------------------------------
| Block Expired Work Manage Task Owner
|--------------------------------------------------------------------------
|
| An expired task owner cannot reclaim ownership through
| the direct CV approval API.
|
| Other eligible tagged users can request CV approval
| after the previous ownership has expired.
|
*/

if ($hasExpiredTaskOwnership && empty($active)) {

    throw ValidationException::withMessages([
        $field => [
            'Your candidate ownership period has expired for this job. '
            . 'You cannot send this candidate for CV approval. '
            . 'Another eligible sourcing user can request approval.'
        ],
    ]);
}
    /*
    |--------------------------------------------------------------------------
    | Preserve Existing Active Ownership
    |--------------------------------------------------------------------------
    */

    usort(
        $active,
        fn ($a, $b) =>
            $a[2]->timestamp <=> $b[2]->timestamp
    );

    if ($active) {

        return [
            'candidate_ownership_days' =>
                $active[0][1],

            'ownership_expires_at' =>
                $active[0][2]->copy()->utc(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Calculate New CV Approval Ownership
    |--------------------------------------------------------------------------
    */

    return [
        'candidate_ownership_days' => $days,

        'ownership_expires_at' => $now->copy()
            ->timezone('Asia/Kolkata')
            ->startOfDay()
            ->addDays($days)
            ->utc(),
    ];
}

    /*
    |--------------------------------------------------------------------------
    | Existing and Legacy Approval Ownership Expiry
    |--------------------------------------------------------------------------
    */

    private function expiry(
        $saved,
        $created,
        int $days
    ): ?Carbon {

        if ($saved) {
            return Carbon::parse($saved, 'UTC')->utc();
        }

        return $created
            ? Carbon::parse($created, 'UTC')
                ->timezone('Asia/Kolkata')
                ->startOfDay()
                ->addDays($days)
                ->utc()
            : null;
    }
}