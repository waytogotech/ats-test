<?php

namespace App\Http\Controllers\Api\Approval;

use App\Http\Controllers\Api\Pipeline\PipelineController;
use App\Http\Controllers\Controller;
use App\Jobs\SendBulkEmailApprovalJob;
use App\Models\Approval\AtsEmailApproval;
use App\Models\Approval\AtsEmailApprovalBatch;
use App\Models\Approval\AtsEmailApprovalBatchDelivery;
use App\Models\Approval\AtsEmailApprovalBatchItem;
use App\Models\Approval\AtsEmailApprovalBatchRecipient;
use App\Models\Approval\AtsEmailApprovalBatchResponse;
use App\Models\Approval\AtsEmailPrefillRequest;
use App\Models\Approval\AtsEmailPrefillRequestItem;
use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Candidates\CandidateResume;
use App\Models\Candidates\CandidateSkill;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\Job\JobBasicDetail;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use App\Services\Approval\BulkEmailApprovalDeliveryService;
use App\Services\Approval\BulkEmailApprovalManualResponseService;
use App\Services\Approval\BulkEmailApprovalTrackerService;
use App\Services\Approval\BulkEmailPrefillService;
use App\Services\Approval\WorkassistEmailResumeService;
use App\Services\AtsNotificationService;
use App\Services\AuditLogService;
use App\Services\CandidateActivityLogger;
use App\Services\CandidateApplicationService;
use App\Services\Candidates\CandidateJobTrackerService;
use App\Services\Pipeline\CandidateRecruitmentStatusService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BulkEmailApprovalController extends Controller
{
    protected function responseData(
        int $status,
        string $message,
        $data = null
    ) {
        return response()->json(
            data_res($status, $message, $data),
            $status
        );
    }

    protected function mappingQuery(
        $user,
        bool $forEmailSend = false,
        bool $forEmailPreview = false
    ) {
        $query = CandidatePipelineMapping::query()
            ->whereHas('pipeline', function ($q) use ($user) {
                $q->where(
                    'organization_id',
                    $user->organization_id
                );
            })
            ->whereIn('job_source', [
                'ats_jobs_only',
                'ats_posted_workassist_job',
            ]);

        if ($forEmailSend) {
            return $query->whereHas('job', function ($job) use ($user) {
                AtsJobInternalRecruiterResponsibility::restrictEmailApprovalJobs($job, $user);
            });
        }

        // START: Email Approval Preview Permission

        if ($forEmailPreview) {

            $query->whereHas(
                'job.atsRecruiter',
                function ($recruiter) use ($user) {
                    $recruiter->where(
                        'organization_id',
                        $user->organization_id
                    );
                }
            );

            return $query->where(function ($scope) use ($user) {

                // Super admin, job owner and email approval tagged users.
                $scope->whereHas('job', function ($job) use ($user) {

                    AtsJobInternalRecruiterResponsibility::restrictEmailApprovalJobs(
                        $job,
                        $user
                    );

                })->orWhere(function ($own) use ($user) {

                    // Sourcing permission without email approval permission.
                    $own->whereHas(
                        'job.internalRecruiterResponsibilities',
                        function ($responsibility) use ($user) {

                            $responsibility
                                ->where('user_id', $user->id)
                                ->where('sourcing', true);
                        }
                    )->whereHas(
                        'atsApplication',
                        function ($application) use ($user) {

                            $application
                                ->where(
                                    'organization_id',
                                    $user->organization_id
                                )
                                ->whereColumn(
                                    'ats_job_applications.job_id',
                                    'ats_candidate_pipeline_mappings.job_id'
                                )
                                ->where(function ($sourcing) use ($user) {

                                    $sourcing->whereHas(
                                        'cvApproval',
                                        function ($approval) use ($user) {

                                            $approval
                                                ->where(
                                                    'organization_id',
                                                    $user->organization_id
                                                )
                                                ->whereColumn(
                                                    'ats_candidate_cv_approvals.job_id',
                                                    'ats_job_applications.job_id'
                                                )
                                                ->where('requested_by', $user->id)
                                                ->where('status', 'Approved');
                                        }
                                    )->orWhere(function ($legacy) use ($user) {

                                        $legacy
                                            ->whereNull('cv_approval_id')
                                            ->where('sourced_by', $user->id);
                                    });
                                });
                        }
                    );
                });
            });
        }

        // END: Email Approval Preview Permission
        if (! $user->hasRole('super-admin')) {

            $visibleUserIds = $user->visibleUserIds();

            $query->where(function ($q) use (
                $user,
                $visibleUserIds
            ) {
                $q->where('created_by', $user->id)
                    ->orWhereHas('job', function ($jobQuery) use (
                        $visibleUserIds
                    ) {
                        $jobQuery->whereIn(
                            'recruiter_id',
                            $visibleUserIds
                        );
                    });
            });
        }

        return $query;
    }

    protected function batchQuery($user)
    {
        $query = AtsEmailApprovalBatch::query()
            ->where(
                'organization_id',
                $user->organization_id
            );

        if (! $user->hasRole('super-admin')) {

            $query->whereIn(
                'created_by',
                $user->visibleUserIds()
            );
        }

        return $query;
    }

    protected function approvalExists(
        CandidatePipelineMapping $mapping,
        PipelineStage $stage
    ): bool {

        $singleExists = AtsEmailApproval::query()
            ->where(
                'candidate_pipeline_mapping_id',
                $mapping->id
            )
            ->where('pipeline_id', $mapping->pipeline_id)
            ->where('pipeline_stage_id', $stage->id)
            ->exists();

        if ($singleExists) {
            return true;
        }

        return AtsEmailApprovalBatchItem::query()
            ->where(
                'candidate_pipeline_mapping_id',
                $mapping->id
            )
            ->whereHas('batch', function ($query) use (
                $mapping,
                $stage
            ) {
                $query->where(
                    'pipeline_id',
                    $mapping->pipeline_id
                )->where(
                    'pipeline_stage_id',
                    $stage->id
                );
            })
            ->exists();
    }

    protected function isEmailApprovalStage(PipelineStage $stage): bool
    {
        return $stage->status === 'active' && (
            (bool) $stage->is_email_approval_stage
            || (bool) $stage->requires_email_approval
            || (bool) $stage->requires_email_approval_completion
            || $stage->slug === 'email_approval'
        );
    }

    protected function resolveApprovalStage(
        CandidatePipelineMapping $mapping
    ): ?PipelineStage {

        if (
            $mapping->status !== 'active'
            || $mapping->is_process_completed
        ) {
            return null;
        }

        $currentStage = $mapping->pipelineStage;

        if (
            ! $currentStage
            || $currentStage->status !== 'active'
            || (int) $currentStage->pipeline_id
                !== (int) $mapping->pipeline_id
        ) {
            return null;
        }

        if ($this->isEmailApprovalStage($currentStage)) {
            return $currentStage;
        }

        $requirements =
            CandidateRecruitmentStatusService::getStageRequirements(
                $mapping,
                $currentStage
            );

        if (! $requirements['is_allowed']) {
            return null;
        }

        $nextStage =
            CandidateRecruitmentStatusService::getNextActiveStage(
                $mapping,
                $currentStage
            );

        if (
            ! $nextStage
            || ! $this->isEmailApprovalStage($nextStage)
        ) {
            return null;
        }

        return $nextStage;
    }

    protected function resolveSourcingRecruiter(
        CandidatePipelineMapping $mapping
    ): array {

        $application = $mapping->atsApplication;

        if (
            ! $application
            || (int) $application->job_id !== (int) $mapping->job_id
            || (int) $application->organization_id
                !== (int) $mapping->pipeline?->organization_id
        ) {
            return [
                'id' => null,
                'name' => null,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Actual CV Approval Requester
        |--------------------------------------------------------------------------
        */

        $cvApproval = $application->cvApproval;

        if (
            $cvApproval
            && $cvApproval->status === 'Approved'
            && (int) $cvApproval->job_id === (int) $mapping->job_id
            && (int) $cvApproval->organization_id
                === (int) $application->organization_id
            && $cvApproval->requested_by
        ) {

            return [
                'id' => (int) $cvApproval->requested_by,
                'name' => $cvApproval->requester?->full_name,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Application Sourcing Recruiter
        |--------------------------------------------------------------------------
        |
        | For historical applications without a linked CV approval,
        | use the already recorded sourcing recruiter.
        |
        */

        if (! $application->cv_approval_id && $application->sourced_by) {

            return [
                'id' => (int) $application->sourced_by,
                'name' => $application->sourcedBy?->full_name,
            ];
        }

        return [
            'id' => null,
            'name' => null,
        ];
    }

    public function eligibleCandidates(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'candidate_pipeline_mapping_id' => 'required|integer|min:1',
            'recruiter_ids' => 'nullable|array',
            'recruiter_ids.*' => 'required|integer|min:1|distinct',
            'recruiter_id' => 'nullable|integer|min:1',
            'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return $this->responseData(
                422,
                $validator->errors()->first(),
                $validator->errors()
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Resolve Job & Pipeline Context From Mapping ID
        |--------------------------------------------------------------------------
        */

        $contextMapping = $this->mappingQuery($user, false, true)
            ->with([
                'job.companyDetail.company',
                'pipeline',
                'pipelineStage',
            ])
            ->find($request->candidate_pipeline_mapping_id);

        if (! $contextMapping) {
            return $this->responseData(
                404,
                'Candidate pipeline mapping not found.'
            );
        }
        $canSendEmailApproval =
            AtsJobInternalRecruiterResponsibility::canSendEmailApproval(
                $user,
                (int) $contextMapping->job_id
            );

        $job = $contextMapping->job;
        $company = $job?->companyDetail?->company;
        $currentStage = $contextMapping->pipelineStage;

        $targetStage = $this->resolveApprovalStage(
            $contextMapping
        );

        if (! $targetStage) {
            return $this->responseData(
                422,
                'Candidate is not eligible for email approval.'
            );
        }

        if (! $company) {
            return $this->responseData(
                422,
                'Company is not mapped with this job.'
            );
        }

        $company->loadMissing(['internalOwners', 'hrContacts']);

        $internalOwners = $company->internalOwners
            ->filter(function ($owner) use ($user) {
                return (int) $owner->organization_id === (int) $user->organization_id
                    && filter_var(trim((string) $owner->email), FILTER_VALIDATE_EMAIL);
            })
            ->map(function ($owner) {
                return [
                    'id' => (int) $owner->id,
                    'recipient_type' => 'internal_owner',
                    'name' => $owner->full_name,
                    'email' => trim($owner->email),
                ];
            })
            ->unique('id')
            ->sortBy('name')
            ->values();

        $externalHr = $company->hrContacts
            ->filter(function ($hr) {
                return $hr->status === 'active'
                    && filter_var(trim((string) $hr->work_email), FILTER_VALIDATE_EMAIL);
            })
            ->map(function ($hr) {
                return [
                    'id' => (int) $hr->id,
                    'recipient_type' => 'external_hr',
                    'name' => $hr->full_name,
                    'email' => trim($hr->work_email),
                    'designation' => $hr->designation,
                ];
            })
            ->unique('id')
            ->sortBy('name')
            ->values();

        $masterData = [
            'internal_owners' => $internalOwners,
            'external_hr' => $externalHr,
            'total_internal_owners' => $internalOwners->count(),
            'total_external_hr' => $externalHr->count(),
            'total_recipients' => $internalOwners->count() + $externalHr->count(),
        ];

        $pipelineId = (int) $contextMapping->pipeline_id;
        $targetStageId = (int) $targetStage->id;

        /*
        |--------------------------------------------------------------------------
        | Job Owner
        |--------------------------------------------------------------------------
        */

        $jobOwner = null;

        if ($job?->recruiter_id) {
            $jobOwner = User::query()
                ->where(
                    'organization_id',
                    $user->organization_id
                )
                ->find($job->recruiter_id);
        }

        /*
        |--------------------------------------------------------------------------
        | Job Details - Screen Header
        |--------------------------------------------------------------------------
        */

        $jobDetails = [
            'job_id' => (int) $contextMapping->job_id,
            'job_title' => $job?->job_title,

            'company_id' => (int) $company->id,
            'company_name' => $company->company_name
                ?? $company->name,

            'pipeline_id' => $pipelineId,

            'previous_stage_id' => (int) $currentStage->id,
            'previous_stage_name' => $currentStage->name,

            'pipeline_stage_id' => $targetStageId,
            'pipeline_stage_name' => $targetStage->name,

            'requires_email_approval' => $this->isEmailApprovalStage($targetStage),
            'can_send_email_approval' => $canSendEmailApproval,

            'is_required' => (bool)
                $targetStage->is_required,

            'can_skip' => ! (bool)
                $targetStage->is_required,

            'job_owner' => $jobOwner ? [
                'id' => (int) $jobOwner->id,
                'name' => $jobOwner->full_name,
            ] : null,
        ];

        /*
        |--------------------------------------------------------------------------
        | Existing Single Email Approval Exclusion
        |--------------------------------------------------------------------------
        */

        $singleApprovalMappings = AtsEmailApproval::query()
            ->select('candidate_pipeline_mapping_id')
            ->whereNotNull('candidate_pipeline_mapping_id')
            ->where('pipeline_id', $pipelineId)
            ->where('pipeline_stage_id', $targetStageId);

        /*
        |--------------------------------------------------------------------------
        | Existing Bulk Email Approval Exclusion
        |--------------------------------------------------------------------------
        */

        $bulkApprovalMappings = AtsEmailApprovalBatchItem::query()
            ->select('candidate_pipeline_mapping_id')
            ->whereNotNull('candidate_pipeline_mapping_id')
            ->whereHas('batch', function ($query) use (
                $pipelineId,
                $targetStageId
            ) {
                $query->where('pipeline_id', $pipelineId)
                    ->where('pipeline_stage_id', $targetStageId);
            });

        /*
        |--------------------------------------------------------------------------
        | Eligible Candidates From Same Job & Previous Stage
        |--------------------------------------------------------------------------
        */

        $records = $this->mappingQuery($user, false, true)
            ->with([
                'candidate.professionalDetail',
                'pipeline',
                'pipelineStage',
                'creator',

                'atsApplication.cvApproval.requester',
                'atsApplication.sourcedBy',
            ])
            ->where('job_id', $contextMapping->job_id)
            ->where('job_source', $contextMapping->job_source)
            ->where('external_job_id', $contextMapping->external_job_id)
            ->where('pipeline_id', $pipelineId)
            ->where(
                'pipeline_stage_id',
                $contextMapping->pipeline_stage_id
            )
            ->where('status', 'active')
            ->where('is_process_completed', false)
            ->whereNotIn('id', $singleApprovalMappings)
            ->whereNotIn('id', $bulkApprovalMappings)
            ->latest('id')
            ->get()
            ->map(function ($mapping) use ($targetStageId) {

                $stage = $this->resolveApprovalStage($mapping);

                if (
                    ! $stage
                    || (int) $stage->id !== $targetStageId
                ) {
                    return null;
                }

                if ($mapping->candidate_source === 'workassist_candidate') {
                    try {
                        $values = app(CandidateJobTrackerService::class)
                            ->getWorkassistEmailTrackerValues($mapping);
                        $profileError = null;
                    } catch (ValidationException $e) {
                        $values = [];
                        $profileError = collect($e->errors())->flatten()->first();
                    }

                    return [
                        'candidate_pipeline_mapping_id' => (int) $mapping->id,
                        'candidate_source' => 'workassist_candidate',
                        'candidate_id' => null,
                        'external_candidate_id' => (int) $mapping->external_candidate_id,
                        'full_name' => $values['full_name'] ?? null,
                        'current_job_title' => $values['current_job_title'] ?? null,
                        'current_company' => $values['current_company'] ?? null,
                        'current_ctc' => $values['current_ctc'] ?? null,
                        'expected_ctc' => $values['expected_ctc'] ?? null,
                        'profile_error' => $profileError,
                        'sourced_by' => $this->resolveSourcingRecruiter($mapping),
                        'cv_status' => 'Eligible',
                        'prefill_request_id' => null,
                        'prefill_status' => 'not_requested',
                        'is_email_approval_eligible' => true,
                    ];
                }

                $candidate = $mapping->candidate;

                $professional = $candidate?->professionalDetail;

                return [
                    'candidate_pipeline_mapping_id' => (int)
                        $mapping->id,

                    'full_name' => $candidate?->full_name,

                    'current_job_title' => $professional?->current_job_title
                        ?? $candidate?->current_job_title,

                    'current_company' => $professional?->current_company
                        ?? $candidate?->current_company,

                    'current_ctc' => $professional?->current_ctc
                        ?? $candidate?->current_ctc,

                    'expected_ctc' => $professional?->expected_ctc
                        ?? $candidate?->expected_ctc,

                    'sourced_by' => $this->resolveSourcingRecruiter($mapping),

                    'cv_status' => 'Eligible',
                    'prefill_request_id' => null,
                    'prefill_status' => 'not_requested',
                    'is_email_approval_eligible' => true,
                ];
            })
            ->filter()
            ->values();

        /*
        |--------------------------------------------------------------------------
        | Overall Recruiter Summary Before Filters & Pagination
        |--------------------------------------------------------------------------
        */

        $prefillItems = $this->openPrefillItems(
            $user,
            $records->pluck('candidate_pipeline_mapping_id'),
            $targetStageId
        );

        $records = $records
            ->reject(function ($row) use ($prefillItems) {
                return $prefillItems->has(
                    $row['candidate_pipeline_mapping_id']
                );
            })
            ->values();

        $totalEligibleCandidates = $records->count();

        $recruiters = $records
            ->filter(function ($record) {
                return ! empty($record['sourced_by']['id']);
            })
            ->groupBy(function ($record) {
                return $record['sourced_by']['id'];
            })
            ->map(function ($items) {

                $first = $items->first();

                return [
                    'id' => (int) $first['sourced_by']['id'],

                    'name' => $first['sourced_by']['name'],

                    'candidates_count' => $items->count(),
                ];
            })
            ->sortBy('name')
            ->values();

        $summary = [
            'total_eligible_candidates' => $totalEligibleCandidates,

            'total_recruiters' => $recruiters->count(),

            'recruiters' => $recruiters,
        ];

        /*
        |--------------------------------------------------------------------------
        | Multiple Recruiter Filter
        |--------------------------------------------------------------------------
        */

        $recruiterIds = array_map(
            'intval',
            $request->input('recruiter_ids') ?? []
        );

        // Support existing single recruiter filter also.
        if ($request->filled('recruiter_id')) {
            $recruiterIds[] = (int) $request->recruiter_id;
        }

        $recruiterIds = array_values(
            array_unique($recruiterIds)
        );

        if (! empty($recruiterIds)) {

            $records = $records
                ->filter(function ($record) use ($recruiterIds) {

                    return in_array(
                        (int) $record['sourced_by']['id'],
                        $recruiterIds,
                        true
                    );
                })
                ->values();
        }

        /*
        |--------------------------------------------------------------------------
        | Search Candidate, Recruiter Or Company
        |--------------------------------------------------------------------------
        */

        if ($request->filled('search')) {

            $search = mb_strtolower(
                trim((string) $request->search)
            );

            $records = $records
                ->filter(function ($record) use ($search) {

                    $searchable = [
                        $record['full_name'] ?? '',
                        $record['current_company'] ?? '',
                        $record['current_job_title'] ?? '',
                        $record['sourced_by']['name'] ?? '',
                    ];

                    foreach ($searchable as $value) {

                        if (
                            is_scalar($value)
                            && str_contains(
                                mb_strtolower((string) $value),
                                $search
                            )
                        ) {
                            return true;
                        }
                    }

                    return false;
                })
                ->values();
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate Pagination
        |--------------------------------------------------------------------------
        */

        $perPage = (int) (
            $request->input('per_page') ?? 10
        );

        $page = (int) (
            $request->input('page') ?? 1
        );

        $total = $records->count();

        $pageRecords = $records
            ->forPage($page, $perPage)
            ->values();

        $pagination = new LengthAwarePaginator(
            $pageRecords,
            $total,
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => Arr::except(
                    $validator->validated(),
                    ['page']
                ),
            ]
        );

        $paginationData = $pagination->toArray();

        // Keep the existing records key rather than duplicating the candidates.
        unset($paginationData['data']);

        /*
        |--------------------------------------------------------------------------
        | Screen 1 Response
        |--------------------------------------------------------------------------
        */

        return $this->responseData(
            200,
            'Eligible candidates fetched successfully.',
            array_merge(
                [
                    'job_details' => $jobDetails,

                    'summary' => $summary,

                    'master_data' => $masterData,

                    'records' => $pageRecords,
                ],
                $paginationData
            )
        );
    }

    public function recipients(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'candidate_pipeline_mapping_id' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return $this->responseData(
                422,
                $validator->errors()->first(),
                $validator->errors()
            );
        }

        $mapping = $this->mappingQuery($user, false, true)
            ->with([
                'job.companyDetail.company.internalOwners',
                'job.companyDetail.company.hrContacts',
            ])
            ->find(
                $request->candidate_pipeline_mapping_id
            );

        if (! $mapping) {
            return $this->responseData(
                404,
                'Candidate pipeline mapping not found.'
            );
        }

        $company = $mapping->job?->companyDetail?->company;

        if (! $company) {
            return $this->responseData(
                422,
                'Company is not mapped with this job.'
            );
        }

        $internalOwners = $company->internalOwners
            ->filter(function ($owner) use ($user) {
                return (int) $owner->organization_id
                    === (int) $user->organization_id
                    && filter_var(
                        trim((string) $owner->email),
                        FILTER_VALIDATE_EMAIL
                    );
            })
            ->map(function ($owner) {
                return [
                    'id' => (int) $owner->id,
                    'recipient_type' => 'internal_owner',
                    'name' => $owner->full_name,
                    'email' => trim($owner->email),
                    'status' => $owner->status,
                    'profile_image' => $owner->avatar_url,
                ];
            })
            ->unique('id')
            ->sortBy('name')
            ->values();

        $externalHr = $company->hrContacts
            ->filter(function ($hr) {
                return $hr->status === 'active'
                    && filter_var(
                        trim((string) $hr->work_email),
                        FILTER_VALIDATE_EMAIL
                    );
            })
            ->map(function ($hr) {
                return [
                    'id' => (int) $hr->id,
                    'recipient_type' => 'external_hr',
                    'name' => $hr->full_name,
                    'email' => trim($hr->work_email),
                    'designation' => $hr->designation,
                    'is_primary' => (bool) $hr->is_primary,
                    'status' => $hr->status,
                ];
            })
            ->unique('id')
            ->sortBy('name')
            ->values();

        return $this->responseData(
            200,
            'Email approval recipients fetched successfully.',
            [
                'company_id' => (int) $company->id,

                'job_id' => $mapping->job_id,

                'internal_owners' => $internalOwners,

                'external_hr' => $externalHr,

                'total_recipients' => $internalOwners->count()
                    + $externalHr->count(),
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Read-only Bulk Approval Listing Visibility
    |--------------------------------------------------------------------------
    | Keep batchQuery() unchanged for actions such as resend.
    | A batch owner or an existing manager can see all items; an additional
    | sourcer can see only items originally sourced by that logged-in user.
    */

    protected function batchListingCreatorIds($user): array
    {
        if ($user->hasRole('super-admin')) {
            return [];
        }

        return collect($user->visibleUserIds())
            ->push($user->id)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    protected function batchListingQuery(
        $user,
        array $creatorIds,
        bool $summaryOnly = false
    ) {
        $query = AtsEmailApprovalBatch::query()
            ->where('organization_id', $user->organization_id);
        if ($summaryOnly) {

            if (! $user->hasRole('super-admin')) {

                $query->where(function ($q) use ($user) {

                    $q->where('created_by', $user->id)

                        ->orWhereIn(
                            'job_id',
                            JobBasicDetail::query()
                                ->where('recruiter_id', $user->id)
                                ->select('id')
                        )

                        ->orWhereHas('items', function ($items) use ($user) {
                            $items->where('sourced_by', $user->id);
                        });
                });
            }

            return $query;
        }

        if (! $user->hasRole('super-admin')) {
            $query->where(function ($q) use ($user, $creatorIds) {
                $q->whereIn('created_by', $creatorIds)
                    ->orWhereIn('job_id', JobBasicDetail::query()
                        ->where('recruiter_id', $user->id)
                        ->select('id'))
                    ->orWhereIn(
                        'job_id',
                        AtsJobInternalRecruiterResponsibility::restrictEmailApprovalJobs(
                            JobBasicDetail::query(),
                            $user
                        )->select('ats_job_basic_details.id')
                    )
                    ->orWhereHas('items', function ($items) use ($user) {
                        $items->where('sourced_by', $user->id);
                    });
            });
        }

        return $query;
    }

    protected function scopeBatchListingItems(
        $query,
        $user,
        array $creatorIds,
        bool $summaryOnly = false
    ) {
        if ($user->hasRole('super-admin')) {
            return $query;
        }

        if ($summaryOnly) {

            return $query->where(function ($q) use ($user) {

                $q->where('sourced_by', $user->id)

                    ->orWhereHas('batch', function ($batch) use ($user) {

                        $batch->where(function ($owned) use ($user) {

                            $owned->where('created_by', $user->id)

                                ->orWhereIn(
                                    'job_id',
                                    JobBasicDetail::query()
                                        ->where('recruiter_id', $user->id)
                                        ->select('id')
                                );
                        });
                    });
            });
        }

        return $query->where(function ($q) use ($user, $creatorIds) {
            $q->where('sourced_by', $user->id)
                ->orWhereHas('batch', function ($batch) use ($creatorIds, $user) {
                    $batch->where(function ($owned) use ($creatorIds, $user) {
                        $owned->whereIn('created_by', $creatorIds)
                            ->orWhereIn('job_id', JobBasicDetail::query()
                                ->where('recruiter_id', $user->id)
                                ->select('id'))
                            ->orWhereIn(
                                'job_id',
                                AtsJobInternalRecruiterResponsibility::restrictEmailApprovalJobs(
                                    JobBasicDetail::query(),
                                    $user
                                )->select('ats_job_basic_details.id')
                            );
                    });
                });
        });
    }

    protected function batchRecipientListingColumns(): array
    {
        return [
            'id',
            'batch_id',
            'recipient_type',
            'recipient_id',
            'name',
            'email',
            'email_status',
            'send_count',
            'last_responded_at',
        ];
    }

    protected function withBatchListingCounts($query, $user, array $creatorIds)
    {
        $visibleItems = function ($q) use ($user, $creatorIds) {
            $this->scopeBatchListingItems($q, $user, $creatorIds);
        };

        $visibleResponses = function ($q) use ($visibleItems) {
            $q->whereHas('item', $visibleItems);
        };

        return $query->withCount([
            'items' => $visibleItems,
            'recipients',

            'items as completed_candidates_count' => function ($q) use ($visibleItems) {
                $visibleItems($q);
                $q->where('status', 'completed');
            },

            'items as rejected_candidates_count' => function ($q) use ($visibleItems) {
                $visibleItems($q);
                $q->where('status', 'rejected');
            },

            'items as pending_candidates_count' => function ($q) use ($visibleItems) {
                $visibleItems($q);
                $q->whereIn('status', ['pending', 'in_progress']);
            },

            'items as skipped_candidates_count' => function ($q) use ($visibleItems) {
                $visibleItems($q);
                $q->where('status', 'skipped');
            },

            'items as expired_candidates_count' => function ($q) use ($visibleItems) {
                $visibleItems($q);
                $q->where('status', 'expired');
            },
        ])->addSelect([
            'job_creator_id' => JobBasicDetail::query()
                ->select('recruiter_id')
                ->whereColumn('ats_job_basic_details.id', 'ats_email_approval_batches.job_id')
                ->limit(1),
            'email_approval_job_id' => AtsJobInternalRecruiterResponsibility::restrictEmailApprovalJobs(
                JobBasicDetail::query(), $user
            )->select('ats_job_basic_details.id')
                ->whereColumn('ats_job_basic_details.id', 'ats_email_approval_batches.job_id')
                ->limit(1),
        ])->with([
            'recipients' => function ($q) use ($visibleResponses, $visibleItems) {
                $q->select($this->batchRecipientListingColumns())
                    ->withCount([
                        'responses as approved_responses_count' => function ($responses) use ($visibleResponses) {
                            $visibleResponses($responses);
                            $responses->where('status', 'approved');
                        },

                        'responses as rejected_responses_count' => function ($responses) use ($visibleResponses) {
                            $visibleResponses($responses);
                            $responses->where('status', 'rejected');
                        },

                        'responses as pending_responses_count' => function ($responses) use ($visibleResponses) {
                            $visibleResponses($responses);
                            $responses->where('status', 'pending');
                        },

                        'responses as actionable_pending_count' => function ($responses) use ($visibleItems) {
                            $responses->where('status', 'pending')
                                ->whereHas('item', function ($items) use ($visibleItems) {
                                    $visibleItems($items);
                                    $items->whereIn('status', ['pending', 'in_progress']);
                                });
                        },
                    ])->orderBy('id');
            },
        ]);
    }

    protected function decorateBatchListing($batch, $user, array $creatorIds)
    {
        $canManageBatch = $user->hasRole('super-admin')
            || in_array((int) $batch->created_by, $creatorIds, true);
        $jobCreatorId = $batch->job_creator_id === null ? null : (int) $batch->job_creator_id;
        $fullAccess = $canManageBatch
    || $jobCreatorId === (int) $user->id
    || $batch->email_approval_job_id !== null;

        $hasActionableExternal =
            in_array(
                $batch->status,
                ['pending', 'in_progress'],
                true
            )
            && $batch->recipients->contains(
                fn ($recipient) => $recipient->recipient_type === 'external_hr'
                    && (int) $recipient->actionable_pending_count > 0
            );

        // Keep the existing resend authorization unchanged.
        $canResendBatch =
            $batch->email_approval_job_id !== null
            && $hasActionableExternal;

        $canManualRespond =
            BulkEmailApprovalManualResponseService::canManualAct(
                $user,
                $batch,
                $jobCreatorId
            )
            && $hasActionableExternal;

        $batch->setAttribute('can_manual_respond', $canManualRespond);

        $batch->setAttribute(
            'visibility_scope',
            $fullAccess ? 'all_candidates' : 'own_candidates'
        );

        $batch->setAttribute('can_manage_batch', $canManageBatch);
        $canSendEmailApproval = $batch->email_approval_job_id !== null;
        $batch->makeHidden('email_approval_job_id');
        $batch->setAttribute('can_send_email_approval', $canSendEmailApproval);

        foreach ($batch->recipients as $recipient) {

            $recipient->setAttribute(
                'can_resend',
                $canResendBatch
                    && $recipient->recipient_type === 'external_hr'
                    && (int) $recipient->send_count > 0
                    && (int) $recipient->actionable_pending_count > 0
            );
        }

        $batch->setAttribute(
            'can_resend',
            $batch->recipients->contains(
                fn ($recipient) => (bool) $recipient->can_resend
            )
        );

        // Keep the saved batch status unchanged. This new field represents
        // only the candidates the logged-in user can see.
        $visibleStatus = $batch->status;

        if (! $fullAccess) {
            $total = (int) $batch->items_count;

            if ((int) $batch->pending_candidates_count > 0) {
                $visibleStatus = $batch->status === 'pending'
                    ? 'pending' : 'in_progress';
            } elseif ($total > 0) {
                if ((int) $batch->skipped_candidates_count === $total) {
                    $visibleStatus = 'skipped';
                } elseif ((int) $batch->expired_candidates_count === $total) {
                    $visibleStatus = 'expired';
                } else {
                    $visibleStatus = 'completed';
                }
            }

            // The free-text message may include details of other candidates.
            $batch->makeHidden(['email_message']);
        }

        $batch->setAttribute('visible_status', $visibleStatus);
        $batch->setAttribute(
            'approved_candidates_count',
            (int) $batch->completed_candidates_count
        );

        $recipients = $batch->recipients;
        $deliveryCounts = $recipients->countBy('email_status');

        $batch->setAttribute('email_delivery_summary', [
            'total' => $recipients->count(),
            'sent' => (int) ($deliveryCounts['sent'] ?? 0),
            'failed' => (int) ($deliveryCounts['failed'] ?? 0),
            'pending' => (int) ($deliveryCounts['pending'] ?? 0),
            'other' => $recipients->count()
                - (int) ($deliveryCounts['sent'] ?? 0)
                - (int) ($deliveryCounts['failed'] ?? 0)
                - (int) ($deliveryCounts['pending'] ?? 0),
        ]);

        return $batch;
    }

    /*
    |--------------------------------------------------------------------------
    | Bulk Approval Listing Filters (read-only)
    |--------------------------------------------------------------------------
    */

    protected function batchListingFilterValidator(
        Request $request,
        bool $summaryOnly = false
    ) {
        $dateRules = ['nullable', 'date_format:Y-m-d'];

        if ($request->filled('from_date') && $request->filled('to_date')) {
            $dateRules[] = 'after_or_equal:from_date';
        }

        return Validator::make($request->all(), [
            'company_id' => 'nullable|integer|min:1',
            'location' => 'nullable|string|max:255',
            'job_id' => 'nullable|integer|min:1',
            'job_title' => 'nullable|string|max:255',
            'pipeline_id' => 'nullable|integer|min:1',
            'pipeline_stage_id' => 'nullable|integer|min:1',
            'created_by' => 'nullable|integer|min:1',
            'status' => 'nullable|string|max:50',
            'email_status' => 'nullable|string|max:50',
            'candidate_id' => 'nullable|integer|min:1',
            'skill' => 'nullable|string|max:200',
            'search' => 'nullable|string|max:250',
            'from_date' => 'nullable|date_format:Y-m-d',
            'to_date' => $dateRules,
            'date_field' => 'nullable|in:created_at,sent_at,completed_at',
            'sort_by' => 'nullable|in:latest,oldest,job_title_asc,job_title_desc,company_name_asc,company_name_desc,sent_at_desc,sent_at_asc',
            'candidate_page' => 'nullable|integer|min:1',
            'candidate_per_page' => 'nullable|integer|min:1|max:200',
            ...($summaryOnly ? [
                'approval_status' => 'nullable|in:approved,rejected,pending,skipped,expired',
                'user_id' => 'nullable|integer|min:1',
                'date' => 'nullable|date_format:Y-m-d',
                'page' => 'nullable|integer|min:1',
                'per_page' => 'nullable|integer|min:1|max:100',
            ] : []),
        ]);
    }

    protected function batchListingSearchText(Request $request): string
    {
        return trim((string) $request->input('search', ''));
    }

    protected function hasBatchCandidateFilters(Request $request): bool
    {
        return $this->batchListingSearchText($request) !== ''
            || $request->filled('candidate_id')
            || trim((string) $request->input('skill', '')) !== '';
    }

    protected function batchListingLike(string $value): string
    {
        return '%'.addcslashes($value, '\\%_').'%';
    }

    protected function applyBatchTextMatch($query, string $search)
    {
        $like = $this->batchListingLike($search);

        return $query->where(function ($q) use ($search, $like) {
            $q->whereRaw(
                "LOWER(JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.job_title'))) LIKE LOWER(?)",
                [$like]
            )->orWhereRaw(
                "LOWER(JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.company_name'))) LIKE LOWER(?)",
                [$like]
            )->orWhereRaw(
                "LOWER(JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.job_location'))) LIKE LOWER(?)",
                [$like]
            );

            if (ctype_digit($search) && strlen($search) <= 19) {
                $q->orWhere('job_id', $search)
                    ->orWhere('external_job_id', $search)
                    ->orWhere('company_id', $search);
            }
        });
    }

    protected function applyBatchCandidateTextMatch($query, string $search, $user)
    {
        $like = $this->batchListingLike($search);

        return $query->where(function ($q) use ($search, $like, $user) {
            $q->whereRaw(
                "LOWER(JSON_UNQUOTE(JSON_EXTRACT(tracker_snapshot, '$.full_name'))) LIKE LOWER(?)",
                [$like]
            )->orWhereRaw(
                "LOWER(JSON_UNQUOTE(JSON_EXTRACT(tracker_snapshot, '$.email'))) LIKE LOWER(?)",
                [$like]
            )->orWhereRaw(
                "LOWER(JSON_UNQUOTE(JSON_EXTRACT(tracker_snapshot, '$.skills'))) LIKE LOWER(?)",
                [$like]
            );

            if (ctype_digit($search) && strlen($search) <= 19) {
                $q->orWhere('candidate_id', $search)
                    ->orWhere('external_candidate_id', $search);
            }

            // The tracker does not always contain email or skills. Search the
            // current ATS candidate record as well, within the same organization.
            $q->orWhere(function ($ats) use ($like, $user, $search) {
                $ats->where('candidate_source', 'ats_candidate')
                    ->whereIn('candidate_id', Candidate::query()
                        ->where('organization_id', $user->organization_id)
                        ->where(function ($candidate) use ($like, $search) {

                            $candidate->where('full_name', 'like', $like)
                                ->orWhere('email', 'like', $like)
                                ->orWhereHas('skills', function ($skills) use ($like) {
                                    $skills->where('skill_name', 'like', $like);
                                });

                            // Same mobile search rule as Work Manage.
                            if (preg_match('/^[0-9]{10}$/D', $search)) {

                                $candidate->orWhere('mobile_number', $search);
                            }
                        })
                        ->select('id'));
            });
        });
    }

    protected function scopeMatchingBatchListingItems(
        $items,
        Request $request,
        $user,
        array $creatorIds,
        bool $summaryOnly = false
    ) {
        $this->scopeBatchListingItems(
            $items,
            $user,
            $creatorIds,
            $summaryOnly
        );

        if ($summaryOnly) {

            if ($request->filled('user_id')) {

                $items->where(
                    'sourced_by',
                    (int) $request->input('user_id')
                );
            }

            if ($request->filled('approval_status')) {

                $approvalStatus = $request->input('approval_status');

                if ($approvalStatus === 'approved') {

                    $items->where('status', 'completed');

                } elseif ($approvalStatus === 'pending') {

                    $items->whereIn(
                        'status',
                        ['pending', 'in_progress']
                    );

                } else {

                    $items->where('status', $approvalStatus);
                }
            }

            $this->applySummaryCandidateDates($items, $request);
        }

        if ($request->filled('candidate_id')) {
            $items->where('candidate_id', (int) $request->input('candidate_id'));
        }

        $skill = trim((string) $request->input('skill', ''));

        if ($skill !== '') {
            $like = $this->batchListingLike($skill);
            $items->where(function ($q) use ($like, $user) {
                $q->whereRaw(
                    "LOWER(JSON_UNQUOTE(JSON_EXTRACT(tracker_snapshot, '$.skills'))) LIKE LOWER(?)",
                    [$like]
                )->orWhere(function ($ats) use ($like, $user) {
                    $ats->where('candidate_source', 'ats_candidate')
                        ->whereIn('candidate_id', Candidate::query()
                            ->where('organization_id', $user->organization_id)
                            ->whereHas('skills', function ($skills) use ($like) {
                                $skills->where('skill_name', 'like', $like);
                            })->select('id'));
                });
            });
        }

        $search = $this->batchListingSearchText($request);

        if ($search !== '') {
            $items->where(function ($q) use ($search, $user) {
                // A batch-level match retains all otherwise-visible matching
                // candidates; a CV-only match retains just that candidate.
                $q->whereHas('batch', function ($batch) use ($search) {
                    $this->applyBatchTextMatch($batch, $search);
                })->orWhere(function ($candidate) use ($search, $user) {
                    $this->applyBatchCandidateTextMatch($candidate, $search, $user);
                });
            });
        }

        return $items;
    }

    protected function summaryCandidateSentAtSql(): string
    {
        return "
        CASE
            WHEN EXISTS (
                SELECT 1
                FROM ats_email_approval_batch_deliveries sd
                WHERE sd.batch_id =
                    ats_email_approval_batch_items.batch_id
            )
            THEN (
                SELECT MAX(d.email_sent_at)
                FROM ats_email_approval_batch_deliveries d
                WHERE d.batch_id =
                    ats_email_approval_batch_items.batch_id
                AND d.delivery_type = 'external_approval'
                AND d.email_status = 'sent'
                AND JSON_CONTAINS(
                    d.batch_item_ids,
                    CAST(
                        ats_email_approval_batch_items.id AS CHAR
                    )
                ) = 1
            )
            ELSE (
                SELECT MAX(
                    COALESCE(r.last_sent_at, r.email_sent_at)
                )
                FROM ats_email_approval_batch_recipients r
                WHERE r.batch_id =
                    ats_email_approval_batch_items.batch_id
                AND r.recipient_type = 'external_hr'
                AND r.send_count > 0
            )
        END
    ";
    }

    protected function applySummaryCandidateDates(
        $items,
        Request $request
    ): void {

        $dateField = match (
            $request->input('date_field', 'created_at')
        ) {
            'sent_at' => $this->summaryCandidateSentAtSql(),

            'completed_at' => 'ats_email_approval_batch_items.completed_at',

            default => 'ats_email_approval_batch_items.created_at',
        };

        if ($request->filled('from_date')) {

            $from = CarbonImmutable::parse(
                $request->input('from_date'),
                'Asia/Kolkata'
            )->startOfDay()->utc();

            $items->whereRaw(
                "($dateField) >= ?",
                [$from->format('Y-m-d H:i:s')]
            );
        }

        if ($request->filled('to_date')) {

            $until = CarbonImmutable::parse(
                $request->input('to_date'),
                'Asia/Kolkata'
            )->startOfDay()->addDay()->utc();

            $items->whereRaw(
                "($dateField) < ?",
                [$until->format('Y-m-d H:i:s')]
            );
        }
    }

    protected function applyBatchLocationFilter($query, string $location)
    {
        // Store and match the exact city/state label from the job snapshot.
        // Unlike a substring match, this cannot confuse two different cities.
        return $query->where(function ($q) use ($location) {
            $q->whereRaw(
                "JSON_CONTAINS(LOWER(COALESCE(JSON_EXTRACT(job_snapshot, '$.locations'), JSON_ARRAY())), JSON_QUOTE(LOWER(?))) = 1",
                [$location]
            )->orWhereRaw(
                "(COALESCE(JSON_TYPE(JSON_EXTRACT(job_snapshot, '$.locations')), 'NULL') <> 'ARRAY' OR COALESCE(JSON_LENGTH(JSON_EXTRACT(job_snapshot, '$.locations')), 0) = 0) AND LOWER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.job_location')))) = LOWER(?)",
                [trim($location)]
            );
        });
    }

    protected function applyBatchListingFilters(
        $query,
        Request $request,
        $user,
        array $creatorIds,
        bool $includeDependencyFilters = true,
        bool $summaryOnly = false
    ) {
        $fields = [
            'pipeline_id',
            'pipeline_stage_id',
            'status',
            'created_by',
        ];

        if ($includeDependencyFilters) {
            $fields = array_merge($fields, ['company_id', 'job_id']);
        }

        foreach ($fields as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->input($field));
            }
        }

        if ($includeDependencyFilters) {
            if ($request->filled('location')) {
                $this->applyBatchLocationFilter($query, trim($request->input('location')));
            }

            if ($request->filled('job_title')) {
                $query->whereRaw(
                    "LOWER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.job_title')))) = LOWER(?)",
                    [trim($request->input('job_title'))]
                );
            }
        }

        if ($request->filled('email_status')) {
            $query->whereHas('recipients', function ($recipients) use ($request) {
                $recipients->where('email_status', $request->input('email_status'));
            });
        }

        // Submitted calendar dates are IST; database timestamps are UTC.
        // Use an exclusive upper bound so the entire 'to_date' is included.
        if (! $summaryOnly) {
            $dateField = $request->input('date_field') ?: 'created_at';

            if ($request->filled('from_date')) {
                $from = CarbonImmutable::parse($request->input('from_date'), 'Asia/Kolkata')
                    ->startOfDay()->utc();
                $query->where($dateField, '>=', $from->format('Y-m-d H:i:s'));
            }

            if ($request->filled('to_date')) {
                $until = CarbonImmutable::parse($request->input('to_date'), 'Asia/Kolkata')
                    ->startOfDay()->addDay()->utc();
                $query->where($dateField, '<', $until->format('Y-m-d H:i:s'));
            }
        }

        if (
            $summaryOnly
            || $this->hasBatchCandidateFilters($request)
        ) {
            $query->whereHas('items', function ($items) use (
                $request,
                $user,
                $creatorIds,
                $summaryOnly
            ) {

                $this->scopeMatchingBatchListingItems(
                    $items,
                    $request,
                    $user,
                    $creatorIds,
                    $summaryOnly
                );
            });
        }

        return $query;
    }

    protected function applyBatchListingSort($query, Request $request)
    {
        switch ($request->input('sort_by', 'latest')) {
            case 'oldest':
                return $query->orderBy('id', 'asc');
            case 'job_title_asc':
                return $query->orderByRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.job_title'))) ASC")->orderByDesc('id');
            case 'job_title_desc':
                return $query->orderByRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.job_title'))) DESC")->orderByDesc('id');
            case 'company_name_asc':
                return $query->orderByRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.company_name'))) ASC")->orderByDesc('id');
            case 'company_name_desc':
                return $query->orderByRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.company_name'))) DESC")->orderByDesc('id');
            case 'sent_at_desc':
                return $query->orderByRaw('sent_at IS NULL ASC')->orderByDesc('sent_at')->orderByDesc('id');
            case 'sent_at_asc':
                return $query->orderByRaw('sent_at IS NULL ASC')->orderBy('sent_at')->orderBy('id');
            default:
                return $query->latest('id');
        }
    }

    protected function withMatchingBatchCandidateCount($query, Request $request, $user, array $creatorIds)
    {
        if ($this->hasBatchCandidateFilters($request)) {
            $query->withCount([
                'items as matching_candidates_count' => function ($items) use ($request, $user, $creatorIds) {
                    $this->scopeMatchingBatchListingItems($items, $request, $user, $creatorIds);
                },
            ]);
        }

        return $query;
    }

    protected function batchMasterLocations($row): array
    {
        $locations = is_array($row->locations_json)
            ? $row->locations_json
            : json_decode((string) $row->locations_json, true);

        $locations = collect(is_array($locations) ? $locations : [])
            ->filter(fn ($location) => is_string($location) && trim($location) !== '')
            ->map(fn ($location) => trim($location))
            ->unique(fn ($location) => mb_strtolower($location))
            ->values();

        if ($locations->isEmpty() && trim((string) $row->job_location) !== '') {
            $locations->push(trim((string) $row->job_location));
        }

        return $locations->all();
    }

    protected function batchListingMaster(Request $request)
    {
        $validator = $this->batchListingFilterValidator($request);

        if ($validator->fails()) {
            return $this->responseData(422, $validator->errors()->first(), $validator->errors());
        }

        return $this->responseData(
            200,
            'Bulk email approval listing master fetched successfully.',
            $this->buildBatchListingMasterData($request)
        );
    }

    protected function buildBatchListingMasterData(
        Request $request,
        ?int $batchId = null,
        bool $summaryOnly = false
    ): array {
        $user = $request->user();
        $creatorIds = $this->batchListingCreatorIds($user);
        $batchScope = $this->batchListingQuery(
            $user,
            $creatorIds,
            $summaryOnly
        );

        // A detail response must not expose candidates from other batches.
        if ($batchId !== null) {
            $batchScope->where('id', $batchId);
        }

        // Historical approval batches, not currently eligible/live mappings.
        // The dependency fields are omitted here to keep upstream options available.
        $base = $this->applyBatchListingFilters(
            clone $batchScope,
            $request,
            $user,
            $creatorIds,
            false,
            $summaryOnly
        );

        $rows = (clone $base)
            ->select(['company_id', 'job_id', 'job_source', 'external_job_id'])
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.company_name')) AS company_name")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.job_title')) AS job_title")
            ->selectRaw("JSON_EXTRACT(job_snapshot, '$.locations') AS locations_json")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(job_snapshot, '$.job_location')) AS job_location")
            ->distinct()
            ->get();

        $companies = $rows->filter(fn ($row) => $row->company_id !== null)
            ->map(fn ($row) => [
                'id' => (int) $row->company_id,
                'name' => $row->company_name,
            ])
            ->whereNotIn(
                'id',
                DB::table('ats_companies')
                    ->where('company_code', 'WTG-DEFAULT')
                    ->pluck('id')
                    ->all()
            )
            ->sortBy(fn ($company) => trim((string) $company['name']) === '' ? 1 : 0)
            ->unique('id')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        $companyRows = $request->filled('company_id')
            ? $rows->filter(fn ($row) => (int) $row->company_id === (int) $request->input('company_id'))
            : $rows;

        $locations = $companyRows->flatMap(fn ($row) => $this->batchMasterLocations($row))
            ->unique(fn ($location) => mb_strtolower($location))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->map(fn ($location) => ['name' => $location, 'value' => $location])
            ->values();

        $jobRows = $companyRows;

        if ($request->filled('location')) {
            $location = mb_strtolower(trim($request->input('location')));
            $jobRows = $jobRows->filter(function ($row) use ($location) {
                return collect($this->batchMasterLocations($row))
                    ->contains(fn ($value) => mb_strtolower($value) === $location);
            });
        }

        $jobs = $jobRows->filter(fn ($row) => $row->job_id !== null)
            ->groupBy(fn ($row) => (int) $row->job_id)
            ->map(function ($group) {
                $row = $group->first(fn ($record) => trim((string) $record->job_title) !== '') ?? $group->first();

                return [
                    'id' => (int) $row->job_id,
                    'job_title' => $row->job_title,
                    'job_source' => $row->job_source,
                    'external_job_id' => $row->external_job_id,
                    'company_id' => (int) $row->company_id,
                    'company_name' => $row->company_name,
                    'locations' => $group
                        ->flatMap(fn ($record) => $this->batchMasterLocations($record))
                        ->unique(fn ($location) => mb_strtolower($location))
                        ->values()->all(),
                ];
            })
            ->sortBy('job_title', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $jobTitles = $jobs->pluck('job_title')
            ->filter(fn ($title) => is_string($title) && trim($title) !== '')
            ->map(fn ($title) => trim($title))
            ->unique(fn ($title) => mb_strtolower($title))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        // Candidate options and skills use all selected filters and the same
        // item visibility rules as listing/detail. Candidates are paginated
        // separately; the skills list is deduplicated over ALL matching CVs.
        $filteredBatches = $this->applyBatchListingFilters(
            clone $batchScope,
            $request,
            $user,
            $creatorIds,
            true,
            $summaryOnly
        );

        $visibleItems = AtsEmailApprovalBatchItem::query()
            ->whereIn('batch_id', (clone $filteredBatches)->select('id'));

        $this->scopeMatchingBatchListingItems(
            $visibleItems,
            $request,
            $user,
            $creatorIds,
            $summaryOnly
        );
        $candidateIds = (clone $visibleItems)
            ->where('candidate_source', 'ats_candidate')
            ->whereNotNull('candidate_id')
            ->select('candidate_id');

        $candidateQuery = Candidate::query()
            ->where('organization_id', $user->organization_id)
            ->whereIn('id', $candidateIds);

        $candidates = (clone $candidateQuery)
            ->orderBy('full_name')
            ->orderBy('id')
            ->paginate(
                (int) ($request->input('candidate_per_page') ?: 100),
                $summaryOnly
    ? [
        'id',
        'full_name',
        'email',
        'mobile_country_code',
        'mobile_number',
    ]
    : ['id', 'full_name', 'email'],
                'candidate_page'
            );

        $currentSkills = CandidateSkill::query()
            ->whereIn('candidate_id', (clone $candidateQuery)->select('id'))
            ->whereNotNull('skill_name')
            ->distinct()
            ->pluck('skill_name');

        $snapshotSkills = (clone $visibleItems)
            ->selectRaw("DISTINCT JSON_UNQUOTE(JSON_EXTRACT(tracker_snapshot, '$.skills')) AS snapshot_skills")
            ->pluck('snapshot_skills')
            ->flatMap(function ($raw) {
                if (! is_string($raw) || trim($raw) === '' || trim($raw) === 'null') {
                    return [];
                }

                $decoded = json_decode($raw, true);

                return is_array($decoded)
                    ? $decoded
                    : (preg_split('/[,|;\r\n]+/u', $raw) ?: []);
            });

        $skills = $currentSkills->concat($snapshotSkills)
            ->filter(fn ($skill) => is_string($skill) && trim($skill) !== '')
            ->map(fn ($skill) => trim($skill))
            ->unique(fn ($skill) => mb_strtolower($skill))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return [
            'companies' => $companies,
            'locations' => $locations,
            'jobs' => $jobs,
            'job_titles' => $jobTitles,
            'candidates' => $candidates->items(),
            'candidate_pagination' => [
                'current_page' => $candidates->currentPage(),
                'per_page' => $candidates->perPage(),
                'total' => $candidates->total(),
                'last_page' => $candidates->lastPage(),
            ],
            'skills' => $skills,
            'status_options' => [
                ['value' => 'pending', 'label' => 'Pending'],
                ['value' => 'in_progress', 'label' => 'In progress'],
                ['value' => 'completed', 'label' => 'Completed'],
                ['value' => 'skipped', 'label' => 'Skipped'],
                ['value' => 'expired', 'label' => 'Expired'],
            ],
            'email_status_options' => [
                ['value' => 'pending', 'label' => 'Pending'],
                ['value' => 'sent', 'label' => 'Sent'],
                ['value' => 'failed', 'label' => 'Failed'],
            ],
            'sort_options' => [
                ['value' => 'latest', 'label' => 'Latest first'],
                ['value' => 'oldest', 'label' => 'Oldest first'],
                ['value' => 'job_title_asc', 'label' => 'Job title A-Z'],
                ['value' => 'job_title_desc', 'label' => 'Job title Z-A'],
                ['value' => 'company_name_asc', 'label' => 'Company A-Z'],
                ['value' => 'company_name_desc', 'label' => 'Company Z-A'],
                ['value' => 'sent_at_desc', 'label' => 'Recently sent'],
                ['value' => 'sent_at_asc', 'label' => 'Oldest sent'],
            ],
            'date_fields' => [
                ['value' => 'created_at', 'label' => 'Created date'],
                ['value' => 'sent_at', 'label' => 'Sent date'],
                ['value' => 'completed_at', 'label' => 'Completed date'],
            ],
        ];
    }

    public function index(Request $request)
    {
        $validator = $this->batchListingFilterValidator($request);

        if ($validator->fails()) {
            return $this->responseData(422, $validator->errors()->first(), $validator->errors());
        }

        $user = $request->user();
        $creatorIds = $this->batchListingCreatorIds($user);

        $query = $this->withBatchListingCounts(
            $this->batchListingQuery($user, $creatorIds),
            $user,
            $creatorIds
        );

        $this->applyBatchListingFilters($query, $request, $user, $creatorIds);
        $this->withMatchingBatchCandidateCount($query, $request, $user, $creatorIds);

        $perPage = max(
            1,
            min(100, (int) $request->input('per_page', 10))
        );

        $records = $this->applyBatchListingSort($query, $request)
            ->paginate($perPage)
            ->withQueryString();

        $records->getCollection()->each(function ($batch) use ($user, $creatorIds) {
            $this->decorateBatchListing($batch, $user, $creatorIds);
            $batch->setAttribute(
                'matching_candidates_count',
                (int) ($batch->matching_candidates_count ?? $batch->items_count)
            );
        });

        $data = $records->toArray();
        $data['master_data'] = $this->buildBatchListingMasterData($request);

        return $this->responseData(
            200,
            'Bulk email approvals fetched successfully.',
            $data
        );
    }

    protected function applySummaryCandidateSort(
        $query,
        Request $request
    ) {
        $sort = $request->input('sort_by', 'latest');

        if (in_array($sort, [
            'job_title_asc',
            'job_title_desc',
            'company_name_asc',
            'company_name_desc',
        ], true)) {

            $field = str_starts_with($sort, 'job_title')
                ? 'job_title'
                : 'company_name';

            $direction = str_ends_with($sort, '_asc')
                ? 'asc'
                : 'desc';

            return $query->orderBy(
                AtsEmailApprovalBatch::query()
                    ->selectRaw(
                        "LOWER(JSON_UNQUOTE(
                        JSON_EXTRACT(job_snapshot, '$.{$field}')
                    ))"
                    )
                    ->whereColumn(
                        'ats_email_approval_batches.id',
                        'ats_email_approval_batch_items.batch_id'
                    )
                    ->limit(1),
                $direction
            )->orderByDesc('id');
        }

        if (in_array($sort, [
            'sent_at_asc',
            'sent_at_desc',
        ], true)) {

            $sentAtSql = $this->summaryCandidateSentAtSql();

            $direction = $sort === 'sent_at_asc'
                ? 'ASC'
                : 'DESC';

            return $query
                ->orderByRaw("($sentAtSql) IS NULL ASC")
                ->orderByRaw("($sentAtSql) {$direction}")
                ->orderByDesc('id');
        }

        return $query->orderBy(
            'id',
            in_array($sort, ['oldest', 'old_to_new'], true)
                ? 'asc'
                : 'desc'
        );
    }

    protected function summaryCandidateRecipients(
        $batch,
        $item,
        $itemDeliveries,
        bool $isPartialBatch,
        bool $canManualRespond,
        callable $person
    ): array {

        $responses = $item->responses
            ->keyBy('batch_recipient_id');

        return $batch->recipients->map(function ($recipient) use (
            $batch,
            $responses,
            $itemDeliveries,
            $isPartialBatch,
            $canManualRespond,
            $person
        ) {

            $external = $recipient->recipient_type === 'external_hr';

            $response = $external
                ? $responses->get($recipient->id)
                : null;

            $attempts = collect();

            if ($isPartialBatch) {

                $attempts = $itemDeliveries->where(
                    'delivery_type',
                    $external
                        ? 'external_approval'
                        : 'read_only_copy'
                );

                if ($external) {

                    $attempts = $attempts->where(
                        'batch_recipient_id',
                        $recipient->id
                    );
                }

                $latest = $attempts
                    ->sortByDesc('id')
                    ->first();

                $sent = $attempts
                    ->where('email_status', 'sent')
                    ->sortBy('email_sent_at');

                $firstSent = $sent->first();

                $lastSent = $sent->last();

                $sendCount = $sent->count();

                $emailStatus = $sendCount > 0
                    ? 'sent'
                    : ($latest?->email_status ?? 'not_sent');

                $latestStatus =
                    $latest?->email_status ?? 'not_sent';

                $firstSentAt = $firstSent?->email_sent_at;

                $lastSentAt = $lastSent?->email_sent_at;

                $firstSentBy = $person(
                    $firstSent?->created_by
                );

                $lastSentBy = $person(
                    $lastSent?->created_by
                );

            } else {

                // Existing full-batch email records.

                $sendCount = (int) $recipient->send_count;

                $emailStatus = $sendCount > 0
                    ? 'sent'
                    : $recipient->email_status;

                $latestStatus = $recipient->email_status;

                $firstSentAt = $recipient->email_sent_at;

                $lastSentAt = $recipient->last_sent_at
                    ?? $recipient->email_sent_at;

                $firstSentBy = $sendCount > 0
                    ? $person($batch->created_by)
                    : null;

                // Legacy resend actor was not stored per delivery.
                $lastSentBy = $sendCount === 1
                    ? $person($batch->created_by)
                    : null;
            }

            $canRespond = $canManualRespond
                && $external
                && $response?->status === 'pending';

            return [

                'batch_recipient_id' => (int) $recipient->id,

                'recipient_id' => (int) $recipient->recipient_id,

                'recipient_type' => $recipient->recipient_type,

                'name' => $recipient->name,

                'email' => $recipient->email,

                'read_only' => ! $external,

                'email_sent' => $sendCount > 0,

                'email_status' => $emailStatus,

                'latest_delivery_status' => $latestStatus,

                'send_count' => $sendCount,

                'first_sent_at' => $firstSentAt,

                'first_sent_by' => $firstSentBy,

                'email_sent_at' => $lastSentAt,

                'sent_by' => $lastSentBy,

                'response_status' => $response?->status,

                'response_source' => $response?->response_source,

                'remarks' => $response?->remarks,

                'reviewed_at' => $response?->reviewed_at,

                'reviewed_by' => $person(
                    $response?->reviewed_by
                ),

                'can_manual_respond' => $canRespond,

                'delivery_history' => $attempts
                    ->sortByDesc('id')
                    ->map(fn ($delivery) => [

                        'delivery_id' => (int) $delivery->id,

                        'email_status' => $delivery->email_status,

                        'requested_by' => $person(
                            $delivery->created_by
                        ),

                        'requested_at' => $delivery->created_at,

                        'email_sent_at' => $delivery->email_sent_at,

                    ])->values()->all(),
            ];

        })->values()->all();
    }

    protected function buildSummaryCandidateRows(
        $items,
        $user
    ): array {

        $batchIds = $items->pluck('batch_id')
            ->unique()
            ->values();

        $jobIds = $items->map(
            fn ($item) => $item->batch?->job_id
        )->filter()->unique()->values();

        $jobs = JobBasicDetail::query()
            ->whereIn('id', $jobIds)
            ->get(['id', 'recruiter_id', 'job_title'])
            ->keyBy('id');

        $candidateIds = $items
            ->where('candidate_source', 'ats_candidate')
            ->pluck('candidate_id')
            ->filter()
            ->unique();

        $profiles = Candidate::query()
            ->where(
                'organization_id',
                $user->organization_id
            )
            ->whereIn('id', $candidateIds)
            ->get([
                'id',
                'full_name',
                'email',
                'mobile_country_code',
                'mobile_number',
            ])
            ->keyBy('id');

        $deliveries = AtsEmailApprovalBatchDelivery::query()
            ->whereIn('batch_id', $batchIds)
            ->orderBy('id')
            ->get();

        $deliveriesByBatch = $deliveries
            ->groupBy('batch_id');

        $deliveriesByItem = [];

        foreach ($deliveries as $delivery) {

            foreach ($delivery->batch_item_ids ?? [] as $itemId) {

                $deliveriesByItem[(int) $itemId][] = $delivery;
            }
        }

        $userIds = $items->pluck('sourced_by')
            ->concat($items->pluck('completed_by'))

            ->concat(
                $items->map(
                    fn ($item) => $item->batch?->created_by
                )
            )

            ->concat($jobs->pluck('recruiter_id'))

            ->concat(
                $items->flatMap(
                    fn ($item) => $item->responses->pluck('reviewed_by')
                )
            )

            ->concat($deliveries->pluck('created_by'))

            ->filter()
            ->unique()
            ->values();

        $users = User::query()
            ->where(
                'organization_id',
                $user->organization_id
            )
            ->whereIn('id', $userIds)
            ->get()
            ->keyBy('id');

        $person = static function ($id) use ($users) {

            if (! $id) {
                return null;
            }

            return [
                'id' => (int) $id,

                'name' => $users->get($id)?->full_name,
            ];
        };

        // Validate current candidate pipeline state in bulk.

        $mappings = CandidatePipelineMapping::query()
            ->whereIn(
                'id',
                $items->pluck(
                    'candidate_pipeline_mapping_id'
                )->filter()->unique()
            )
            ->whereHas('pipeline', fn ($pipeline) => $pipeline->where(
                'organization_id',
                $user->organization_id
            )
            )
            ->get([
                'id',
                'job_id',
                'pipeline_id',
                'pipeline_stage_id',
                'status',
                'is_process_completed',
            ])
            ->keyBy('id');

        $activeStages = PipelineStage::query()
            ->whereIn(
                'id',
                $items->map(
                    fn ($item) => $item->batch?->pipeline_stage_id
                )->filter()->unique()
            )
            ->where('status', 'active')
            ->where('requires_email_approval', true)
            ->get(['id', 'pipeline_id'])
            ->keyBy('id');

        return $items->map(function ($item) use (
            $user,
            $jobs,
            $profiles,
            $person,
            $mappings,
            $activeStages,
            $deliveriesByBatch,
            $deliveriesByItem
        ) {

            $batch = $item->batch;

            if (! $batch) {
                return null;
            }

            $job = $jobs->get($batch->job_id);

            $jobCreatorId = $job?->recruiter_id
                ? (int) $job->recruiter_id
                : null;

            $isJobCreator =
                $jobCreatorId === (int) $user->id;

            $isBatchCreator =
                (int) $batch->created_by === (int) $user->id;

            $fullAccess = $user->hasRole('super-admin')
                || $isJobCreator
                || $isBatchCreator;

            $mapping = $mappings->get(
                $item->candidate_pipeline_mapping_id
            );

            $stage = $activeStages->get(
                $batch->pipeline_stage_id
            );

            $canManualRespond =
                BulkEmailApprovalManualResponseService::canManualAct(
                    $user,
                    $batch,
                    $jobCreatorId
                )

                && in_array(
                    $batch->status,
                    ['pending', 'in_progress'],
                    true
                )

                && in_array(
                    $item->status,
                    ['pending', 'in_progress'],
                    true
                )

                && $mapping
                && $stage

                && $mapping->status === 'active'
                && ! $mapping->is_process_completed

                && (int) $mapping->job_id
                    === (int) $batch->job_id

                && (int) $mapping->pipeline_id
                    === (int) $batch->pipeline_id

                && (int) $mapping->pipeline_stage_id
                    === (int) $batch->pipeline_stage_id

                && (int) $stage->pipeline_id
                    === (int) $batch->pipeline_id;

            $recipients = collect(
                $this->summaryCandidateRecipients(
                    $batch,
                    $item,
                    collect(
                        $deliveriesByItem[(int) $item->id] ?? []
                    ),
                    $deliveriesByBatch->has($batch->id),
                    $canManualRespond,
                    $person
                )
            );

            $externalRecipients = $recipients
                ->where('recipient_type', 'external_hr');

            $sentRecipients = $externalRecipients
                ->where('email_sent', true);

            $latestSent = $sentRecipients
                ->sortByDesc('email_sent_at')
                ->first();

            $emailStatus = 'not_sent';

            if (
                $externalRecipients->isNotEmpty()
                && $sentRecipients->count()
                    === $externalRecipients->count()
            ) {
                $emailStatus = 'sent';

            } elseif ($sentRecipients->isNotEmpty()) {

                $emailStatus = 'partially_sent';

            } elseif (
                $externalRecipients
                    ->where('email_status', 'pending')
                    ->isNotEmpty()
            ) {
                $emailStatus = 'pending';

            } elseif (
                $externalRecipients
                    ->where('email_status', 'failed')
                    ->isNotEmpty()
            ) {
                $emailStatus = 'failed';
            }

            $approvalStatus = match ($item->status) {

                'completed' => 'approved',

                'in_progress' => 'pending',

                default => $item->status,
            };

            $snapshot = $item->tracker_snapshot ?? [];

            $profile = $item->candidate_source === 'ats_candidate'
                ? $profiles->get($item->candidate_id)
                : null;

            $jobSnapshot = $batch->job_snapshot ?? [];

            return [

                'batch_id' => (int) $batch->id,

                'batch_item_id' => (int) $item->id,

                'candidate_pipeline_mapping_id' => (int) $item->candidate_pipeline_mapping_id,

                'visibility_scope' => $fullAccess
                    ? 'all_candidates'
                    : 'own_candidates',

                'is_job_creator' => $isJobCreator,

                'is_batch_creator' => $isBatchCreator,

                'job_details' => [

                    'job_id' => (int) $batch->job_id,

                    'job_title' => $jobSnapshot['job_title']
                        ?? $job?->job_title,

                    'job_source' => $batch->job_source,

                    'external_job_id' => $batch->external_job_id,

                    'company_id' => $batch->company_id,

                    'company_name' => $jobSnapshot['company_name'] ?? null,

                    'job_location' => $jobSnapshot['job_location'] ?? null,

                    'locations' => $jobSnapshot['locations'] ?? [],

                    'job_creator' => $person($jobCreatorId),
                ],

                'candidate_details' => [

                    'candidate_id' => $item->candidate_id,

                    'external_candidate_id' => $item->external_candidate_id,

                    'candidate_source' => $item->candidate_source,

                    'full_name' => $snapshot['full_name']
                        ?? $profile?->full_name,

                    'email' => $snapshot['email']
                        ?? $profile?->email,

                    'mobile_country_code' => $profile?->mobile_country_code,

                    'mobile_number' => $profile?->mobile_number
                        ?? $snapshot['mobile_number']
                        ?? null,

                    'resume_url' => $item->candidate_source === 'workassist_candidate'
                        ? ($item->resume_url
                            ? action([self::class, 'show'], [
                                'id' => $batch->id,
                                'resume_item_id' => $item->id,
                            ])
                            : null)
                        : $item->resume_url,

                    'tracker_data' => $snapshot,
                ],

                'sourced_by' => $person($item->sourced_by),

                'batch_created_by' => $person($batch->created_by),

                'email_sent_by' => $latestSent['sent_by'] ?? null,

                'email_subject' => $batch->email_subject,

                'email_message' => $fullAccess
                    ? $batch->email_message
                    : null,

                'approval_condition_note' => $fullAccess
                    ? $batch->approval_condition_note
                    : null,

                'email_sent' => $sentRecipients->isNotEmpty(),

                'email_status' => $emailStatus,

                'email_sent_at' => $latestSent['email_sent_at'] ?? null,

                'submitted_at' => $item->created_at,

                'batch_status' => $batch->status,

                'email_approval_status' => $approvalStatus,

                'required_approval_count' => (int) $batch->required_approval_count,

                'approved_count' => (int) $item->approved_count,

                'rejected_count' => (int) $item->rejected_count,

                'pending_count' => (int) $item->pending_count,

                'remarks' => $item->remarks,

                'completed_at' => $item->completed_at,

                'completed_by' => $person($item->completed_by),

                'can_manual_respond' => $recipients->contains(
                    fn ($recipient) => $recipient['can_manual_respond'] === true
                ),

                'recipients' => $recipients->values()->all(),
            ];

        })->filter()->values()->all();
    }

    /**
     * Internal adapter for the existing single-candidate pipeline context URL.
     * No route is registered for this method.
     */
    public function pipelineCandidateContext(Request $request): ?JsonResponse
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'candidate_pipeline_mapping_id' => 'required|integer|min:1',
            'pipeline_stage_id' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return $this->responseData(422, 'Invalid data provided.', $validator->errors());
        }

        // Do not restrict to active mappings here: completed approvals remain
        // readable after the candidate has moved to another stage.
        $mapping = CandidatePipelineMapping::query()
            ->whereHas('pipeline', fn ($query) => $query->where(
                'organization_id', $user->organization_id
            ))
            ->whereIn('job_source', ['ats_jobs_only', 'ats_posted_workassist_job'])
            ->with(['pipeline', 'pipelineStage', 'job'])
            ->find((int) $request->input('candidate_pipeline_mapping_id'));

        if (! $mapping) {
            return null;
        }

        $stage = PipelineStage::query()
            ->where('pipeline_id', $mapping->pipeline_id)
            ->find((int) $request->input('pipeline_stage_id'));

        if (! $stage || ! $this->isEmailApprovalStage($stage)) {
            return null;
        }

        $itemQuery = AtsEmailApprovalBatchItem::query()
            ->where('candidate_pipeline_mapping_id', $mapping->id)
            ->whereHas('batch', function ($query) use ($user, $mapping, $stage) {
                $query->where('organization_id', $user->organization_id)
                    ->where('job_id', $mapping->job_id)
                    ->where('job_source', $mapping->job_source)
                    ->where('pipeline_id', $mapping->pipeline_id)
                    ->where('pipeline_stage_id', $stage->id);
            });

        $item = $itemQuery->with(['batch.recipients', 'responses'])
            ->latest('id')->first();

        // A prefill preparation alone is not a submitted approval.
        // Allow the legacy context to provide its initial/old-record UI.
        if (! $item) {
            return null;
        }

        $isSuperAdmin = $user->hasRole('super-admin');

        $canView = $isSuperAdmin
            || (int) ($mapping->job?->recruiter_id ?? 0) === (int) $user->id
            || (int) $item->batch->created_by === (int) $user->id
            || (int) $item->sourced_by === (int) $user->id;

        if (! $canView) {
            return $this->responseData(
                403,
                'You are not authorized to access this email approval.'
            );
        }

        $batch = $item->batch;

        $prefill = AtsEmailPrefillRequestItem::query()
            ->where('candidate_pipeline_mapping_id', $mapping->id)
            ->whereHas('request', function ($query) use ($user, $batch) {
                $query->where('organization_id', $user->organization_id)
                    ->where('email_approval_batch_id', $batch->id)
                    ->where('pipeline_stage_id', $batch->pipeline_stage_id);
            })
            ->with('request')
            ->latest('id')
            ->first();

        $row = $this->buildSummaryCandidateRows(collect([$item]), $user)[0] ?? null;

        if (! $row) {
            return $this->responseData(404, 'Bulk email approval not found.');
        }

        // Keep the temporary pipeline-board movement restriction independent
        // from the existing manual-response and resend permissions.
        $isBoardManager = (int) $user->id === 1
            || $isSuperAdmin
            || (int) ($mapping->job?->recruiter_id ?? 0) === (int) $user->id;

        $status = $item->status;
        $completed = $status === 'completed';
        $skipped = $status === 'skipped';
        $rejected = $status === 'rejected';
        $pending = in_array($status, ['pending', 'in_progress'], true);
        $current = (int) $mapping->pipeline_stage_id === (int) $stage->id;
        $active = $mapping->status === 'active' && ! $mapping->is_process_completed;
        $batchOpen = in_array($batch->status, ['pending', 'in_progress'], true);
        $editable = $isBoardManager && $current && $active && $pending && $batchOpen;

        $jobCreatorId = $mapping->job?->recruiter_id;
        $canResend = $pending && $batchOpen && $current && $active
            && BulkEmailApprovalManualResponseService::canAct(
                $user,
                $batch,
                $jobCreatorId === null ? null : (int) $jobCreatorId
            );

        $recipientRows = collect($row['recipients'])->map(function ($recipient) use ($canResend) {
            $external = $recipient['recipient_type'] === 'external_hr';

            return array_merge($recipient, [
                // id remains the company contact ID for the old context UI.
                // Bulk actions must use batch_recipient_id, not id.
                'id' => $recipient['recipient_id'],
                'approval_recipient_id' => null,
                'mandatory_approval' => 0,
                'is_existing_recipient' => true,
                'approval_status' => $external
                    ? $recipient['response_status']
                    : 'not_applicable',
                'can_select' => false,
                'can_resend' => $canResend && $external
                    && $recipient['response_status'] === 'pending'
                    && (int) $recipient['send_count'] > 0,
            ]);
        });

        $internalOwners = $recipientRows->where('recipient_type', 'internal_owner')->values()->all();
        $externalHr = $recipientRows->where('recipient_type', 'external_hr')->values()->all();

        $requiredCount = (int) $batch->required_approval_count;
        $approvedCount = (int) $item->approved_count;
        $conditionMet = ! $skipped && ! $rejected
            && ($completed || ($requiredCount > 0 && $approvedCount >= $requiredCount));

        $canMoveNext = false;

        if ($isBoardManager && ($completed || $skipped) && $current && $active) {
            $nextStage = CandidateRecruitmentStatusService::getNextActiveStage($mapping, $stage);

            $canMoveNext = $nextStage
                && ! $nextStage->is_hired_stage
                && ! $nextStage->is_rejection_stage
                && CandidateRecruitmentStatusService::getStageRequirements($mapping, $stage)['is_allowed']
                && CandidateRecruitmentStatusService::getStageRequirements($mapping, $nextStage, false)['is_allowed']
                && app(PipelineController::class)
                    ->getMissingRequiredStagesForMove($mapping, $nextStage)->isEmpty();
        }

        $details = [
            'approval_mode' => 'bulk',
            'email_approval_id' => null,
            'batch_id' => (int) $batch->id,
            'batch_item_id' => (int) $item->id,
            'batch_status' => $batch->status,
            'prefill_request_id' => $prefill?->request_id,
            'pipeline_stage_id' => (int) $stage->id,
            'status' => $status,
            'email_approval_status' => $row['email_approval_status'],
            'is_required' => (bool) $stage->is_required,
            'is_current_stage' => $current,
            'is_email_approval_stage' => true,
            'requires_email_approval' => $pending && $isBoardManager,
            'requires_email_approval_completion' => ! $completed && ! $skipped,
            'is_email_approval_started' => ! $skipped,
            'is_email_approval_completed' => $completed,
            'is_email_approval_rejected' => $rejected,
            'is_email_approval_skipped' => $skipped,
            'show_popup' => false,
            'show_manage_popup' => $editable,
            'can_view_details' => true,
            'can_skip' => false,
            'can_continue' => $editable,
            'can_send_email' => false,
            'can_mark_completed' => false,
            'can_move_to_next_stage' => $canMoveNext,
            'can_manual_respond' => (bool) $row['can_manual_respond'],
            'can_resend' => $recipientRows->contains('can_resend', true),
            'resend_scope' => 'batch_pending_candidates',
            'total_recipients' => $recipientRows->count(),
            'required_approval_count' => $requiredCount,
            'remaining_approvals_count' => $skipped ? 0 : max(0, $requiredCount - $approvedCount),
            // Bulk uses a minimum approval count, not mandatory individual HRs.
            'approval_condition_type' => 'minimum_approvals',
            'mandatory_approval_count' => 0,
            'mandatory_approved_count' => 0,
            'mandatory_pending_count' => 0,
            'mandatory_rejected_count' => 0,
            'approved_count' => $approvedCount,
            'rejected_count' => (int) $item->rejected_count,
            'pending_count' => (int) $item->pending_count,
            'is_approval_condition_met' => $conditionMet,
            'validity_days' => (int) $batch->validity_days,
            'approval_condition_note' => $row['approval_condition_note'],
            'email_subject' => $row['email_subject'],
            'email_message' => $row['email_message'],
            'email_sent' => $row['email_sent'],
            'email_status' => $row['email_status'],
            'email_sent_at' => $row['email_sent_at'],
            'email_sent_by' => $row['email_sent_by'],
            'submitted_at' => $row['submitted_at'],
            'batch_created_by' => $row['batch_created_by'],
            'sourced_by' => $row['sourced_by'],
            'completed_at' => $row['completed_at'],
            'completed_by' => $row['completed_by'],
            'remarks' => $row['remarks'],
        ];

        $data = [
            'approval_mode' => 'bulk',
            'batch_id' => (int) $batch->id,
            'batch_item_id' => (int) $item->id,
            'prefill_request_id' => $prefill?->request_id,
            'prefill_status' => $prefill?->request?->status,
            'can_open_tracker_preview' => false,
            'visibility_scope' => $row['visibility_scope'],
            'candidate_pipeline_mapping_id' => (int) $mapping->id,
            'candidate_id' => $mapping->candidate_id,
            'external_candidate_id' => $mapping->external_candidate_id,
            'candidate_source' => $mapping->candidate_source,
            'job_id' => $mapping->job_id,
            'external_job_id' => $mapping->external_job_id,
            'job_source' => $mapping->job_source,
            'job_title' => $row['job_details']['job_title'],
            'pipeline_id' => $mapping->pipeline_id,
            'pipeline_stage' => [
                'id' => $stage->id,
                'name' => $stage->name,
                'is_required' => (bool) $stage->is_required,
                'is_email_approval_stage' => true,
            ],
            'company' => [
                'id' => $batch->company_id,
                'name' => $row['job_details']['company_name'],
            ],
            'candidate' => array_merge($row['candidate_details'], [
                'id' => $mapping->candidate_id,
                'name' => $row['candidate_details']['full_name'],
            ]),
            'selected_fields' => $batch->selected_fields ?? [],
            'internal_owners' => $internalOwners,
            'external_hr' => $externalHr,
            'internal_owners_count' => count($internalOwners),
            'external_hr_count' => count($externalHr),
            'total_recipients' => $recipientRows->count(),
            'email_approval_details' => $details,
            'validity_days_master' => [
                ['id' => 1, 'name' => '1 Day'],
                ['id' => 3, 'name' => '3 Days'],
                ['id' => 7, 'name' => '7 Days'],
                ['id' => 15, 'name' => '15 Days'],
                ['id' => 30, 'name' => '30 Days'],
            ],
            'can_view_details' => true,
            'can_skip' => false,
            'can_continue' => $editable,
            'can_send_email' => false,
            'can_manual_respond' => $details['can_manual_respond'],
            'can_resend' => $details['can_resend'],
        ];

        $data['stage_action'] = CandidateRecruitmentStatusService::getStageAction(
            $mapping,
            $stage,
            [
                'can_move' => false,
                'can_skip' => false,
                'can_continue' => $editable,
                'can_move_to_next_stage' => $canMoveNext,
                'action_required' => $editable
                    ? 'manage_email_approval'
                    : ($canMoveNext ? 'none' : 'movement_blocked'),
                'message' => $editable
                    ? 'Manage the existing bulk email approval.'
                    : ($canMoveNext
                        ? 'The immediate next stage is eligible.'
                        : 'Email approval details are available for review.'),
            ]
        );

        return $this->responseData(200, 'Email approval context fetched successfully.', $data);
    }

    public function summary(Request $request)
    {
        // Same location alias and sorting values as Work Manage.
        if (! $request->filled('location') && $request->filled('name')) {
            $request->merge(['location' => $request->input('name')]);
        }

        if ($request->input('sort_by') === 'new_to_old') {
            $request->merge(['sort_by' => 'latest']);
        } elseif ($request->input('sort_by') === 'old_to_new') {
            $request->merge(['sort_by' => 'oldest']);
        }

        if (
            $request->filled('date')
            && ! $request->filled('from_date')
            && ! $request->filled('to_date')
        ) {
            $request->merge([
                'from_date' => $request->input('date'),
                'to_date' => $request->input('date'),
            ]);
        }

        $validator = $this->batchListingFilterValidator($request, true);

        if ($validator->fails()) {
            return $this->responseData(
                422,
                $validator->errors()->first(),
                $validator->errors()
            );
        }

        $user = $request->user();

        if (
            $request->filled('user_id')
            && ! $user->hasRole('super-admin')
            && (int) $request->input('user_id') !== (int) $user->id
        ) {
            return $this->responseData(
                403,
                'You cannot access another recruiter’s sourcing summary.'
            );
        }

        $creatorIds = $this->batchListingCreatorIds($user);

        $query = $this->batchListingQuery(
            $user,
            $creatorIds,
            true
        );

        $this->applyBatchListingFilters(
            $query,
            $request,
            $user,
            $creatorIds,
            true,
            true
        );

        // Keep the existing batch counters.
        $counts = (clone $query)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $visibleItems = AtsEmailApprovalBatchItem::query()
            ->whereIn('batch_id', (clone $query)->select('id'));

        $this->scopeMatchingBatchListingItems(
            $visibleItems,
            $request,
            $user,
            $creatorIds,
            true
        );

        $itemCounts = (clone $visibleItems)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        /*
        |--------------------------------------------------------------------------
        | Job-wise Counts Across All Matching Candidate Records
        |--------------------------------------------------------------------------
        */

        $jobSummary = DB::query()
            ->fromSub(
                (clone $visibleItems)->select('batch_id', 'status'),
                'visible_cv'
            )
            ->join(
                'ats_email_approval_batches as b',
                'b.id',
                '=',
                'visible_cv.batch_id'
            )
            ->select(['b.job_id', 'b.company_id'])
            ->selectRaw("MAX(JSON_UNQUOTE(JSON_EXTRACT(b.job_snapshot, '$.job_title'))) AS job_title")
            ->selectRaw("MAX(JSON_UNQUOTE(JSON_EXTRACT(b.job_snapshot, '$.company_name'))) AS company_name")
            ->selectRaw('COUNT(*) AS total_candidates')
            ->selectRaw("SUM(CASE WHEN visible_cv.status = 'completed' THEN 1 ELSE 0 END) AS approved")
            ->selectRaw("SUM(CASE WHEN visible_cv.status = 'rejected' THEN 1 ELSE 0 END) AS rejected")
            ->selectRaw("SUM(CASE WHEN visible_cv.status IN ('pending', 'in_progress') THEN 1 ELSE 0 END) AS pending")
            ->selectRaw("SUM(CASE WHEN visible_cv.status = 'skipped' THEN 1 ELSE 0 END) AS skipped")
            ->selectRaw("SUM(CASE WHEN visible_cv.status = 'expired' THEN 1 ELSE 0 END) AS expired")
            ->groupBy('b.job_id', 'b.company_id')
            ->orderBy('job_title')
            ->get()
            ->map(fn ($job) => [
                'job_id' => (int) $job->job_id,
                'company_id' => (int) $job->company_id,
                'job_title' => $job->job_title,
                'company_name' => $job->company_name,
                'total_candidates' => (int) $job->total_candidates,
                'approved' => (int) $job->approved,
                'rejected' => (int) $job->rejected,
                'pending' => (int) $job->pending,
                'skipped' => (int) $job->skipped,
                'expired' => (int) $job->expired,
            ])->values();

        /*
        |--------------------------------------------------------------------------
        | Candidate-wise Pagination
        |--------------------------------------------------------------------------
        */

        $candidateQuery = (clone $visibleItems)
            ->with(['batch.recipients', 'responses']);

        $paginator = $this->applySummaryCandidateSort(
            $candidateQuery,
            $request
        )->paginate(
            (int) ($request->input('per_page') ?: 10)
        )->withQueryString();

        $records = $this->buildSummaryCandidateRows(
            $paginator->getCollection(),
            $user
        );

        /*
        |--------------------------------------------------------------------------
        | Existing Filter Master Data
        |--------------------------------------------------------------------------
        */

        $masterData = $this->buildBatchListingMasterData(
            $request,
            null,
            true
        );

        $masterData['approval_status_options'] = [
            ['value' => 'approved', 'label' => 'Approved'],
            ['value' => 'pending', 'label' => 'Pending'],
            ['value' => 'rejected', 'label' => 'Rejected'],
            ['value' => 'skipped', 'label' => 'Skipped'],
            ['value' => 'expired', 'label' => 'Expired'],
        ];

        $masterData['sort_options'][0]['value'] = 'new_to_old';
        $masterData['sort_options'][1]['value'] = 'old_to_new';

        // Work Manage-style recruiter dropdown, only for Super Admin.
        if ($user->hasRole('super-admin')) {
            $sourcingUserIds = AtsEmailApprovalBatchItem::query()
                ->whereIn(
                    'batch_id',
                    AtsEmailApprovalBatch::query()
                        ->where('organization_id', $user->organization_id)
                        ->select('id')
                )
                ->whereNotNull('sourced_by')
                ->select('sourced_by');

            $masterData['users'] = User::query()
                ->where('organization_id', $user->organization_id)
                ->whereIn('id', $sourcingUserIds)
                ->get()
                ->map(fn ($recruiter) => [
                    'id' => (int) $recruiter->id,
                    'name' => $recruiter->full_name,
                ])
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->values();
        }

        return $this->responseData(
            200,
            'Bulk email approval summary fetched successfully.',
            [
                'total' => (clone $query)->count(),
                'pending' => (int) ($counts['pending'] ?? 0),
                'in_progress' => (int) ($counts['in_progress'] ?? 0),
                'completed' => (int) ($counts['completed'] ?? 0),
                'skipped' => (int) ($counts['skipped'] ?? 0),
                'expired' => (int) ($counts['expired'] ?? 0),
                'candidate_summary' => [
                    'total' => (int) $itemCounts->sum(),
                    'approved' => (int) ($itemCounts['completed'] ?? 0),
                    'rejected' => (int) ($itemCounts['rejected'] ?? 0),
                    'pending' => (int) ($itemCounts['pending'] ?? 0)
                        + (int) ($itemCounts['in_progress'] ?? 0),
                    'skipped' => (int) ($itemCounts['skipped'] ?? 0),
                    'expired' => (int) ($itemCounts['expired'] ?? 0),
                ],
                'master_data' => $masterData,
                'job_summary' => $jobSummary,
                'records' => $records,
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                    'next_page_url' => $paginator->nextPageUrl(),
                    'prev_page_url' => $paginator->previousPageUrl(),
                    'links' => $paginator->linkCollection(),
                ],
            ]
        );
    }

    public function show(Request $request, int $id)
    {
        // Optional file response on the existing authenticated batch route.
        // Requests without this parameter retain the original JSON response.
        if (array_key_exists('resume_item_id', $request->query())) {
            $resumeValidator = Validator::make($request->query(), [
                'resume_item_id' => 'required|integer|min:1',
            ]);

            if ($resumeValidator->fails()) {
                return $this->responseData(
                    422,
                    $resumeValidator->errors()->first(),
                    $resumeValidator->errors()
                );
            }

            return $this->viewBatchItemResume(
                $request,
                $id,
                (int) $resumeValidator->validated()['resume_item_id']
            );
        }

        $validator = $this->batchListingFilterValidator($request);

        if ($validator->fails()) {
            return $this->responseData(422, $validator->errors()->first(), $validator->errors());
        }

        $user = $request->user();
        $creatorIds = $this->batchListingCreatorIds($user);

        $query = $this->withBatchListingCounts(
            $this->batchListingQuery($user, $creatorIds),
            $user,
            $creatorIds
        );

        $this->withMatchingBatchCandidateCount($query, $request, $user, $creatorIds);

        $batch = $query->with([
            'items' => function ($items) use ($request, $user, $creatorIds) {
                $this->scopeMatchingBatchListingItems($items, $request, $user, $creatorIds);

                $items->with([
                    'responses.recipient' => function ($recipient) {
                        $recipient->select($this->batchRecipientListingColumns());
                    },
                ])->orderBy('id');
            },
        ])->find($id);

        if (! $batch) {
            return $this->responseData(
                404,
                'Bulk email approval not found.'
            );
        }

        $this->decorateBatchListing($batch, $user, $creatorIds);
        $batch->setAttribute(
            'matching_candidates_count',
            (int) ($batch->matching_candidates_count ?? $batch->items_count)
        );

        foreach ($batch->items as $item) {
            $itemCanManualRespond = false;

            foreach ($item->responses as $response) {
                $canRespond = (bool) $batch->can_manual_respond
                    && in_array($item->status, ['pending', 'in_progress'], true)
                    && $response->status === 'pending'
                    && $response->recipient?->recipient_type === 'external_hr';

                $response->setAttribute('can_manual_respond', $canRespond);
                $itemCanManualRespond = $itemCanManualRespond || $canRespond;
            }

            $item->setAttribute('can_manual_respond', $itemCanManualRespond);
        }

        $data = $batch->toArray();
        $data['master_data'] = $this->buildBatchListingMasterData($request, (int) $batch->id);

        return $this->responseData(
            200,
            'Bulk email approval details fetched successfully.',
            $data
        );
    }

    public function master(Request $request)
    {
        if ($request->input('scope') === 'listing') {
            return $this->batchListingMaster($request);
        }

        $mappings = $this->mappingQuery(
            $request->user(),
            false,
            true
        )
            ->with([
                'job.companyDetail.company',
                'pipeline',
                'pipelineStage',
            ])
            ->where('status', 'active')
            ->where('is_process_completed', false)
            ->get();

        $companies = $mappings
            ->map(function ($mapping) {

                $company = $mapping->job?->companyDetail?->company;

                if (! $company) {
                    return null;
                }

                return [
                    'id' => (int) $company->id,
                    'name' => $company->company_name,
                ];
            })
            ->filter()
            ->whereNotIn(
                'id',
                DB::table('ats_companies')
                    ->where('company_code', 'WTG-DEFAULT')
                    ->pluck('id')
                    ->all()
            )
            ->unique('id')
            ->sortBy('name')
            ->values();

        if ($request->filled('company_id')) {

            $mappings = $mappings->filter(function ($mapping) use ($request) {

                return (int) $mapping->job?->companyDetail?->company?->id
                    === (int) $request->company_id;
            });
        }

        $jobs = $mappings
            ->filter(fn ($mapping) => $mapping->job !== null)
            ->map(function ($mapping) {

                return [
                    'id' => (int) $mapping->job_id,
                    'job_title' => $mapping->job->job_title,
                    'job_source' => $mapping->job_source,
                    'external_job_id' => $mapping->external_job_id,
                    'company_id' => $mapping->job?->companyDetail?->company?->id,
                ];
            })
            ->unique('id')
            ->sortBy('job_title')
            ->values();

        if ($request->filled('job_id')) {

            $mappings = $mappings->filter(
                fn ($mapping) => (int) $mapping->job_id === (int) $request->job_id
            );
        }

        $pipelines = $mappings
            ->filter(fn ($mapping) => $mapping->pipeline !== null)
            ->map(function ($mapping) {

                return [
                    'id' => (int) $mapping->pipeline_id,
                    'name' => $mapping->pipeline->name,
                ];
            })
            ->unique('id')
            ->values();

        if ($request->filled('pipeline_id')) {

            $mappings = $mappings->filter(
                fn ($mapping) => (int) $mapping->pipeline_id
                        === (int) $request->pipeline_id
            );
        }

        $stages = PipelineStage::query()
            ->whereIn(
                'pipeline_id',
                $mappings->pluck('pipeline_id')->unique()->values()
            )
            ->where('status', 'active')
            ->where(function ($query) {
                $query->where('is_email_approval_stage', true)
                    ->orWhere('requires_email_approval', true)
                    ->orWhere('requires_email_approval_completion', true)
                    ->orWhere('slug', 'email_approval');
            })
            ->orderBy('sort_order')
            ->get()
            ->map(function ($stage) {

                return [
                    'id' => (int) $stage->id,
                    'pipeline_id' => (int) $stage->pipeline_id,
                    'name' => $stage->name,
                    'requires_email_approval' => true,
                    'is_required' => (bool) $stage->is_required,
                ];
            });

        return $this->responseData(
            200,
            'Bulk email approval master fetched successfully.',
            [
                'companies' => $companies,
                'jobs' => $jobs,
                'pipelines' => $pipelines,
                'pipeline_stages' => $stages,
            ]
        );
    }

    protected function validateSelectedMappings(
        $user,
        array $mappingIds,
        int $stageId,
        bool $forEmailSend = false,
        bool $forEmailPreview = false
    ) {
        $mappingIds = array_values(
            array_unique(array_map('intval', $mappingIds))
        );

        sort($mappingIds);

        $mappings = $this->mappingQuery(
            $user,
            $forEmailSend,
            $forEmailPreview
        )
            ->whereIn('id', $mappingIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($mappings->count() !== count($mappingIds)) {

            throw ValidationException::withMessages([
                'candidate_pipeline_mapping_ids' => 'One or more selected candidates are invalid or inaccessible.',
            ]);
        }

        $mappings->load([
            'candidate',
            'pipeline',
            'pipelineStage',
            'job.companyDetail.company.internalOwners',
            'job.companyDetail.company.hrContacts',

            'atsApplication.cvApproval.requester',
            'atsApplication.sourcedBy',
        ]);

        $first = $mappings->first();

        $company = $first->job?->companyDetail?->company;

        if (! $company) {

            throw ValidationException::withMessages([
                'company_id' => 'Company is not mapped with this job.',
            ]);
        }

        foreach ($mappings as $mapping) {

            if (
                (int) $mapping->job_id !== (int) $first->job_id
                || $mapping->job_source !== $first->job_source
                || (int) $mapping->external_job_id
                    !== (int) $first->external_job_id
                || (int) $mapping->pipeline_id
                    !== (int) $first->pipeline_id
            ) {

                throw ValidationException::withMessages([
                    'candidate_pipeline_mapping_ids' => 'All candidates must belong to the same job and pipeline.',
                ]);
            }

            $stage = $this->resolveApprovalStage($mapping);

            if (! $stage || (int) $stage->id !== $stageId) {

                throw ValidationException::withMessages([
                    'pipeline_stage_id' => "Candidate mapping {$mapping->id} is not eligible for this email approval stage.",
                ]);
            }

            if ($this->approvalExists($mapping, $stage)) {

                throw ValidationException::withMessages([
                    'candidate_pipeline_mapping_ids' => "Email approval already exists for candidate mapping {$mapping->id}.",
                ]);
            }
        }

        return $mappings;
    }

    protected function resolveSelectedRecipients(
        $company,
        $user,
        array $selectedRecipients
    ): array {

        $recipients = [];
        $usedEmails = [];

        foreach ($selectedRecipients as $selected) {

            $type = $selected['recipient_type'];
            $id = (int) $selected['recipient_id'];

            if ($type === 'internal_owner') {

                $owner = $company->internalOwners
                    ->firstWhere('id', $id);

                if (
                    ! $owner
                    || (int) $owner->organization_id
                        !== (int) $user->organization_id
                ) {

                    throw ValidationException::withMessages([
                        'recipients' => 'Invalid internal owner selected.',
                    ]);
                }

                $name = $owner->full_name;
                $email = trim((string) $owner->email);

            } else {

                $hr = $company->hrContacts
                    ->firstWhere('id', $id);

                if (! $hr || $hr->status !== 'active') {

                    throw ValidationException::withMessages([
                        'recipients' => 'Invalid external HR selected.',
                    ]);
                }

                $name = $hr->full_name;
                $email = trim((string) $hr->work_email);
            }

            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {

                throw ValidationException::withMessages([
                    'recipients' => 'Selected recipient has an invalid email.',
                ]);
            }

            $emailKey = strtolower($email);

            if (isset($usedEmails[$emailKey])) {

                throw ValidationException::withMessages([
                    'recipients' => 'Duplicate recipient email selected.',
                ]);
            }

            $usedEmails[$emailKey] = true;

            $recipients[] = [
                'recipient_type' => $type,
                'recipient_id' => $id,
                'name' => $name,
                'email' => $email,
            ];
        }

        return $recipients;
    }

    protected function resolveBulkResume(
        CandidatePipelineMapping $mapping
    ): string {

        if ($mapping->candidate_source === 'workassist_candidate') {
            return app(WorkassistEmailResumeService::class)
                ->prepare($mapping);
        }

        if ($mapping->candidate_source !== 'ats_candidate') {

            throw ValidationException::withMessages([
                'resume' => 'Resume source is not configured for this candidate.',
            ]);
        }

        $resume = CandidateResume::query()
            ->where('candidate_id', $mapping->candidate_id)
            ->latest('id')
            ->first();

        if (! $resume || ! $resume->file_path) {

            throw ValidationException::withMessages([
                'resume' => "Resume not found for candidate mapping {$mapping->id}.",
            ]);
        }

        $path = ltrim(
            (string) parse_url($resume->file_path, PHP_URL_PATH),
            '/'
        );

        while (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        $prefix = 'candidate-resumes/'
            .$mapping->pipeline->organization_id.'/'
            .$mapping->candidate_id.'/';

        if (
            ! str_starts_with($path, $prefix)
            || str_contains($path, '..')
            || str_contains($path, '\\')
            || ! Storage::disk('public')->exists($path)
        ) {

            throw ValidationException::withMessages([
                'resume' => 'Invalid or missing candidate resume file.',
            ]);
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('public');

        return $disk->url($path);
    }

    // Accept the existing mapping-id keyed object and the new list of
    // objects containing candidate_pipeline_mapping_id. Keep the tracker
    // service and its original manualValues[mapping_id] lookup unchanged.
    protected function normalizeBulkManualValues(Request $request): ?JsonResponse
    {
        $manualValues = $request->input('manual_values');

        if (! is_array($manualValues) || $manualValues === [] || ! array_is_list($manualValues)) {
            return null;
        }

        $validator = Validator::make(
            ['manual_values' => $manualValues],
            [
                'manual_values' => 'array|max:100',
                'manual_values.*' => 'required|array',
                'manual_values.*.candidate_pipeline_mapping_id' => 'required|integer|min:1|distinct',
            ]
        );

        if ($validator->fails()) {
            return $this->responseData(
                422,
                $validator->errors()->first(),
                $validator->errors()
            );
        }

        $selected = $request->input('candidate_pipeline_mapping_ids');
        $selectedIds = is_array($selected)
            ? array_map(fn ($id) => is_scalar($id) ? (string) $id : '', $selected)
            : [];

        $normalized = [];

        foreach ($manualValues as $index => $row) {
            $mappingId = (int) $row['candidate_pipeline_mapping_id'];

            if (! in_array((string) $mappingId, $selectedIds, true)) {
                $message = 'The manual values mapping ID must be included in candidate_pipeline_mapping_ids.';

                return $this->responseData(422, $message, [
                    "manual_values.{$index}.candidate_pipeline_mapping_id" => [$message],
                ]);
            }

            unset($row['candidate_pipeline_mapping_id']);
            $normalized[$mappingId] = $row;
        }

        // Existing wildcard validation checks the remaining manual field values.
        $request->merge(['manual_values' => $normalized]);

        return null;
    }

    /**
     * The existing preview route is read-only unless a POST explicitly
     * requests a tracker save. No approval batch or email is created here.
     */
    public function trackerPreview(Request $request)
    {
        if (! $request->boolean('save_tracker_values')) {
            return $this->buildTrackerPreviewResponse($request);
        }

        if (! $request->isMethod('POST')) {
            return $this->responseData(
                422,
                'Tracker values can only be saved using POST.'
            );
        }

        try {
            return DB::transaction(function () use ($request) {
                $response = $this->buildTrackerPreviewResponse($request, true);

                // Roll back every tracker edit if preview validation fails.
                if ($response->getStatusCode() >= 400) {
                    throw new HttpResponseException(
                        $response
                    );
                }

                return $response;
            }, 3);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (AuthorizationException $e) {
            return $this->responseData(403, $e->getMessage());
        }
    }

    protected function buildTrackerPreviewResponse(
        Request $request,
        bool $saveTrackerValues = false
    ) {
        $user = $request->user();

        // GET query strings cannot carry an empty array directly.
        // selected_fields= means Clear optional (full_name remains required).
        // Omitted selected_fields continues to use the normal defaults.
        if (
            $request->isMethod('GET')
            && $request->query->has('selected_fields')
            && in_array($request->query('selected_fields'), [null, ''], true)
        ) {
            $request->merge(['selected_fields' => []]);
        }

        if ($manualValuesError = $this->normalizeBulkManualValues($request)) {
            return $manualValuesError;
        }

        $validator = Validator::make($request->all(), [
            'candidate_pipeline_mapping_ids' => 'required|array|min:1|max:100',
            'candidate_pipeline_mapping_ids.*' => 'required|integer|min:1|distinct',
            'pipeline_stage_id' => 'required|integer|min:1',
            'recruiter_id' => 'nullable|integer|min:1',
            'selected_fields' => 'nullable|array',
            'selected_fields.*' => 'string|max:100',
            'manual_values' => 'nullable|array',
            'manual_values.*' => 'array',
            'manual_values.*.*' => 'nullable|string|max:5000',
            'validity_days' => 'nullable|integer|min:1|max:90',
            'email_subject' => 'nullable|string|max:255',
            'email_message' => 'nullable|string|max:20000',
            'approval_condition_note' => 'nullable|string|max:5000',
            'required_approval_count' => 'nullable|integer|min:1',
            'recipients' => 'nullable|array|max:50',
            'recipients.*.recipient_type' => 'required|in:internal_owner,external_hr',
            'recipients.*.recipient_id' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return $this->responseData(
                422,
                $validator->errors()->first(),
                $validator->errors()
            );
        }

        try {
            $tracker = app(BulkEmailApprovalTrackerService::class);
            $prefillService = app(
                BulkEmailPrefillService::class
            );

            $selectedFields = $tracker->normalizeSelectedFields(
                $request->input('selected_fields')
            );

            $trackerValues = [];
            if ($saveTrackerValues) {
                $saveData = Validator::make($request->all(), [
                    'save_tracker_values' => 'required|boolean|accepted',
                    'selected_fields' => 'required|array|min:1|max:32',
                    'tracker_values' => 'required|array|min:1|max:100',
                    'tracker_values.*' => 'required|array|min:1|max:32',
                ])->validate();
                $trackerValues = $saveData['tracker_values'];
            }

            $mappings = DB::transaction(function () use ($request, $user) {
                return $this->validateSelectedMappings(
                    $user,
                    $request->candidate_pipeline_mapping_ids,
                    (int) $request->pipeline_stage_id,
                    false,
                    true
                );
            }, 3);

            $first = $mappings->first();
            /*
|--------------------------------------------------------------------------
| Company Wise Default Tracker Selection
|--------------------------------------------------------------------------
*/

            $company = $first->job->companyDetail->company;

            $unsupportedCompanyManualFields = [];

            if ($request->input('selected_fields') === null) {

                $fieldMaster = collect($tracker->fieldMaster());

                // Company configured database tracker fields.
                $companyTrackerFields = collect(
                    $company->tracker_fields ?? []
                )
                    ->intersect(
                        $fieldMaster
                            ->where('source', 'database')
                            ->pluck('key')
                    )
                    ->values()
                    ->all();

                // Company configured manual tracker fields.
                $manualFieldMaster = $fieldMaster
                    ->where('source', 'manual');

                $companyManualFields = [];

                foreach ($company->manual_tracker_fields ?? [] as $manualField) {

                    $normalizedName = Str::slug(
                        $manualField,
                        '_'
                    );

                    $matchedField = $manualFieldMaster->first(
                        fn ($field) => $field['key'] === $normalizedName
                            || Str::slug(
                                $field['label'],
                                '_'
                            ) === $normalizedName
                    );

                    if ($matchedField) {

                        $companyManualFields[] = $matchedField['key'];

                    } else {

                        $unsupportedCompanyManualFields[] = $manualField;
                    }
                }

                $selectedFields = $tracker->normalizeSelectedFields(
                    array_values(
                        array_unique(
                            array_merge(
                                $companyTrackerFields,
                                $companyManualFields
                            )
                        )
                    )
                );
            }

            $canSendEmailApproval =
    AtsJobInternalRecruiterResponsibility::canSendEmailApproval(
        $user,
        (int) $first->job_id
    );

            $mappings->loadMissing([
                'candidate.professionalDetail',
                'candidate.skills',
            ]);

            $jobSnapshot = $tracker->buildJobSnapshot($first);
            $manualValues = $request->input('manual_values', []) ?? [];
            $prefillItems = $this->openPrefillItems($user, $mappings->pluck('id'), (int) $request->pipeline_stage_id);

            if ($saveTrackerValues) {
                $this->saveDirectEmailTrackerValues(
                    $user,
                    $mappings,
                    $selectedFields,
                    $trackerValues,
                    $manualValues,
                    $prefillItems,
                    $canSendEmailApproval
                );
            }

            $partialPreparation = config(
                'bulk_email_approval.partial_prefill_enabled',
                false
            )

    && $prefillItems->count() === $mappings->count()

    && $prefillItems->pluck('request_id')
        ->unique()
        ->count() === 1;

            $previewPrefill = $partialPreparation
                ? $prefillItems->first()->request
                : null;

            $lockedPreviewBatch = null;

            if ($previewPrefill) {

                $selectedFields =
                    $tracker->normalizeSelectedFields(
                        $previewPrefill->selected_fields
                    );

                $manualValues = [];

                if (
                    $previewPrefill->email_approval_batch_id

                    && $canSendEmailApproval

                    && $this->canSubmitPrefillRequest(
                        $user,
                        $previewPrefill
                    )
                ) {

                    $lockedPreviewBatch =
                        AtsEmailApprovalBatch::query()
                            ->where(
                                'organization_id',
                                $user->organization_id
                            )
                            ->with('recipients')
                            ->find(
                                $previewPrefill->email_approval_batch_id
                            );
                }
            }
            $manualValues = $this->mergePrefillValues($prefillItems, $manualValues, $selectedFields);
            $candidates = $mappings->map(function ($mapping) use (
                $selectedFields,
                $manualValues,
                $prefillItems,
                $user,
                $canSendEmailApproval
            ) {

                $item = $prefillItems->get($mapping->id);

                $row = $this->prefillCandidateRow(
                    $mapping,
                    $selectedFields,
                    $manualValues[$mapping->id] ?? [],
                    $item,
                    $user,
                    $canSendEmailApproval,
                    $item?->request?->selected_fields
                );

                return $row;

            })->values();

            $canSubmitPreparation = $canSendEmailApproval

    && (
        ! $lockedPreviewBatch

        || in_array(
            $lockedPreviewBatch->status,
            ['pending', 'in_progress', 'completed'],
            true
        )
    )

   && $prefillItems->unique('request_id')->every(function ($item) use ($user) {

       return $this->canSubmitPrefillRequest(
           $user,
           $item->request
       );
   });

            if (! $canSubmitPreparation) {
                $candidates = $candidates->map(function ($candidate) {
                    $candidate['can_submit'] = false;

                    return $candidate;
                });
            }

            $preparationSummary =
    $prefillService->getPreparationSummary(
        $candidates,
        $canSendEmailApproval,
        $partialPreparation
    );

            $preparationSummary['can_submit'] =
                $preparationSummary['can_submit']
                && $canSubmitPreparation;
            // START: TRACKER RECRUITER FILTER

            $recruiters = $candidates
                ->filter(fn ($candidate) => ! empty($candidate['recruiter']['id']))
                ->groupBy('recruiter.id')
                ->map(function ($items) {
                    $recruiter = $items->first()['recruiter'];

                    return [
                        'id' => (int) $recruiter['id'],
                        'name' => $recruiter['name'],
                        'candidates_count' => $items->count(),
                        'ready_candidates_count' => $items
                            ->where('is_ready', true)
                            ->count(),
                        'pending_candidates_count' => $items
                            ->where('is_ready', false)
                            ->count(),
                    ];
                })
                ->sortBy('name')
                ->values();

            $selectedRecruiterId = $request->filled('recruiter_id')
                ? (int) $request->input('recruiter_id')
                : null;

            $filteredCandidates = $candidates;

            if ($selectedRecruiterId !== null) {
                $filteredCandidates = $candidates
                    ->filter(function ($candidate) use ($selectedRecruiterId) {
                        return (int) ($candidate['recruiter']['id'] ?? 0)
                            === $selectedRecruiterId;
                    })
                    ->values();
            }

            // END: TRACKER RECRUITER FILTER

            $fields = collect($tracker->fieldMaster())
                ->groupBy('group')
                ->map(function ($items) {
                    return $items->map(function ($field) {
                        return [
                            'key' => $field['key'],
                            'label' => $field['label'],
                            'source' => $field['source'],
                        ];
                    })->values();
                });

            $company = $first->job->companyDetail->company;
            $requiredApprovalCount = (int) (
                $request->input('required_approval_count') ?? 1
            );
            $selectedRecipients = [];
            $selectedExternalRecipientCount = 0;

            if ($lockedPreviewBatch) {
                $requiredApprovalCount = (int) $lockedPreviewBatch->required_approval_count;

                $selectedRecipients = $lockedPreviewBatch->recipients
                    ->map(fn ($r) => [
                        'recipient_type' => $r->recipient_type,
                        'recipient_id' => (int) $r->recipient_id,
                        'name' => $r->name,
                        'email' => $r->email,
                    ])
                    ->all();

                $selectedExternalRecipientCount = collect($selectedRecipients)
                    ->where('recipient_type', 'external_hr')
                    ->count();
            } elseif (! empty($request->input('recipients'))) {
                $selectedRecipients = $this->resolveSelectedRecipients(
                    $company,
                    $user,
                    $request->input('recipients')
                );

                $selectedExternalRecipientCount = collect($selectedRecipients)
                    ->where('recipient_type', 'external_hr')
                    ->count();

                if (
                    $selectedExternalRecipientCount > 0
                    && $requiredApprovalCount > $selectedExternalRecipientCount
                ) {
                    throw ValidationException::withMessages([
                        'required_approval_count' => 'Required approval count cannot exceed selected External HR count.',
                    ]);
                }
            }

            $selectedRecipientKeys = collect($selectedRecipients)
                ->map(fn ($recipient) => $recipient['recipient_type'].':'.$recipient['recipient_id']
                )->all();

            $internalOwners = $company->internalOwners
                ->filter(function ($owner) use ($user) {
                    return (int) $owner->organization_id
                        === (int) $user->organization_id
                        && filter_var(
                            trim((string) $owner->email),
                            FILTER_VALIDATE_EMAIL
                        );
                })->map(function ($owner) use ($selectedRecipientKeys) {
                    return [
                        'id' => (int) $owner->id,
                        'recipient_type' => 'internal_owner',
                        'name' => $owner->full_name,
                        'email' => trim($owner->email),
                        'is_selected' => in_array(
                            'internal_owner:'.$owner->id,
                            $selectedRecipientKeys,
                            true
                        ),
                    ];
                })->unique('id')->sortBy('name')->values();

            $externalHr = $company->hrContacts
                ->filter(function ($hr) {
                    return $hr->status === 'active'
                        && filter_var(
                            trim((string) $hr->work_email),
                            FILTER_VALIDATE_EMAIL
                        );
                })->map(function ($hr) use ($selectedRecipientKeys) {
                    return [
                        'id' => (int) $hr->id,
                        'recipient_type' => 'external_hr',
                        'name' => $hr->full_name,
                        'email' => trim($hr->work_email),
                        'designation' => $hr->designation,
                        'is_selected' => in_array(
                            'external_hr:'.$hr->id,
                            $selectedRecipientKeys,
                            true
                        ),
                    ];
                })->unique('id')->sortBy('name')->values();

            $selectedRecipientCount = count($selectedRecipients);
            if ($lockedPreviewBatch) {

                $savedContacts = $lockedPreviewBatch->recipients
                    ->map(fn ($r) => [

                        'id' => (int) $r->recipient_id,

                        'recipient_type' => $r->recipient_type,

                        'name' => $r->name,

                        'email' => $r->email,

                        'is_selected' => true,
                    ]);

                $internalOwners = $savedContacts
                    ->where('recipient_type', 'internal_owner')
                    ->values();

                $externalHr = $savedContacts
                    ->where('recipient_type', 'external_hr')
                    ->values();
            }

            $emailConfig = [
                'validity_days' => (int) ($request->input('validity_days') ?? 7),
                'validity_options' => [1, 3, 7, 15, 30],
                'required_approval_count' => $requiredApprovalCount,
                'min_required_approval_count' => 1,
                'max_required_approval_count' => $selectedExternalRecipientCount,
                'email_subject' => $request->input('email_subject')
                    ?? 'CV approval request | '.$jobSnapshot['job_title'],
                'email_message' => $request->input('email_message')
                    ?? 'Please review the selected profiles for the '
                    .$jobSnapshot['job_title']
                    .' role and confirm your decision for each candidate.',
                'approval_condition_note' => $request->input('approval_condition_note'),
            ];
            if ($lockedPreviewBatch) {

                $emailConfig = array_replace($emailConfig, [

                    'validity_days' => (int) $lockedPreviewBatch->validity_days,

                    'email_subject' => $lockedPreviewBatch->email_subject,

                    'email_message' => $lockedPreviewBatch->email_message,

                    'approval_condition_note' => $lockedPreviewBatch->approval_condition_note,
                ]);
            }

            return $this->responseData(
                200,
                'Candidate tracker preview fetched successfully.',
                [
                    'job_details' => $jobSnapshot,
                    'pipeline_id' => (int) $first->pipeline_id,
                    'pipeline_stage_id' => (int) $request->pipeline_stage_id,
                    'can_send_email_approval' => $canSendEmailApproval,
                    'prefill_request_id' => $previewPrefill?->id,
                    'email_approval_batch_id' => $lockedPreviewBatch?->id,
                    'email_config_locked' => $lockedPreviewBatch !== null,
                    'preparation_summary' => $preparationSummary,
                    'total_candidates' => $candidates->count(),
                    'resume_available_count' => $candidates->where(
                        'resume_available',
                        true
                    )->count(),
                    'can_submit' => $canSubmitPreparation
  && (
      $partialPreparation

      ? $candidates->contains(
          fn ($candidate) => $candidate['can_submit']
      )

      : $candidates->every(
          fn ($candidate) => $candidate['can_submit']
      )
  )
    && $selectedExternalRecipientCount > 0
    && $requiredApprovalCount <= $selectedExternalRecipientCount
    && filled($emailConfig['email_subject'])
    && filled($emailConfig['email_message']),
                    'fields' => $fields,
                    'selected_fields' => $selectedFields,
                    'unsupported_company_manual_fields' => $previewPrefill
        ? []
        : $unsupportedCompanyManualFields,
                    'selected_recruiter_id' => $selectedRecruiterId,
                    'recruiters' => $recruiters,
                    'filtered_candidates_count' => $filteredCandidates->count(),
                    'candidates' => $filteredCandidates,
                    'recipients' => [
                        'internal_owners' => $internalOwners,
                        'external_hr' => $externalHr,
                        'total_recipients' => $internalOwners->count()
                            + $externalHr->count(),
                        'selected_recipients_count' => $selectedRecipientCount,
                    ],
                    'email_config' => $emailConfig,
                ]
            )->header('Cache-Control', 'private, no-store');

        } catch (ValidationException $e) {
            return $this->responseData(
                422,
                collect($e->errors())->flatten()->first(),
                $e->errors()
            );
        }
    }

    protected function openPrefillItems($user, $ids, int $stageId)
    {
        return AtsEmailPrefillRequestItem::query()->whereIn('candidate_pipeline_mapping_id', $ids)
            ->whereHas('request', fn ($q) => $q->where('organization_id', $user->organization_id)->where('pipeline_stage_id', $stageId)->where('status', 'open'))
            ->with('request')->orderBy('id')->get()->keyBy('candidate_pipeline_mapping_id');
    }

    protected function mergePrefillValues($items, array $values, array $fields): array
    {
        $service = app(BulkEmailPrefillService::class);
        foreach ($items as $id => $item) {
            $values[$id] = array_replace(array_intersect_key($item->manual_values ?? [], array_flip($fields)), $service->validateManualValues($values[$id] ?? [], $fields));
        }

        return $values;
    }

    protected function prefillCandidateRow(
        $mapping,
        array $fields,
        array $values,
        $item = null,
        ?User $actor = null,
        bool $canManagePrefill = false,
        ?array $openRequestFields = null
    ): array {

        $row = app(BulkEmailPrefillService::class)
            ->getCandidateReadiness(
                $mapping,
                $fields,
                $values,
                fn ($m) => $this->resolveBulkResume($m)
            );

        unset($row['resume_url']);

        $row['field_errors'] = (object) $row['field_errors'];

        $row['candidate_id'] = (int) $mapping->candidate_id;

        if ($mapping->candidate_source === 'workassist_candidate') {
            $row['candidate_id'] = null;
            $row['candidate_source'] = 'workassist_candidate';
            $row['external_candidate_id'] = (int) $mapping->external_candidate_id;
        }

        $row['recruiter'] =
            $this->resolveSourcingRecruiter($mapping);

        $row['prefill_request_id'] = $item?->request_id;

        $row['prefill_status'] = $item
            ? ($row['is_ready'] ? 'ready' : 'pending')
            : 'not_requested';

        $row['editable_system_fields'] = [];

        if (
            $actor !== null
            && $item !== null
            && $openRequestFields !== null
            && (
                $canManagePrefill
                || (
                    (int) $item->sourced_by === (int) $actor->id
                    && $item->requested_at !== null
                )
            )
            && app(CandidateJobTrackerService::class)
                ->canFillMissingEmailPrefillProfile(
                    $actor,
                    $mapping
                )
        ) {

            $row['editable_system_fields'] =
                collect($row['missing_fields'])
                    ->where('source', 'database')
                    ->pluck('key')
                    ->diff(['job_title'])
                    ->intersect($openRequestFields)
                    ->values()
                    ->all();
        }

        // Direct approval: only an authorized sender can fill missing WA fields.
        if (
            $mapping->candidate_source === 'workassist_candidate'
            && $item === null
            && $actor !== null
            && $canManagePrefill
            && app(CandidateJobTrackerService::class)
                ->canFillMissingEmailPrefillProfile($actor, $mapping)
        ) {
            $row['editable_system_fields'] = collect($row['missing_fields'])
                ->where('source', 'database')
                ->pluck('key')
                ->diff(['job_title'])
                ->intersect($fields)
                ->values()
                ->all();
        }

        return $row;
    }

    public function requestMissingData(Request $request)
    {
        if ($error = $this->normalizeBulkManualValues($request)) {
            return $error;
        }
        $data = $request->validate([
            'candidate_pipeline_mapping_ids' => 'required|array|min:1|max:100',
            'candidate_pipeline_mapping_ids.*' => 'required|integer|min:1|distinct',
            'pipeline_stage_id' => 'required|integer|min:1',
            'selected_fields' => 'required|array|min:1', 'selected_fields.*' => 'required|string|max:100|distinct',
            'manual_values' => 'nullable|array', 'manual_values.*' => 'array', 'manual_values.*.*' => 'nullable|string|max:5000',
        ]);
        $user = $request->user();
        try {
            $prefill = DB::transaction(function () use ($data, $user) {
                $mappings = $this->validateSelectedMappings($user, $data['candidate_pipeline_mapping_ids'], (int) $data['pipeline_stage_id'], true);
                $mappings->loadMissing(['candidate.professionalDetail', 'candidate.skills']);

                return app(BulkEmailPrefillService::class)->createRequest($user, $mappings, (int) $data['pipeline_stage_id'], $data['selected_fields'], $data['manual_values'] ?? [], fn ($m) => $this->resolveSourcingRecruiter($m), fn ($m) => $this->resolveBulkResume($m));
            }, 3);

            return $this->responseData(200, 'Preparation saved.', ['prefill_request_id' => $prefill->id, 'total_candidates' => $prefill->items->count(), 'requested_candidates_count' => $prefill->items->whereNotNull('requested_at')->count(), 'requested_recruiters_count' => $prefill->items->whereNotNull('requested_at')->pluck('sourced_by')->unique()->count(), 'email_sent' => false]);
        } catch (ValidationException $e) {
            return $this->responseData(422, collect($e->errors())->flatten()->first(), $e->errors());
        } catch (AuthorizationException $e) {
            return $this->responseData(403, $e->getMessage());
        }
    }

    protected function visiblePrefillQuery($user)
    {
        return AtsEmailPrefillRequest::query()->where('organization_id', $user->organization_id)
            ->where(function ($q) use ($user) {
                $q->whereHas('items', fn ($i) => $i->where('sourced_by', $user->id)->whereNotNull('requested_at'));
                $jobs = JobBasicDetail::query();
                AtsJobInternalRecruiterResponsibility::restrictEmailApprovalJobs($jobs, $user);
                $q->orWhereIn('job_id', $jobs->select('ats_job_basic_details.id'));
            });
    }

    protected function canSubmitPrefillRequest(
        $user,
        ?AtsEmailPrefillRequest $prefill
    ): bool {

        return $prefill !== null
            && (int) $prefill->organization_id
                === (int) $user->organization_id

            && $prefill->status === 'open'

            && AtsJobInternalRecruiterResponsibility::canSendEmailApproval(
                $user,
                (int) $prefill->job_id
            );
    }

    protected function canRemindPrefillRequest(
        $user,
        ?AtsEmailPrefillRequest $prefill
    ): bool {

        return $prefill !== null
            && (int) $prefill->organization_id
                === (int) $user->organization_id

            && $prefill->status === 'open'

            && (
                $user->hasRole('super-admin')
                || (int) $prefill->requested_by === (int) $user->id
            );
    }

    protected function prefillDetailsData($prefill, $user): array
    {
        $manager = AtsJobInternalRecruiterResponsibility::canSendEmailApproval(
            $user,
            (int) $prefill->job_id
        );

        $items = $prefill->items()
            ->when(! $manager, fn ($q) => $q
                ->where('sourced_by', $user->id)
                ->whereNotNull('requested_at'))
            ->with([
                'mapping.candidate.professionalDetail',
                'mapping.candidate.skills',
                'mapping.pipeline',
                'mapping.job.companyDetail.company',
                'mapping.atsApplication.cvApproval.requester',
                'mapping.atsApplication.sourcedBy',
            ])
            ->get();

        $rows = $items
            ->filter(fn ($i) => $i->mapping !== null)
            ->map(fn ($i) => $this->prefillCandidateRow(
                $i->mapping,
                $prefill->selected_fields,
                array_intersect_key(
                    $i->manual_values ?? [],
                    array_flip($prefill->selected_fields)
                ),
                $i,
                $user,
                $manager,
                $prefill->status === 'open'
                    ? $prefill->selected_fields
                    : null
            ))
            ->values();

        $deliveryService =
    app(BulkEmailApprovalDeliveryService::class);

        $partialBatch =
            $prefill->email_approval_batch_id

            && $deliveryService->isPartialBatch(
                (int) $prefill->email_approval_batch_id
            );

        $partialPreparation = $partialBatch

            || (
                $prefill->status === 'open'

                && config(
                    'bulk_email_approval.partial_prefill_enabled',
                    false
                )
            );

        $partialBatchStatus = $partialBatch

            ? AtsEmailApprovalBatch::query()
                ->whereKey($prefill->email_approval_batch_id)
                ->value('status')

            : null;

        if ($partialPreparation) {

            $submittedIds =
                app(BulkEmailPrefillService::class)
                    ->submittedMappingIds($prefill);

            $rows = $rows->map(function ($row) use (
                $submittedIds,
                $prefill
            ) {

                $submitted = in_array(
                    (int) $row['candidate_pipeline_mapping_id'],
                    $submittedIds,
                    true
                );

                $row['is_submitted'] = $submitted;

                $row['email_approval_batch_id'] = $submitted
                    ? (int) $prefill->email_approval_batch_id
                    : null;

                if ($submitted) {

                    $row['prefill_status'] = 'submitted';

                    $row['cv_status'] = 'Submitted';

                    $row['can_submit'] = false;

                    $row['editable_system_fields'] = [];
                }

                $row['can_edit'] =
                    $prefill->status === 'open'
                    && ! $submitted;

                return $row;
            });
        }

        $canSubmitPreparation = $manager

            && $this->canSubmitPrefillRequest(
                $user,
                $prefill
            )

            && (
                ! $partialBatch

                || (
                    config(
                        'bulk_email_approval.partial_prefill_enabled',
                        false
                    )

                    && in_array(
                        $partialBatchStatus,
                        ['pending', 'in_progress', 'completed'],
                        true
                    )
                )
            );

        if (! $canSubmitPreparation) {
            $rows = $rows->map(function ($row) {
                $row['can_submit'] = false;

                return $row;
            });
        }

        $summary = app(BulkEmailPrefillService::class)
            ->getPreparationSummary(
                $rows,
                $manager && $prefill->status === 'open',
                $partialPreparation
            );

        $summary['can_submit'] = $summary['can_submit']
            && $canSubmitPreparation;
        $summary['can_remind'] = $canSubmitPreparation
    && $this->canRemindPrefillRequest($user, $prefill)
    && $summary['pending_candidates_count'] > 0;

        $job = $items->first()?->mapping;

        return [
            'prefill_request_id' => $prefill->id,
            'email_approval_batch_id' => $prefill->email_approval_batch_id,
            'job_id' => $prefill->job_id,
            'job_details' => $job
                ? app(BulkEmailApprovalTrackerService::class)
                    ->buildJobSnapshot($job)
                : null,
            'pipeline_stage_id' => $prefill->pipeline_stage_id,
            'status' => $prefill->status,
            'selected_fields' => $prefill->selected_fields,
            'requested_at' => $prefill->requested_at,
            'can_edit' => $prefill->status === 'open',
            'summary' => $summary,
            'candidates' => $rows,
        ];
    }

    public function myEmailPrefill(Request $request)
    {
        $data = $request->validate(['per_page' => 'nullable|integer|min:1|max:100', 'page' => 'nullable|integer|min:1', 'company_id' => 'nullable|integer|min:1', 'job_id' => 'nullable|integer|min:1', 'status' => 'nullable|in:open,submitted']);
        $user = $request->user();
        $query = $this->visiblePrefillQuery($user);
        foreach (['company_id', 'job_id', 'status'] as $key) {
            if (! empty($data[$key])) {
                $query->where($key, $data[$key]);
            }
        }
        $page = $query->latest('id')->paginate($data['per_page'] ?? 10);
        $page->getCollection()->transform(function ($prefill) use ($user) {
            $row = $this->prefillDetailsData($prefill, $user);
            unset($row['candidates']);

            return $row;
        });

        return $this->responseData(200, 'Email prefill requests fetched.', $page);
    }

    public function emailPrefillDetails(Request $request, int $id)
    {
        $user = $request->user();

        $prefill = $this->visiblePrefillQuery($user)
            ->findOrFail($id);

        // Preserve existing prefill response and permissions.
        $data = $this->prefillDetailsData($prefill, $user);

        $items = collect();
        $recipients = collect();
        $deliveriesByItem = [];

        $batch = null;
        $isPartialBatch = false;

        if ($prefill->email_approval_batch_id) {

            $batch = AtsEmailApprovalBatch::query()
                ->where('organization_id', $user->organization_id)
                ->where('job_id', $prefill->job_id)
                ->where(
                    'pipeline_stage_id',
                    $prefill->pipeline_stage_id
                )
                ->find($prefill->email_approval_batch_id);
        }

        if ($batch) {

            $mappingIds = collect($data['candidates'])
                ->pluck('candidate_pipeline_mapping_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            // Load only candidates visible in this prefill response.
            $items = AtsEmailApprovalBatchItem::query()
                ->where('batch_id', $batch->id)
                ->whereIn(
                    'candidate_pipeline_mapping_id',
                    $mappingIds
                )
                ->with('responses')
                ->get()
                ->keyBy('candidate_pipeline_mapping_id');

            $recipients = $batch->recipients()
                ->orderBy('id')
                ->get([
                    'id',
                    'batch_id',
                    'recipient_type',
                    'recipient_id',
                    'name',
                    'email',
                    'email_status',
                    'email_sent_at',
                    'send_count',
                ]);

            // Candidate-wise delivery records for partial batches.
            $deliveries = AtsEmailApprovalBatchDelivery::query()
                ->where('batch_id', $batch->id)
                ->orderByDesc('id')
                ->get([
                    'id',
                    'batch_id',
                    'batch_recipient_id',
                    'delivery_type',
                    'batch_item_ids',
                    'email_status',
                    'email_sent_at',
                ]);

            $isPartialBatch = $deliveries->isNotEmpty();

            foreach ($deliveries as $delivery) {

                foreach ($delivery->batch_item_ids ?? [] as $itemId) {

                    $deliveriesByItem[(int) $itemId][] =
                        $delivery;
                }
            }
        }

        $canSendPreparation =
            (bool) ($data['summary']['can_submit'] ?? false)
            && (
                ! $prefill->email_approval_batch_id
                || (
                    $batch
                    && $isPartialBatch
                    && config(
                        'bulk_email_approval.partial_prefill_enabled',
                        false
                    )
                )
            );

        $data['candidates'] = collect($data['candidates'])
            ->map(function ($row) use (
                $batch,
                $items,
                $recipients,
                $deliveriesByItem,
                $isPartialBatch,
                $canSendPreparation
            ) {

                $mappingId = (int)
                    $row['candidate_pipeline_mapping_id'];

                $item = $items->get($mappingId);

                $isSubmitted = $item !== null
                    || (bool) ($row['is_submitted'] ?? false);

                $row['is_submitted'] = $isSubmitted;

                $row['can_send_email'] =
                    $canSendPreparation
                    && ! $isSubmitted
                    && (bool) ($row['can_submit'] ?? false);

                $row['email_sent'] = false;
                $row['email_status'] = 'not_sent';
                $row['email_sent_at'] = null;
                $row['email_approval_status'] = 'not_sent';
                $row['email_approval_details'] = null;

                if (! $item || ! $batch) {
                    return $row;
                }

                $row['email_approval_batch_id'] =
                    (int) $batch->id;

                $responses = $item->responses
                    ->keyBy('batch_recipient_id');

                $itemDeliveries = collect(
                    $deliveriesByItem[(int) $item->id] ?? []
                );

                $recipientDetails = $recipients
                    ->map(function ($recipient) use (
                        $responses,
                        $itemDeliveries,
                        $isPartialBatch
                    ) {

                        $external =
                            $recipient->recipient_type
                            === 'external_hr';

                        $response = $external
                            ? $responses->get($recipient->id)
                            : null;

                        if ($isPartialBatch) {

                            $attempts = $itemDeliveries
                                ->where(
                                    'delivery_type',
                                    $external
                                        ? 'external_approval'
                                        : 'read_only_copy'
                                );

                            if ($external) {

                                $attempts = $attempts->where(
                                    'batch_recipient_id',
                                    $recipient->id
                                );
                            }

                            $latest = $attempts->first();

                            $sent = $attempts
                                ->where('email_status', 'sent');

                            $lastSent = $sent
                                ->sortByDesc('email_sent_at')
                                ->first();

                            $emailStatus = $lastSent
                                ? 'sent'
                                : (
                                    $latest?->email_status
                                    ?? 'not_sent'
                                );

                            $emailSentAt =
                                $lastSent?->email_sent_at;

                            $sendCount = $sent->count();

                            $latestStatus =
                                $latest?->email_status
                                ?? 'not_sent';

                        } else {

                            // Preserve legacy full-batch email logic.
                            $sendCount = (int)
                                $recipient->send_count;

                            $emailStatus = $sendCount > 0
                                ? 'sent'
                                : $recipient->email_status;

                            $emailSentAt =
                                $recipient->email_sent_at;

                            $latestStatus =
                                $recipient->email_status;
                        }

                        return [
                            'batch_recipient_id' => (int) $recipient->id,

                            'recipient_type' => $recipient->recipient_type,

                            'recipient_id' => (int) $recipient->recipient_id,

                            'name' => $recipient->name,

                            'email' => $recipient->email,

                            'read_only' => ! $external,

                            'email_sent' => $sendCount > 0,

                            'email_status' => $emailStatus,

                            'latest_delivery_status' => $latestStatus,

                            'email_sent_at' => $emailSentAt,

                            'send_count' => $sendCount,

                            'response_status' => $response?->status,
                        ];
                    })
                    ->values();

                // Only personal external approval emails count here.
                $externalRecipients = $recipientDetails
                    ->where('recipient_type', 'external_hr');

                $sentRecipients = $externalRecipients
                    ->where('email_sent', true);

                $totalExternal = $externalRecipients->count();

                $totalSent = $sentRecipients->count();

                if (
                    $totalExternal > 0
                    && $totalSent === $totalExternal
                ) {

                    $row['email_status'] = 'sent';

                } elseif ($totalSent > 0) {

                    $row['email_status'] = 'partially_sent';

                } elseif (
                    $externalRecipients
                        ->where('email_status', 'pending')
                        ->isNotEmpty()
                ) {

                    $row['email_status'] = 'pending';

                } elseif (
                    $externalRecipients
                        ->where('email_status', 'failed')
                        ->isNotEmpty()
                ) {

                    $row['email_status'] = 'failed';
                }

                $row['email_sent'] = $totalSent > 0;

                $row['email_sent_at'] = $sentRecipients
                    ->max('email_sent_at');

                $row['email_approval_status'] =
                    match ($item->status) {
                        'completed' => 'approved',
                        'in_progress' => 'pending',
                        default => $item->status,
                    };

                $row['email_approval_details'] = [

                    'batch_id' => (int) $batch->id,

                    'batch_item_id' => (int) $item->id,

                    'batch_status' => $batch->status,

                    'item_status' => $item->status,

                    'email_subject' => $batch->email_subject,

                    'validity_days' => (int)
                        $batch->validity_days,

                    'required_approval_count' => (int)
                        $batch->required_approval_count,

                    'approved_count' => (int) $item->approved_count,

                    'rejected_count' => (int) $item->rejected_count,

                    'pending_count' => (int) $item->pending_count,

                    'submitted_at' => $item->created_at,

                    'completed_at' => $item->completed_at,

                    'recipients' => $recipientDetails,
                ];

                return $row;
            })
            ->values();

        return $this->responseData(
            200,
            'Email prefill details fetched.',
            $data
        );
    }

    public function remindEmailPrefill(Request $request, int $id)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'recruiter_id' => 'nullable|integer|min:1',
            'remind_all' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return $this->responseData(
                422,
                $validator->errors()->first(),
                $validator->errors()
            );
        }

        $recruiterId = $request->filled('recruiter_id')
            ? (int) $request->input('recruiter_id')
            : null;

        $remindAll = $request->boolean('remind_all');

        if ($remindAll === ($recruiterId !== null)) {
            return $this->responseData(
                422,
                'Select a recruiter or enable remind_all.'
            );
        }

        try {
            $result = DB::transaction(function () use (
                $user,
                $id,
                $recruiterId
            ) {
                $prefill = AtsEmailPrefillRequest::query()
                    ->where('organization_id', $user->organization_id)
                    ->lockForUpdate()
                    ->findOrFail($id);

                if ($prefill->status !== 'open') {
                    throw ValidationException::withMessages([
                        'prefill_request_id' => [
                            'Only open prefill requests can be reminded.',
                        ],
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Reminder Permission
                |--------------------------------------------------------------------------
                */

                if (
                    ! $this->canRemindPrefillRequest($user, $prefill)
                    || ! AtsJobInternalRecruiterResponsibility::canSendEmailApproval(
                        $user,
                        (int) $prefill->job_id
                    )
                ) {
                    throw new AuthorizationException(
                        'Only the prefill requester or super admin can send reminders.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Refresh Current Candidate Readiness
                |--------------------------------------------------------------------------
                */

                $details = $this->prefillDetailsData($prefill, $user);

                $pending = collect($details['candidates'])
                    ->filter(function ($candidate) use ($recruiterId) {
                        return ! ($candidate['is_submitted'] ?? false)
    && ! $candidate['is_ready']
                                && (
                                    $recruiterId === null
                                    || (int) ($candidate['recruiter']['id'] ?? 0)
                                        === $recruiterId
                                );
                    })
                    ->values();

                if ($pending->isEmpty()) {
                    throw ValidationException::withMessages([
                        'candidates' => [
                            'No pending candidates found for reminder.',
                        ],
                    ]);
                }

                $items = $prefill->items()
                    ->whereIn(
                        'candidate_pipeline_mapping_id',
                        $pending->pluck('candidate_pipeline_mapping_id')
                    )
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('candidate_pipeline_mapping_id');

                /*
                |--------------------------------------------------------------------------
                | Group Pending CVs By Actual Sourcing Recruiter
                |--------------------------------------------------------------------------
                */

                $pendingRecruiters = [];

                foreach ($pending as $candidate) {

                    $mappingId = (int)
                        $candidate['candidate_pipeline_mapping_id'];

                    $sourcedBy = (int)
                        ($candidate['recruiter']['id'] ?? 0);

                    $item = $items->get($mappingId);

                    if (
                        ! $item
                        || $sourcedBy <= 0
                        || (int) $item->sourced_by !== $sourcedBy
                    ) {
                        throw ValidationException::withMessages([
                            'candidates.'.$mappingId => [
                                'Valid assigned sourcing recruiter not found.',
                            ],
                        ]);
                    }

                    $pendingRecruiters[$sourcedBy][] = $mappingId;
                }

                /*
                |--------------------------------------------------------------------------
                | Validate Recruiters Within Organization
                |--------------------------------------------------------------------------
                */

                $validRecruitersCount = User::query()
                    ->where('organization_id', $user->organization_id)
                    ->whereIn('id', array_keys($pendingRecruiters))
                    ->count();

                if ($validRecruitersCount !== count($pendingRecruiters)) {
                    throw ValidationException::withMessages([
                        'recruiter_id' => [
                            'One or more sourcing recruiters are invalid.',
                        ],
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Send Consolidated Recruiter Notifications
                |--------------------------------------------------------------------------
                */

                $remindedRecruiters = [];

                $jobTitle = $details['job_details']['job_title']
                    ?? 'this job';

                foreach ($pendingRecruiters as $sourcingId => $mappingIds) {

                    $count = count($mappingIds);

                    // Allow access for candidates that have newly become pending.
                    // Existing requested_at values remain unchanged.

                    $prefill->items()
                        ->whereIn(
                            'candidate_pipeline_mapping_id',
                            $mappingIds
                        )
                        ->whereNull('requested_at')
                        ->update([
                            'requested_at' => now(),
                            'updated_by' => $user->id,
                        ]);

                    $notification = AtsNotificationService::send(
                        userId: (int) $sourcingId,

                        module: 'email_approval',

                        process: 'email_prefill',

                        type: 'missing_data_request',

                        title: 'Email Prefill Reminder',

                        message: 'Reminder: '.$count
                            .' candidate(s) require missing data for '
                            .$jobTitle.'.',

                        entityType: 'email_prefill_request',

                        entityId: (int) $prefill->id,

                        data: [
                            'prefill_request_id' => (int) $prefill->id,
                            'job_id' => (int) $prefill->job_id,
                            'pending_candidates_count' => $count,
                            'candidate_pipeline_mapping_ids' => $mappingIds,
                            'is_reminder' => true,
                        ],

                        redirectData: [
                            'module' => 'my_email_prefill',
                            'prefill_request_id' => (int) $prefill->id,
                        ],

                        organizationId: (int) $user->organization_id,

                        createdBy: (int) $user->id
                    );

                    if (! $notification) {
                        throw ValidationException::withMessages([
                            'notification' => [
                                'Unable to send reminder to sourcing recruiter.',
                            ],
                        ]);
                    }

                    $remindedRecruiters[] = [
                        'recruiter_id' => (int) $sourcingId,
                        'pending_candidates_count' => $count,
                    ];
                }

                return [
                    'prefill_request_id' => (int) $prefill->id,
                    'reminded_recruiters_count' => count($remindedRecruiters),
                    'pending_candidates_count' => $pending->count(),
                    'recruiters' => $remindedRecruiters,
                ];

            }, 3);

            return $this->responseData(
                200,
                'Reminder sent successfully.',
                $result
            );

        } catch (AuthorizationException $e) {

            return $this->responseData(
                403,
                $e->getMessage()
            );

        } catch (ValidationException $e) {

            return $this->responseData(
                422,
                collect($e->errors())->flatten()->first(),
                $e->errors()
            );

        } catch (ModelNotFoundException $e) {

            return $this->responseData(
                404,
                'Prefill request not found.'
            );
        }
    }

    public function saveEmailPrefill(
        Request $request,
        int $id,
        int $mappingId
    ) {
        $data = $request->validate([
            'manual_values' => 'required_without:tracker_values|array',
            'manual_values.*' => 'nullable|string|max:5000',
            'tracker_values' => 'required_without:manual_values|array|max:32',
        ]);

        $user = $request->user();

        try {

            DB::transaction(function () use (
                $user,
                $id,
                $mappingId,
                $data
            ) {

                $prefill = $this->visiblePrefillQuery($user)
                    ->where('status', 'open')
                    ->findOrFail($id);

                $this->validateSelectedMappings(
                    $user,
                    [$mappingId],
                    (int) $prefill->pipeline_stage_id,
                    false,
                    true
                );

                app(BulkEmailPrefillService::class)
                    ->updateManualValues(
                        $user,
                        $id,
                        $mappingId,
                        $data['manual_values'] ?? [],
                        $data['tracker_values'] ?? []
                    );

            }, 3);

            return $this->emailPrefillDetails(
                $request,
                $id
            );

        } catch (ValidationException $e) {

            return $this->responseData(
                422,
                collect($e->errors())->flatten()->first(),
                $e->errors()
            );

        } catch (AuthorizationException $e) {

            return $this->responseData(
                403,
                $e->getMessage()
            );
        }
    }

    protected function viewBatchItemResume(
        Request $request,
        int $batchId,
        int $batchItemId
    ) {
        $user = $request->user();
        $creatorIds = $this->batchListingCreatorIds($user);

        $items = AtsEmailApprovalBatchItem::query()
            ->where('batch_id', $batchId)
            ->where('candidate_source', 'workassist_candidate')
            ->whereIn('batch_id', $this->batchListingQuery(
                $user, $creatorIds, true
            )->select('id'));

        $this->scopeBatchListingItems($items, $user, $creatorIds, true);

        $item = $items->with('batch')->findOrFail($batchItemId);

        try {
            return app(WorkassistEmailResumeService::class)
                ->responseForItem($item, (int) $item->batch->organization_id);
        } catch (ValidationException $e) {
            abort(404, 'Candidate resume not found.');
        }
    }

    /**
     * Direct-email edits use the same preview endpoint and are authorized
     * against the validated pipeline mappings. Open prefill requests must
     * continue to use their existing item-save endpoint.
     */
    protected function saveDirectEmailTrackerValues(
        User $user,
        $mappings,
        array $selectedFields,
        array $trackerValues,
        array $manualValues,
        $prefillItems,
        bool $canSendEmailApproval
    ): void {
        if (! $canSendEmailApproval) {
            throw new AuthorizationException(
                'You are not authorized to send email approval for this job.'
            );
        }

        $mappingById = $mappings->keyBy('id');
        $service = app(CandidateJobTrackerService::class);
        $prefillService = app(BulkEmailPrefillService::class);

        foreach ($trackerValues as $mappingId => $values) {
            $id = (int) $mappingId;

            if ($id < 1 || (string) $id !== (string) $mappingId
                || ! $mappingById->has($id)) {
                throw ValidationException::withMessages([
                    'tracker_values' => 'Tracker values must be keyed by a selected candidate pipeline mapping ID.',
                ]);
            }

            $mapping = $mappingById->get($id);

            if ($prefillItems->has($id)) {
                throw ValidationException::withMessages([
                    'prefill_request_id' => 'Please update the existing prefill request.',
                ]);
            }

            // Source is taken from the validated DB mapping, not the request.
            // Existing ATS direct-preview/profile editing rules stay unchanged.
            if ($mapping->candidate_source !== 'workassist_candidate') {
                throw ValidationException::withMessages([
                    'tracker_values.'.$id => 'Use the existing ATS candidate profile editor for this candidate.',
                ]);
            }

            $prefillService->validateManualValues(
                $manualValues[$id] ?? [],
                $selectedFields
            );

            // The service only persists permitted missing fields in the ATS
            // job tracker, never a Workassist candidate profile.
            $service->saveWorkassistEmailTracker(
                $user, $mapping, $selectedFields, $values
            );
        }
    }

    public function store(Request $request)
    {
        $user = $request->user();

        // START: PREFILL REQUEST PAYLOAD
        $prefillValidator = Validator::make($request->all(), [
            'prefill_request_id' => 'nullable|integer|min:1',
        ]);

        if ($prefillValidator->fails()) {
            return $this->responseData(
                422,
                $prefillValidator->errors()->first(),
                $prefillValidator->errors()
            );
        }

        if ($request->filled('prefill_request_id')) {

            $prefill = AtsEmailPrefillRequest::query()
                ->where('organization_id', $user->organization_id)
                ->where('status', 'open')
                ->find($request->input('prefill_request_id'));

            if (! $prefill) {
                return $this->responseData(
                    422,
                    'Invalid or already submitted prefill request.'
                );
            }

            if (! AtsJobInternalRecruiterResponsibility::canSendEmailApproval(
                $user,
                (int) $prefill->job_id
            )) {
                return $this->responseData(
                    403,
                    'You are not authorized to send email approval for this job.'
                );
            }
            if (! $this->canSubmitPrefillRequest($user, $prefill)) {
                return $this->responseData(
                    403,
                    'Only the super admin, job creator or email approval tagged recruiter can send email approval for this preparation.'
                );
            }

            $partialEnabled = config(
                'bulk_email_approval.partial_prefill_enabled',
                false
            );

            if (
                $prefill->email_approval_batch_id
                && ! $partialEnabled
            ) {

                return $this->responseData(
                    422,
                    'Partial prefill submission is temporarily disabled.'
                );
            }

            $mappingIds = $prefill->items()
                ->pluck('candidate_pipeline_mapping_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            if ($partialEnabled) {

                $mappingIds = array_values(
                    array_diff(
                        $mappingIds,

                        app(BulkEmailPrefillService::class)
                            ->submittedMappingIds($prefill)
                    )
                );
            }

            $request->merge([

                'candidate_pipeline_mapping_ids' => $partialEnabled
                    && $request->has('candidate_pipeline_mapping_ids')

                    ? $request->input('candidate_pipeline_mapping_ids')
                    : $mappingIds,

                'pipeline_stage_id' => (int) $prefill->pipeline_stage_id,

                'selected_fields' => $prefill->selected_fields,

                'manual_values' => [],
            ]);

            if (
                $partialEnabled
                && $prefill->email_approval_batch_id
            ) {

                $existingBatch = AtsEmailApprovalBatch::query()
                    ->where(
                        'organization_id',
                        $user->organization_id
                    )
                    ->with('recipients')
                    ->find($prefill->email_approval_batch_id);

                if (! $existingBatch) {

                    return $this->responseData(
                        422,
                        'Saved approval batch is no longer available.'
                    );
                }

                $request->merge([

                    'required_approval_count' => $existingBatch->required_approval_count,

                    'validity_days' => $existingBatch->validity_days,

                    'approval_condition_note' => $existingBatch->approval_condition_note,

                    'email_subject' => $existingBatch->email_subject,

                    'email_message' => $existingBatch->email_message,

                    'recipients' => $existingBatch->recipients
                        ->map(fn ($r) => [

                            'recipient_type' => $r->recipient_type,

                            'recipient_id' => (int) $r->recipient_id,

                        ])
                        ->values()
                        ->all(),
                ]);
            }
        }
        // END: PREFILL REQUEST PAYLOAD

        if ($manualValuesError = $this->normalizeBulkManualValues($request)) {
            return $manualValuesError;
        }

        $validator = Validator::make($request->all(), [

            'candidate_pipeline_mapping_ids' => 'required|array|min:1|max:100',

            'candidate_pipeline_mapping_ids.*' => 'required|integer|min:1|distinct',

            'pipeline_stage_id' => 'required|integer|min:1',

            'required_approval_count' => 'required|integer|min:1',

            'validity_days' => 'nullable|integer|min:1|max:90',

            'approval_condition_note' => 'nullable|string|max:5000',

            'email_subject' => 'required|string|max:255',

            'email_message' => 'required|string|max:20000',

            'selected_fields' => 'nullable|array',

            'selected_fields.*' => 'string|max:100',
            'manual_values' => 'nullable|array',

            'manual_values.*' => 'array',

            'manual_values.*.*' => 'nullable|string|max:5000',

            'recipients' => 'required|array|min:1|max:50',

            'recipients.*.recipient_type' => 'required|in:internal_owner,external_hr',

            'recipients.*.recipient_id' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {

            return $this->responseData(
                422,
                $validator->errors()->first(),
                $validator->errors()
            );
        }

        try {

            $batch = DB::transaction(function () use ($request, $user) {

                $mappings = $this->validateSelectedMappings(
                    $user,
                    $request->candidate_pipeline_mapping_ids,
                    (int) $request->pipeline_stage_id,
                    true
                );

                $first = $mappings->first();

                if (! AtsJobInternalRecruiterResponsibility::canSendEmailApproval(
                    $user,
                    (int) $first->job_id
                )) {
                    throw new AuthorizationException(
                        'You are not authorized to send email approval for this job.'
                    );
                }

                $company = $first->job->companyDetail->company;
                // START: BULK CANDIDATE TRACKER

                $tracker = app(
                    BulkEmailApprovalTrackerService::class
                );

                $selectedFields =
                    $tracker->normalizeSelectedFields(
                        $request->input('selected_fields')
                    );

                $jobSnapshot = $tracker->buildJobSnapshot(
                    $first
                );

                $manualValues = $request->input(
                    'manual_values',
                    []
                ) ?? [];

                $mappings->loadMissing([
                    'candidate.professionalDetail',
                    'candidate.skills',
                ]);

                $prefillItems = $this->openPrefillItems($user, $mappings->pluck('id'), (int) $request->pipeline_stage_id);
                $prefillIds = $prefillItems->pluck('request_id')->unique()->values();
                $partial = config(
                    'bulk_email_approval.partial_prefill_enabled',
                    false
                ) && $request->filled('prefill_request_id');

                $partialPrefill = null;

                $existingBatch = null;
                // START: VALIDATE SELECTED PREFILL REQUEST
                if ($request->filled('prefill_request_id')) {

                    $requestedPrefillId = (int) $request->input('prefill_request_id');

                    if (
                        $prefillIds->count() !== 1
                        || (int) $prefillIds->first() !== $requestedPrefillId
                    ) {
                        throw ValidationException::withMessages([
                            'prefill_request_id' => 'The selected prefill request is no longer available.',
                        ]);
                    }
                }
                // END: VALIDATE SELECTED PREFILL REQUEST
                foreach ($prefillIds as $prefillId) {
                    $preparation = AtsEmailPrefillRequest::query()->where('organization_id', $user->organization_id)->where('status', 'open')->lockForUpdate()->findOrFail($prefillId);
                    if (! $this->canSubmitPrefillRequest($user, $preparation)) {
                        throw new AuthorizationException(
                            'Only the prefill requester or super admin can send email approval for this preparation.'
                        );
                    }
                    $savedIds = $preparation->items()
                        ->pluck('candidate_pipeline_mapping_id')
                        ->map(fn ($id) => (int) $id)
                        ->sort()
                        ->values()
                        ->all();

                    $chosenIds = $mappings->pluck('id')
                        ->map(fn ($id) => (int) $id)
                        ->sort()
                        ->values()
                        ->all();

                    if (
                        collect($preparation->selected_fields)
                            ->sort()->values()->all()

                        !== collect($selectedFields)
                            ->sort()->values()->all()
                    ) {
                        throw ValidationException::withMessages([
                            'prefill_request_id' => 'Use the complete saved preparation and its selected fields.',
                        ]);
                    }

                    if (! $partial) {

                        if (
                            $preparation->email_approval_batch_id
                            || $savedIds !== $chosenIds
                        ) {

                            throw ValidationException::withMessages([
                                'prefill_request_id' => 'Use the complete saved preparation and its selected fields.',
                            ]);
                        }

                    } else {

                        if (
                            array_diff($chosenIds, $savedIds)
                            || $prefillItems->count() !== count($chosenIds)
                        ) {
                            throw ValidationException::withMessages([
                                'candidate_pipeline_mapping_ids' => 'Select candidates from this preparation only.',
                            ]);
                        }

                        $partialPrefill = $preparation;

                        if ($preparation->email_approval_batch_id) {

                            $existingBatch = AtsEmailApprovalBatch::query()
                                ->where(
                                    'organization_id',
                                    $user->organization_id
                                )
                                ->lockForUpdate()
                                ->findOrFail(
                                    $preparation->email_approval_batch_id
                                );

                            if (
                                ! app(BulkEmailApprovalDeliveryService::class)
                                    ->isPartialBatch((int) $existingBatch->id)

                                || ! in_array(
                                    $existingBatch->status,
                                    ['pending', 'in_progress', 'completed'],
                                    true
                                )

                                || (int) $existingBatch->job_id
                                    !== (int) $first->job_id

                                || (int) $existingBatch->company_id
                                    !== (int) $company->id

                                || (int) $existingBatch->pipeline_id
                                    !== (int) $first->pipeline_id

                                || (int) $existingBatch->pipeline_stage_id
                                    !== (int) $preparation->pipeline_stage_id
                            ) {

                                throw ValidationException::withMessages([
                                    'prefill_request_id' => 'Saved approval batch cannot be extended.',
                                ]);
                            }

                            if (
                                array_intersect(
                                    $chosenIds,
                                    app(BulkEmailPrefillService::class)
                                        ->submittedMappingIds($preparation)
                                )
                            ) {
                                throw ValidationException::withMessages([
                                    'candidate_pipeline_mapping_ids' => 'One or more selected candidates have already been submitted.',
                                ]);
                            }
                        }

                        $prefillItems = $preparation->items()
                            ->whereIn(
                                'candidate_pipeline_mapping_id',
                                $chosenIds
                            )
                            ->lockForUpdate()
                            ->get()
                            ->keyBy('candidate_pipeline_mapping_id');
                    }
                }
                $manualValues = $this->mergePrefillValues($prefillItems, $manualValues, $selectedFields);

                // END: BULK CANDIDATE TRACKER

                $recipients = $existingBatch

    ? $existingBatch->recipients()
        ->get()
        ->map(fn ($recipient) => [
            'recipient_type' => $recipient->recipient_type,
            'recipient_id' => $recipient->recipient_id,
            'name' => $recipient->name,
            'email' => $recipient->email,
        ])
        ->all()

    : $this->resolveSelectedRecipients(
        $company,
        $user,
        $request->recipients
    );

                if ($existingBatch) {

                    $currentRecipients =
                        $this->resolveSelectedRecipients(
                            $company,
                            $user,
                            array_map(fn ($r) => [
                                'recipient_type' => $r['recipient_type'],
                                'recipient_id' => $r['recipient_id'],
                            ], $recipients)
                        );

                    foreach ($currentRecipients as $index => $current) {

                        if (
                            strcasecmp(
                                $current['email'],
                                $recipients[$index]['email']
                            ) !== 0
                        ) {

                            throw ValidationException::withMessages([
                                'recipients' => 'A saved approval recipient email has changed. The existing batch cannot be extended safely.',
                            ]);
                        }
                    }
                }

                $requiredCount = (int) (
                    $existingBatch
                        ? $existingBatch->required_approval_count
                        : $request->required_approval_count
                );

                $externalRecipientCount = collect($recipients)
                    ->where('recipient_type', 'external_hr')
                    ->count();

                if ($externalRecipientCount === 0) {
                    throw ValidationException::withMessages([
                        'recipients' => 'Please select at least one External HR.',
                    ]);
                }

                if ($requiredCount > $externalRecipientCount) {
                    throw ValidationException::withMessages([
                        'required_approval_count' => 'Required approval count cannot exceed selected External HR count.',
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Final Candidate Validation Before Any Database Write
                |--------------------------------------------------------------------------
                */
                $validationErrors = [];
                $validatedResumeUrls = [];
                $validatedWorkassistSnapshots = [];

                foreach ($mappings as $mapping) {

                    $mappingId = (int) $mapping->id;

                    $candidateName = $mapping->candidate?->full_name
                        ?? "Candidate mapping {$mappingId}";

                    $review = $tracker->buildCandidateReview(
                        $mapping,
                        $selectedFields,
                        $manualValues[$mappingId] ?? []
                    );

                    if ($mapping->candidate_source === 'workassist_candidate') {
                        $candidateName = $review['tracker']['full_name'] ?? $candidateName;
                        // Preserve the original always-present job title in final snapshot.
                        $validatedWorkassistSnapshots[$mappingId] = array_merge(
                            ['job_title' => $mapping->job?->job_title],
                            $review['tracker']
                        );
                    }

                    foreach ($review['field_errors'] as $key => $message) {
                        $validationErrors["candidates.{$mappingId}.{$key}"] =
                            $candidateName.': '.$message;
                    }

                    try {
                        $validatedResumeUrls[$mappingId] =
                            $this->resolveBulkResume($mapping);
                    } catch (ValidationException $e) {
                        $validationErrors["candidates.{$mappingId}.resume"] =
                            $candidateName.': '.collect($e->errors())
                                ->flatten()
                                ->first();
                    }
                }

                if (! empty($validationErrors)) {
                    throw ValidationException::withMessages($validationErrors);
                }

                $batch = $existingBatch ?? AtsEmailApprovalBatch::create([

                    'organization_id' => $user->organization_id,
                    'company_id' => $company->id,
                    'job_id' => $first->job_id,
                    'job_source' => $first->job_source,
                    'external_job_id' => $first->external_job_id,
                    'pipeline_id' => $first->pipeline_id,
                    'pipeline_stage_id' => $request->pipeline_stage_id,

                    'required_approval_count' => $requiredCount,
                    'validity_days' => (int) ($request->input('validity_days') ?? 7),

                    'approval_condition_note' => $request->approval_condition_note,

                    'email_subject' => $request->email_subject,
                    'email_message' => $request->email_message,

                    'selected_fields' => $selectedFields,

                    'job_snapshot' => $jobSnapshot,

                    'status' => 'pending',
                    'created_by' => $user->id,
                ]);

                $batchRecipients = $existingBatch
    ? $existingBatch->recipients()->get()
    : collect();

                foreach (
                    $existingBatch ? [] : $recipients as $recipient
                ) {

                    $batchRecipients->push(
                        AtsEmailApprovalBatchRecipient::create([
                            'batch_id' => $batch->id,
                            'recipient_type' => $recipient['recipient_type'],
                            'recipient_id' => $recipient['recipient_id'],
                            'name' => $recipient['name'],
                            'email' => $recipient['email'],
                            'email_status' => 'pending',
                            'send_count' => 0,
                        ])
                    );
                }

                $approvalRecipients = $batchRecipients
                    ->where('recipient_type', 'external_hr')
                    ->values();
                $newItemIds = [];
                foreach ($mappings as $mapping) {

                    $resumeUrl = $validatedResumeUrls[(int) $mapping->id];

                    $item = AtsEmailApprovalBatchItem::create([

                        'batch_id' => $batch->id,

                        'candidate_pipeline_mapping_id' => $mapping->id,

                        'candidate_id' => $mapping->candidate_id,

                        'candidate_source' => $mapping->candidate_source,

                        'external_candidate_id' => $mapping->external_candidate_id,

                        'sourced_by' => $this->resolveSourcingRecruiter($mapping)['id'],

                        'resume_url' => $resumeUrl,

                        'tracker_snapshot' => $validatedWorkassistSnapshots[(int) $mapping->id]
                            ?? $tracker->buildCandidateSnapshot(
                                $mapping,
                                $selectedFields,
                                $manualValues[$mapping->id] ?? []
                            ),

                        'approved_count' => 0,
                        'rejected_count' => 0,
                        'pending_count' => $approvalRecipients->count(),

                        'status' => 'pending',
                    ]);
                    $newItemIds[] = (int) $item->id;
                    foreach ($approvalRecipients as $recipient) {

                        AtsEmailApprovalBatchResponse::create([
                            'batch_item_id' => $item->id,
                            'batch_recipient_id' => $recipient->id,
                            'status' => 'pending',
                        ]);
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Move Candidate To Email Approval Stage
                    |--------------------------------------------------------------------------
                    */

                    $this->moveCandidateToEmailApprovalStage(
                        $mapping,
                        $batch,
                        $item,
                        $user
                    );
                }
                if ($partial && $partialPrefill) {

                    $deliveryService =
                        app(BulkEmailApprovalDeliveryService::class);

                    if ($existingBatch) {

                        $batch->update([
                            'status' => 'in_progress',
                            'completed_at' => null,
                        ]);
                    }

                    $remaining = array_diff(

                        $partialPrefill->items()
                            ->pluck('candidate_pipeline_mapping_id')
                            ->map(fn ($id) => (int) $id)
                            ->all(),

                        $batch->items()
                            ->pluck('candidate_pipeline_mapping_id')
                            ->map(fn ($id) => (int) $id)
                            ->all()
                    );

                    $partialPrefill->update([
                        'email_approval_batch_id' => $batch->id,

                        'status' => empty($remaining)
                            ? 'submitted'
                            : 'open',

                        'submitted_by' => empty($remaining)
                            ? $user->id
                            : null,

                        'submitted_at' => empty($remaining)
                            ? now()
                            : null,
                    ]);

                    if (
                        $batchRecipients->contains(
                            fn ($r) => $r->recipient_type === 'internal_owner'
                        )
                    ) {

                        $deliveryService->queue(
                            $batch,
                            null,
                            $newItemIds,
                            (int) $user->id
                        );
                    }

                    foreach ($approvalRecipients as $recipient) {

                        $deliveryService->queue(
                            $batch,
                            $recipient,
                            $newItemIds,
                            (int) $user->id
                        );
                    }

                    return $batch->fresh([
                        'items',
                        'recipients',
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Common Read-Only Email: External TO / Internal CC
                |--------------------------------------------------------------------------
                */

                if (
                    $batchRecipients->contains(
                        fn ($recipient) => $recipient->recipient_type === 'internal_owner'
                    )
                ) {
                    SendBulkEmailApprovalJob::dispatch(
                        (int) $batch->id,
                        0,
                        false,
                        true
                    )->afterCommit();
                }

                /*
                |--------------------------------------------------------------------------
                | Personal Approval Emails - External HR Only
                |--------------------------------------------------------------------------
                */

                foreach ($approvalRecipients as $recipient) {

                    SendBulkEmailApprovalJob::dispatch(
                        (int) $batch->id,
                        (int) $recipient->id
                    )->afterCommit();
                }

                AtsEmailPrefillRequest::query()->whereIn('id', $prefillIds)->update([
                    'status' => 'submitted', 'email_approval_batch_id' => $batch->id,
                    'submitted_by' => $user->id, 'submitted_at' => now(),
                ]);

                return $batch->fresh([
                    'items',
                    'recipients',
                ]);

            }, 3);

            return $this->responseData(
                201,
                'Bulk email approval batch created successfully.',
                $batch
            );

        } catch (AuthorizationException $e) {

            return $this->responseData(403, $e->getMessage());

        } catch (ValidationException $e) {

            return $this->responseData(
                422,
                collect($e->errors())->flatten()->first(),
                $e->errors()
            );
        }
    }

    protected function moveCandidateToEmailApprovalStage(
        CandidatePipelineMapping $mapping,
        AtsEmailApprovalBatch $batch,
        AtsEmailApprovalBatchItem $item,
        $user
    ): CandidatePipelineMapping {

        $stage = $this->resolveApprovalStage($mapping);

        if (
            ! $stage
            || (int) $stage->id !== (int) $batch->pipeline_stage_id
        ) {
            throw ValidationException::withMessages([
                'pipeline_stage_id' => 'Candidate is not eligible for this email approval stage.',
            ]);
        }

        if (
            (int) $mapping->pipeline_stage_id
            === (int) $stage->id
        ) {
            return $mapping;
        }

        $fromStageId = (int) $mapping->pipeline_stage_id;

        $fromStageName = $mapping->pipelineStage?->name;

        $mapping->update([
            'pipeline_stage_id' => $stage->id,
            'stage' => $stage->slug ?: $stage->name,
        ]);

        $mapping->refresh();

        app(CandidateApplicationService::class)->sync($mapping);

        $activityData = [

            'candidate_pipeline_mapping_id' => (int) $mapping->id,

            'candidate_id' => $mapping->candidate_id,

            'external_candidate_id' => $mapping->external_candidate_id,

            'candidate_source' => $mapping->candidate_source,

            'job_id' => $mapping->job_id,

            'external_job_id' => $mapping->external_job_id,

            'job_source' => $mapping->job_source,

            'pipeline_id' => (int) $mapping->pipeline_id,

            'from_stage_id' => $fromStageId,

            'from_stage_name' => $fromStageName,

            'to_stage_id' => (int) $stage->id,

            'to_stage_name' => $stage->name,

            'batch_id' => (int) $batch->id,

            'batch_item_id' => (int) $item->id,

            'automatic_movement' => true,

            'source_module' => 'bulk_email_approval',
        ];

        CandidateActivityLogger::log(
            $mapping,
            'stage_moved',
            'Moved to '.$stage->name,
            'Candidate moved to bulk email approval stage.',
            [
                'actor_id' => $user->id,

                'pipeline_stage_id' => $stage->id,

                'from_stage_id' => $fromStageId,

                'to_stage_id' => $stage->id,

                'subject_type' => 'bulk_email_approval',

                'subject_id' => $item->id,

                'metadata' => $activityData,
            ]
        );

        AuditLogService::log(
            module: 'candidate_pipeline_mappings',
            entityType: 'candidate_pipeline_mapping',
            entityId: (int) $mapping->id,
            action: 'stage_moved',
            actor: $user,
            data: $activityData,
            organizationId: (int) $batch->organization_id
        );

        return $mapping->refresh();
    }

    public function skip(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [

            'candidate_pipeline_mapping_ids' => 'required|array|min:1|max:100',

            'candidate_pipeline_mapping_ids.*' => 'required|integer|min:1|distinct',

            'pipeline_stage_id' => 'required|integer|min:1',

            'remarks' => 'nullable|string|max:5000',
        ]);

        if ($validator->fails()) {

            return $this->responseData(
                422,
                $validator->errors()->first(),
                $validator->errors()
            );
        }

        try {

            $batch = DB::transaction(function () use (
                $request,
                $user
            ) {

                $mappings = $this->validateSelectedMappings(
                    $user,
                    $request->candidate_pipeline_mapping_ids,
                    (int) $request->pipeline_stage_id
                );

                $first = $mappings->first();
                $openPrefill = $this->openPrefillItems(
                    $user,
                    $mappings->pluck('id'),
                    (int) $request->pipeline_stage_id
                );

                foreach (
                    $openPrefill->pluck('request_id')->unique()->sort() as $prefillId
                ) {

                    $preparation = AtsEmailPrefillRequest::query()
                        ->where('organization_id', $user->organization_id)
                        ->where('status', 'open')
                        ->lockForUpdate()
                        ->find($prefillId);

                    if (
                        $preparation?->email_approval_batch_id

                        && app(BulkEmailApprovalDeliveryService::class)
                            ->isPartialBatch(
                                (int) $preparation->email_approval_batch_id
                            )
                    ) {
                        throw ValidationException::withMessages([
                            'prefill_request_id' => 'This preparation is partially submitted. Send remaining candidates using the existing preparation.',
                        ]);
                    }
                }

                $stage = PipelineStage::query()
                    ->where('pipeline_id', $first->pipeline_id)
                    ->where('status', 'active')
                    ->find($request->pipeline_stage_id);

                if (! $stage || ! $this->isEmailApprovalStage($stage)) {

                    throw ValidationException::withMessages([
                        'pipeline_stage_id' => 'Invalid email approval stage.',
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Required Stage Cannot Be Skipped
                |--------------------------------------------------------------------------
                */

                if ((bool) $stage->is_required) {

                    throw ValidationException::withMessages([
                        'pipeline_stage_id' => 'Required email approval stage cannot be skipped.',
                    ]);
                }

                $company = $first->job->companyDetail->company;

                $batch = AtsEmailApprovalBatch::create([

                    'organization_id' => $user->organization_id,

                    'company_id' => $company->id,

                    'job_id' => $first->job_id,

                    'job_source' => $first->job_source,

                    'external_job_id' => $first->external_job_id,

                    'pipeline_id' => $first->pipeline_id,

                    'pipeline_stage_id' => $stage->id,

                    'required_approval_count' => 0,

                    'validity_days' => 7,

                    'approval_condition_note' => $request->remarks,

                    'selected_fields' => [],

                    'status' => 'skipped',

                    'created_by' => $user->id,

                    'completed_at' => now(),
                ]);

                foreach ($mappings as $mapping) {

                    $item = AtsEmailApprovalBatchItem::create([

                        'batch_id' => $batch->id,

                        'candidate_pipeline_mapping_id' => $mapping->id,

                        'candidate_id' => $mapping->candidate_id,

                        'candidate_source' => $mapping->candidate_source,

                        'external_candidate_id' => $mapping->external_candidate_id,

                        'sourced_by' => $this->resolveSourcingRecruiter($mapping)['id'],

                        'tracker_snapshot' => [

                            'full_name' => $mapping->candidate?->full_name,

                            'job_title' => $mapping->job?->job_title,
                        ],

                        'approved_count' => 0,

                        'rejected_count' => 0,

                        'pending_count' => 0,

                        'status' => 'skipped',

                        'completed_by' => $user->id,

                        'completed_at' => now(),

                        'remarks' => $request->remarks,
                    ]);

                    /*
                    |--------------------------------------------------------------------------
                    | Enter Email Approval Stage
                    |--------------------------------------------------------------------------
                    */

                    $mapping =
                        $this->moveCandidateToEmailApprovalStage(
                            $mapping,
                            $batch,
                            $item,
                            $user
                        );

                    /*
                    |--------------------------------------------------------------------------
                    | Record Skip Activity
                    |--------------------------------------------------------------------------
                    */

                    $activityData = [

                        'batch_id' => (int) $batch->id,

                        'batch_item_id' => (int) $item->id,

                        'candidate_pipeline_mapping_id' => (int) $mapping->id,

                        'pipeline_id' => (int) $mapping->pipeline_id,

                        'pipeline_stage_id' => (int) $stage->id,

                        'status' => 'skipped',

                        'remarks' => $request->remarks,
                    ];

                    CandidateActivityLogger::log(
                        $mapping,
                        'email_approval_skipped',
                        'Email approval skipped',
                        $request->remarks
                            ?: 'Optional email approval stage skipped.',
                        [
                            'actor_id' => $user->id,

                            'pipeline_stage_id' => $stage->id,

                            'subject_type' => 'bulk_email_approval',

                            'subject_id' => $item->id,

                            'metadata' => $activityData,
                        ]
                    );

                    AuditLogService::log(
                        module: 'bulk_email_approval',
                        entityType: 'bulk_email_approval_item',
                        entityId: (int) $item->id,
                        action: 'skipped',
                        actor: $user,
                        data: $activityData,
                        organizationId: (int) $user->organization_id
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Move To Next Eligible Stage
                    |--------------------------------------------------------------------------
                    */

                    CandidateRecruitmentStatusService::moveToNextStage(
                        $mapping,
                        (int) $stage->id,
                        $user,
                        $request->remarks,
                        'bulk_email_approval',
                        (int) $item->id
                    );
                }

                return $batch->fresh([
                    'items',
                    'recipients',
                ]);

            }, 3);

            return $this->responseData(
                200,
                'Bulk email approval skipped successfully.',
                $batch
            );

        } catch (ValidationException $e) {

            return $this->responseData(
                422,
                collect($e->errors())->flatten()->first(),
                $e->errors()
            );
        }
    }

    public function manualResponse(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'batch_item_id' => 'required|integer|min:1',
            'batch_recipient_id' => 'required|integer|min:1',
            'status' => 'required|in:approved,rejected',
            'remarks' => 'required|string|max:5000',
        ]);

        if ($validator->fails()) {
            return $this->responseData(422, $validator->errors()->first(), $validator->errors());
        }

        try {
            $data = app(BulkEmailApprovalManualResponseService::class)->submitManualResponse(
                $request->user(),
                $id,
                (int) $request->input('batch_item_id'),
                (int) $request->input('batch_recipient_id'),
                $request->input('status'),
                $request->input('remarks')
            );

            return $this->responseData(
                200,
                'Manual HR approval response saved successfully.',
                $data
            );
        } catch (AuthorizationException $e) {
            return $this->responseData(403, $e->getMessage());
        } catch (ModelNotFoundException $e) {
            return $this->responseData(404, 'Bulk email approval or candidate mapping not found.');
        } catch (ValidationException $e) {
            return $this->responseData(422, collect($e->errors())->flatten()->first(), $e->errors());
        }
    }

    public function resend(Request $request, int $id)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [

            'recipient_ids' => 'sometimes|array|min:1|max:50',

            'recipient_ids.*' => 'required|integer|min:1|distinct',
        ]);

        if ($validator->fails()) {

            return $this->responseData(
                422,
                $validator->errors()->first(),
                $validator->errors()
            );
        }

        try {

            $result = DB::transaction(function () use (
                $request,
                $user,
                $id
            ) {

                $batch = $this->batchListingQuery(
                    $user,
                    $this->batchListingCreatorIds($user)
                )
                    ->lockForUpdate()
                    ->find($id);

                if (! $batch) {

                    return [
                        'status' => 404,
                        'message' => 'Bulk email approval not found.',
                        'data' => null,
                    ];
                }

                $jobCreatorId = JobBasicDetail::query()
                    ->whereKey($batch->job_id)
                    ->value('recruiter_id');

                if (
                    ! BulkEmailApprovalManualResponseService::canAct(
                        $user,
                        $batch,
                        $jobCreatorId === null
                            ? null
                            : (int) $jobCreatorId
                    )
                ) {
                    return [
                        'status' => 403,
                        'message' => 'Only the super admin, job creator or email approval tagged recruiter can resend approval emails.',
                        'data' => null,
                    ];
                }

                /*
                |--------------------------------------------------------------------------
                | Validate Batch Status
                |--------------------------------------------------------------------------
                */

                if (! in_array(
                    $batch->status,
                    ['pending', 'in_progress'],
                    true
                )) {

                    throw ValidationException::withMessages([
                        'batch' => 'This email approval batch is already closed.',
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Find Eligible Recipients
                |--------------------------------------------------------------------------
                */

                $query = AtsEmailApprovalBatchRecipient::query()
                    ->where('batch_id', $batch->id);

                if ($request->has('recipient_ids')) {

                    $selectedIds = array_map(
                        'intval',
                        $request->recipient_ids
                    );

                    $validCount = (clone $query)
                        ->whereIn('id', $selectedIds)
                        ->count();

                    if ($validCount !== count($selectedIds)) {

                        throw ValidationException::withMessages([
                            'recipient_ids' => 'One or more selected recipients are invalid.',
                        ]);
                    }

                    $query->whereIn('id', $selectedIds);
                }

                $recipients = $query
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $queuedRecipients = [];
                $skippedRecipients = [];

                foreach ($recipients as $recipient) {
                    if (
                        $recipient->recipient_type !== 'external_hr'
                        || (int) $recipient->send_count < 1
                    ) {

                        $skippedRecipients[] = [
                            'id' => (int) $recipient->id,
                            'name' => $recipient->name,
                            'email' => $recipient->email,

                            'reason' => $recipient->recipient_type !== 'external_hr'
                                ? 'Resend is allowed only for External HR.'
                                : 'The first approval email has not been sent successfully.',
                        ];

                        continue;
                    }

                    $pendingCount = $recipient->responses()
                        ->where('status', 'pending')
                        ->whereHas('item', function ($query) use (
                            $batch
                        ) {
                            $query
                                ->where('batch_id', $batch->id)
                                ->whereIn('status', [
                                    'pending',
                                    'in_progress',
                                ]);
                        })
                        ->count();

                    /*
                    |--------------------------------------------------------------------------
                    | Skip Recipients Without Pending Responses
                    |--------------------------------------------------------------------------
                    */

                    if ($pendingCount === 0) {

                        $skippedRecipients[] = [
                            'id' => (int) $recipient->id,

                            'name' => $recipient->name,

                            'email' => $recipient->email,

                            'reason' => 'No pending candidate approvals.',
                        ];

                        continue;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Dispatch Resend Email
                    |--------------------------------------------------------------------------
                    */

                    $deliveryService =
    app(BulkEmailApprovalDeliveryService::class);

                    if ($deliveryService->isPartialBatch((int) $batch->id)) {

                        $itemIds = $recipient->responses()
                            ->where('status', 'pending')
                            ->whereHas('item', fn ($items) => $items
                                ->where('batch_id', $batch->id)
                                ->whereIn('status', [
                                    'pending',
                                    'in_progress',
                                ])
                            )
                            ->pluck('batch_item_id')
                            ->map(fn ($itemId) => (int) $itemId)
                            ->all();

                        $deliveryService->queue(
                            $batch,
                            $recipient,
                            $itemIds,
                            (int) $user->id
                        );

                    } else {

                        SendBulkEmailApprovalJob::dispatch(
                            (int) $batch->id,
                            (int) $recipient->id,
                            true
                        )->afterCommit();
                    }

                    $queuedRecipients[] = [

                        'id' => (int) $recipient->id,

                        'recipient_type' => $recipient->recipient_type,

                        'recipient_id' => (int) $recipient->recipient_id,

                        'name' => $recipient->name,

                        'email' => $recipient->email,

                        'pending_candidates_count' => $pendingCount,

                        'email_status' => $recipient->email_status,

                        'send_count' => (int) $recipient->send_count,
                    ];
                }

                if (empty($queuedRecipients)) {

                    throw ValidationException::withMessages([
                        'recipients' => 'No eligible recipients available for resend.',
                    ]);
                }

                return [

                    'status' => 202,

                    'message' => 'Bulk approval emails queued successfully.',

                    'data' => [

                        'batch_id' => (int) $batch->id,

                        'total_recipients' => $recipients->count(),

                        'queued_count' => count($queuedRecipients),

                        'skipped_count' => count($skippedRecipients),

                        'queued_recipients' => $queuedRecipients,

                        'skipped_recipients' => $skippedRecipients,
                    ],
                ];

            }, 3);

            return $this->responseData(
                $result['status'],
                $result['message'],
                $result['data']
            );

        } catch (ValidationException $e) {

            return $this->responseData(
                422,
                collect($e->errors())->flatten()->first(),
                $e->errors()
            );
        }
    }
}
