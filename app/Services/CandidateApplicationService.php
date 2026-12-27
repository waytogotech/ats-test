<?php

namespace App\Services;

use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Job\AtsJobApplication;
use App\Models\Job\JobBasicDetail;
use App\Models\Pipeline\Pipeline;
use App\Models\Pipeline\PipelineStage;
use App\Services\Pipeline\CvApprovalPipelineService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class CandidateApplicationService
{
    /*
    |--------------------------------------------------------------------------
    | ATS Master Application Status IDs
    |--------------------------------------------------------------------------
    */
    public const UNDER_REVIEW = 10;

    public const APPLIED = 49;

    public const IN_PROGRESS = 12;

    public const INTERVIEW = 13;

    public const OFFERED = 14;

    public const HIRED = 42;

    public const REJECTED = 16;

    /*
    |--------------------------------------------------------------------------
    | Application Tab Status Mapping
    |--------------------------------------------------------------------------
    */

    public const TAB_STATUS_MAP = [
        'under_review' => [10],
        'in_progress' => [49, 12],
        'interview' => [13],
        'offered' => [14, 42],
        'rejected' => [16],
        'hired' => [42],
    ];

    /*
    |--------------------------------------------------------------------------
    | Resolve Application Status From Pipeline Stage
    |--------------------------------------------------------------------------
    */

    public function resolveStatus(
        PipelineStage $stage
    ): int {

        /*
        |--------------------------------------------------------------------------
        | Get Current Pipeline Stages
        |--------------------------------------------------------------------------
        */

        $stages = PipelineStage::query()
            ->where('pipeline_id', $stage->pipeline_id)
            ->where('status', 'active')
            ->orderBy('sort_order', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | First Assigned Stage = Applied
        |--------------------------------------------------------------------------
        |
        | Same logic as existing CV Approval Controller.
        | Stage name or slug does not matter.
        |
        */
        if (
            (int) $stage->sort_order === 1
            && strtolower(trim($stage->name)) === 'sourcing'
        ) {
            return self::UNDER_REVIEW;
        }

        if (
            (int) $stage->sort_order === 2
            && strtolower(trim($stage->name)) === 'internal approval'
        ) {
            return self::APPLIED;
        }

        $firstStage = $stages->first(
            fn ($item) => (bool) $item->is_required
        ) ?? $stages->first();

        if (
            $firstStage &&
            (int) $firstStage->id === (int) $stage->id
        ) {
            return self::APPLIED;
        }

        /*
        |--------------------------------------------------------------------------
        | Rejected Stage
        |--------------------------------------------------------------------------
        */

        if ($stage->is_rejection_stage) {
            return self::REJECTED;
        }

        /*
        |--------------------------------------------------------------------------
        | Hired Stage
        |--------------------------------------------------------------------------
        */

        if ($stage->is_hired_stage) {
            return self::HIRED;
        }

        /*
        |--------------------------------------------------------------------------
        | Offer Stage
        |--------------------------------------------------------------------------
        */

        if (
            $stage->is_offer_stage ||
            $stage->requires_offer_completion
        ) {
            return self::OFFERED;
        }

        /*
        |--------------------------------------------------------------------------
        | Interview Stage
        |--------------------------------------------------------------------------
        */

        if (
            $stage->requires_interview_schedule ||
            $stage->requires_interview_completion
        ) {
            return self::INTERVIEW;
        }

        /*
        |--------------------------------------------------------------------------
        | Email Approval Stage
        |--------------------------------------------------------------------------
        */

        if (
            $stage->is_email_approval_stage ||
            $stage->requires_email_approval ||
            $stage->requires_email_approval_completion
        ) {
            return self::IN_PROGRESS;
        }

        /*
        |--------------------------------------------------------------------------
        | Other Stages After Interview Or Offer
        |--------------------------------------------------------------------------
        */

        $previousStages = $stages->filter(
            fn ($item) => (int) $item->sort_order <
                (int) $stage->sort_order
        )->reverse();

        foreach ($previousStages as $previousStage) {

            if (
                $previousStage->is_offer_stage ||
                $previousStage->requires_offer_completion
            ) {
                return self::OFFERED;
            }

            if (
                $previousStage->requires_interview_schedule ||
                $previousStage->requires_interview_completion
            ) {
                return self::INTERVIEW;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | All Other Stages Before Interview
        |--------------------------------------------------------------------------
        */

        return self::IN_PROGRESS;
    }

    /*
    |--------------------------------------------------------------------------
    | Create Or Synchronize ATS Application
    |--------------------------------------------------------------------------
    */
    public function syncRejectedCv(
        AtsCandidateCvApproval $cvApproval
    ): ?AtsJobApplication {

        return $this->syncUnassignedCv(
            $cvApproval,
            self::REJECTED,
            'Rejected'
        );
    }

    public function syncPendingCv(
        AtsCandidateCvApproval $cvApproval
    ): ?AtsJobApplication {

        return $this->syncUnassignedCv(
            $cvApproval,
            self::UNDER_REVIEW,
            'Pending'
        );
    }

    public function removePendingCv(
        AtsCandidateCvApproval $cvApproval
    ): void {

        DB::transaction(function () use ($cvApproval) {

            $application = AtsJobApplication::query()
                ->where(
                    'organization_id',
                    $cvApproval->organization_id
                )
                ->where('job_id', $cvApproval->job_id)
                ->where('cv_approval_id', $cvApproval->id)
                ->where(
                    'application_status_id',
                    self::UNDER_REVIEW
                )
                ->lockForUpdate()
                ->first();

            if (! $application) {
                return;
            }
            $mapping = null;

            if ($application->candidate_pipeline_mapping_id) {

                $mapping = CandidatePipelineMapping::query()
                    ->whereKey($application->candidate_pipeline_mapping_id)
                    ->where('job_id', $application->job_id)
                    ->whereHas('pipeline', function ($query) use ($application) {
                        $query->where(
                            'organization_id',
                            $application->organization_id
                        );
                    })
                    ->lockForUpdate()
                    ->firstOrFail();
                $isExternalMapping = in_array(
                    $application->candidate_source,
                    [
                        'workassist_candidate',
                        'workassist_registered',
                    ],
                    true
                );

                $mappingCandidateSources = $isExternalMapping
                    ? ['workassist_candidate', 'workassist_registered']
                    : ['ats_candidate', 'ats_registered'];

                $mappingCandidateId = $isExternalMapping
                    ? $mapping->external_candidate_id
                    : $mapping->candidate_id;

                if (
                    ! in_array(
                        $mapping->candidate_source,
                        $mappingCandidateSources,
                        true
                    )
                    || (int) $mappingCandidateId
                        !== (int) $application->candidate_reference_id
                    || $mapping->job_source !== $application->job_source
                ) {
                    throw new RuntimeException(
                        'Candidate pipeline mapping does not match application.'
                    );
                }
                $stage = PipelineStage::query()
                    ->where('pipeline_id', $mapping->pipeline_id)
                    ->findOrFail($mapping->pipeline_stage_id);

                if (
                    strtolower(trim($stage->name)) !== 'sourcing'
                    && ! $stage->is_rejection_stage
                ) {
                    throw new RuntimeException(
                        'Candidate is already in recruitment process.'
                    );
                }
            }
            $isExternal = in_array(
                $application->candidate_source,
                [
                    'workassist_candidate',
                    'workassist_registered',
                ],
                true
            );

            $previousApproval =
                AtsCandidateCvApproval::query()
                    ->where(
                        'organization_id',
                        $application->organization_id
                    )
                    ->where('job_id', $application->job_id)
                    ->whereIn('job_source', [
                        'ats_jobs_only',
                        'ats_posted_workassist_job',
                    ])
                    ->whereIn(
                        'candidate_source',
                        $isExternal
                            ? [
                                'workassist_candidate',
                                'workassist_registered',
                            ]
                            : [
                                'ats_candidate',
                                'ats_registered',
                            ]
                    )
                    ->where(
                        $isExternal
                            ? 'external_candidate_id'
                            : 'candidate_id',
                        $application->candidate_reference_id
                    )
                    ->where('id', '<', $cvApproval->id)
                    ->orderByDesc('id')
                    ->first();

            if (
                $previousApproval &&
                $previousApproval->status === 'Rejected'
            ) {

                if ($mapping) {

                    $rejectionStages = PipelineStage::query()
                        ->where('pipeline_id', $mapping->pipeline_id)
                        ->where('status', 'active')
                        ->where('is_rejection_stage', true)
                        ->get();

                    if ($rejectionStages->count() !== 1) {
                        throw new RuntimeException(
                            'Valid rejection stage could not be resolved.'
                        );
                    }

                    $rejectionStage = $rejectionStages->first();

                    $mapping->pipeline_stage_id =
                        $rejectionStage->id;

                    $mapping->stage = $rejectionStage->slug
                        ?: Str::slug(
                            $rejectionStage->name,
                            '_'
                        );

                    $mapping->recruitment_status = 'rejected';

                    $mapping->is_process_completed = true;

                    $mapping->process_completed_at =
                        $previousApproval->reviewed_at ?? now();

                    $mapping->recruitment_status_updated_by =
                        $previousApproval->reviewed_by;

                    $mapping->recruitment_status_updated_at =
                        $previousApproval->reviewed_at ?? now();

                    $mapping->recruitment_remarks =
                        $previousApproval->rejection_reason;

                    $mapping->save();

                    $application->pipeline_id =
                        $mapping->pipeline_id;

                    $application->pipeline_stage_id =
                        $mapping->pipeline_stage_id;
                }

                $application->update([

                    'cv_approval_id' => $previousApproval->id,

                    'sourced_by' => $previousApproval->requested_by,

                    'application_status_id' => self::REJECTED,

                    'status_updated_at' => $previousApproval->reviewed_at ?? now(),

                    'approved_by' => null,

                    'approved_at' => null,
                ]);

            } elseif (! $previousApproval) {

                if ($mapping) {

                    if (
                        strtolower(trim($stage->name)) !== 'sourcing'
                        || (int) $stage->sort_order !== 1
                        || $mapping->is_process_completed
                        || $mapping->interviews()->exists()
                        || $mapping->offers()->exists()
                        || AtsJobApplication::query()
                            ->where(
                                'candidate_pipeline_mapping_id',
                                $mapping->id
                            )
                            ->where('id', '<>', $application->id)
                            ->exists()
                    ) {
                        throw new RuntimeException(
                            'Candidate pipeline mapping cannot be removed safely.'
                        );
                    }
                }

                $application->delete();

                if ($mapping) {
                    $mapping->delete();
                }

            } else {

                throw new RuntimeException(
                    'Previous CV approval requires reconciliation.'
                );
            }
        });
    }

    private function syncUnassignedCv(
        AtsCandidateCvApproval $cvApproval,
        int $statusId,
        string $expectedStatus
    ): ?AtsJobApplication {

        return DB::transaction(function () use (
            $cvApproval,
            $statusId,
            $expectedStatus
        ) {

            $cvApproval = AtsCandidateCvApproval::query()
                ->lockForUpdate()
                ->findOrFail($cvApproval->id);

            // Only ATS-created jobs.
            if (! in_array($cvApproval->job_source, [
                'ats_jobs_only',
                'ats_posted_workassist_job',
            ], true)) {
                return null;
            }

            if ($cvApproval->status !== $expectedStatus) {
                throw new RuntimeException(
                    'Candidate CV must be '.$expectedStatus.'.'
                );
            }

            $isExternal = in_array(
                $cvApproval->candidate_source,
                [
                    'workassist_candidate',
                    'workassist_registered',
                ],
                true
            );

            $isAts = in_array(
                $cvApproval->candidate_source,
                [
                    'ats_candidate',
                    'ats_registered',
                ],
                true
            );

            if (! $isExternal && ! $isAts) {
                throw new RuntimeException(
                    'Invalid application candidate source.'
                );
            }

            $candidateSource = $isExternal
                ? 'workassist_candidate'
                : 'ats_candidate';

            $candidateReferenceId = $isExternal
                ? $cvApproval->external_candidate_id
                : $cvApproval->candidate_id;

            if (
                ! $candidateReferenceId
                || ! $cvApproval->job_id
                || ! $cvApproval->organization_id
            ) {
                throw new RuntimeException(
                    'Application candidate, job or organization is missing.'
                );
            }

            $organizationId = (int) $cvApproval->organization_id;

            $job = JobBasicDetail::query()
                ->findOrFail($cvApproval->job_id);

            // Same candidate + same job = one application.
            $application = AtsJobApplication::query()
                ->where('organization_id', $organizationId)
                ->where('job_id', $job->id)
                ->where('candidate_source', $candidateSource)
                ->where(
                    'candidate_reference_id',
                    $candidateReferenceId
                )
                ->lockForUpdate()
                ->first();
            if ($statusId === self::UNDER_REVIEW) {

                $hasConflictingApproval =
                    AtsCandidateCvApproval::query()
                        ->where('organization_id', $organizationId)
                        ->where('job_id', $job->id)
                        ->whereIn('job_source', [
                            'ats_jobs_only',
                            'ats_posted_workassist_job',
                        ])
                        ->whereIn(
                            'candidate_source',
                            $isExternal
                                ? [
                                    'workassist_candidate',
                                    'workassist_registered',
                                ]
                                : [
                                    'ats_candidate',
                                    'ats_registered',
                                ]
                        )
                        ->where(
                            $isExternal
                                ? 'external_candidate_id'
                                : 'candidate_id',
                            $candidateReferenceId
                        )
                        ->where(function ($q) use ($cvApproval) {

                            $q->where('id', '>', $cvApproval->id)
                                ->orWhere('status', 'Approved');
                        })
                        ->exists();

                if ($hasConflictingApproval) {

                    throw new RuntimeException(
                        'A newer or approved CV request already exists.'
                    );
                }

                if (
                    $application &&
                    ! in_array(
                        (int) $application->application_status_id,
                        [
                            self::UNDER_REVIEW,
                            self::REJECTED,
                        ],
                        true
                    )
                ) {
                    throw new RuntimeException(
                        'Existing application is already in recruitment process.'
                    );
                }
            }

            if (
                $application &&
                (int) $application->cv_approval_id > (int) $cvApproval->id
            ) {
                throw new RuntimeException(
                    'A newer CV approval is already linked to this application.'
                );
            }

            if (
                $application
                && ! in_array(
                    (int) $application->application_status_id,
                    [
                        self::UNDER_REVIEW,
                        self::REJECTED,
                    ],
                    true
                )
            ) {
                throw new RuntimeException(
                    'Existing application is already in recruitment process.'
                );
            }

            $pipelineService = app(CvApprovalPipelineService::class);

            $mapping = $expectedStatus === 'Pending'
                ? $pipelineService->syncPendingCv($cvApproval)
                : $pipelineService->syncRejectedCv($cvApproval);

            if (! $mapping) {
                throw new RuntimeException(
                    'Candidate pipeline mapping could not be resolved.'
                );
            }

            if (
                $application
                && $application->candidate_pipeline_mapping_id !== null
                && (int) $application->candidate_pipeline_mapping_id
                    !== (int) $mapping->id
            ) {
                throw new RuntimeException(
                    'Duplicate candidate pipeline mapping found for this job.'
                );
            }

            if (! $application) {

                $application = new AtsJobApplication;

                $application->applied_at =
    $statusId === self::UNDER_REVIEW
        ? ($cvApproval->requested_at ?? now())
        : ($cvApproval->reviewed_at ?? now());

                $application->job_owner_id =
                    $job->recruiter_id;
            }

            $externalJobId = $cvApproval->external_job_id;

            if (
                ! $externalJobId
                && $cvApproval->job_source ===
                    'ats_posted_workassist_job'
            ) {
                $externalJobId = AtsJobMapping::query()
                    ->where('organization_id', $organizationId)
                    ->where('ats_job_id', $job->id)
                    ->where('sync_status', 'published')
                    ->whereIn(
                        DB::raw('LOWER(TRIM(external_platform))'),
                        ['workassist', 'workasssit']
                    )
                    ->orderByDesc('id')
                    ->value('external_job_id');
            }

            $application->fill([

                'organization_id' => $organizationId,

                'company_id' => $job->companyDetail?->company_id,

                'candidate_source' => $candidateSource,

                'candidate_id' => $isAts
                    ? $cvApproval->candidate_id
                    : null,

                'external_candidate_id' => $isExternal
                    ? $cvApproval->external_candidate_id
                    : null,

                'candidate_reference_id' => $candidateReferenceId,

                'job_source' => $cvApproval->job_source,

                'job_id' => $job->id,

                'external_job_id' => $externalJobId,

                'sourced_by' => $cvApproval->requested_by,

                'cv_approval_id' => $cvApproval->id,

                'approved_by' => null,

                'approved_at' => null,

                'candidate_pipeline_mapping_id' => $mapping->id,

                'pipeline_id' => $mapping->pipeline_id,

                'pipeline_stage_id' => $mapping->pipeline_stage_id,

                'application_status_id' => $statusId,

                'status_updated_at' => $statusId === self::UNDER_REVIEW
                        ? ($cvApproval->requested_at ?? now())
                        : ($cvApproval->reviewed_at ?? now()),
            ]);

            $application->save();

            return $application;
        });
    }

    public function sync(
        CandidatePipelineMapping $mapping,
        ?AtsCandidateCvApproval $cvApproval = null
    ): ?AtsJobApplication {

        return DB::transaction(function () use (
            $mapping,
            $cvApproval
        ) {

            $mapping = CandidatePipelineMapping::query()
                ->lockForUpdate()
                ->findOrFail($mapping->id);

            /*
            |--------------------------------------------------------------------------
            | Only ATS-created Jobs
            |--------------------------------------------------------------------------
            */

            if (! in_array($mapping->job_source, [
                'ats_jobs_only',
                'ats_posted_workassist_job',
            ], true)) {
                return null;
            }

            /*
            |--------------------------------------------------------------------------
            | Normalize Candidate Source
            |--------------------------------------------------------------------------
            */

            $isExternal = in_array(
                $mapping->candidate_source,
                [
                    'workassist_candidate',
                    'workassist_registered',
                ],
                true
            );

            $isAts = in_array(
                $mapping->candidate_source,
                [
                    'ats_candidate',
                    'ats_registered',
                ],
                true
            );

            if (! $isExternal && ! $isAts) {
                throw new RuntimeException(
                    'Invalid application candidate source.'
                );
            }

            $candidateSource = $isExternal
                ? 'workassist_candidate'
                : 'ats_candidate';

            $candidateReferenceId = $isExternal
                ? $mapping->external_candidate_id
                : $mapping->candidate_id;

            if (! $candidateReferenceId || ! $mapping->job_id) {
                throw new RuntimeException(
                    'Application candidate or job ID is missing.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Job, Pipeline And Current Stage
            |--------------------------------------------------------------------------
            */

            $job = JobBasicDetail::query()
                ->findOrFail($mapping->job_id);

            $pipeline = Pipeline::query()
                ->findOrFail($mapping->pipeline_id);

            $stage = PipelineStage::query()
                ->where('pipeline_id', $mapping->pipeline_id)
                ->findOrFail($mapping->pipeline_stage_id);

            $organizationId = (int) $pipeline->organization_id;

            if (! $organizationId) {
                throw new RuntimeException(
                    'Pipeline organization is missing.'
                );
            }

            $statusId = $this->resolveStatus($stage);

            /*
            |--------------------------------------------------------------------------
            | One Candidate + One Job = One Application
            |--------------------------------------------------------------------------
            */

            $application = AtsJobApplication::query()
                ->where('organization_id', $organizationId)
                ->where('job_id', $mapping->job_id)
                ->where('candidate_source', $candidateSource)
                ->where(
                    'candidate_reference_id',
                    $candidateReferenceId
                )
                ->lockForUpdate()
                ->first();
            // Pending CV cannot progress without explicit CV approval.
            if (
                $application
                && ! $cvApproval
                && (int) $application->application_status_id
                    === self::UNDER_REVIEW
            ) {
                throw new RuntimeException(
                    'CV approval is pending. Candidate cannot move to another stage.'
                );
            }

            $attachRejectedApplication =
    $application
    && $application->candidate_pipeline_mapping_id === null;
            if (
                $application
                && $cvApproval
                && (
                    (int) $application->cv_approval_id
                        > (int) $cvApproval->id
                    || (
                        (int) $application->application_status_id
                            === self::UNDER_REVIEW
                        && (int) $application->cv_approval_id
                            !== (int) $cvApproval->id
                    )
                )
            ) {
                throw new RuntimeException(
                    'Application requires the latest valid CV approval.'
                );
            }

            if (
                $attachRejectedApplication
                && (
                    ! $cvApproval
                    || ! in_array(
                        (int) $application->application_status_id,
                        [
                            self::UNDER_REVIEW,
                            self::REJECTED,
                        ],
                        true
                    )
                    || (
                        (int) $application->application_status_id
                            === self::UNDER_REVIEW
                        && (int) $application->cv_approval_id
                            !== (int) $cvApproval->id
                    )
                    || (int) $application->cv_approval_id
                        > (int) $cvApproval->id
                )
            ) {
                throw new RuntimeException(
                    'Application requires valid CV approval before pipeline assignment.'
                );
            }

            if (
                $application
                && ! $attachRejectedApplication
                && (int) $application->candidate_pipeline_mapping_id
                    !== (int) $mapping->id
            ) {
                throw new RuntimeException(
                    'Duplicate candidate pipeline mapping found for this job.'
                );
            }

            if (! $application) {

                $application = new AtsJobApplication;

                $application->candidate_pipeline_mapping_id =
                    $mapping->id;

                $application->applied_at =
                    $mapping->created_at ?? now();

                $application->job_owner_id =
                    $job->recruiter_id;
            }

            /*
            |--------------------------------------------------------------------------
            | CV Approval And Sourcing Recruiter
            |--------------------------------------------------------------------------
            */

            if ($cvApproval || ! $application->cv_approval_id) {

                $approvalQuery = AtsCandidateCvApproval::query()
                    ->where('organization_id', $organizationId)
                    ->where('job_id', $mapping->job_id)
                    ->whereIn('job_source', [
                        'ats_jobs_only',
                        'ats_posted_workassist_job',
                    ])
                    ->whereIn(
                        'candidate_source',
                        $isExternal
                            ? [
                                'workassist_candidate',
                                'workassist_registered',
                            ]
                            : [
                                'ats_candidate',
                                'ats_registered',
                            ]
                    )
                    ->where(
                        $isExternal
                            ? 'external_candidate_id'
                            : 'candidate_id',
                        $candidateReferenceId
                    )
                    ->where('status', 'Approved');

                if ($cvApproval) {

                    $cvApproval = $approvalQuery
                        ->whereKey($cvApproval->id)
                        ->firstOrFail();

                } else {

                    $approvals = $approvalQuery
                        ->whereNotNull('requested_by')
                        ->orderByDesc('id')
                        ->get();

                    // Assign historical sourcing owner only
                    // when the requester is unambiguous.
                    if (
                        $approvals->pluck('requested_by')
                            ->unique()
                            ->count() === 1
                    ) {
                        $cvApproval = $approvals->first();
                    }
                }

                if ($cvApproval) {

                    $application->cv_approval_id =
                        $cvApproval->id;

                    $application->sourced_by =
                        $cvApproval->requested_by;

                    $application->approved_by =
                        $cvApproval->reviewed_by;

                    $application->approved_at =
                        $cvApproval->reviewed_at;
                }
            }
            if ($attachRejectedApplication) {

                if (
                    ! $cvApproval
                    || (int) $statusId !== self::APPLIED
                ) {
                    throw new RuntimeException(
                        'Approved CV must enter the first pipeline stage.'
                    );
                }

                $application->candidate_pipeline_mapping_id =
                    $mapping->id;
            }
            // New applications require an approved CV.
            // Existing applications can continue to synchronize.
            if (! $application->exists && ! $cvApproval) {
                return null;
            }

            /*
            |--------------------------------------------------------------------------
            | Workassist Published Job Mapping
            |--------------------------------------------------------------------------
            */

            $externalJobId = $mapping->external_job_id;

            if (
                ! $externalJobId &&
                $mapping->job_source === 'ats_posted_workassist_job'
            ) {

                $externalJobId = AtsJobMapping::query()
                    ->where('organization_id', $organizationId)
                    ->where('ats_job_id', $mapping->job_id)
                    ->where('sync_status', 'published')
                    ->whereIn(
                        DB::raw('LOWER(TRIM(external_platform))'),
                        ['workassist', 'workasssit']
                    )
                    ->orderByDesc('id')
                    ->value('external_job_id');
            }

            /*
            |--------------------------------------------------------------------------
            | Application Status Updated At
            |--------------------------------------------------------------------------
            */

            if (
                ! $application->exists ||
                (int) $application->application_status_id
                    !== $statusId
            ) {
                $application->status_updated_at = now();
            }

            /*
            |--------------------------------------------------------------------------
            | Insert Or Update Application
            |--------------------------------------------------------------------------
            */

            $application->fill([
                'organization_id' => $organizationId,

                'company_id' => $job->companyDetail?->company_id,

                'candidate_source' => $candidateSource,

                'candidate_id' => $isAts
                    ? $mapping->candidate_id
                    : null,

                'external_candidate_id' => $isExternal
                    ? $mapping->external_candidate_id
                    : null,

                'candidate_reference_id' => $candidateReferenceId,

                'job_source' => $mapping->job_source,

                'job_id' => $mapping->job_id,

                'external_job_id' => $externalJobId,

                'pipeline_id' => $mapping->pipeline_id,

                'pipeline_stage_id' => $mapping->pipeline_stage_id,

                'application_status_id' => $statusId,
            ]);

            $application->save();

            return $application;
        });
    }
}
