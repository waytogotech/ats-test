<?php

namespace App\Services\Pipeline;

use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Job\AtsJobApplication;
use App\Models\Pipeline\JobPipelineMapping;
use App\Models\Pipeline\Pipeline;
use App\Models\Pipeline\PipelineStage;
use App\Services\CandidateActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class CvApprovalPipelineService
{
    public function syncPendingCv(
        AtsCandidateCvApproval $cvApproval
    ): ?CandidatePipelineMapping {
        return $this->sync($cvApproval, 'Pending');
    }

    public function syncApprovedCv(
        AtsCandidateCvApproval $cvApproval
    ): ?CandidatePipelineMapping {
        return $this->sync($cvApproval, 'Approved');
    }

    public function syncRejectedCv(
        AtsCandidateCvApproval $cvApproval
    ): ?CandidatePipelineMapping {
        return $this->sync($cvApproval, 'Rejected');
    }

    private function sync(
        AtsCandidateCvApproval $cvApproval,
        string $expectedStatus
    ): ?CandidatePipelineMapping {

        return DB::transaction(function () use (
            $cvApproval,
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
                    'Invalid CV approval status.'
                );
            }

            $organizationId =
                (int) $cvApproval->organization_id;

            $jobId = (int) $cvApproval->job_id;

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
                    'Invalid candidate source.'
                );
            }

            $candidateSources = $isExternal
                ? [
                    'workassist_candidate',
                    'workassist_registered',
                ]
                : [
                    'ats_candidate',
                    'ats_registered',
                ];

            $candidateSource = $isExternal
                ? 'workassist_candidate'
                : 'ats_candidate';

            $candidateReferenceId = $isExternal
                ? $cvApproval->external_candidate_id
                : $cvApproval->candidate_id;

            if (
                ! $organizationId ||
                ! $jobId ||
                ! $candidateReferenceId
            ) {
                throw new RuntimeException(
                    'Candidate, job or organization is missing.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve Existing Job Pipeline
            |--------------------------------------------------------------------------
            */

            $jobMappings = JobPipelineMapping::query()
                ->where('organization_id', $organizationId)
                ->where('job_id', $jobId)
                ->whereIn('job_source', [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ])
                ->where('status', 'active')
                ->lockForUpdate()
                ->get();

            if ($jobMappings->count() !== 1) {
                throw new RuntimeException(
                    'Job must have exactly one active pipeline.'
                );
            }

            $jobMapping = $jobMappings->first();

            $pipeline = Pipeline::query()
                ->where('organization_id', $organizationId)
                ->where('status', 'active')
                ->findOrFail($jobMapping->pipeline_id);

            /*
            |--------------------------------------------------------------------------
            | Validate Mandatory Pipeline Stages
            |--------------------------------------------------------------------------
            */

            $stages = PipelineStage::query()
                ->where('pipeline_id', $pipeline->id)
                ->where('status', 'active')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            $sourcingStages = $stages->filter(
                fn ($stage) => Str::lower(trim($stage->name)) === 'sourcing'
                    && (int) $stage->sort_order === 1
            );

            $internalApprovalStages = $stages->filter(
                fn ($stage) => Str::lower(trim($stage->name))
                        === 'internal approval'
                    && (int) $stage->sort_order === 2
            );

            $rejectionStages = $stages->filter(
                fn ($stage) => (bool) $stage->is_rejection_stage
            );

            if (
                $sourcingStages->count() !== 1 ||
                $internalApprovalStages->count() !== 1 ||
                $rejectionStages->count() !== 1
            ) {
                throw new RuntimeException(
                    'Required CV approval pipeline stages are missing or invalid.'
                );
            }

            $sourcingStage = $sourcingStages->first();

            $internalApprovalStage =
                $internalApprovalStages->first();

            $rejectionStage = $rejectionStages->first();

            /*
            |--------------------------------------------------------------------------
            | Prevent Stale Or Conflicting CV Approvals
            |--------------------------------------------------------------------------
            */

            $approvalQuery = AtsCandidateCvApproval::query()
                ->where('organization_id', $organizationId)
                ->where('job_id', $jobId)
                ->whereIn('job_source', [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ])
                ->whereIn(
                    'candidate_source',
                    $candidateSources
                )
                ->where(
                    $isExternal
                        ? 'external_candidate_id'
                        : 'candidate_id',
                    $candidateReferenceId
                );

            if (
                (clone $approvalQuery)
                    ->where('id', '>', $cvApproval->id)
                    ->exists()
            ) {
                throw new RuntimeException(
                    'A newer CV approval request already exists.'
                );
            }

            if (
                (clone $approvalQuery)
                    ->where('id', '<>', $cvApproval->id)
                    ->where('status', 'Approved')
                    ->exists()
            ) {
                throw new RuntimeException(
                    'An approved CV already exists for this candidate and job.'
                );
            }

            $previousApproval = (clone $approvalQuery)
                ->where('id', '<', $cvApproval->id)
                ->orderByDesc('id')
                ->first();

            /*
            |--------------------------------------------------------------------------
            | Same Candidate + Same Job = One Mapping
            |--------------------------------------------------------------------------
            */

            $existingMappings =
                CandidatePipelineMapping::query()
                    ->where('job_id', $jobId)
                    ->whereIn('job_source', [
                        'ats_jobs_only',
                        'ats_posted_workassist_job',
                    ])
                    ->whereIn(
                        'candidate_source',
                        $candidateSources
                    )
                    ->where(
                        $isExternal
                            ? 'external_candidate_id'
                            : 'candidate_id',
                        $candidateReferenceId
                    )
                    ->whereHas(
                        'pipeline',
                        fn ($query) => $query->where(
                            'organization_id',
                            $organizationId
                        )
                    )
                    ->lockForUpdate()
                    ->get();

            if ($existingMappings->count() > 1) {
                throw new RuntimeException(
                    'Duplicate candidate pipeline mappings found.'
                );
            }

            $mapping = $existingMappings->first();

            if (
                $mapping &&
                (int) $mapping->pipeline_id !== (int) $pipeline->id
            ) {
                throw new RuntimeException(
                    'Candidate belongs to a different job pipeline.'
                );
            }

            $fromStageId = $mapping
                ? (int) $mapping->pipeline_stage_id
                : null;

            /*
            |--------------------------------------------------------------------------
            | Protect Existing Recruitment Process
            |--------------------------------------------------------------------------
            */

            if ($mapping) {

                $allowedStageIds = [
                    (int) $sourcingStage->id,
                    (int) $rejectionStage->id,
                ];

                if ($expectedStatus === 'Approved') {
                    $allowedStageIds[] =
                        (int) $internalApprovalStage->id;
                }

                if (! in_array(
                    $fromStageId,
                    $allowedStageIds,
                    true
                )) {
                    throw new RuntimeException(
                        'Candidate is already in an advanced recruitment stage.'
                    );
                }

                if (
                    $fromStageId === (int) $rejectionStage->id
                    && $expectedStatus !== 'Rejected'
                ) {
                    $existingApplication = AtsJobApplication::query()
                        ->where('organization_id', $organizationId)
                        ->where('job_id', $jobId)
                        ->where('candidate_pipeline_mapping_id', $mapping->id)
                        ->whereIn('candidate_source', $candidateSources)
                        ->where(
                            $isExternal
                                ? 'external_candidate_id'
                                : 'candidate_id',
                            $candidateReferenceId
                        )
                        ->lockForUpdate()
                        ->first();

                    $isDirectReapproval =
                        $expectedStatus === 'Approved'
                        && $existingApplication
                        && (int) $existingApplication->cv_approval_id
                            === (int) $cvApproval->id
                        && (int) $existingApplication->application_status_id === 16;

                    $isResendAfterRejection =
                        $previousApproval
                        && $previousApproval->status === 'Rejected'
                        && $existingApplication
                        && (
                            (
                                (int) $existingApplication->cv_approval_id
                                    === (int) $previousApproval->id
                                && (int) $existingApplication->application_status_id === 16
                            )
                            ||
                            (
                                (int) $existingApplication->cv_approval_id
                                    === (int) $cvApproval->id
                                && (int) $existingApplication->application_status_id === 10
                            )
                        );

                    if (
                        (! $isDirectReapproval && ! $isResendAfterRejection)
                        || $mapping->interviews()->exists()
                        || $mapping->offers()->exists()
                    ) {
                        throw new RuntimeException(
                            'Only a previously rejected CV can re-enter the approval process.'
                        );
                    }
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve Target Stage
            |--------------------------------------------------------------------------
            */

            $targetStage = match ($expectedStatus) {

                'Approved' => $internalApprovalStage,

                'Rejected' => $rejectionStage,

                'Pending' => $mapping &&
                    $fromStageId === (int) $rejectionStage->id
                        ? $rejectionStage
                        : $sourcingStage,

                default => throw new RuntimeException(
                    'Unsupported CV approval status.'
                ),
            };

            /*
            |--------------------------------------------------------------------------
            | Create Or Reuse Candidate Mapping
            |--------------------------------------------------------------------------
            */

            $isNewMapping = ! $mapping;

            if (! $mapping) {

                $mapping = new CandidatePipelineMapping;

                $mapping->fill([
                    'candidate_id' => $isAts
                        ? $cvApproval->candidate_id
                        : null,

                    'candidate_source' => $candidateSource,

                    'external_candidate_id' => $isExternal
                        ? $cvApproval->external_candidate_id
                        : null,

                    'job_id' => $jobId,

                    'job_source' => $cvApproval->job_source,

                    'external_job_id' => null,

                    'pipeline_id' => $pipeline->id,

                    'status' => 'active',

                    'created_by' => $cvApproval->requested_by,
                ]);
            }

            $mapping->pipeline_stage_id =
                $targetStage->id;

            $mapping->stage = $targetStage->slug
                ?: Str::slug($targetStage->name, '_');
            // START: CV Approval Recruitment Status Synchronization

            if ($expectedStatus === 'Rejected') {

                $mapping->recruitment_status = 'rejected';
                $mapping->is_process_completed = true;
                $mapping->process_completed_at = now();

                $mapping->recruitment_status_updated_by =
                    $cvApproval->reviewed_by;

                $mapping->recruitment_status_updated_at = now();

                $mapping->recruitment_remarks =
                    $cvApproval->rejection_reason;

            } elseif ($expectedStatus === 'Approved') {

                $mapping->recruitment_status = 'in_progress';
                $mapping->is_process_completed = false;
                $mapping->process_completed_at = null;

                $mapping->recruitment_status_updated_by =
                    $cvApproval->reviewed_by;

                $mapping->recruitment_status_updated_at = now();

                $mapping->recruitment_remarks = null;

            }

            // END: CV Approval Recruitment Status Synchronization

            $mapping->save();

            /*
            |--------------------------------------------------------------------------
            | Existing Candidate Activity Logger
            |--------------------------------------------------------------------------
            */

            if (
                $isNewMapping ||
                $fromStageId !== (int) $targetStage->id
            ) {

                $title = match ($expectedStatus) {
                    'Pending' => 'CV Approval Requested',
                    'Approved' => 'CV Approved',
                    'Rejected' => 'CV Rejected',
                };

                CandidateActivityLogger::log(
                    $mapping,
                    'cv_approval',
                    $title,
                    'Candidate assigned to '.$targetStage->name,
                    [
                        'from_stage_id' => $fromStageId,

                        'to_stage_id' => $targetStage->id,

                        'subject_type' => 'cv_approval',

                        'subject_id' => $cvApproval->id,

                        'actor_id' => $expectedStatus === 'Pending'
                            ? $cvApproval->requested_by
                            : $cvApproval->reviewed_by,

                        'metadata' => [
                            'cv_approval_id' => $cvApproval->id,
                            'cv_approval_status' => $expectedStatus,
                        ],
                    ]
                );
            }

            return $mapping;
        });
    }
}
