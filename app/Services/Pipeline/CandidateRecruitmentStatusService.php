<?php

namespace App\Services\Pipeline;

use App\Models\Approval\AtsEmailApproval;
use App\Models\Approval\AtsEmailApprovalBatchItem;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Interview\AtsInterview;
use App\Models\Offer\AtsOffer;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\CandidateActivityLogger;
use App\Services\CandidateApplicationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CandidateRecruitmentStatusService
{
    public const STATUSES = [
        'in_progress' => 'In Progress',

        'email_approval_pending' => 'Email Approval Pending',
        'email_approved' => 'Email Approved',
        'email_approval_rejected' => 'Email Approval Rejected',

        'interview_scheduled' => 'Interview Scheduled',
        'interview_in_progress' => 'Interview In Progress',
        'interview_cancelled' => 'Interview Cancelled',
        'interview_no_show' => 'Interview No Show',

        'next_round' => 'Next Round',
        'on_hold' => 'On Hold',
        'selected' => 'Selected',
        'not_selected' => 'Not Selected',

        'offer_created' => 'Offer Created',
        'offer_sent' => 'Offer Sent',
        'offer_accepted' => 'Offer Accepted',
        'offer_declined' => 'Offer Declined',
        'offer_withdrawn' => 'Offer Withdrawn',
        'offer_expired' => 'Offer Expired',

        'rejected' => 'Rejected',
        'hired' => 'Hired',
        'candidate_withdrawn' => 'Candidate Withdrawn',
    ];

    public const COMPLETED_STATUSES = [
        'not_selected',
        'rejected',
        'hired',
        'candidate_withdrawn',
    ];

    public static function statusName(
        ?string $status
    ): string {
        $status = $status ?: 'in_progress';

        return self::STATUSES[$status]
            ?? ucwords(str_replace('_', ' ', $status));
    }

    public static function isCompleted(
        string $status
    ): bool {
        return in_array(
            $status,
            self::COMPLETED_STATUSES,
            true
        );
    }

    public static function hasPendingCvApproval(
        CandidatePipelineMapping $mapping
    ): bool {

        if (! in_array($mapping->job_source, [
            'ats_jobs_only',
            'ats_posted_workassist_job',
        ], true)) {
            return false;
        }

        return $mapping->atsApplication()
            ->where(
                'application_status_id',
                CandidateApplicationService::UNDER_REVIEW
            )
            ->exists();
    }

    public static function getNextActiveStage(
        CandidatePipelineMapping $mapping,
        PipelineStage $currentStage
    ): ?PipelineStage {

        if (
            (int) $mapping->pipeline_id !==
            (int) $currentStage->pipeline_id
        ) {
            return null;
        }

        return PipelineStage::query()
            ->where('pipeline_id', $mapping->pipeline_id)
            ->where('status', 'active')
            ->where('sort_order', '>', $currentStage->sort_order)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
    }

    public static function getStageRequirements(
        CandidatePipelineMapping $mapping,
        PipelineStage $stage,
        bool $validateCompletion = true
    ): array {

        $errors = [];
        if (self::hasPendingCvApproval($mapping)) {
            return [
                'is_allowed' => false,
                'errors' => [
                    'CV approval is pending. Candidate cannot move to another stage.',
                ],
            ];
        }

        if (
            (int) $mapping->pipeline_id !==
            (int) $stage->pipeline_id
            || $stage->status !== 'active'
        ) {
            return [
                'is_allowed' => false,
                'errors' => ['Invalid pipeline stage.'],
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Email Approval Validation
        |--------------------------------------------------------------------------
        */

        if (
            $stage->is_email_approval_stage
            || $stage->requires_email_approval
            || $stage->requires_email_approval_completion
            || $stage->slug === 'email_approval'
        ) {

            $approval = AtsEmailApproval::query()
                ->where(
                    'organization_id',
                    $mapping->pipeline->organization_id
                )
                ->where(
                    'candidate_pipeline_mapping_id',
                    $mapping->id
                )
                ->where('pipeline_id', $mapping->pipeline_id)
                ->where('pipeline_stage_id', $stage->id)
                ->latest('id')
                ->first();

            // Bulk email approval fallback.
            if (! $approval) {

                $approval = AtsEmailApprovalBatchItem::query()
                    ->where(
                        'candidate_pipeline_mapping_id',
                        $mapping->id
                    )
                    ->whereHas('batch', function ($query) use (
                        $mapping,
                        $stage
                    ) {
                        $query->where(
                            'organization_id',
                            $mapping->pipeline->organization_id
                        )
                            ->where(
                                'pipeline_id',
                                $mapping->pipeline_id
                            )
                            ->where(
                                'pipeline_stage_id',
                                $stage->id
                            );
                    })
                    ->latest('id')
                    ->first();
            }

            if (! $approval) {

                $errors[] = 'Email approval process is required.';

            } elseif (
                ($validateCompletion || $stage->requires_email_approval_completion)
                && ! in_array(
                    $approval->status,
                    ['completed', 'skipped'],
                    true
                )
            ) {

                $errors[] = 'Email approval completion is required.';
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Interview Validation
        |--------------------------------------------------------------------------
        */

        if (
            $stage->requires_interview_schedule
            || $stage->requires_interview_completion
        ) {

            $interview = $mapping->interviews()
                ->where('pipeline_id', $mapping->pipeline_id)
                ->where('pipeline_stage_id', $stage->id)
                ->latest('id')
                ->first();

            if (! $interview) {

                $errors[] = 'Interview scheduling is required.';

            } elseif (
                in_array(
                    $interview->status,
                    ['cancelled', 'no_show'],
                    true
                )
            ) {

                $errors[] = 'A valid interview is required.';

            } elseif (
                ($validateCompletion || $stage->requires_interview_completion)
                && (
                    $interview->status !== 'completed'
                    || ! in_array(
                        $interview->result,
                        ['selected', 'next_round'],
                        true
                    )
                )
            ) {

                $errors[] = 'Successful interview completion is required.';
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Offer Validation
        |--------------------------------------------------------------------------
        */

        if (
            $stage->is_offer_stage
            || $stage->requires_offer_completion
        ) {

            $offer = $mapping->offers()
                ->where('pipeline_id', $mapping->pipeline_id)
                ->where('pipeline_stage_id', $stage->id)
                ->latest('id')
                ->first();

            if (! $offer) {

                $errors[] = 'Offer creation is required.';

            } elseif (
                ($validateCompletion || $stage->requires_offer_completion)
                && (
                    $offer->status !== 'completed'
                    || $offer->result !== 'accepted'
                )
            ) {

                $errors[] = 'Offer acceptance is required.';
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Hired Stage Validation
        |--------------------------------------------------------------------------
        */

        if ($stage->is_hired_stage) {

            $offer = $mapping->offers()
                ->where('pipeline_id', $mapping->pipeline_id)
                ->latest('id')
                ->first();

            if (
                ! $offer
                || $offer->status !== 'completed'
                || $offer->result !== 'accepted'
            ) {

                $errors[] = 'Candidate offer must be accepted before hiring.';
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Rejection Stage Validation
        |--------------------------------------------------------------------------
        */

        if ($stage->is_rejection_stage) {

            // Rejection movement will continue through
            // the existing rejection-specific workflow.

            $errors[] = 'Rejection requires a valid rejection decision.';
        }

        return [
            'is_allowed' => empty($errors),
            'errors' => $errors,
        ];
    }

    public static function moveToNextStage(
        CandidatePipelineMapping $mapping,
        int $expectedStageId,
        ?User $actor = null,
        ?string $remarks = null,
        string $sourceModule = 'pipeline',
        ?int $subjectId = null
    ): CandidatePipelineMapping {

        return DB::transaction(function () use (
            $mapping,
            $expectedStageId,
            $actor,
            $remarks,
            $sourceModule,
            $subjectId
        ) {

            $actor = $actor ?? auth()->user();

            $mapping = CandidatePipelineMapping::query()
                ->whereKey($mapping->id)
                ->lockForUpdate()
                ->firstOrFail();

            $mapping->loadMissing([
                'pipeline',
                'pipelineStage',
            ]);

            /*
            |--------------------------------------------------------------------------
            | Mapping Validation
            |--------------------------------------------------------------------------
            */

            if (
                $mapping->status !== 'active'
                || $mapping->is_process_completed
                || (int) $mapping->pipeline_stage_id !== $expectedStageId
                || ! $mapping->pipeline
                || (
                    $actor
                    && (int) $actor->organization_id
                        !== (int) $mapping->pipeline->organization_id
                )
            ) {
                return $mapping;
            }

            if (self::hasPendingCvApproval($mapping)) {
                return $mapping;
            }
            $currentStage = $mapping->pipelineStage;

            if (
                ! $currentStage
                || $currentStage->status !== 'active'
            ) {
                return $mapping;
            }

            /*
            |--------------------------------------------------------------------------
            | Current Stage Requirements
            |--------------------------------------------------------------------------
            */

            $currentRequirements = self::getStageRequirements(
                $mapping,
                $currentStage
            );

            if (! $currentRequirements['is_allowed']) {
                return $mapping;
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve Next Active Stage
            |--------------------------------------------------------------------------
            */

            $nextStage = self::getNextActiveStage(
                $mapping,
                $currentStage
            );

            if (! $nextStage || $nextStage->is_hired_stage || $nextStage->is_rejection_stage) {
                return $mapping;
            }

            /*
            |--------------------------------------------------------------------------
            | Next Stage Requirements
            |--------------------------------------------------------------------------
            */

            $requirements = self::getStageRequirements(
                $mapping,
                $nextStage,
                false
            );

            /*
             * Do not throw validation error.
             *
             * Current process completion must remain successful
             * even when the next stage requirements are pending.
             */

            if (! $requirements['is_allowed']) {
                return $mapping;
            }

            /*
            |--------------------------------------------------------------------------
            | Automatic Stage Movement
            |--------------------------------------------------------------------------
            */

            $fromStageId = (int) $currentStage->id;

            $mapping->update([
                'pipeline_stage_id' => $nextStage->id,

                'stage' => $nextStage->slug
                    ?: $nextStage->name,
            ]);

            $mapping->refresh();
            $mapping = self::syncFromStage(
                $mapping,
                $nextStage,
                $actor,
                $remarks
            );

            // Synchronize application after automatic stage movement.
            app(CandidateApplicationService::class)->sync($mapping);

            /*
            |--------------------------------------------------------------------------
            | Activity and Audit Data
            |--------------------------------------------------------------------------
            */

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

                'from_stage_name' => $currentStage->name,

                'to_stage_id' => (int) $nextStage->id,

                'to_stage_name' => $nextStage->name,

                'source_module' => $sourceModule,

                'subject_id' => $subjectId,

                'automatic_movement' => true,

                'recruitment_status' => $mapping->recruitment_status,

                'remarks' => $remarks,
            ];

            CandidateActivityLogger::log(
                $mapping,
                'stage_moved',
                'Moved to '.$nextStage->name,
                'Candidate automatically moved after process completion.',
                [
                    'actor_id' => $actor?->id,

                    'pipeline_stage_id' => $nextStage->id,

                    'from_stage_id' => $fromStageId,

                    'to_stage_id' => $nextStage->id,

                    'subject_type' => $sourceModule,

                    'subject_id' => $subjectId,

                    'metadata' => $activityData,
                ]
            );

            AuditLogService::log(
                module: 'candidate_pipeline_mappings',
                entityType: 'candidate_pipeline_mapping',
                entityId: (int) $mapping->id,
                action: 'stage_moved',
                actor: $actor,
                data: $activityData,
                organizationId: (int) $mapping->pipeline->organization_id
            );

            return $mapping->refresh();
        });
    }

    /**
     * Normalize server-side eligibility decisions for the frontend.
     * Controllers must supply decisions from their existing validators;
     * this method does not authorize or perform a stage movement.
     */
    public static function getStageAction(
        CandidatePipelineMapping $mapping,
        ?PipelineStage $targetStage = null,
        array $decision = []
    ): array {
        $mapping->loadMissing(['pipeline', 'pipelineStage']);

        $currentStage = $mapping->pipelineStage;
        $completed = (bool) $mapping->is_process_completed;
        $response = [
            'can_move' => false,
            'can_skip' => false,
            'can_continue' => false,
            'can_move_to_next_stage' => false,
            'is_process_completed' => $completed,
            'action_required' => 'none',
            'message' => '',
        ];
        if (self::hasPendingCvApproval($mapping)) {

            $response['action_required'] = 'cv_approval_pending';

            $response['message'] =
                'CV approval is pending. Candidate cannot move to another stage.';

            return $response;
        }
        if ($completed) {
            $response['action_required'] = 'process_completed';
            $response['message'] = 'This recruitment process is already completed.';

            return $response;
        }

        if ($mapping->status !== 'active' || ! $mapping->pipeline
            || ! $currentStage || $currentStage->status !== 'active'
            || (int) $currentStage->pipeline_id !== (int) $mapping->pipeline_id
            || ($targetStage && ($targetStage->status !== 'active'
                || (int) $targetStage->pipeline_id !== (int) $mapping->pipeline_id))) {
            $response['action_required'] = 'movement_blocked';
            $response['message'] = 'Candidate or pipeline stage is not active or valid.';

            return $response;
        }

        // Permission and process eligibility must be checked by the caller.
        // Missing decisions default to false rather than granting access.
        foreach (['can_move', 'can_skip', 'can_continue', 'can_move_to_next_stage'] as $flag) {
            $response[$flag] = ($decision[$flag] ?? false) === true;
        }

        // A next-stage action is meaningful only if an active next stage exists.
        if ($response['can_move_to_next_stage']
            && ! self::getNextActiveStage($mapping, $currentStage)) {
            $response['can_move_to_next_stage'] = false;
        }

        // Moving to the same stage is not a stage transition.
        if (! $targetStage || (int) $targetStage->id === (int) $currentStage->id) {
            $response['can_move'] = false;
        }

        $response['action_required'] = (string) ($decision['action_required']
            ?? ($response['can_move'] || $response['can_move_to_next_stage'] ? 'none' : 'movement_blocked'));
        $response['message'] = (string) ($decision['message'] ?? '');

        return $response;
    }

    public static function updateStatus(
        CandidatePipelineMapping $mapping,
        string $newStatus,
        ?User $actor = null,
        ?string $remarks = null,
        string $sourceModule = 'pipeline',
        ?int $subjectId = null
    ): CandidatePipelineMapping {

        if (! array_key_exists(
            $newStatus,
            self::STATUSES
        )) {
            throw ValidationException::withMessages([
                'recruitment_status' => 'Invalid recruitment status.',
            ]);
        }

        $actor = $actor ?? auth()->user();

        return DB::transaction(function () use (
            $mapping,
            $newStatus,
            $actor,
            $remarks,
            $sourceModule,
            $subjectId
        ) {
            $lockedMapping =
                CandidatePipelineMapping::query()
                    ->whereKey($mapping->id)
                    ->lockForUpdate()
                    ->firstOrFail();

            $lockedMapping->loadMissing('pipeline');

            $organizationId =
                $lockedMapping->pipeline?->organization_id;

            if (
                ! $organizationId
                || (
                    $actor
                    && (int) $actor->organization_id
                        !== (int) $organizationId
                )
            ) {
                throw ValidationException::withMessages([
                    'recruitment_status' => 'Invalid recruitment organization.',
                ]);
            }
            if (self::hasPendingCvApproval($lockedMapping)) {

                throw ValidationException::withMessages([
                    'recruitment_status' => 'CV approval is pending. Recruitment status cannot be changed.',
                ]);
            }
            $oldStatus =
                $lockedMapping->recruitment_status
                ?? 'in_progress';

            $oldCompleted =
                (bool) $lockedMapping->is_process_completed;

            $isCompleted =
                self::isCompleted($newStatus);

            /*
             * Prevent completed recruitment processes
             * from being overwritten accidentally.
             *
             * Not Selected -> Rejected is allowed
             * for movement into a rejection stage.
             */
            if (
                $oldCompleted
                && $oldStatus !== $newStatus
                && ! (
                    $oldStatus === 'not_selected'
                    && $newStatus === 'rejected'
                )
            ) {
                throw ValidationException::withMessages([
                    'recruitment_status' => 'This recruitment process is already completed.',
                ]);
            }

            /*
             * Avoid duplicate status updates
             * and duplicate audit logs.
             */
            if (
                $oldStatus === $newStatus
                && $oldCompleted === $isCompleted
            ) {
                return $lockedMapping;
            }

            $completedAt = $isCompleted
                ? ($lockedMapping->process_completed_at ?? now())
                : null;

            $lockedMapping->update([
                'recruitment_status' => $newStatus,

                'is_process_completed' => $isCompleted,

                'process_completed_at' => $completedAt,

                'recruitment_status_updated_by' => $actor?->id,

                'recruitment_status_updated_at' => now(),

                'recruitment_remarks' => $remarks,
            ]);

            $auditData = [
                'candidate_pipeline_mapping_id' => $lockedMapping->id,

                'candidate_id' => $lockedMapping->candidate_id,

                'candidate_source' => $lockedMapping->candidate_source,

                'external_candidate_id' => $lockedMapping->external_candidate_id,

                'job_id' => $lockedMapping->job_id,

                'job_source' => $lockedMapping->job_source,

                'external_job_id' => $lockedMapping->external_job_id,

                'pipeline_id' => $lockedMapping->pipeline_id,

                'pipeline_stage_id' => $lockedMapping->pipeline_stage_id,

                'old_status' => $oldStatus,

                'old_status_name' => self::statusName($oldStatus),

                'new_status' => $newStatus,

                'new_status_name' => self::statusName($newStatus),

                'old_is_process_completed' => $oldCompleted,

                'is_process_completed' => $isCompleted,

                'source_module' => $sourceModule,

                'subject_id' => $subjectId,

                'remarks' => $remarks,
            ];

            /*
             * Existing ATS audit log.
             */
            AuditLogService::log(
                module: 'candidate_pipeline_mappings',
                entityType: 'candidate_pipeline_mapping',
                entityId: (int) $lockedMapping->id,
                action: 'recruitment_status_changed',
                actor: $actor,
                data: $auditData,
                organizationId: (int) $organizationId
            );

            /*
             * Existing candidate activity timeline.
             */
            try {
                CandidateActivityLogger::log(
                    $lockedMapping,
                    'recruitment_status_changed',
                    'Recruitment Status Updated',
                    self::statusName($oldStatus)
                        .' to '
                        .self::statusName($newStatus),
                    [
                        'actor_id' => $actor?->id,

                        'pipeline_stage_id' => $lockedMapping->pipeline_stage_id,

                        'subject_type' => $sourceModule,

                        'subject_id' => $subjectId,

                        'metadata' => $auditData,
                    ]
                );
            } catch (\Throwable $e) {
                Log::error(
                    'Recruitment status activity log error',
                    [
                        'mapping_id' => $lockedMapping->id,

                        'old_status' => $oldStatus,

                        'new_status' => $newStatus,

                        'error' => $e->getMessage(),
                    ]
                );
            }

            return $lockedMapping->refresh();
        });
    }

    public static function syncFromStage(
        CandidatePipelineMapping $mapping,
        PipelineStage $stage,
        ?User $actor = null,
        ?string $remarks = null
    ): CandidatePipelineMapping {

        if (
            (int) $mapping->pipeline_id
                !== (int) $stage->pipeline_id
            || (int) $mapping->pipeline_stage_id
                !== (int) $stage->id
            || $stage->status !== 'active'
        ) {
            throw ValidationException::withMessages([
                'pipeline_stage_id' => 'Invalid pipeline stage.',
            ]);
        }

        if ($stage->is_hired_stage) {

            $latestOffer =
                $mapping->offers()
                    ->orderByDesc('id')
                    ->first();

            if (
                ! $latestOffer
              || $latestOffer->status !== 'completed'
                || $latestOffer->result !== 'accepted'
            ) {
                throw ValidationException::withMessages([
                    'pipeline_stage_id' => 'Candidate offer must be accepted before hiring.',
                ]);
            }

            return self::updateStatus(
                $mapping,
                'hired',
                $actor,
                $remarks,
                'pipeline',
                (int) $stage->id
            );
        }

        if ($stage->is_rejection_stage) {
            return self::updateStatus(
                $mapping,
                'rejected',
                $actor,
                $remarks,
                'pipeline',
                (int) $stage->id
            );
        }

        /*
         * Normal stage movement must not overwrite
         * interview or offer decisions.
         *
         * Email approval will be synchronized
         * from the future company approval module.
         */
        return $mapping;
    }

    public static function syncFromInterview(
        AtsInterview $interview,
        ?User $actor = null
    ): ?CandidatePipelineMapping {

        $mapping =
            $interview->pipelineMapping()->first();

        if (! $mapping) {
            return null;
        }

        /*
         * Ignore interviews belonging to a previous
         * pipeline stage.
         */
        if (
            (int) $mapping->pipeline_id
                !== (int) $interview->pipeline_id
            || (int) $mapping->pipeline_stage_id
                !== (int) $interview->pipeline_stage_id
        ) {
            return $mapping;
        }

        /*
         * An older interview must not overwrite
         * the latest interview decision.
         */
        $latestInterviewId =
            $mapping->interviews()
                ->where(
                    'pipeline_stage_id',
                    $interview->pipeline_stage_id
                )
                ->orderByDesc('id')
                ->value('id');

        if (
            (int) $latestInterviewId
                !== (int) $interview->id
        ) {
            return $mapping;
        }

        /*
         * Interview changes must not overwrite
         * an ongoing offer process.
         */
        if (
            str_starts_with(
                $mapping->recruitment_status ?? '',
                'offer_'
            )
        ) {
            return $mapping;
        }

        $newStatus = match ($interview->status) {

            'scheduled',
            'rescheduled' => 'interview_scheduled',

            'in_progress' => 'interview_in_progress',

            'cancelled' => 'interview_cancelled',

            'no_show' => 'interview_no_show',

            'completed' => match ($interview->result) {

                'selected' => 'selected',

                'rejected' => 'not_selected',

                'next_round' => 'next_round',

                'on_hold' => 'on_hold',

                default => null,
            },

            default => null,
        };

        if (! $newStatus) {
            return $mapping;
        }
        // Automatically move rejected candidate to rejection stage.
        if (
            $interview->status === 'completed'
            && $interview->result === 'rejected'
        ) {
            return DB::transaction(function () use (
                $mapping,
                $interview,
                $actor
            ) {
                $actor = $actor ?? auth()->user();

                $mapping = CandidatePipelineMapping::query()
                    ->whereKey($mapping->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    (int) $mapping->pipeline_id !== (int) $interview->pipeline_id
                    || (int) $mapping->pipeline_stage_id !== (int) $interview->pipeline_stage_id
                ) {
                    return $mapping;
                }

                $rejectionStage = PipelineStage::query()
                    ->where('pipeline_id', $mapping->pipeline_id)
                    ->where('status', 'active')
                    ->where('is_rejection_stage', true)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->first();

                if (! $rejectionStage) {
                    throw ValidationException::withMessages([
                        'pipeline_stage_id' => 'Active rejection stage not found in this pipeline.',
                    ]);
                }

                $fromStageId = (int) $mapping->pipeline_stage_id;

                $fromStageName = $mapping->pipelineStage?->name;

                // Preserve existing interview rejection status history.
                $mapping = self::updateStatus(
                    $mapping,
                    'not_selected',
                    $actor,
                    $interview->decision_note,
                    'interview',
                    (int) $interview->id
                );

                // Move candidate to rejection stage.
                $mapping->update([
                    'pipeline_stage_id' => $rejectionStage->id,
                    'stage' => $rejectionStage->slug
                        ?: $rejectionStage->name,
                ]);

                $mapping->refresh();
                // Complete recruitment process as rejected.
                $mapping = self::syncFromStage(
                    $mapping,
                    $rejectionStage,
                    $actor,
                    $interview->decision_note
                );

                // Synchronize application with rejected stage.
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
                    'interview_id' => (int) $interview->id,
                    'from_stage_id' => $fromStageId,
                    'from_stage_name' => $fromStageName,
                    'to_stage_id' => (int) $rejectionStage->id,
                    'to_stage_name' => $rejectionStage->name,
                    'interview_result' => 'rejected',
                    'recruitment_status' => 'rejected',
                    'automatic_movement' => true,
                    'remarks' => $interview->decision_note,
                ];

                CandidateActivityLogger::log(
                    $mapping,
                    'stage_moved',
                    'Moved to '.$rejectionStage->name,
                    'Candidate automatically moved to rejection stage after interview rejection.',
                    [
                        'actor_id' => $actor?->id,
                        'pipeline_stage_id' => $rejectionStage->id,
                        'from_stage_id' => $fromStageId,
                        'to_stage_id' => $rejectionStage->id,
                        'subject_type' => 'interview',
                        'subject_id' => $interview->id,
                        'metadata' => $activityData,
                    ]
                );

                AuditLogService::log(
                    module: 'candidate_pipeline_mappings',
                    entityType: 'candidate_pipeline_mapping',
                    entityId: (int) $mapping->id,
                    action: 'stage_moved',
                    actor: $actor,
                    data: $activityData,
                    organizationId: (int) $mapping->pipeline->organization_id
                );

                return $mapping->refresh();
            });
        }

        return DB::transaction(function () use (
            $mapping,
            $newStatus,
            $actor,
            $interview
        ) {

            $mapping = CandidatePipelineMapping::query()
                ->whereKey($mapping->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                (int) $mapping->pipeline_id !== (int) $interview->pipeline_id
                || (int) $mapping->pipeline_stage_id !== (int) $interview->pipeline_stage_id
                || $mapping->status !== 'active'
                || $mapping->is_process_completed
                || str_starts_with(
                    $mapping->recruitment_status ?? '',
                    'offer_'
                )
            ) {
                return $mapping;
            }

            $latestInterviewId = $mapping->interviews()
                ->where('pipeline_id', $mapping->pipeline_id)
                ->where('pipeline_stage_id', $interview->pipeline_stage_id)
                ->latest('id')
                ->value('id');

            if ((int) $latestInterviewId !== (int) $interview->id) {
                return $mapping;
            }

            $mapping = self::updateStatus(
                $mapping,
                $newStatus,
                $actor,
                $interview->decision_note,
                'interview',
                (int) $interview->id
            );

            /*
            |--------------------------------------------------------------------------
            | Automatic Movement After Interview Selection
            |--------------------------------------------------------------------------
            */

            if (
                $interview->status === 'completed'
                && $interview->result === 'selected'
            ) {
                return self::moveToNextStage(
                    $mapping,
                    (int) $interview->pipeline_stage_id,
                    $actor,
                    $interview->decision_note,
                    'interview',
                    (int) $interview->id
                );
            }

            return $mapping;
        });
    }

    public static function syncFromOffer(
        AtsOffer $offer,
        ?User $actor = null,
        ?string $remarks = null
    ): ?CandidatePipelineMapping {

        $mapping =
            $offer->pipelineMapping()->first();

        if (! $mapping) {
            return null;
        }

        /*
         * Prevent older offers from overwriting
         * the latest offer status.
         */
        $latestOfferId =
            $mapping->offers()
                ->orderByDesc('id')
                ->value('id');

        if (
            (int) $latestOfferId
                !== (int) $offer->id
        ) {
            return $mapping;
        }

        $newStatus = match ($offer->result) {

            'accepted' => 'offer_accepted',

            'declined' => 'offer_declined',

            'withdrawn' => 'offer_withdrawn',

            'expired' => 'offer_expired',

            default => match ($offer->status) {

                'draft' => 'offer_created',

                'in_progress' => 'offer_sent',

                default => null,
            },
        };

        if (! $newStatus) {
            return $mapping;
        }
        if (
            $offer->status === 'completed'
            && $offer->result === 'accepted'
        ) {
            return DB::transaction(function () use (
                $mapping,
                $offer,
                $actor,
                $remarks
            ) {
                $mapping = CandidatePipelineMapping::query()
                    ->lockForUpdate()
                    ->findOrFail($mapping->id);

                $actor = $actor ?? auth()->user();

                if (
                    $mapping->is_process_completed
                    && $mapping->recruitment_status === 'hired'
                ) {
                    return $mapping;
                }

                $currentStage = $mapping->pipelineStage;

                if (
                    ! $currentStage
                    || ! $currentStage->is_offer_stage
                    || (int) $offer->pipeline_stage_id !== (int) $currentStage->id
                ) {
                    throw ValidationException::withMessages([
                        'pipeline_stage_id' => 'Candidate must be in the offer stage.',
                    ]);
                }

                $hiredStage = $mapping->pipeline
                    ->stages()
                    ->where('status', 'active')
                    ->where('is_hired_stage', true)
                    ->where('sort_order', '>', $currentStage->sort_order)
                    ->orderBy('sort_order')
                    ->first();

                if (! $hiredStage) {
                    throw ValidationException::withMessages([
                        'pipeline_stage_id' => 'No active hired stage configured after the offer stage.',
                    ]);
                }

                $mapping = self::updateStatus(
                    $mapping,
                    'offer_accepted',
                    $actor,
                    $remarks ?? $offer->decision_note,
                    'offer',
                    (int) $offer->id
                );

                $mapping->update([
                    'pipeline_stage_id' => $hiredStage->id,
                    'stage' => $hiredStage->slug,
                    'status' => 'active',
                ]);
                $mapping = self::syncFromStage(
                    $mapping->refresh(),
                    $hiredStage,
                    $actor,
                    $remarks ?? $offer->decision_note
                );

                // Synchronize application with hired stage.
                app(CandidateApplicationService::class)->sync($mapping);

                $data = [
                    'offer_id' => (int) $offer->id,
                    'from_stage_id' => (int) $currentStage->id,
                    'from_stage_name' => $currentStage->name,
                    'to_stage_id' => (int) $hiredStage->id,
                    'to_stage_name' => $hiredStage->name,
                    'automatic_movement' => true,
                    'recruitment_status' => 'hired',
                ];

                CandidateActivityLogger::log(
                    $mapping,
                    'stage_moved',
                    'Moved to '.$hiredStage->name,
                    'Candidate automatically moved after offer acceptance.',
                    [
                        'actor_id' => $actor?->id,
                        'pipeline_stage_id' => $hiredStage->id,
                        'from_stage_id' => $currentStage->id,
                        'to_stage_id' => $hiredStage->id,
                        'subject_type' => 'offer',
                        'subject_id' => $offer->id,
                        'metadata' => $data,
                    ]
                );

                AuditLogService::log(
                    module: 'candidate_pipeline_mappings',
                    entityType: 'candidate_pipeline_mapping',
                    entityId: (int) $mapping->id,
                    action: 'stage_moved',
                    actor: $actor,
                    data: $data,
                    organizationId: (int) $mapping->pipeline->organization_id
                );

                return $mapping->refresh();
            });
        }

        return self::updateStatus(
            $mapping,
            $newStatus,
            $actor,
            $remarks,
            'offer',
            (int) $offer->id
        );
    }

    public static function format(
        CandidatePipelineMapping $mapping
    ): array {

        $mapping->loadMissing(
            'recruitmentStatusUpdatedBy'
        );

        $status =
            $mapping->recruitment_status
            ?? 'in_progress';

        $updatedBy =
            $mapping->recruitmentStatusUpdatedBy;

        return [
            'recruitment_status' => $status,

            'recruitment_status_name' => self::statusName($status),

            'is_process_completed' => (bool) $mapping->is_process_completed,

           'process_completed_at' => filled($mapping->process_completed_at)
    ? \Carbon\Carbon::parse(
        $mapping->process_completed_at
    )->format('Y-m-d H:i:s')
    : null,

            'recruitment_status_updated_by' => $updatedBy
                    ? [
                        'id' => (int) $updatedBy->id,

                        'name' => trim(
                            ($updatedBy->first_name ?? '')
                            .' '
                            .($updatedBy->last_name ?? '')
                        ),
                    ]
                    : null,
'recruitment_status_updated_at' => filled($mapping->recruitment_status_updated_at)
    ? \Carbon\Carbon::parse(
        $mapping->recruitment_status_updated_at
    )->format('Y-m-d H:i:s')
    : null,

            'recruitment_remarks' => $mapping->recruitment_remarks,
        ];
    }
}
