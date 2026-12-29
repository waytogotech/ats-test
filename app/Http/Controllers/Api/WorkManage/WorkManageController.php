<?php

namespace App\Http\Controllers\Api\WorkManage;

use App\Http\Controllers\Api\Approval\CvApprovalController;
use App\Http\Controllers\Controller;
use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\Candidates\Candidate;
use App\Models\Job\JobBasicDetail;
use App\Models\User;
use App\Models\WorkManage\WorkManageTask;
use App\Models\WorkManage\WorkManageTaskCandidate;
use App\Services\AuditLogService;
use App\Services\Candidates\CandidateJobTrackerService;
use App\Services\Candidates\CandidateOwnershipService;
use App\Services\UserAvatarService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class WorkManageController extends Controller
{
    private function reply(int $code, string $message, $data = null)
    {
        return response()->json(data_res($code, $message, $data), $code);
    }

 private function invalid(array $errors, bool $showActualMessage = true)
{
    if (
        isset($errors['date_of_birth'])
        || isset($errors['tracker_fields'])
    ) {
        $showActualMessage = true;
    }

        $defaultMessage = Config::get(
            'api_messages.invalid',
            'Invalid data provided.'
        );

        return $this->reply(
            422,
            $showActualMessage
                ? (collect($errors)->flatten()->first() ?? $defaultMessage)
                : $defaultMessage,
            $errors
        );
    }

    private function validateInput(Request $request, array $rules): array
    {
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }

        return $validator->validated();
    }

    private function run(
        callable $callback,
        bool $showActualMessage = true
    ) {
        try {
            return $callback();
        } catch (ValidationException $e) {
            return $this->invalid(
                $e->errors(),
                $showActualMessage
            );
        } catch (UniqueConstraintViolationException $e) {
            return $this->invalid([
                'candidate_id' => [
                    'Candidate is already added to this job. Update the existing entry.',
                ],
            ], $showActualMessage);
        } catch (HttpExceptionInterface $e) {
            return $this->reply(
                $e->getStatusCode(),
                $e->getMessage() ?: 'Access denied.'
            );
        } catch (Throwable $e) {
            Log::error('WorkManage API error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->reply(
                500,
                'Unable to process work management request.'
            );
        }
    }

    private function superAdmin(User $user): bool
    {
        return $user->hasRole('super-admin');
    }

    private function owner(Request $request, ?int $userId = null): User
    {
        $actor = $request->user();
        if (! $this->superAdmin($actor) && $userId && $userId !== (int) $actor->id) {
            abort(403, 'You cannot access another user\'s tasks.');
        }
        $id = $this->superAdmin($actor) ? ($userId ?: (int) $actor->id) : (int) $actor->id;

        return User::query()/* ->where('organization_id', $actor->organization_id) // Future organization scope */ ->findOrFail($id);
    }

    private function entryRules(bool $create = true): array
    {
        return [
            'candidate_source' => [$create ? 'required' : 'sometimes', 'in:ats_candidate,workassist_candidate'],
            'candidate_id' => ['nullable', 'required_if:candidate_source,ats_candidate', 'integer', 'min:1'],
            'external_candidate_id' => ['nullable', 'required_if:candidate_source,workassist_candidate', 'integer', 'min:1'],
            'email' => ['nullable', 'email', 'max:255'],
            'mobile_number' => ['nullable', 'regex:/^[0-9]{10}$/'],
            'calling_status' => [
                'required',
                'in:Interested,Follow Up,Not Interested,Scheduled,Called,Call Later,Send Again for Approval,Not Responding',
            ],
            'reminder_at' => ['nullable', 'date'],
            'cv_approval_id' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    // private function jobForOwner(User $owner, string $source, int $jobId): array
    // {
    //     if ($source === 'workassist_job') {
    //         throw ValidationException::withMessages(['job_source' => ['Workassist-only jobs require the existing Workassist API ownership and status verification integration.']]);
    //     }
    //     $job = JobBasicDetail::query()
    //         ->with(['companyDetail.company', 'companyDetail.primaryHr', 'jobLocation', 'industry'])
    //         /* ->where('organization_id', $owner->organization_id) // Future organization scope */
    //         ->where(function ($query) use ($owner) {
    //             $query->where('recruiter_id', $owner->id)
    //                 ->orWhereHas('internalRecruiterResponsibilities', function ($responsibility) use ($owner) {
    //                     $responsibility->where('user_id', $owner->id)
    //                         ->where('sourcing', 1);
    //                 });
    //         })
    //         ->find($jobId);
    //     if (! $job) {
    //         throw ValidationException::withMessages(['job_id' => ['Job not found for selected user.']]);
    //     }
    //     $mapping = AtsJobMapping::query()/* ->where('organization_id', $owner->organization_id) // Future organization scope */
    //         ->whereIn(DB::raw('LOWER(TRIM(external_platform))'), ['workassist', 'workasssit'])
    //         ->where('ats_job_id', $job->id)
    //         ->where('sync_status', 'published')->whereNotNull('external_job_id')->first();
    //     if ($source === 'ats_jobs_only' && $mapping) {
    //         throw ValidationException::withMessages(['job_source' => ['This is an ATS-posted Workassist job.']]);
    //     }
    //     if ($source === 'ats_posted_workassist_job') {
    //         if (! $mapping) {
    //             throw ValidationException::withMessages(['job_source' => ['ATS-posted Workassist mapping not found.']]);
    //         }
    //         $externalJobId = (int) $mapping->external_job_id;
    //         $externalRecruiterIds = AtsUserRecruiterMapping::query()
    //             ->where('ats_user_id', $owner->id)
    //             ->where('external_platform', 'workassist')
    //             ->where('is_active', true)
    //             ->pluck('external_recruiter_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    //         if (! $externalRecruiterIds) {
    //             throw ValidationException::withMessages(['job_id' => ['Active Workassist recruiter mapping not found.']]);
    //         }
    //         $url = rtrim((string) env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/recruiter/jobs';
    //         if (! filter_var($url, FILTER_VALIDATE_URL)) {
    //             throw new \RuntimeException('WORKASSIST_API_URL is not configured correctly.');
    //         }
    //         $page = 1;
    //         do {
    //             $response = Http::connectTimeout(3)->timeout(20)
    //                 ->withHeaders(['authkey' => env('WORKASSIST_ATS_AUTH_KEY'), 'Accept' => 'application/json'])
    //                 ->post($url, [
    //                     'external_recruiter_ids' => $externalRecruiterIds,
    //                     'shared_external_job_ids' => [$externalJobId],
    //                     'external_job_ids' => [$externalJobId],
    //                     'summary_login_external_recruiter_ids' => $externalRecruiterIds,
    //                     'per_page' => 100,
    //                     'page' => $page,
    //                     'sort_by' => 'new_to_old',
    //                     'status_id' => 26,
    //                 ]);
    //             if (! $response->successful()) {
    //                 throw new \RuntimeException('Workassist job API failed with HTTP ' . $response->status());
    //             }
    //             $body = $response->json();
    //             $items = data_get($body, 'data.jobs.data');
    //             if (! is_array($items)) {
    //                 throw new \RuntimeException('Unexpected Workassist jobs response format.');
    //             }
    //             foreach ($items as $remote) {
    //                 $remoteId = (int) (data_get($remote, 'workassist_job_id') ?: data_get($remote, 'external_job_id') ?: data_get($remote, 'id'));
    //                 $remoteStatus = data_get($remote, 'status_id', data_get($remote, 'status.id'));
    //                 if ($remoteId === $externalJobId && $remoteStatus !== null && (int) $remoteStatus === 26) {
    //                     return ['job' => $job, 'external_job_id' => $externalJobId];
    //                 }
    //             }
    //             $lastPage = (int) data_get($body, 'data.jobs.last_page', 1);
    //             $page++;
    //             if ($page > 1000 && $page <= $lastPage) {
    //                 throw new \RuntimeException('Workassist job pagination exceeded the safety limit.');
    //             }
    //         } while ($page <= $lastPage);
    //         throw ValidationException::withMessages(['job_id' => ['Selected ATS-posted Workassist job is not active or is not accessible to this recruiter.']]);
    //     }
    //     if ((int) $job->status_id !== 26) {
    //         throw ValidationException::withMessages(['job_id' => ['Only active jobs can be selected.']]);
    //     }
    //     return ['job' => $job, 'external_job_id' => null];
    // }
    private function jobForOwner(
        User $owner,
        string $source,
        int $jobId
    ): array {
        if ($source === 'workassist_job') {
            throw ValidationException::withMessages([
                'job_source' => [
                    'Workassist-only jobs require the existing Workassist API ownership and status verification integration.',
                ],
            ]);
        }

        $job = JobBasicDetail::query()
            ->with([
                'companyDetail.company',
                'companyDetail.primaryHr',
                'jobLocation',
                'industry',
            ])
            /* ->where('organization_id', $owner->organization_id) // Future organization scope */
            ->where(function ($query) use ($owner) {
                $query->where('recruiter_id', $owner->id)
                    ->orWhereHas(
                        'internalRecruiterResponsibilities',
                        function ($responsibility) use ($owner) {
                            $responsibility
                                ->where('user_id', $owner->id)
                                ->where('sourcing', 1);
                        }
                    );
            })
            ->find($jobId);

        if (! $job) {
            throw ValidationException::withMessages([
                'job_id' => ['Job not found for selected user.'],
            ]);
        }

        $mapping = AtsJobMapping::query()
            /* ->where('organization_id', $owner->organization_id) // Future organization scope */
            ->whereIn(
                DB::raw('LOWER(TRIM(external_platform))'),
                ['workassist', 'workasssit']
            )
            ->where('ats_job_id', $job->id)
            ->where('sync_status', 'published')
            ->whereNotNull('external_job_id')
            ->first();

        if ($source === 'ats_jobs_only' && $mapping) {
            throw ValidationException::withMessages([
                'job_source' => [
                    'This is an ATS-posted Workassist job.',
                ],
            ]);
        }

        if ($source === 'ats_posted_workassist_job') {

            if (! $mapping) {
                throw ValidationException::withMessages([
                    'job_source' => [
                        'ATS-posted Workassist mapping not found.',
                    ],
                ]);
            }

            $externalJobId = (int) $mapping->external_job_id;

            if ((int) $job->status_id !== 26) {
                throw ValidationException::withMessages([
                    'job_id' => [
                        'Only active jobs can be selected.',
                    ],
                ]);
            }

            $url = rtrim((string) env('WORKASSIST_API_URL'), '/')
                .'/api/v1/ats/job-status-details';

            if (! filter_var($url, FILTER_VALIDATE_URL)) {
                throw new \RuntimeException(
                    'WORKASSIST_API_URL is not configured correctly.'
                );
            }

            $response = Http::connectTimeout(3)
                ->timeout(20)
                ->withHeaders([
                    'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
                    'Accept' => 'application/json',
                ])
                ->post($url, [
                    'external_job_ids' => [$externalJobId],
                ]);

            $items = data_get($response->json(), 'data.jobs');

            if (! $response->successful() || ! is_array($items)) {
                throw new \RuntimeException(
                    'Workassist job status verification failed.'
                );
            }

            foreach ($items as $remote) {
                if (
                    (int) data_get($remote, 'external_job_id') === $externalJobId
                    && (int) data_get($remote, 'status_id') === 26
                    && (int) data_get($remote, 'is_ats_posted') === 1
                ) {
                    return [
                        'job' => $job,
                        'external_job_id' => $externalJobId,
                    ];
                }
            }

            throw ValidationException::withMessages([
                'job_id' => [
                    'Selected ATS-posted Workassist job is not active.',
                ],
            ]);
        }

        if ((int) $job->status_id !== 26) {
            throw ValidationException::withMessages([
                'job_id' => [
                    'Only active jobs can be selected.',
                ],
            ]);
        }

        return [
            'job' => $job,
            'external_job_id' => null,
        ];
    }

    private function workassistCandidateById(int $externalCandidateId): array
    {
        if ($externalCandidateId < 1) {
            throw ValidationException::withMessages(['external_candidate_id' => ['Valid Workassist candidate ID is required.']]);
        }

        return Cache::remember('workmanage:wa-candidate:'.$externalCandidateId, now()->addSeconds(30), function () use ($externalCandidateId) {
            // Reuse the existing targeted details endpoint already used by CvApprovalController.
            // Do not scan the full paginated job-seekers list.
            $url = rtrim((string) env('WORKASSIST_API_URL'), '/').'/api/v1/ats/job-seekers-details';
            if (! filter_var($url, FILTER_VALIDATE_URL)) {
                throw new \RuntimeException('WORKASSIST_API_URL is not configured correctly.');
            }

            $response = Http::connectTimeout(5)->timeout(15)
                ->withHeaders(['authkey' => env('WORKASSIST_ATS_AUTH_KEY'), 'Accept' => 'application/json'])
                ->post($url, ['job_seeker_ids' => [$externalCandidateId]]);

            if (! $response->successful() || (int) data_get($response->json(), 'status', 0) !== 200) {
                throw new \RuntimeException('Workassist candidate details API failed with HTTP '.$response->status());
            }

            $items = data_get($response->json(), 'data', []);
            if (isset($items['job_seekers'])) {
                $items = data_get($items, 'job_seekers.data', data_get($items, 'job_seekers', []));
            }
            if (isset($items['data']) && is_array($items['data'])) {
                $items = $items['data'];
            }
            if (! is_array($items)) {
                throw new \RuntimeException('Unexpected Workassist candidate details response format.');
            }

            foreach ($items as $candidate) {
                if (is_array($candidate) && (int) data_get($candidate, 'id') === $externalCandidateId) {
                    return $candidate;
                }
            }

            throw ValidationException::withMessages(['external_candidate_id' => ['Workassist candidate not found for the supplied ID.']]);
        });
    }

    private function candidateForOwner(User $owner, string $source, ?int $candidateId, ?int $externalCandidateId = null, ?string $email = null, ?string $mobile = null): void
    {
        if ($source === 'ats_candidate') {
            $candidate = Candidate::query()/* ->where('organization_id', $owner->organization_id) // Future organization scope */ ->find($candidateId);
            if (! $candidate) {
                throw ValidationException::withMessages(['candidate_id' => ['Candidate not found in your organization.']]);
            }

            return;
        }

        $candidate = $this->workassistCandidateById((int) $externalCandidateId);
        // Keep verification for callers that still send these optional fields.
        if ($email !== null && strtolower(trim((string) data_get($candidate, 'email'))) !== strtolower(trim($email))) {
            throw ValidationException::withMessages(['external_candidate_id' => ['Workassist candidate email does not match the selected candidate.']]);
        }
        if ($mobile !== null) {
            $remoteMobile = preg_replace('/\D+/', '', (string) data_get($candidate, 'mobile_number'));
            if (substr($remoteMobile, -10) !== $mobile) {
                throw ValidationException::withMessages(['external_candidate_id' => ['Workassist candidate mobile does not match the selected candidate.']]);
            }
        }
    }

    private function reminder(string $status, ?string $date): ?string
    {
        if ($status !== 'Call Later') {
            return null;
        }
        if (! $date) {
            throw ValidationException::withMessages(['reminder_at' => ['Reminder date and time are required for Call Later.']]);
        }
        $when = Carbon::parse($date, 'Asia/Kolkata');
        if ($when->lessThanOrEqualTo(Carbon::now('Asia/Kolkata'))) {
            throw ValidationException::withMessages(['reminder_at' => ['Reminder must be in the future.']]);
        }

        return $when->format('Y-m-d H:i:s');
    }

    private function approval(WorkManageTask $task, int $candidateId, string $status, ?int $approvalId, ?User $actor = null): ?int
    {
        return $this->resolveInterestedApproval($task, 'ats_candidate', $candidateId, $status, $approvalId, $actor);
    }

    private function resolveInterestedApproval(
        WorkManageTask $task,
        string $source,
        int $candidateId,
        string $status,
        ?int $approvalId,
        ?User $actor
    ): ?int {
        if (! in_array($status, [
            'Interested',
            'Send Again for Approval',
        ], true)) {
            return null;
        }

        if (! in_array($task->job_source, [
            'ats_jobs_only',
            'ats_posted_workassist_job',
        ], true)) {
            throw ValidationException::withMessages([
                'job_source' => [
                    'CV approval is supported only for ATS-created jobs.',
                ],
            ]);
        }

        $query = AtsCandidateCvApproval::query()
            ->where('organization_id', $task->organization_id)
            ->where('job_source', $task->job_source)
            ->where('job_id', $task->job_id)
            ->where('candidate_source', $source)
            ->where(
                $source === 'workassist_candidate'
                    ? 'external_candidate_id'
                    : 'candidate_id',
                $candidateId
            );

        if (
            $approvalId
            && ! (clone $query)->whereKey($approvalId)->exists()
        ) {
            throw ValidationException::withMessages([
                'cv_approval_id' => [
                    'Approval does not match the selected job and candidate.',
                ],
            ]);
        }

        $latest = (clone $query)
            ->orderByDesc('id')
            ->first();

        if (
            $status === 'Send Again for Approval'
            && (! $latest || $latest->status !== 'Rejected')
        ) {
            throw ValidationException::withMessages([
                'calling_status' => [
                    'Send Again for Approval is allowed only after CV rejection.',
                ],
            ]);
        }

        if (
            $status === 'Interested'
            && $latest
            && $latest->status === 'Rejected'
        ) {
            throw ValidationException::withMessages([
                'calling_status' => [
                    'Please select Send Again for Approval.',
                ],
            ]);
        }
        if (
            $status === 'Interested'
            && $latest
            && in_array($latest->status, [
                'Pending',
                'Approved',
            ], true)
        ) {
            throw ValidationException::withMessages([
                'calling_status' => [
                    'Interested is not allowed after a CV approval request is Pending or Approved.',
                ],
            ]);
        }

        if (! $actor) {
            throw ValidationException::withMessages([
                'cv_approval_id' => [
                    'Unable to identify approval requester.',
                ],
            ]);
        }
      

        $approvalRequest = Request::create(
            '/api/cv-approval/request',
            'POST',
            [
                'job_source' => $task->job_source,
                'job_id' => $task->job_id,
                'candidate_source' => $source,

                'candidate_id' => $source === 'ats_candidate'
                        ? $candidateId
                        : null,

                'external_candidate_id' => $source === 'workassist_candidate'
                        ? $candidateId
                        : null,
            ]
        );

        $approvalRequest->setUserResolver(
            static fn () => $actor
        );
        $approvalRequest->attributes->set(
            'internal_work_manage_cv_approval',
            true
        );
        $response = app(CvApprovalController::class)
            ->requestApproval($approvalRequest);

        $body = json_decode(
            $response->getContent(),
            true
        ) ?: [];

        $createdId = (int) (
            $body['data']['cv_approval_id'] ?? 0
        );

        if ($response->getStatusCode() !== 200 || ! $createdId) {

    $message = (string) (
        $body['message']
            ?? 'CV approval request failed.'
    );

    /*
    |--------------------------------------------------------------------------
    | Forward Candidate Tracker Validation Errors
    |--------------------------------------------------------------------------
    */

 if (
    $response->getStatusCode() === 422
    && is_array($body['data'] ?? null)
    && (
        isset($body['data']['tracker_fields'])
        || isset($body['data']['date_of_birth'])
    )
) {
    throw ValidationException::withMessages(
        $body['data']
    );
}

    // Preserve all other existing CV approval errors.
    throw ValidationException::withMessages([
        'cv_approval_id' => [$message],
    ]);
}

        return $createdId;
    }

    private function taskOwned(Request $request, int $id): WorkManageTask
    {
        $actor = $request->user();
        $task = WorkManageTask::query()/* ->where('organization_id', $actor->organization_id) // Future organization scope */ ->findOrFail($id);
        if (! $this->superAdmin($actor) && (int) $task->user_id !== (int) $actor->id) {
            abort(403, 'You cannot modify this task.');
        }

        return $task;
    }

    private function companyWorkPeriods(
        WorkManageTask $task
    ): array {

        $task->loadMissing('job.companyDetail.company');

        $company = $task->job?->companyDetail?->company;

        $ownershipDays = max(
            1,
            (int) ($company?->candidate_ownership_days ?? 7)
        );

        return [
            'candidate_ownership_days' => min(
                $ownershipDays,
                65535
            ),
        ];
    }

    private function candidateWorkPeriods(
        WorkManageTask $task,
        WorkManageTaskCandidate $entry
    ): array {

        $defaults = $this->companyWorkPeriods($task);

        $ownershipDays = (int) (
            $entry->candidate_ownership_days
            ?? $defaults['candidate_ownership_days']
        );

        $createdAt = Carbon::parse(
            $entry->created_at ?? $task->task_date
        )
            ->timezone('Asia/Kolkata')
            ->startOfDay();

        $ownershipExpiresAt = $entry->ownership_expires_at
            ? Carbon::parse(
                $entry->ownership_expires_at
            )->timezone('Asia/Kolkata')
            : $createdAt->copy()->addDays($ownershipDays);

        return [
            'candidate_ownership_days' => $ownershipDays,
            'ownership_expires_at' => $ownershipExpiresAt,
        ];
    }

    private function validateCandidateOwnership(
        WorkManageTask $task,
        string $source,
        int $candidateId
    ): void {
        $field = $source === 'workassist_candidate'
            ? 'external_candidate_id'
            : 'candidate_id';

        $entries = WorkManageTaskCandidate::query()
            ->where('candidate_source', $source)
            ->where($field, $candidateId)
            ->whereHas('task', function ($query) use ($task) {
                $query
                    ->where('organization_id', $task->organization_id)
                    ->where('job_id', $task->job_id);
            })
            ->lockForUpdate()
            ->get();

        $entries->load('task.job.companyDetail.company');

        $now = Carbon::now('Asia/Kolkata');

        foreach ($entries as $entry) {
            $existingTask = $entry->task;

            if ((int) $existingTask->user_id === (int) $task->user_id) {
                throw ValidationException::withMessages([
                    $field => [
                        'Candidate already added by this user for this job. Duplicate entry is not allowed.',
                    ],
                    'existing_entry_id' => [(string) $entry->id],
                ]);
            }

            $periods = $this->candidateWorkPeriods(
                $existingTask,
                $entry
            );

            if ($now->lessThan($periods['ownership_expires_at'])) {
                $assignedUser = User::query()
    // ->where('organization_id', $task->organization_id)
                    ->find($existingTask->user_id);

                $assignedUserName = trim(
                    ($assignedUser?->first_name ?? '')
                    .' '
                    .($assignedUser?->last_name ?? '')
                );

                $assignedUserName = $assignedUserName ?: 'another user';
                throw ValidationException::withMessages([
                    $field => [
                        'Candidate is currently assigned to '
.$assignedUserName
.' for this job. You can add this candidate after '
                        .$periods['ownership_expires_at']->format('d-m-Y h:i A')
                        .'.',
                    ],
                ]);
            }
        }
    }

    private function validateCandidateEditPeriod(
        WorkManageTask $task,
        WorkManageTaskCandidate $entry
    ): void {

        $periods = $this->candidateWorkPeriods(
            $task,
            $entry
        );

        if (
            Carbon::now('Asia/Kolkata')
                ->greaterThanOrEqualTo(
                    $periods['ownership_expires_at']
                )
        ) {
            throw ValidationException::withMessages([
                'task_date' => [
                    'Candidate ownership period has expired. This candidate task is frozen.',
                ],
            ]);
        }
    }

    private function latestTaskCandidateCvStatus(
        WorkManageTask $task,
        string $source,
        int $candidateId,
        bool $lock = false,
        ?int $linkedApprovalId = null
    ): ?string {

        // First verify the approval linked to this task candidate.
        if ($linkedApprovalId) {

            $linkedQuery = AtsCandidateCvApproval::query()
                ->where('id', $linkedApprovalId)
                ->where('organization_id', $task->organization_id)
                ->where('job_source', $task->job_source)
                ->where('job_id', $task->job_id)
                ->where('candidate_source', $source)
                ->where(
                    $source === 'workassist_candidate'
                        ? 'external_candidate_id'
                        : 'candidate_id',
                    $candidateId
                );

            if ($lock) {
                $linkedQuery->lockForUpdate();
            }

            $linkedApproval = $linkedQuery->first();

            if ($linkedApproval) {
                return $linkedApproval->status;
            }
        }

        // Otherwise get the latest approval for this exact candidate and job.
        $query = AtsCandidateCvApproval::query()
            ->where('organization_id', $task->organization_id)
            ->where('job_source', $task->job_source)
            ->where('job_id', $task->job_id)
            ->where('candidate_source', $source)
            ->where(
                $source === 'workassist_candidate'
                    ? 'external_candidate_id'
                    : 'candidate_id',
                $candidateId
            )
            ->orderByDesc('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first()?->status;
    }

    private function newCandidateCallingStatuses(
        int $organizationId,
        int $jobId,
        string $jobSource,
        string $candidateSource,
        int $candidateId
    ): array {

        $latestApproval = AtsCandidateCvApproval::query()
            ->where('organization_id', $organizationId)
            ->where('job_source', $jobSource)
            ->where('job_id', $jobId)
            ->where('candidate_source', $candidateSource)
            ->where(
                $candidateSource === 'workassist_candidate'
                    ? 'external_candidate_id'
                    : 'candidate_id',
                $candidateId
            )
            ->orderByDesc('id')
            ->first();

        $statuses = [
            'Interested',
            'Follow Up',
            'Not Interested',
            'Scheduled',
            'Called',
            'Call Later',
            'Not Responding',
        ];

        // Interested only when no previous CV approval exists.
        if ($latestApproval !== null) {
            $statuses = array_values(array_filter(
                $statuses,
                fn ($status) => $status !== 'Interested'
            ));
        }

        // New task candidate cannot use Send Again for Approval.
        return $statuses;
    }

    private function candidateEditFlags(
        WorkManageTask $task,
        WorkManageTaskCandidate $entry,
        User $actor
    ): array {
        $periods = $this->candidateWorkPeriods($task, $entry);

        $now = Carbon::now('Asia/Kolkata');

        $isFrozen = $now->greaterThanOrEqualTo(
            $periods['ownership_expires_at']
        );

        $canEdit = ! $isFrozen && (
            $this->superAdmin($actor)
            || (
                (int) $task->user_id === (int) $actor->id
                && (int) $entry->created_by === (int) $actor->id
            )
        );

        $remainingOwnershipDays = max(
            0,
            (int) ceil(
                ($periods['ownership_expires_at']->timestamp - $now->timestamp) / 86400
            )
        );

        $latestCvStatus = $this->latestTaskCandidateCvStatus(
            $task,
            $entry->candidate_source,
            (int) (
                $entry->candidate_source === 'workassist_candidate'
                    ? $entry->external_candidate_id
                    : $entry->candidate_id
            ),
            false,
            $entry->cv_approval_id
                ? (int) $entry->cv_approval_id
                : null
        );

        $callingStatuses = [
            'Interested',
            'Follow Up',
            'Not Interested',
            'Scheduled',
            'Called',
            'Call Later',
            'Send Again for Approval',
            'Not Responding',
        ];

        $callingStatuses = array_values(array_filter(
            $callingStatuses,
            function ($status) use ($canEdit, $latestCvStatus) {

                if (! $canEdit) {
                    return false;
                }

                if ($status === 'Interested') {
                    return $latestCvStatus === null;
                }

                if ($status === 'Send Again for Approval') {
                    return $latestCvStatus === 'Rejected';
                }

                return true;
            }
        ));

        if ($latestCvStatus === 'Approved') {
            $callingStatuses = [];
        }

        return [
            'cv_approval_status' => $latestCvStatus,

            'candidate_ownership_days' => $periods['candidate_ownership_days'],

            'remaining_ownership_days' => $remainingOwnershipDays,

            'ownership_expires_at' => $periods['ownership_expires_at']
                ->toIso8601String(),

            'is_frozen' => $isFrozen,

            'can_update' => $canEdit,

            'can_delete' => false,

            'can_show_interested' => $canEdit && $latestCvStatus === null,

            'can_show_send_again_for_approval' => $canEdit && $latestCvStatus === 'Rejected',

            'calling_statuses' => $callingStatuses,
        ];
    }

    private function duplicateCandidateEntry(WorkManageTask $task, string $source, int $id): ?WorkManageTaskCandidate
    {
        // Check the actual source-specific ID columns, including older rows
        // where candidate_key was missing or built incorrectly.
        return WorkManageTaskCandidate::query()
            ->where('work_manage_task_id', $task->id)
            ->where('candidate_source', $source)
            ->where($source === 'workassist_candidate' ? 'external_candidate_id' : 'candidate_id', $id)
            ->first();
    }

    private function createCandidate(WorkManageTask $task, array $data, User $actor): WorkManageTaskCandidate
    {
        if ($data['calling_status'] === 'Send Again for Approval') {
            throw ValidationException::withMessages([
                'calling_status' => [
                    'Send Again for Approval is allowed only for an existing task candidate after CV rejection.',
                ],
            ]);
        }
        $source = $data['candidate_source'];
        $candidateId = isset($data['candidate_id']) ? (int) $data['candidate_id'] : null;
        $externalCandidateId = isset($data['external_candidate_id']) ? (int) $data['external_candidate_id'] : null;
        if ($source === 'ats_candidate' && (! $candidateId || $externalCandidateId !== null)) {
            throw ValidationException::withMessages(['candidate_id' => ['Valid ATS candidate ID is required and external candidate ID must be null.']]);
        }
        if ($source === 'workassist_candidate' && (! $externalCandidateId || $candidateId !== null)) {
            throw ValidationException::withMessages(['external_candidate_id' => ['Valid Workassist candidate ID is required and ATS candidate ID must be null.']]);
        }
        $id = $source === 'workassist_candidate' ? $externalCandidateId : $candidateId;
        $field = $source === 'workassist_candidate' ? 'external_candidate_id' : 'candidate_id';
        $candidateKey = ($source === 'workassist_candidate' ? 'wa:' : 'ats:').$id;
        $jobKey = $task->external_job_id && $task->job_source !== 'ats_jobs_only'
            ? 'wa:'.$task->external_job_id : 'ats:'.$task->job_id;

        $existing = $this->duplicateCandidateEntry($task, $source, $id);
        if ($existing) {
            throw ValidationException::withMessages([
                $field => ['Candidate already added in this work task job.'],
                'existing_entry_id' => [(string) $existing->id],
            ]);
        }
        $this->validateCandidateOwnership(
            $task,
            $source,
            (int) $id
        );

        /*
        |--------------------------------------------------------------------------
        | Check Existing CV Approval Ownership
        |--------------------------------------------------------------------------
        */

        app(CandidateOwnershipService::class)->resolve(
            (int) $task->organization_id,
            (int) $task->job_id,
            $source,
            (int) $id,
            (int) $task->user_id
        );

        $periods = $this->companyWorkPeriods($task);

        $startDate = Carbon::now('Asia/Kolkata')->startOfDay();

        $ownershipExpiresAt = $startDate->copy()
            ->addDays($periods['candidate_ownership_days']);

        $owner = User::query()/* ->where('organization_id', $task->organization_id) // Future organization scope */ ->findOrFail($task->user_id);
        $this->candidateForOwner($owner, $source, $candidateId, $externalCandidateId, $data['email'] ?? null, $data['mobile_number'] ?? null);
        $reminder = $this->reminder($data['calling_status'], $data['reminder_at'] ?? null);
        $approvalId = $source === 'ats_candidate'
            ? $this->approval($task, $candidateId, $data['calling_status'], $data['cv_approval_id'] ?? null, $actor)
            : $this->workassistApproval($task, $externalCandidateId, $data['calling_status'], $data['cv_approval_id'] ?? null, $actor);

        return $task->candidates()->create([
            'organization_id' => $task->organization_id,
            'job_key' => $jobKey,
            'candidate_ownership_days' => $periods['candidate_ownership_days'],

            'ownership_expires_at' => $ownershipExpiresAt
                ->copy()->timezone(config('app.timezone')),
            'candidate_key' => $candidateKey,
            'candidate_source' => $source,
            'candidate_id' => $source === 'ats_candidate' ? $candidateId : null,
            'external_candidate_id' => $source === 'workassist_candidate' ? $externalCandidateId : null,
            'calling_status' => $data['calling_status'],
            'reminder_at' => $reminder,
            'cv_approval_id' => $approvalId,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);
    }

    private function workassistApproval(WorkManageTask $task, int $externalCandidateId, string $status, ?int $approvalId, ?User $actor = null): ?int
    {
        return $this->resolveInterestedApproval($task, 'workassist_candidate', $externalCandidateId, $status, $approvalId, $actor);
    }

    // public function candidateSearch(Request $request)
    // {
    //     return $this->run(function () use ($request) {
    //         $data = $this->validateInput($request, [
    //             'email' => ['required', 'email', 'max:255'],
    //             'mobile_number' => ['required', 'regex:/^[0-9]{10}$/'],
    //         ]);

    //         $email = strtolower(trim($data['email']));
    //         $mobile = trim($data['mobile_number']);

    //         // Search both fields independently: an email/mobile mismatch must not be hidden.
    //         $atsCandidates = Candidate::query()
    //             /* ->where('organization_id', $request->user()->organization_id) // Future organization scope */
    //             ->where(function ($query) use ($email, $mobile) {
    //                 $query->whereRaw('LOWER(TRIM(email)) = ?', [$email])
    //                     ->orWhere('mobile_number', $mobile);
    //             })
    //             ->with('professionalDetail')
    //             ->get()
    //             ->map(function ($candidate) {
    //                 $item = $candidate->toArray();
    //                 $item['candidate_source'] = 'ats_candidate';
    //                 $item['external_candidate_id'] = null;
    //                 return $item;
    //             });

    //             $remoteCandidates = collect();

    //         // $url = rtrim((string) env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job-seekers';
    //         // if (! filter_var($url, FILTER_VALIDATE_URL)) {
    //         //     throw new \RuntimeException('WORKASSIST_API_URL is not configured correctly.');
    //         // }

    //         // $remoteCandidates = collect();
    //         // foreach ([$email, $mobile] as $term) {
    //         //     $page = 1;
    //         //     do {
    //         //         $response = Http::connectTimeout(8)->timeout(30)
    //         //             ->withHeaders([
    //         //                 'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
    //         //                 'Accept' => 'application/json',
    //         //             ])->post($url, [
    //         //                 'search' => $term,
    //         //                 'per_page' => 100,
    //         //                 'page' => $page,
    //         //             ]);

    //         //         if (! $response->successful()) {
    //         //             throw new \RuntimeException('Workassist candidate search failed with HTTP ' . $response->status());
    //         //         }

    //         //         $json = $response->json();
    //         //         $items = data_get($json, 'data.job_seekers.data')
    //         //             ?? data_get($json, 'data.candidates.data')
    //         //             ?? data_get($json, 'data.data')
    //         //             ?? data_get($json, 'data.job_seekers')
    //         //             ?? data_get($json, 'data');
    //         //         if (! is_array($items)) {
    //         //             throw new \RuntimeException('Unexpected Workassist candidate search response format.');
    //         //         }
    //         //         if (isset($items['data']) && is_array($items['data'])) {
    //         //             $items = $items['data'];
    //         //         }
    //         //         $remoteCandidates = $remoteCandidates->concat($items);
    //         //         $lastPage = (int) (data_get($json, 'data.job_seekers.last_page')
    //         //             ?? data_get($json, 'data.candidates.last_page')
    //         //             ?? data_get($json, 'data.last_page') ?? 1);
    //         //         $page++;
    //         //         if ($page > 1000 && $page <= $lastPage) {
    //         //             throw new \RuntimeException('Workassist candidate search pagination safety limit exceeded.');
    //         //         }
    //         //     } while ($page <= $lastPage);
    //         // }

    //         // $remoteCandidates = $remoteCandidates
    //         //     ->filter(fn ($candidate) => is_array($candidate) && ! empty($candidate['id']))
    //         //     ->unique(fn ($candidate) => (string) $candidate['id'])
    //         //     ->map(function ($candidate) {
    //         //         $candidate['candidate_source'] = 'workassist_candidate';
    //         //         $candidate['external_candidate_id'] = $candidate['id'];
    //         //         return $candidate;
    //         //     });

    //         $all = $atsCandidates->concat($remoteCandidates)->values();
    //         $emailMatches = $all->filter(fn ($candidate) =>
    //             strtolower(trim((string) data_get($candidate, 'email'))) === $email
    //         );
    //         $mobileMatches = $all->filter(function ($candidate) use ($mobile) {
    //             $number = preg_replace('/\D+/', '', (string) data_get($candidate, 'mobile_number'));
    //             return strlen($number) >= 10 && substr($number, -10) === $mobile;
    //         });
    //         $matched = $emailMatches->filter(function ($candidate) use ($mobile) {
    //             $number = preg_replace('/\D+/', '', (string) data_get($candidate, 'mobile_number'));
    //             return strlen($number) >= 10 && substr($number, -10) === $mobile;
    //         })->values();

    //         // A conflict anywhere across either platform takes precedence over success.
    //         $emailMismatch = $emailMatches->count() > $matched->count();
    //         $mobileMismatch = $mobileMatches->count() > $matched->count();
    //         if ($emailMismatch || $mobileMismatch) {
    //             $message = $emailMismatch && $mobileMismatch
    //                 ? 'Email and mobile number belong to different candidates.'
    //                 : ($emailMismatch
    //                     ? 'Email is registered with another mobile number.'
    //                     : 'Mobile number is registered with another email address.');
    //             return $this->invalid([
    //                 $emailMismatch ? 'email' : 'mobile_number' => [$message],
    //             ]);
    //         }

    //         if ($matched->isEmpty()) {
    //             if ($emailMatches->isNotEmpty()) {
    //                 return $this->invalid(['mobile_number' => ['Email is registered with another mobile number.']]);
    //             }
    //             if ($mobileMatches->isNotEmpty()) {
    //                 return $this->invalid(['email' => ['Mobile number is registered with another email address.']]);
    //             }
    //             return $this->reply(200, 'Candidate not found.', [
    //                 'found' => false,
    //                 'candidates' => [],
    //             ]);
    //         }

    //         $candidates = $matched->map(function ($candidate) {
    //             $source = data_get($candidate, 'candidate_source');
    //             $isWorkassist = $source === 'workassist_candidate';
    //             $id = (int) data_get($candidate, 'id', 0);
    //             $name = data_get($candidate, 'full_name')
    //                 ?: data_get($candidate, 'name')
    //                 ?: trim(implode(' ', array_filter([
    //                     data_get($candidate, 'first_name'),
    //                     data_get($candidate, 'middle_name'),
    //                     data_get($candidate, 'last_name'),
    //                 ], fn ($part) => filled($part))));
    //             $organization = data_get($candidate, 'professional_detail.current_organization')
    //                 ?: data_get($candidate, 'professional_detail.current_company')
    //                 ?: data_get($candidate, 'professional_detail.current_company_name')
    //                 ?: data_get($candidate, 'current_organization')
    //                 ?: data_get($candidate, 'current_company')
    //                 ?: data_get($candidate, 'current_company_name');
    //             $ctc = data_get($candidate, 'professional_detail.current_ctc')
    //                 ?? data_get($candidate, 'professional_detail.ctc')
    //                 ?? data_get($candidate, 'current_ctc')
    //                 ?? data_get($candidate, 'ctc');

    //             return [
    //                 'candidate_id' => $isWorkassist ? null : $id,
    //                 'candidate_source' => $source,
    //                 'external_candidate_id' => $isWorkassist ? $id : null,
    //                 'name' => $name ?: null,
    //                 'email' => data_get($candidate, 'email'),
    //                 'mobile_number' => data_get($candidate, 'mobile_number'),
    //                 'current_organization' => $organization ?: null,
    //                 'ctc' => $ctc,
    //             ];
    //         })->values();

    //         return $this->reply(200, 'Candidate search completed.', [
    //             'found' => true,
    //             'candidates' => $candidates,
    //         ]);
    //     });
    // }

    public function candidateSearch(Request $request)
    {
        return $this->run(function () use ($request) {
            $data = $this->validateInput($request, [
                'email' => ['required', 'email', 'max:255'],
                'mobile_number' => ['required', 'regex:/^[0-9]{10}$/'],
                'user_id' => ['nullable', 'integer', 'min:1'],
                'job_id' => ['nullable', 'integer', 'min:1'],
                'job_source' => ['nullable', 'in:ats_jobs_only,ats_posted_workassist_job'],
            ]);

            $candidateStatusOwner = null;
$trackerJob = null;

            if (! empty($data['job_id']) || ! empty($data['job_source'])) {
                if (empty($data['job_id']) || empty($data['job_source'])) {
                    throw ValidationException::withMessages([
                        'job_id' => ['Both job_id and job_source are required to resolve candidate calling statuses.'],
                    ]);
                }

                $candidateStatusOwner = $this->owner(
                    $request,
                    isset($data['user_id']) ? (int) $data['user_id'] : null
                );

            // Reuse existing job visibility and active-job verification.
$trackerJob = $this->jobForOwner(
    $candidateStatusOwner,
    $data['job_source'],
    (int) $data['job_id']
);
            }

            $email = strtolower(trim($data['email']));
            $mobile = trim($data['mobile_number']);

            // Search both fields independently: an email/mobile mismatch must not be hidden.
            $atsCandidates = Candidate::query()
                /* ->where('organization_id', $request->user()->organization_id) // Future organization scope */
                ->where(function ($query) use ($email, $mobile) {
                    $query->whereRaw('LOWER(TRIM(email)) = ?', [$email])
                        ->orWhere('mobile_number', $mobile);
                })
                ->with('professionalDetail')
                ->get()
                ->map(function ($candidate) {
                    $item = $candidate->toArray();
                    $item['candidate_source'] = 'ats_candidate';
                    $item['external_candidate_id'] = null;

                    return $item;
                });

            $remoteCandidates = collect();

            // $url = rtrim((string) env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job-seekers';
            // if (! filter_var($url, FILTER_VALIDATE_URL)) {
            //     throw new \RuntimeException('WORKASSIST_API_URL is not configured correctly.');
            // }

            // $remoteCandidates = collect();
            // foreach ([$email, $mobile] as $term) {
            //     $page = 1;
            //     do {
            //         $response = Http::connectTimeout(8)->timeout(30)
            //             ->withHeaders([
            //                 'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
            //                 'Accept' => 'application/json',
            //             ])->post($url, [
            //                 'search' => $term,
            //                 'per_page' => 100,
            //                 'page' => $page,
            //             ]);

            //         if (! $response->successful()) {
            //             throw new \RuntimeException('Workassist candidate search failed with HTTP ' . $response->status());
            //         }

            //         $json = $response->json();
            //         $items = data_get($json, 'data.job_seekers.data')
            //             ?? data_get($json, 'data.candidates.data')
            //             ?? data_get($json, 'data.data')
            //             ?? data_get($json, 'data.job_seekers')
            //             ?? data_get($json, 'data');
            //         if (! is_array($items)) {
            //             throw new \RuntimeException('Unexpected Workassist candidate search response format.');
            //         }
            //         if (isset($items['data']) && is_array($items['data'])) {
            //             $items = $items['data'];
            //         }
            //         $remoteCandidates = $remoteCandidates->concat($items);
            //         $lastPage = (int) (data_get($json, 'data.job_seekers.last_page')
            //             ?? data_get($json, 'data.candidates.last_page')
            //             ?? data_get($json, 'data.last_page') ?? 1);
            //         $page++;
            //         if ($page > 1000 && $page <= $lastPage) {
            //             throw new \RuntimeException('Workassist candidate search pagination safety limit exceeded.');
            //         }
            //     } while ($page <= $lastPage);
            // }

            // $remoteCandidates = $remoteCandidates
            //     ->filter(fn ($candidate) => is_array($candidate) && ! empty($candidate['id']))
            //     ->unique(fn ($candidate) => (string) $candidate['id'])
            //     ->map(function ($candidate) {
            //         $candidate['candidate_source'] = 'workassist_candidate';
            //         $candidate['external_candidate_id'] = $candidate['id'];
            //         return $candidate;
            //     });

            $all = $atsCandidates->concat($remoteCandidates)->values();
            $emailMatches = $all->filter(fn ($candidate) => strtolower(trim((string) data_get($candidate, 'email'))) === $email
            );
            $mobileMatches = $all->filter(function ($candidate) use ($mobile) {
                $number = preg_replace('/\D+/', '', (string) data_get($candidate, 'mobile_number'));

                return strlen($number) >= 10 && substr($number, -10) === $mobile;
            });
            $matched = $emailMatches->filter(function ($candidate) use ($mobile) {
                $number = preg_replace('/\D+/', '', (string) data_get($candidate, 'mobile_number'));

                return strlen($number) >= 10 && substr($number, -10) === $mobile;
            })->values();

            // A conflict anywhere across either platform takes precedence over success.
            $emailMismatch = $emailMatches->count() > $matched->count();
            $mobileMismatch = $mobileMatches->count() > $matched->count();

            $searchErrors = [];

            if ($emailMismatch || $mobileMismatch) {
                $message = $emailMismatch && $mobileMismatch
                    ? 'Email and mobile number belong to different candidates.'
                    : ($emailMismatch
                        ? 'Email is registered with another mobile number.'
                        : 'Mobile number is registered with another email address.');

                $searchErrors = [
                    $emailMismatch ? 'email' : 'mobile_number' => [$message],
                ];
            }

            if ($matched->isEmpty() && empty($searchErrors)) {
                return $this->reply(200, 'Candidate not found.', [
                    'found' => false,
                    'candidates' => [],
                ]);
            }

            $resultCandidates = empty($searchErrors)
                ? $matched
                : $emailMatches->concat($mobileMatches)
                    ->unique(fn ($candidate) => data_get($candidate, 'candidate_source').':'.
                        data_get($candidate, 'id')
                    )
                    ->values();

           $candidates = $resultCandidates->map(function ($candidate) use (
    $data,
    $candidateStatusOwner,
    $trackerJob,
    $searchErrors,
    $request
) {
    $source = data_get($candidate, 'candidate_source');
    $isWorkassist = $source === 'workassist_candidate';
    $id = (int) data_get($candidate, 'id', 0);

    /*
    |--------------------------------------------------------------------------
    | Company Wise Candidate Tracker Completion
    |--------------------------------------------------------------------------
    */

    $canSubmit = null;

    if (
        $candidateStatusOwner
        && $trackerJob
        && empty($searchErrors)
        && $id > 0
    ) {
        try {

            $tracker = app(
                CandidateJobTrackerService::class
            )->preview(
                $trackerJob['job'],
                $request->user(),
                [
                    'job_source' => $data['job_source'],

                    'external_job_id' =>
                        $trackerJob['external_job_id'] ?? null,

                    'candidate_source' => $source,

                    'candidate_id' => $isWorkassist
                        ? null
                        : $id,

                    'external_candidate_id' => $isWorkassist
                        ? $id
                        : null,
                ]
            );

            $canSubmit = $tracker['can_submit'] ?? null;

        } catch (Throwable $e) {

            Log::warning(
                'WorkManage candidate tracker preview failed.',
                [
                    'job_id' => $data['job_id'],
                    'candidate_source' => $source,
                    'candidate_id' => $id,
                    'error_type' => get_class($e),
                ]
            );
        }
    }
                $name = data_get($candidate, 'full_name')
                    ?: data_get($candidate, 'name')
                    ?: trim(implode(' ', array_filter([
                        data_get($candidate, 'first_name'),
                        data_get($candidate, 'middle_name'),
                        data_get($candidate, 'last_name'),
                    ], fn ($part) => filled($part))));
                $organization = data_get($candidate, 'professional_detail.current_organization')
                    ?: data_get($candidate, 'professional_detail.current_company')
                    ?: data_get($candidate, 'professional_detail.current_company_name')
                    ?: data_get($candidate, 'current_organization')
                    ?: data_get($candidate, 'current_company')
                    ?: data_get($candidate, 'current_company_name');
                $ctc = data_get($candidate, 'professional_detail.current_ctc')
                    ?? data_get($candidate, 'professional_detail.ctc')
                    ?? data_get($candidate, 'current_ctc')
                    ?? data_get($candidate, 'ctc');

                return [
                    'candidate_id' => $isWorkassist ? null : $id,
                    'candidate_source' => $source,
                    'external_candidate_id' => $isWorkassist ? $id : null,
                    'name' => $name ?: null,
                    'email' => data_get($candidate, 'email'),
                    'mobile_number' => data_get($candidate, 'mobile_number'),
                    'current_organization' => $organization ?: null,
                    'ctc' => $ctc,

'can_submit' => $canSubmit,

'calling_statuses' => $candidateStatusOwner
                        ? $this->newCandidateCallingStatuses(
                            (int) $candidateStatusOwner->organization_id,
                            (int) $data['job_id'],
                            $data['job_source'],
                            $source,
                            $id
                        )
                        : [],
                ];
            })->values();
            if (! empty($searchErrors)) {
                return $this->invalid(array_merge($searchErrors, [
                    'found' => true,
                    'candidates' => $candidates,
                ]));
            }

            return $this->reply(200, 'Candidate search completed.', [
                'found' => true,
                'candidates' => $candidates,
            ]);
        });
    }

    private function taskCandidateResponse(WorkManageTaskCandidate $entry, array $input = []): array
    {
        $entry->load(['candidate', 'cvApproval']);
        $result = $entry->makeHidden([
            'task_edit_days',
            'edit_expires_at',
        ])->toArray();

        if ($entry->candidate_source !== 'workassist_candidate') {
            return $result;
        }

        // Resolve Workassist candidate details using its saved external ID.
        $externalId = (int) $entry->external_candidate_id;
        $candidate = $this->workassistCandidateById($externalId);
        $name = data_get($candidate, 'full_name')
            ?: data_get($candidate, 'name')
            ?: trim(implode(' ', array_filter([
                data_get($candidate, 'first_name'),
                data_get($candidate, 'middle_name'),
                data_get($candidate, 'last_name'),
            ], fn ($part) => filled($part))));
        $result['candidate'] = [
            'candidate_id' => null,
            'candidate_source' => 'workassist_candidate',
            'external_candidate_id' => $externalId,
            'name' => $name ?: null,
            'email' => data_get($candidate, 'email'),
            'mobile_number' => data_get($candidate, 'mobile_number'),
            'current_organization' => data_get($candidate, 'professional_detail.current_organization')
                ?: data_get($candidate, 'professional_detail.current_company')
                ?: data_get($candidate, 'professional_detail.current_company_name')
                ?: data_get($candidate, 'current_organization')
                ?: data_get($candidate, 'current_company')
                ?: data_get($candidate, 'current_company_name'),
            'ctc' => data_get($candidate, 'professional_detail.current_ctc')
                ?? data_get($candidate, 'professional_detail.ctc')
                ?? data_get($candidate, 'current_ctc')
                ?? data_get($candidate, 'ctc'),
        ];

        return $result;
    }

    private function taskAuditLog(WorkManageTask $task)
    {
        return AuditLogService::getEntityLog(
            organizationId: (int) $task->organization_id,
            module: 'work_management',
            entityType: 'work_manage_task',
            entityId: (int) $task->id
        );
    }

    private function taskCandidateAuditLog(
        WorkManageTask $task,
        WorkManageTaskCandidate $entry
    ) {
        $auditLog = $this->taskAuditLog($task);

        if ($auditLog === null) {
            return null;
        }

        $activityLogs = collect(data_get($auditLog, 'activity_logs', []))
            ->filter(function ($event) use ($entry) {
                return (int) data_get($event, 'data.task_candidate_id')
                    === (int) $entry->id;
            })
            ->values()
            ->all();

        data_set($auditLog, 'activity_logs', $activityLogs);

        return $auditLog;
    }

    private function recordTaskAudit(WorkManageTask $task, WorkManageTaskCandidate $entry, User $actor, string $action, array $changes = []): void
    {
        if ($action === 'updated' && empty($changes)) {
            return;
        }

        if (empty($changes) && in_array($action, ['created', 'deleted'], true)) {
            foreach (['calling_status', 'reminder_at', 'cv_approval_id', 'notes'] as $field) {
                $value = $entry->getAttribute($field);

                if ($value === null) {
                    continue;
                }

                $changes[$field] = [
                    'old' => $action === 'created' ? null : $value,
                    'new' => $action === 'created' ? $value : null,
                ];
            }
        }

        AuditLogService::log(
            module: 'work_management',
            entityType: 'work_manage_task',
            entityId: (int) $task->id,
            action: $action,
            actor: $actor,
            data: [
                'task_id' => (int) $task->id,
                'task_candidate_id' => (int) $entry->id,
                'job_id' => (int) $task->job_id,
                'job_source' => $task->job_source,
                'candidate_source' => $entry->candidate_source,
                'candidate_id' => $entry->candidate_id,
                'external_candidate_id' => $entry->external_candidate_id,
                'changed_fields' => $changes,
                'task_candidate' => $entry->makeHidden([
                    'task_edit_days',
                    'edit_expires_at',
                ])->toArray(),
            ],
            organizationId: (int) $task->organization_id
        );
    }

    private function candidateResponseWithAudit(WorkManageTaskCandidate $entry, array $input = []): array
    {
        $result = $this->taskCandidateResponse($entry, $input);
        $task = $entry->task
    ?? WorkManageTask::query()->findOrFail(
        $entry->work_manage_task_id
    );

        $result = array_merge(
            $result,
            $this->candidateEditFlags(
                $task,
                $entry,
                request()->user()
            )
        );
        $result['audit_log'] = $this->taskCandidateAuditLog(
            $entry->task ?? WorkManageTask::query()->findOrFail($entry->work_manage_task_id),
            $entry
        );

        return $result;
    }

    public function store(Request $request)
    {
        return $this->run(function () use ($request) {
            // Handle existing task candidate update.
            if ($request->filled('work_manage_task_id')) {

                $updateData = $this->validateInput($request, [
                    'work_manage_task_id' => ['required', 'integer', 'min:1'],
                    'job_id' => ['required', 'integer', 'min:1'],
                    'job_source' => ['required', 'in:ats_jobs_only,ats_posted_workassist_job,workassist_job'],
                    'candidate_source' => ['required', 'in:ats_candidate,workassist_candidate'],
                    'candidate_id' => ['nullable', 'required_if:candidate_source,ats_candidate', 'integer', 'min:1'],
                    'external_candidate_id' => ['nullable', 'required_if:candidate_source,workassist_candidate', 'integer', 'min:1'],
                ]);

                $task = $this->taskOwned(
                    $request,
                    (int) $updateData['work_manage_task_id']
                );

                if (
                    (int) $task->job_id !== (int) $updateData['job_id']
                    || $task->job_source !== $updateData['job_source']
                ) {
                    throw ValidationException::withMessages([
                        'job_id' => ['Selected job does not match the existing work task.'],
                    ]);
                }

                $source = $updateData['candidate_source'];

                $field = $source === 'workassist_candidate'
                    ? 'external_candidate_id'
                    : 'candidate_id';

                $entry = WorkManageTaskCandidate::query()
                    ->where('work_manage_task_id', $task->id)
                    ->where('candidate_source', $source)
                    ->where($field, (int) $updateData[$field])
                    ->first();

                if (! $entry) {
                    throw ValidationException::withMessages([
                        $field => ['Candidate not found in the selected work task.'],
                    ]);
                }

                return $this->updateCandidate(
                    $request,
                    (int) $task->id,
                    (int) $entry->id
                );
            }
            $data = $this->validateInput($request, array_merge([
                'user_id' => ['nullable', 'integer', 'min:1'],
                'job_source' => ['required', 'in:ats_jobs_only,ats_posted_workassist_job,workassist_job'],
                'job_id' => ['required', 'integer', 'min:1'],
            ], $this->entryRules()));
            $actor = $request->user();
            $owner = $this->owner($request, isset($data['user_id']) ? (int) $data['user_id'] : null);
            $job = $this->jobForOwner($owner, $data['job_source'], (int) $data['job_id']);
            $today = Carbon::now('Asia/Kolkata')->toDateString();
            $entry = DB::transaction(function () use ($actor, $owner, $job, $today, $data) {
                JobBasicDetail::query()->whereKey($job['job']->id)->lockForUpdate()->firstOrFail();
                // Reuse one parent for the same owner, job and source, regardless of date.
                $task = WorkManageTask::query()
                    ->where('organization_id', $actor->organization_id)
                    ->where('user_id', $owner->id)
                    ->where('job_source', $data['job_source'])
                    ->where('job_id', $job['job']->id)
                    ->orderBy('id')->first();

                // Also detect duplicates in legacy parent tasks before creating a new one.
                $source = $data['candidate_source'];
                $id = (int) ($source === 'workassist_candidate' ? $data['external_candidate_id'] : $data['candidate_id']);
                $field = $source === 'workassist_candidate' ? 'external_candidate_id' : 'candidate_id';
                $existing = WorkManageTaskCandidate::query()
                    ->where('candidate_source', $source)
                    ->where($field, $id)
                    ->whereIn('work_manage_task_id', WorkManageTask::query()
                        ->where('organization_id', $actor->organization_id)
                        ->where('user_id', $owner->id)
                        ->where('job_source', $data['job_source'])
                        ->where('job_id', $job['job']->id)->select('id'))->first();
                if ($existing) {
                    throw ValidationException::withMessages([
                        $field => ['Candidate already added in this work task job.'],
                        'existing_entry_id' => [(string) $existing->id],
                    ]);
                }
                if (! $task) {
                    $task = WorkManageTask::query()->create([
                        'organization_id' => $actor->organization_id,
                        'user_id' => $owner->id,
                        'job_source' => $data['job_source'],
                        'job_id' => $job['job']->id,
                        'external_job_id' => $job['external_job_id'],
                        'task_date' => $today,
                        'created_by' => $actor->id,
                    ]);
                }
                $createdEntry = $this->createCandidate($task, $data, $actor);
                $this->recordTaskAudit($task, $createdEntry, $actor, 'created');

                return $createdEntry;
            });

            return $this->reply(200, 'Task saved successfully.', $this->candidateResponseWithAudit($entry, $data));
        }, false);
    }

    public function addCandidate(Request $request, int $id)
    {
        return $this->run(function () use ($request, $id) {
            $data = $this->validateInput($request, $this->entryRules());
            $task = $this->taskOwned($request, $id);
            $entry = DB::transaction(function () use ($task, $data, $request) {
                JobBasicDetail::query()
                    ->whereKey($task->job_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->jobForOwner(
                    User::query()->findOrFail($task->user_id),
                    $task->job_source,
                    (int) $task->job_id
                );
                // Serialize additions to this task; unique DB index protects across tasks/dates.
                WorkManageTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
                $createdEntry = $this->createCandidate($task, $data, $request->user());
                $this->recordTaskAudit($task, $createdEntry, $request->user(), 'created');

                return $createdEntry;
            });

            return $this->reply(200, 'Candidate added successfully.', $this->candidateResponseWithAudit($entry, $data));
        }, false);
    }

    public function showCandidate(Request $request, int $id, int $entryId)
    {
        return $this->run(function () use ($request, $id, $entryId) {
            $task = $this->taskOwned($request, $id);
            $entry = $task->candidates()->whereKey($entryId)->firstOrFail();

            $result = $this->candidateResponseWithAudit($entry);
            $result['task_id'] = (int) $task->id;
            $result['job_id'] = (int) $task->job_id;
            $result['job_source'] = $task->job_source;
            $result['task_date'] = $task->task_date;

            return $this->reply(200, 'Task candidate details fetched successfully.', $result);
        });
    }

    public function updateCandidate(Request $request, int $id, int $entryId)
    {
        return $this->run(function () use ($request, $id, $entryId) {
            $data = $this->validateInput($request, [
                'calling_status' => [
                    'sometimes',
                    'required',
                    'in:Interested,Follow Up,Not Interested,Scheduled,Called,Call Later,Send Again for Approval,Not Responding',
                ],
                'reminder_at' => ['required_if:calling_status,Call Later', 'nullable', 'date_format:Y-m-d H:i:s'],
                'notes' => ['nullable', 'string', 'max:500'],
            ]);
            if (! array_key_exists('calling_status', $data) && ! array_key_exists('notes', $data)) {
                throw ValidationException::withMessages(['calling_status' => ['Calling status or notes is required.']]);
            }
            $task = $this->taskOwned($request, $id);
            // if (Carbon::parse($task->task_date, 'Asia/Kolkata')->toDateString() !== Carbon::now('Asia/Kolkata')->toDateString()) {
            //     throw ValidationException::withMessages(['task_date' => ['Candidate can only be updated on the task date.']]);
            // }

            $entry = DB::transaction(function () use ($task, $entryId, $data, $request) {

                /*
                |--------------------------------------------------------------------------
                | Lock Job Before Task And CV Approval
                |--------------------------------------------------------------------------
                */

                JobBasicDetail::query()
                    ->whereKey($task->job_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedTask = WorkManageTask::query()
                    ->whereKey($task->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $entry = WorkManageTaskCandidate::query()
                    ->where('work_manage_task_id', $lockedTask->id)
                    ->whereKey($entryId)
                    ->lockForUpdate()
                    ->firstOrFail();
                $actor = $request->user();

                if (
                    ! $this->superAdmin($actor)
                    && (int) $entry->created_by !== (int) $actor->id
                ) {
                    abort(403, 'Only the task creator can update this task candidate.');
                }
                $this->validateCandidateEditPeriod(
                    $lockedTask,
                    $entry
                );

                $previousValues = $entry->only([
                    'calling_status',
                    'reminder_at',
                    'cv_approval_id',
                    'notes',
                ]);

                $oldStatus = $entry->calling_status;
                $newStatus = $data['calling_status'] ?? $oldStatus;
                $statusChanged = $newStatus !== $oldStatus;
                $approval = null;
                if ($entry->cv_approval_id) {
                    $approval = AtsCandidateCvApproval::query()
                        ->where('organization_id', $lockedTask->organization_id)
                        ->where('job_source', $lockedTask->job_source)
                        ->where('job_id', $lockedTask->job_id)
                        ->where('candidate_source', $entry->candidate_source)
                        ->where($entry->candidate_source === 'workassist_candidate' ? 'external_candidate_id' : 'candidate_id',
                            $entry->candidate_source === 'workassist_candidate' ? $entry->external_candidate_id : $entry->candidate_id)
                        ->whereKey($entry->cv_approval_id)
                        ->lockForUpdate()
                        ->first();
                    if (! $approval) {
                        abort(403, 'Linked CV approval is missing or does not match this candidate.');
                    }
                }

                /*
|--------------------------------------------------------------------------
| Validate Calling Status Against Latest CV Approval
|--------------------------------------------------------------------------
*/

                if (
                    array_key_exists('calling_status', $data)
                    && in_array($newStatus, [
                        'Interested',
                        'Send Again for Approval',
                    ], true)
                ) {
                    $latestCvStatus = $this->latestTaskCandidateCvStatus(
                        $lockedTask,
                        $entry->candidate_source,
                        (int) (
                            $entry->candidate_source === 'workassist_candidate'
                                ? $entry->external_candidate_id
                                : $entry->candidate_id
                        ),
                        true
                    );

                    if (
                        $newStatus === 'Interested'
                        && $latestCvStatus !== null
                    ) {
                        throw ValidationException::withMessages([
                            'calling_status' => [
                                'Interested is not allowed when a CV approval already exists.',
                            ],
                        ]);
                    }

                    if (
                        $newStatus === 'Send Again for Approval'
                        && $latestCvStatus !== 'Rejected'
                    ) {
                        throw ValidationException::withMessages([
                            'calling_status' => [
                                'Send Again for Approval is allowed only after CV rejection.',
                            ],
                        ]);
                    }
                }
                if ($statusChanged && $approval && $approval->status === 'Approved') {
                    throw ValidationException::withMessages([
                        'calling_status' => ['Calling status cannot be changed after CV approval is Approved. Only notes can be updated.'],
                    ]);
                }

                $approvalId = $entry->cv_approval_id;
                if (
                    $statusChanged
                    && in_array($oldStatus, [
                        'Interested',
                        'Send Again for Approval',
                    ], true)
                    && ! in_array($newStatus, [
                        'Interested',
                        'Send Again for Approval',
                    ], true)
                    && $approval
                    && $approval->status !== 'Rejected'
                ) {
                    if ($approval->status !== 'Pending') {
                        throw ValidationException::withMessages([
                            'calling_status' => ['Calling status cannot be changed while CV approval is '.$approval->status.'.'],
                        ]);
                    }
                    if (WorkManageTaskCandidate::query()
                        ->where('cv_approval_id', $approval->id)
                        ->where('id', '!=', $entry->id)
                        ->exists()) {
                        abort(403, 'CV approval is linked to another task candidate.');
                    }
                    // Detach first to prevent approval deletion from cascading into the task entry.
                    // The surrounding transaction rolls this back if removal is denied.
                    $entry->cv_approval_id = null;
                    $entry->save();
                    // Use the existing CV Approval removal endpoint so its permission,
                    // Pending-only restriction, audit logging and response rules stay intact.
                    // Both actions run in the same database transaction.
                    $approvalRequest = Request::create('/api/cv-approval/'.$approval->id, 'DELETE');
                    $approvalRequest->setUserResolver(static fn () => $request->user());
                    $removalResponse = app(CvApprovalController::class)->destroy($approvalRequest, $approval->id);
                    $removalBody = json_decode($removalResponse->getContent(), true) ?: [];
                    if ($removalResponse->getStatusCode() !== 200) {
                        throw ValidationException::withMessages([
                            'cv_approval_id' => [(string) ($removalBody['message'] ?? 'Unable to remove pending CV approval.')],
                        ]);
                    }
                    $approvalId = null;
                }

                if (
                    (
                        $statusChanged
                        && in_array($newStatus, [
                            'Interested',
                            'Send Again for Approval',
                        ], true)
                    )
                    ||
                    (
                        array_key_exists('calling_status', $data)
                        && $newStatus === 'Send Again for Approval'
                        && $approval
                        && $approval->status === 'Rejected'
                    )
                ) {
                    // Revalidate active job and sourcing permission
                    // before creating a new CV approval request.
                    $this->jobForOwner(
                        User::query()->findOrFail($lockedTask->user_id),
                        $lockedTask->job_source,
                        (int) $lockedTask->job_id
                    );

                    $approvalId =
                        $entry->candidate_source === 'workassist_candidate'

                        ? $this->workassistApproval(
                            $lockedTask,
                            (int) $entry->external_candidate_id,
                            $newStatus,
                            $approvalId,
                            $request->user()
                        )

                        : $this->approval(
                            $lockedTask,
                            (int) $entry->candidate_id,
                            $newStatus,
                            $approvalId,
                            $request->user()
                        );
                }

                $reminder = $statusChanged
                    ? $this->reminder($newStatus, $data['reminder_at'] ?? null)
                    : $entry->reminder_at;
                if (! $statusChanged && $newStatus === 'Call Later' && array_key_exists('reminder_at', $data)) {
                    $reminder = $this->reminder($newStatus, $data['reminder_at']);
                }
                $entry->fill([
                    'calling_status' => $newStatus,
                    'reminder_at' => $reminder,
                    'cv_approval_id' => $approvalId,
                    'notes' => array_key_exists('notes', $data)
                        ? $data['notes']
                        : $entry->notes,
                ]);

                $changedFields = [];

                foreach ($previousValues as $field => $oldValue) {
                    $newValue = $entry->getAttribute($field);

                    if (($oldValue === null) !== ($newValue === null) || (string) $oldValue !== (string) $newValue) {
                        $changedFields[$field] = [
                            'old' => $oldValue,
                            'new' => $newValue,
                        ];
                    }
                }

                if (! empty($changedFields)) {
                    $entry->updated_by = $request->user()->id;
                    $entry->save();

                    $this->recordTaskAudit(
                        $lockedTask,
                        $entry,
                        $request->user(),
                        'updated',
                        $changedFields
                    );
                }

                return $entry;
            });
            $updatedEntry = $entry->fresh()->load(['candidate', 'cvApproval']);
            $updatedResponse = $updatedEntry->makeHidden([
                'task_edit_days',
                'edit_expires_at',
            ])->toArray();
            $updatedResponse = array_merge(
                $updatedResponse,
                $this->candidateEditFlags(
                    $task,
                    $updatedEntry,
                    $request->user()
                )
            );
            $updatedResponse['audit_log'] = $this->taskCandidateAuditLog(
                $task,
                $updatedEntry
            );

            return $this->reply(200, 'Task candidate updated successfully.', $updatedResponse);
        });
    }

    public function removeCandidate(Request $request, int $id, int $entryId)
    {
        return $this->reply(
            403,
            'Task candidate deletion is not allowed.'
        );

        return $this->run(function () use ($request, $id, $entryId) {
            $task = $this->taskOwned($request, $id);
            if ((int) $task->created_by !== (int) $request->user()->id) {
                abort(403, 'Only the task creator can remove a candidate from this task.');
            }

            DB::transaction(function () use ($task, $entryId, $request) {
                $lockedTask = WorkManageTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
                $entry = WorkManageTaskCandidate::query()
                    ->where('work_manage_task_id', $lockedTask->id)
                    ->whereKey($entryId)
                    ->lockForUpdate()
                    ->firstOrFail();

                // A candidate can only be removed on the day this entry was added.
                if (Carbon::parse($entry->created_at)->timezone('Asia/Kolkata')->toDateString()
                    !== Carbon::now('Asia/Kolkata')->toDateString()) {
                    throw ValidationException::withMessages([
                        'created_at' => ['Candidate can only be removed on the date they were added to the task.'],
                    ]);
                }

                if ($entry->calling_status === 'Interested') {
                    $approvalQuery = AtsCandidateCvApproval::query()
                        ->where('organization_id', $lockedTask->organization_id)
                        ->where('job_source', $lockedTask->job_source)
                        ->where('job_id', $lockedTask->job_id)
                        ->where('candidate_source', $entry->candidate_source)
                        ->where(
                            $entry->candidate_source === 'workassist_candidate' ? 'external_candidate_id' : 'candidate_id',
                            $entry->candidate_source === 'workassist_candidate' ? $entry->external_candidate_id : $entry->candidate_id
                        );

                    if ($entry->cv_approval_id) {
                        $approvalQuery->whereKey($entry->cv_approval_id);
                    }
                    $approval = $approvalQuery->lockForUpdate()->first();

                    if ($entry->cv_approval_id && ! $approval) {
                        abort(403, 'Linked CV approval is missing or does not match this candidate.');
                    }
                    if ($approval && $approval->status !== 'Pending') {
                        abort(403, 'Interested candidate cannot be removed because CV approval status is '.$approval->status.'.');
                    }
                    if ($approval && WorkManageTaskCandidate::query()
                        ->where('cv_approval_id', $approval->id)
                        ->where('id', '!=', $entry->id)
                        ->exists()) {
                        abort(403, 'CV approval is linked to another task candidate.');
                    }

                    if ($approval) {
                        // Preserve the existing CV approval controller's permission checks,
                        // Pending-only deletion, audit log and response unchanged.
                        $entry->cv_approval_id = null;
                        $entry->save();

                        $approvalRequest = Request::create('/api/cv-approval/'.$approval->id, 'DELETE');
                        $approvalRequest->setUserResolver(static fn () => $request->user());
                        $removalResponse = app(CvApprovalController::class)->destroy($approvalRequest, $approval->id);
                        $removalBody = json_decode($removalResponse->getContent(), true) ?: [];
                        if ($removalResponse->getStatusCode() !== 200) {
                            throw ValidationException::withMessages([
                                'cv_approval_id' => [(string) ($removalBody['message'] ?? 'Unable to remove pending CV approval.')],
                            ]);
                        }
                    }
                }

                // For non-Interested statuses, remove only the task candidate.
                $this->recordTaskAudit($lockedTask, $entry, $request->user(), 'deleted');
                $entry->delete();
            });

            return $this->reply(200, 'Task candidate removed successfully.');
        });
    }

    public function destroy(Request $request, int $id)
    {
        return $this->reply(
            403,
            'Work management task deletion is not allowed.'
        );

        return $this->run(function () use ($request, $id) {
            if (! $this->superAdmin($request->user())) {
                abort(403, 'Only super-admin can delete tasks.');
            }
            $task = $this->taskOwned($request, $id);

            DB::transaction(function () use ($task, $request) {
                $task = WorkManageTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

                $approvalIds = $task->candidates()
                    ->whereNotNull('cv_approval_id')
                    ->pluck('cv_approval_id')
                    ->map(fn ($approvalId) => (int) $approvalId)
                    ->unique()
                    ->values();

                // Lock and check every linked approval BEFORE deleting any task data.
                // Approved, Rejected and any other non-Pending statuses are protected.
                $approvals = AtsCandidateCvApproval::query()
                    ->whereIn('id', $approvalIds->all())
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($approvalIds as $approvalId) {
                    $approval = $approvals->get($approvalId);
                    if (! $approval) {
                        abort(403, 'Task cannot be deleted because a linked CV approval record is missing.');
                    }
                    if (strcasecmp(trim((string) $approval->status), 'Pending') !== 0) {
                        abort(403, 'Task cannot be deleted because CV approval ID '.$approvalId.' is '.$approval->status.'. Only Pending approvals can be deleted.');
                    }
                }

                // Delete task entries explicitly, even when database cascade is absent.
                foreach ($task->candidates()->get() as $removedEntry) {
                    $this->recordTaskAudit($task, $removedEntry, $request->user(), 'deleted');
                }
                $task->candidates()->delete();
                $task->delete();

                // Delete only Pending approvals that no other task entry references.
                foreach ($approvalIds as $approvalId) {
                    $stillLinked = WorkManageTaskCandidate::query()
                        ->where('cv_approval_id', $approvalId)
                        ->exists();

                    if (! $stillLinked) {
                        $approvals->get($approvalId)->delete();
                    }
                }
            });

            return $this->reply(200, 'Task deleted successfully.');
        });
    }

    public function masterData(Request $request)
    {
        return $this->run(function () use ($request) {
            // Accept the frontend's location dropdown `name` key as an alias.
            // The existing `location` key takes priority when both are supplied.
            if (! $request->filled('location') && $request->filled('name')) {
                $request->merge(['location' => $request->input('name')]);
            }
            $data = $this->validateInput($request, [
                'user_id' => ['nullable', 'integer', 'min:1'],
                'company_id' => ['nullable', 'integer', 'min:0'],
                'location' => ['nullable', 'string', 'max:255'],
                'job_id' => ['nullable', 'integer', 'min:1'],
                'job_source' => ['nullable', 'in:ats_jobs_only,ats_posted_workassist_job,workassist_job'],
                'date' => ['nullable', 'date_format:Y-m-d'],
                'from_date' => ['nullable', 'date_format:Y-m-d'],
                'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
                'search' => ['nullable', 'string', 'max:255'],
                'worked_job_id' => ['nullable', 'integer', 'min:1'],
                'worked_location' => ['nullable', 'string', 'max:255'],
                'calling_status' => [
                    'nullable',
                    'in:Interested,Follow Up,Not Interested,Scheduled,Called,Call Later,Send Again for Approval,Not Responding',
                ],
                'sort_by' => ['nullable', 'in:new_to_old,old_to_new'],
                'page' => ['nullable', 'integer', 'min:1'],
                'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            ]);

            $actor = $request->user();
            $owner = $this->owner($request, isset($data['user_id']) ? (int) $data['user_id'] : null);
            // Masters are built from the complete ATS job table, never from the current task page.
            // Super-admin sees all jobs until a user is selected; others see only their own.
            $allJobsQuery = JobBasicDetail::query()
                ->with(['companyDetail.company', 'jobLocation']);
            if (! $this->superAdmin($actor) || isset($data['user_id'])) {
                $allJobsQuery->where(function ($query) use ($owner) {
                    $query->where('recruiter_id', $owner->id)
                        ->orWhereHas('internalRecruiterResponsibilities', function ($responsibility) use ($owner) {
                            $responsibility->where('user_id', $owner->id)
                                ->where('sourcing', 1);
                        });
                });
            }
            $allJobs = $allJobsQuery->get();
            $localById = $allJobs->keyBy('id');

            $publishedMappings = AtsJobMapping::query()
                ->whereIn(DB::raw('LOWER(TRIM(external_platform))'), ['workassist', 'workasssit'])
                ->where('sync_status', 'published')
                ->whereNotNull('external_job_id')
                ->whereIn('ats_job_id', $allJobs->pluck('id')->all() ?: [-1])
                ->get()->keyBy('ats_job_id');

            $companyOf = static function ($job): array {
                $company = $job->companyDetail?->company;

                return [
                    'id' => (int) ($company?->id ?? 0),
                    'name' => trim((string) ($company?->company_name ?? '')) ?: 'No Company Assigned',
                ];
            };

            $companies = $allJobs->map($companyOf)->unique('id')
                ->sort(fn ($a, $b) => strnatcasecmp($a['name'], $b['name']))->values();
            $detailsByKey = [];
            $jobOptionsAll = $allJobs->map(function ($job) use ($companyOf, $publishedMappings) {
                $company = $companyOf($job);
                $mapping = $publishedMappings->get($job->id);
                $locations = $job->jobLocation->pluck('city_name')
                    ->map(fn ($name) => trim((string) $name))
                    ->filter()->unique(fn ($name) => mb_strtolower($name))->values()->all();

                return [
                    'id' => (int) $job->id,
                    'job_id' => (int) $job->id,
                    'external_job_id' => $mapping ? (int) $mapping->external_job_id : null,
                    'job_source' => $mapping ? 'ats_posted_workassist_job' : 'ats_jobs_only',
                    'job_title' => $job->job_title,
                    'company_id' => $company['id'],
                    'company_name' => $company['name'],
                    'locations' => $locations,
                ];
            });

            // Preserve the original job pool for historical task filters.
            $companyJobs = isset($data['company_id'])
                ? $jobOptionsAll->where('company_id', (int) $data['company_id'])
                : collect();

            // Verify active jobs before building any dependent master.
            $jobOptions = $jobOptionsAll->filter(fn ($job) => ! empty($job['locations']) && trim((string) $job['job_title']) !== ''
            )->values();
            if (isset($data['job_source'])) {
                $jobOptions = $jobOptions->where('job_source', $data['job_source'])->values();
            }
            // START: ACTIVE JOB MASTER FILTER

            $jobOptions = $jobOptions->filter(function ($job) use ($localById) {
                $localJob = $localById->get((int) $job['id']);

                return $localJob && (int) $localJob->status_id === 26;
            });

            $externalJobIds = $jobOptions
                ->where('job_source', 'ats_posted_workassist_job')
                ->pluck('external_job_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $activeExternalJobIds = [];

            if (! empty($externalJobIds)) {
                try {
                    $url = rtrim((string) env('WORKASSIST_API_URL'), '/')
                        .'/api/v1/ats/job-status-details';

                    if (! filter_var($url, FILTER_VALIDATE_URL)) {
                        throw new \RuntimeException(
                            'WORKASSIST_API_URL is not configured correctly.'
                        );
                    }

                    sort($externalJobIds, SORT_NUMERIC);

                    $cacheKey = 'workmanage:active-status:v3:'.hash(
                        'sha256',
                        json_encode([
                            $url,
                            $actor->organization_id,
                            $actor->id,
                            $owner->id,
                            $externalJobIds,
                        ])
                    );

                    $activeExternalJobIds = Cache::remember(
                        $cacheKey,
                        now()->addSeconds(30),
                        function () use ($url, $externalJobIds) {

                            $response = Http::connectTimeout(3)
                                ->timeout(20)
                                ->withHeaders([
                                    'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
                                    'Accept' => 'application/json',
                                ])
                                ->post($url, [
                                    'external_job_ids' => $externalJobIds,
                                ]);

                            $items = data_get($response->json(), 'data.jobs');

                            if (! $response->successful() || ! is_array($items)) {
                                throw new \RuntimeException(
                                    'Workassist job status verification failed.'
                                );
                            }

                            return collect($items)
                                ->filter(fn ($job) => (int) data_get($job, 'status_id') === 26
                                    && (int) data_get($job, 'is_ats_posted') === 1
                                    && in_array(
                                        (int) data_get($job, 'external_job_id'),
                                        $externalJobIds,
                                        true
                                    )
                                )
                                ->pluck('external_job_id')
                                ->map(fn ($id) => (int) $id)
                                ->unique()
                                ->values()
                                ->all();
                        }
                    );

                } catch (Throwable $e) {
                    Log::warning(
                        'WorkManage active job master verification failed',
                        ['error' => $e->getMessage()]
                    );
                }
            }

            $activeExternalJobIds = array_unique($activeExternalJobIds);

            $jobOptions = $jobOptions->filter(
                function ($job) use ($activeExternalJobIds) {

                    if ($job['job_source'] === 'ats_jobs_only') {
                        return true;
                    }

                    if ($job['job_source'] === 'ats_posted_workassist_job') {
                        return in_array(
                            (int) $job['external_job_id'],
                            $activeExternalJobIds,
                            true
                        );
                    }

                    return false;
                }
            );

            $activeJobOptionsAll = $jobOptions->values();

            /*
            |--------------------------------------------------------------------------
            | Company and Location Master Job Pool
            |--------------------------------------------------------------------------
            |
            | Super Admin without user_id: All jobs.
            | Super Admin with user_id: Selected user's own and sourcing-tagged jobs.
            | Normal User: Own and sourcing-tagged jobs.
            |
            | Draft jobs are excluded from company and location masters.
            | Active status is mandatory only for job title selection.
            |
            */

            $masterJobOptions = $jobOptionsAll->filter(
                function ($job) use ($localById) {

                    $localJob = $localById->get(
                        (int) $job['id']
                    );

                    return $localJob
                        && (int) $localJob->status_id > 0
                        && (int) $localJob->status_id !== 24
                        && (int) $job['company_id'] > 0;
                }
            )->values();

            if (isset($data['job_source'])) {
                $masterJobOptions = $masterJobOptions
                    ->where('job_source', $data['job_source'])
                    ->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Company Master
            |--------------------------------------------------------------------------
            */

            $companies = $masterJobOptions
                ->map(fn ($job) => [
                    'id' => (int) $job['company_id'],
                    'name' => $job['company_name'],
                ])
                ->unique('id')
                ->sort(fn ($a, $b) => strnatcasecmp($a['name'], $b['name'])
                )
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Selected Company Job Pool
            |--------------------------------------------------------------------------
            */

            $masterCompanyJobs = isset($data['company_id'])
                ? $masterJobOptions
                    ->where('company_id', (int) $data['company_id'])
                    ->values()
                : collect();

            /*
            |--------------------------------------------------------------------------
            | Company Wise Location Master
            |--------------------------------------------------------------------------
            */

            $locations = $masterCompanyJobs
                ->flatMap(fn ($job) => $job['locations'])
                ->map(fn ($name) => trim((string) $name))
                ->filter()
                ->unique(fn ($name) => mb_strtolower($name))
                ->sort(fn ($a, $b) => strnatcasecmp($a, $b))
                ->values()
                ->map(fn ($name) => [
                    'name' => $name,
                    'value' => $name,
                ]);

            /*
            |--------------------------------------------------------------------------
            | Selected Company's Active Jobs
            |--------------------------------------------------------------------------
            */

            $activeCompanyJobs = isset($data['company_id'])
                ? $activeJobOptionsAll
                    ->where('company_id', (int) $data['company_id'])
                    ->values()
                : collect();

            /*
            |--------------------------------------------------------------------------
            | Company and Location Wise Active Job Title Master
            |--------------------------------------------------------------------------
            */

            $jobOptions = isset($data['company_id'], $data['location'])
                ? $activeCompanyJobs
                    ->filter(fn ($job) => collect($job['locations'])
                        ->contains(fn ($name) => mb_strtolower(trim((string) $name))
                            === mb_strtolower(trim($data['location']))
                        )
                    )
                    ->values()
                : collect();

            $jobOptions = $jobOptions->sort(
                fn ($a, $b) => strnatcasecmp(
                    (string) $a['job_title'],
                    (string) $b['job_title']
                )
            )->values();
            $selectedJob = null;
            if (isset($data['job_id'])) {
                $match = $jobOptions->first(fn ($job) => (int) $job['id'] === (int) $data['job_id']
                    && (! isset($data['job_source']) || $job['job_source'] === $data['job_source']));
                if ($match) {
                    $local = $localById->get((int) $match['id']);
                    if ($local) {
                        $local->loadMissing(['companyDetail.company', 'companyDetail.primaryHr.mobiles', 'companyDetail.primaryHr.locations', 'jobLocation']);
                        $company = $local->companyDetail?->company;
                        $hr = $local->companyDetail?->primaryHr;
                        $recruiter = User::query()->find((int) $local->recruiter_id);
                        $recruiterCompany = ($detailsByKey[$match['job_source'].':'.$match['id']]['recruiter_company_name'] ?? null);
                        $displayCompanyName = $company?->company_name ?: ($recruiterCompany ?: 'No Company Assigned');
                        $remoteCompanyLogo = $detailsByKey[$match['job_source'].':'.$match['id']]['recruiter_company_logo'] ?? null;
                        if (is_array($remoteCompanyLogo)) {
                            $remoteCompanyLogo = $remoteCompanyLogo['url'] ?? $remoteCompanyLogo['path'] ?? null;
                        }
                        if (is_string($remoteCompanyLogo) && $remoteCompanyLogo !== '' && ! filter_var($remoteCompanyLogo, FILTER_VALIDATE_URL)) {
                            $workassistAssetBase = rtrim((string) env('WORKASSIST_ASSET_URL', ''), '/');
                            $remoteCompanyLogo = $workassistAssetBase !== ''
                                ? $workassistAssetBase.'/'.ltrim($remoteCompanyLogo, '/')
                                : null;
                        }
                        $selectedJob = [
                            'id' => (int) $local->id,
                            'job_id' => (int) $local->id,
                            'external_job_id' => $match['external_job_id'],
                            'job_source' => $match['job_source'],
                            'job_title' => $local->job_title,
                            'company_details' => [
                                'id' => (int) ($company?->id ?? 0),
                                'name' => $displayCompanyName,
                                'industry' => $company?->industry,
                                'website' => $company?->website,
                                'address' => $company?->address,
                                'logo' => $company?->company_logo_url ?? $remoteCompanyLogo,
                            ],
                            'hr_details' => [
                                'name' => $hr?->full_name,
                                'designation' => $hr?->designation,
                                'email' => $hr?->work_email,
                                'mobile_number' => $hr?->mobiles?->firstWhere('is_primary', true)?->mobile_number
                                    ?? $hr?->mobiles?->first()?->mobile_number,
                                'location' => ($hr?->locations?->map(function ($location) {
                                    return collect([$location->area, $location->city, $location->state])
                                        ->filter(fn ($part) => filled($part))
                                        ->implode(', ');
                                })->filter()->unique()->implode('; ')) ?: $company?->address,
                            ],
                            'selected_job_details' => [
                                'role' => $local->job_title,
                                'location' => $local->jobLocation->pluck('city_name')->filter()->implode(', '),
                                'positions' => $local->num_open_position,
                                'work_mode' => null,
                                'department' => null,
                            ],
                            'recruiter' => $recruiter ? [
                                'id' => (int) $recruiter->id,
                                'name' => trim(($recruiter->first_name ?? '').' '.($recruiter->last_name ?? '')),
                                'email' => $recruiter->email,
                                'country_code' => $recruiter->mobile_country_code,
                                'mobile_number' => $recruiter->mobile_number,
                                'profile_image' => ($detailsByKey[$match['job_source'].':'.$match['id']]['recruiter_profile_image'] ?? null)
    ?: app(UserAvatarService::class)->cachedAvatarUrl($recruiter),
                                'company_name' => $recruiterCompany,
                            ] : null,
                        ];
                    }
                }
            }

            $query = WorkManageTask::query();
            if (! $this->superAdmin($actor) || isset($data['user_id'])) {
                $query->where('user_id', $owner->id);
            }
            // START: WORKED MASTERS
            $workedTasks = (clone $query)->whereHas('candidates')
                ->select(['job_id', 'job_source', 'external_job_id'])
                ->distinct()->with('job.jobLocation')->get();
            // Keep the listing/filter pool unchanged; scope only the masters.
            $workedMasterTasks = $this->superAdmin($actor) && ! isset($data['user_id'])
                ? WorkManageTask::query()->where('user_id', $actor->id)
                    ->whereHas('candidates')->select(['job_id', 'job_source', 'external_job_id'])
                    ->distinct()->with('job.jobLocation')->get()
                : $workedTasks;
            $workedJobs = $workedMasterTasks->filter(fn ($task) => $task->job !== null)
                ->map(fn ($task) => [
                    'id' => (int) $task->job_id,
                    'job_title' => $task->job->job_title,
                    'job_source' => $task->job_source,
                    'external_job_id' => $task->external_job_id,
                ])->unique('id')->sort(fn ($a, $b) => strnatcasecmp((string) $a['job_title'], (string) $b['job_title']))->values();
            $workedLocations = $workedMasterTasks->flatMap(fn ($task) => $task->job?->jobLocation?->pluck('city_name') ?? [])
                ->map(fn ($name) => trim((string) $name))->filter()
                ->unique(fn ($name) => mb_strtolower($name))
                ->sort(fn ($a, $b) => strnatcasecmp($a, $b))->values()
                ->map(fn ($name) => ['name' => $name, 'value' => $name]);
            // END: WORKED MASTERS

            // No implicit today filter: latest tasks across all dates by default.
            // if (isset($data['date'])) $query->whereDate('task_date', $data['date']);
            // if (isset($data['from_date'])) $query->whereDate('task_date', '>=', $data['from_date']);
            // if (isset($data['to_date'])) $query->whereDate('task_date', '<=', $data['to_date']);
            if (isset($data['job_source'])) {
                $query->where('job_source', $data['job_source']);
            }

            // Apply company -> location -> job to tasks using the same scoped job pool.
            if (isset($data['company_id'])) {
                $eligible = $companyJobs;
                if (isset($data['location'])) {
                    $eligible = $eligible->filter(fn ($job) => collect($job['locations'])
                        ->contains(fn ($name) => mb_strtolower($name) === mb_strtolower(trim($data['location']))));
                }
                if (isset($data['job_id'])) {
                    $eligible = $eligible->where('id', (int) $data['job_id']);
                }
                $query->whereIn('job_id', $eligible->pluck('id')->all() ?: [-1]);
            } elseif (isset($data['job_id'])) {
                $query->where('job_id', (int) $data['job_id']);
            }
            if (isset($data['calling_status'])) {
                $query->whereHas('candidates', fn ($q) => $q->where('calling_status', $data['calling_status']));
            }
            // START: WORKED FILTERS
            if (isset($data['worked_job_id'])) {
                $query->where('job_id', (int) $data['worked_job_id']);
            }
            if (isset($data['worked_location'])) {
                $location = mb_strtolower(trim($data['worked_location']));
                $eligibleWorkedIds = $workedTasks->filter(fn ($task) => $task->job?->jobLocation?->contains(
                    fn ($city) => mb_strtolower(trim((string) $city->city_name)) === $location
                ))->pluck('job_id')->unique()->all();
                $query->whereIn('job_id', $eligibleWorkedIds ?: [-1]);
            }
            // END: WORKED FILTERS
            $query->orderBy('id', ($data['sort_by'] ?? 'new_to_old') === 'old_to_new' ? 'asc' : 'desc');
            // The table displays one row per candidate, not one row per parent task.
            // Keep all existing task-level filters and pagination response keys.
            $taskIds = (clone $query)->select('ats_work_manage_tasks.id');
            $candidateQuery = WorkManageTaskCandidate::query()
                ->with(['candidate', 'cvApproval'])
                ->whereIn('work_manage_task_id', $taskIds);
            // Filter candidate creation dates using IST calendar days and UTC database timestamps.
            if (! empty($data['date'])) {
                $startDate = Carbon::parse($data['date'], 'Asia/Kolkata')->startOfDay()->utc();
                $endDate = Carbon::parse($data['date'], 'Asia/Kolkata')->startOfDay()->addDay()->utc();
                $candidateQuery->where('created_at', '>=', $startDate)
                    ->where('created_at', '<', $endDate);
            }
            if (! empty($data['from_date'])) {
                $fromDate = Carbon::parse($data['from_date'], 'Asia/Kolkata')->startOfDay()->utc();
                $candidateQuery->where('created_at', '>=', $fromDate);
            }
            if (! empty($data['to_date'])) {
                $toDate = Carbon::parse($data['to_date'], 'Asia/Kolkata')->startOfDay()->addDay()->utc();
                $candidateQuery->where('created_at', '<', $toDate);
            }
            if (isset($data['calling_status'])) {
                $candidateQuery->where('calling_status', $data['calling_status']);
            }
            // START: TASK CANDIDATE SEARCH
            $search = trim((string) ($data['search'] ?? ''));
            if ($search !== '') {
                $term = '%'.$search.'%';
                $numeric = ctype_digit($search);
                $searchId = $numeric ? (int) $search : null;
                $matchingTaskIds = (clone $query)->where(function ($q) use ($term, $numeric, $searchId) {
                    $q->whereHas('job', fn ($j) => $j->where('job_title', 'like', $term))
                        ->orWhereHas(
                            'job.companyDetail.company',
                            fn ($company) => $company->where('company_name', 'like', $term)
                        );

                    if ($numeric) {
                        $q->orWhere('job_id', $searchId)
                            ->orWhere('external_job_id', $searchId)
                            ->orWhere('id', $searchId)
                            ->orWhereHas(
                                'job.companyDetail.company',
                                fn ($company) => $company->where('id', $searchId)
                            );
                    }
                })->pluck('id')->all();

                // Only inspect external candidates already present in the filtered task scope.
                $externalIds = (clone $candidateQuery)
                    ->where('candidate_source', 'workassist_candidate')
                    ->whereNotNull('external_candidate_id')
                    ->whereNotIn('work_manage_task_id', $matchingTaskIds)
                    ->when($numeric, fn ($q) => $q->where('external_candidate_id', '!=', $searchId))
                    ->distinct()->pluck('external_candidate_id');
                $matchedExternalIds = [];
                foreach ($externalIds as $externalId) {
                    $remote = $this->workassistCandidateById((int) $externalId);
                    $name = data_get($remote, 'full_name') ?: data_get($remote, 'name') ?: trim(implode(' ', array_filter([
                        data_get($remote, 'first_name'), data_get($remote, 'middle_name'), data_get($remote, 'last_name'),
                    ])));
                    $mobileMatch = preg_match('/^[0-9]{10}$/D', $search) === 1
    && (string) data_get($remote, 'mobile_number') === $search;

                    if (
                        mb_stripos((string) $name, $search) !== false
                        || mb_stripos((string) data_get($remote, 'email'), $search) !== false
                        || $mobileMatch
                    ) {
                        $matchedExternalIds[] = (int) $externalId;
                    }
                }
                $candidateQuery->where(function ($q) use ($term, $numeric, $searchId, $matchingTaskIds, $matchedExternalIds) {
                    $q->whereIn('work_manage_task_id', $matchingTaskIds)
                        ->orWhere(function ($ats) use ($term, $numeric, $searchId) {
                            $ats->where('candidate_source', 'ats_candidate')->where(function ($match) use ($term, $numeric, $searchId) {
                                $match->whereHas('candidate', function ($c) use ($term) {

                                    $mobileSearch = substr($term, 1, -1);

                                    $c->where('full_name', 'like', $term)
                                        ->orWhere('email', 'like', $term);

                                    if (preg_match('/^[0-9]{10}$/D', $mobileSearch)) {
                                        $c->orWhere('mobile_number', $mobileSearch);
                                    }
                                });
                                if ($numeric) {
                                    $match->orWhere('candidate_id', $searchId);
                                }
                            });
                        })->orWhere(function ($wa) use ($numeric, $searchId, $matchedExternalIds) {
                            $wa->where('candidate_source', 'workassist_candidate')->where(function ($match) use ($numeric, $searchId, $matchedExternalIds) {
                                $match->whereIn('external_candidate_id', $matchedExternalIds);
                                if ($numeric) {
                                    $match->orWhere('external_candidate_id', $searchId);
                                }
                            });
                        });
                });
            }
            // END: TASK CANDIDATE SEARCH
            $candidateQuery->orderBy('id', ($data['sort_by'] ?? 'new_to_old') === 'old_to_new' ? 'asc' : 'desc');
            $paginator = $candidateQuery->paginate((int) ($data['per_page'] ?? 10))->withQueryString();

            $pageTasks = WorkManageTask::query()
                ->with(['job.companyDetail.company', 'job.jobLocation'])
                ->whereIn('id', $paginator->getCollection()->pluck('work_manage_task_id')->unique()->all())
                ->get()->keyBy('id');
            $taskCreators = User::query()
                ->whereIn('id', $paginator->getCollection()->pluck('created_by')->filter()->unique()->values()->all())
                ->get()->keyBy('id');
            $taskRows = $paginator->getCollection()->map(function ($entry) use ($pageTasks, $taskCreators, $actor) {
                $task = $pageTasks->get($entry->work_manage_task_id);
                $creator = $taskCreators->get($entry->created_by);
                $candidate = $entry->candidate;
                if ($entry->candidate_source === 'workassist_candidate') {
                    $candidate = $this->workassistCandidateById((int) $entry->external_candidate_id);
                }
                $value = static fn ($key, $default = null) => data_get($candidate, $key, $default);
                $name = $value('full_name') ?: $value('name') ?: trim(implode(' ', array_filter([
                    $value('first_name'), $value('middle_name'), $value('last_name'),
                ], fn ($part) => filled($part))));
                $organization = $value('professional_detail.current_organization')
                    ?: $value('professional_detail.current_company')
                    ?: $value('professional_detail.current_company_name')
                    ?: $value('current_organization') ?: $value('current_company') ?: $value('current_company_name');
                $ctc = $value('professional_detail.current_ctc') ?? $value('professional_detail.ctc')
                    ?? $value('current_ctc') ?? $value('ctc');
                $company = $task?->job?->companyDetail?->company;

                return [
                    'id' => (int) $entry->id,
                    'work_manage_task_id' => (int) $entry->work_manage_task_id,
                    'candidate_source' => $entry->candidate_source,
                    'candidate_id' => $entry->candidate_id,
                    'external_candidate_id' => $entry->external_candidate_id,
                    'date_time' => $entry->created_at?->toIso8601String(),
                    'organization_pitched_for' => $company?->company_name ?: 'No Company Assigned',
                    'role' => $task?->job?->job_title,
                    'location' => $task?->job?->jobLocation?->pluck('city_name')->filter()->implode(', '),
                    'name' => $name ?: null,
                    'current_organization' => $organization ?: null,
                    'mobile_number' => $value('mobile_number'),
                    'email' => $value('email'),
                    'ctc' => $ctc,
                    'calling_status' => $entry->calling_status,
                    'cv_approval_id' => $entry->cv_approval_id,
                    'created_by' => $creator ? [
                        'id' => (int) $creator->id,
                        'name' => trim(implode(' ', array_filter([
                            $creator->first_name,
                            $creator->middle_name ?? null,
                            $creator->last_name,
                        ]))),
                        'profile_image' => app(UserAvatarService::class)->cachedAvatarUrl($creator),
                    ] : null,
                    ...($task
    ? $this->candidateEditFlags($task, $entry, $actor)
    : [
        'cv_approval_status' => null,
        'candidate_ownership_days' => null,
        'remaining_ownership_days' => 0,
        'ownership_expires_at' => null,
        'is_frozen' => true,
        'can_update' => false,
        'can_delete' => false,
        'can_show_interested' => false,
        'can_show_send_again_for_approval' => false,
        'calling_statuses' => [],
    ]
                    ),
                    'audit_log' => $task ? $this->taskCandidateAuditLog($task, $entry) : null,
                ];
            })->values();

            $users = $this->superAdmin($actor) ? User::query()
                // ->where('organization_id', $actor->organization_id) // Future organization scope
                ->when(! $this->superAdmin($actor), fn ($q) => $q->whereRaw('1 = 0')) // Normal user: no user master
                ->get(['id', 'first_name', 'last_name'])
                ->map(fn ($user) => [
                    'id' => (int) $user->id,
                    'name' => trim(implode(' ', array_filter([
                        $user->first_name, $user->middle_name ?? null, $user->last_name,
                    ], fn ($value) => $value !== null && trim((string) $value) !== ''))),
                ])->sort(fn ($a, $b) => strnatcasecmp($a['name'], $b['name']))->values() : collect();

            return $this->reply(200, 'Work management data fetched successfully.', [
                'master_data' => [
                    ...($this->superAdmin($actor) ? ['users' => $users] : []),
                    'companies' => $companies,
                    'worked_jobs' => $workedJobs,
                    'worked_locations' => $workedLocations,
                    'locations' => $locations,
                    'jobs' => $jobOptions->map(fn ($job) => [
                        'id' => (int) $job['id'],
                        'job_title' => $job['job_title'],
                        'job_source' => $job['job_source'],
                        'external_job_id' => $job['external_job_id'],
                    ])->values(),
                    'calling_statuses' => [
                        'Interested',
                        'Follow Up',
                        'Not Interested',
                        'Scheduled',
                        'Called',
                        'Call Later',
                        'Send Again for Approval',
                        'Not Responding',
                    ],
                    'new_candidate_calling_statuses' => [
                        'Interested',
                        'Follow Up',
                        'Not Interested',
                        'Scheduled',
                        'Called',
                        'Call Later',
                        'Not Responding',
                    ],
                ],
                'job_details' => $selectedJob,
                'summary' => ['total_tasks' => $paginator->total()],
                'tasks' => $taskRows,
                'pagination' => [
                    'current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(), 'total' => $paginator->total(),
                    'from' => $paginator->firstItem(), 'to' => $paginator->lastItem(),
                    'next_page_url' => $paginator->nextPageUrl(), 'prev_page_url' => $paginator->previousPageUrl(),
                    'links' => $paginator->linkCollection(),
                ],
            ]);
        });
    }
}
