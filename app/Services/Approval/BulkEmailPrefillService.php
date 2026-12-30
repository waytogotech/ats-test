<?php

namespace App\Services\Approval;

use App\Models\Approval\AtsEmailApprovalBatchItem;
use App\Models\Approval\AtsEmailPrefillRequest;
use App\Models\Approval\AtsEmailPrefillRequestItem;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\User;
use App\Services\AtsNotificationService;
use App\Services\Candidates\CandidateJobTrackerService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BulkEmailPrefillService
{
    protected BulkEmailApprovalTrackerService $tracker;

    public function __construct(
        BulkEmailApprovalTrackerService $tracker
    ) {
        $this->tracker = $tracker;
    }

    /*
    |--------------------------------------------------------------------------
    | Candidate Readiness
    |--------------------------------------------------------------------------
    */

    public function getCandidateReadiness(
        CandidatePipelineMapping $mapping,
        array $selectedFields,
        array $manualValues,
        callable $resumeResolver
    ): array {

        $review = $this->tracker->buildCandidateReview(
            $mapping,
            $selectedFields,
            $manualValues
        );

        $fieldMaster = collect(
            $this->tracker->fieldMaster()
        )->keyBy('key');

        $missingFields = collect(
            $review['missing_fields']
        )->map(function ($key) use ($fieldMaster) {

            return [
                'key' => $key,
                'label' => $fieldMaster[$key]['label'],
                'source' => $fieldMaster[$key]['source'],
            ];

        })->values();

        $systemMissingCount = $missingFields
            ->where('source', 'database')
            ->count();

        $manualMissingCount = $missingFields
            ->where('source', 'manual')
            ->count();

        $resumeAvailable = true;
        $resumeUrl = null;
        $resumeError = null;

        try {

            $resumeUrl = $resumeResolver($mapping);

            $resumeAvailable = filled($resumeUrl);

        } catch (ValidationException $e) {

            $resumeAvailable = false;
            $resumeError = collect($e->errors())->flatten()->first();
        }

        $isReady = $review['can_submit']
            && $resumeAvailable;

        return [
            'candidate_pipeline_mapping_id' => (int) $mapping->id,

            'full_name' => $mapping->candidate_source === 'workassist_candidate'
                ? ($review['tracker']['full_name'] ?? null)
                : $mapping->candidate?->full_name,

            'tracker' => $review['tracker'],

            'missing_fields' => $missingFields->all(),

            'missing_fields_count' => $missingFields->count(),

            'system_missing_fields_count' => $systemMissingCount,

            'manual_missing_fields_count' => $manualMissingCount,

            'field_errors' => $review['field_errors'],

            'resume_available' => $resumeAvailable,

            'resume_error' => $resumeError,
            'resume_url' => $resumeUrl,

            'is_ready' => $isReady,

            'cv_status' => $isReady ? 'Ready' : 'Pending',

            'can_submit' => $isReady,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Overall Preparation Summary
    |--------------------------------------------------------------------------
    */

    public function getPreparationSummary(
        Collection $candidates,
        bool $canSendEmailApproval,
        bool $partialPreparation = false
    ): array {

        if ($partialPreparation) {

            $submitted = $candidates->filter(
                fn ($row) => $row['is_submitted'] ?? false
            );

            $remaining = $candidates->reject(
                fn ($row) => $row['is_submitted'] ?? false
            )->values();

            $summary = $this->getPreparationSummary(
                $remaining,
                $canSendEmailApproval
            );

            $summary['total_candidates'] =
                $candidates->count();

            $summary['submitted_candidates_count'] =
                $submitted->count();

            $summary['remaining_candidates_count'] =
                $remaining->count();

            $summary['ready_to_send_count'] =
                $summary['ready_candidates_count'];

            $summary['all_candidates_submitted'] =
                $candidates->isNotEmpty()
                && $remaining->isEmpty();

            $summary['all_candidates_ready'] =
                $candidates->isNotEmpty()
                && $summary['pending_candidates_count'] === 0;

            $summary['can_submit'] =
                $canSendEmailApproval
                && $summary['ready_to_send_count'] > 0;

            return $summary;
        }

        $totalCandidates = $candidates->count();

        $readyCandidates = $candidates
            ->where('is_ready', true)
            ->count();

        $pendingCandidates =
            $totalCandidates - $readyCandidates;

        $allCandidatesReady =
            $totalCandidates > 0
            && $pendingCandidates === 0;

        return [
            'total_candidates' => $totalCandidates,

            'ready_candidates_count' => $readyCandidates,

            'pending_candidates_count' => $pendingCandidates,

            'total_missing_fields_count' => (int) $candidates->sum(
                'missing_fields_count'
            ),

            'system_missing_fields_count' => (int) $candidates->sum(
                'system_missing_fields_count'
            ),

            'manual_missing_fields_count' => (int) $candidates->sum(
                'manual_missing_fields_count'
            ),

            'missing_resume_count' => $candidates
                ->where('resume_available', false)
                ->count(),

            'all_candidates_ready' => $allCandidatesReady,

            'can_request_missing_data' => $canSendEmailApproval
                && $pendingCandidates > 0,

            'can_send_email_approval' => $canSendEmailApproval,

            'can_submit' => $canSendEmailApproval
                && $allCandidatesReady,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Manual Tracker Values
    |--------------------------------------------------------------------------
    */

    public function validateManualValues(
        array $manualValues,
        array $selectedFields
    ): array {

        $allowedFields = array_intersect(
            array_keys(
                BulkEmailApprovalTrackerService::MANUAL_FIELDS
            ),
            $selectedFields
        );

        foreach ($manualValues as $key => $value) {

            if (! in_array(
                $key,
                $allowedFields,
                true
            )) {

                throw ValidationException::withMessages([
                    'manual_values.'.$key => 'This tracker field is not editable or selected.',
                ]);
            }

            if (
                $value !== null
                && (
                    ! is_string($value)
                    || mb_strlen($value) > 5000
                )
            ) {

                throw ValidationException::withMessages([
                    'manual_values.'.$key => 'Invalid manual tracker value.',
                ]);
            }
        }

        return $manualValues;
    }

    /*
    |--------------------------------------------------------------------------
    | Save Preparation & Request Missing Data
    |--------------------------------------------------------------------------
    |
    | Mappings must be validated by the existing controller before calling
    | this method. Controller must reuse its existing sourcing and resume
    | resolver functions.
    |
    */

    public function createRequest(
        User $user,
        Collection $mappings,
        int $pipelineStageId,
        array $selectedFields,
        array $manualValues,
        callable $sourcingResolver,
        callable $resumeResolver
    ): AtsEmailPrefillRequest {

        if ($mappings->isEmpty()) {

            throw ValidationException::withMessages([
                'candidate_pipeline_mapping_ids' => 'Please select at least one candidate.',
            ]);
        }

        $first = $mappings->first();

        if (
            ! AtsJobInternalRecruiterResponsibility::canSendEmailApproval(
                $user,
                (int) $first->job_id
            )
        ) {

            throw new AuthorizationException(
                'You are not authorized to request email prefill.'
            );
        }

        $selectedFields =
            $this->tracker->normalizeSelectedFields(
                $selectedFields
            );

        return DB::transaction(function () use (
            $user,
            $mappings,
            $first,
            $pipelineStageId,
            $selectedFields,
            $manualValues,
            $sourcingResolver,
            $resumeResolver
        ) {

            // Serialize preparation creation for the same job.
            $first->job()
                ->lockForUpdate()
                ->firstOrFail();

            $jobSnapshot =
                $this->tracker->buildJobSnapshot($first);

            $mappingIds = $mappings
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values();

            $openRequests = AtsEmailPrefillRequest::query()
                ->where('organization_id', $user->organization_id)
                ->where('job_id', $first->job_id)
                ->where('job_source', $first->job_source)
                ->where('external_job_id', $first->external_job_id)
                ->where('pipeline_id', $first->pipeline_id)
                ->where('pipeline_stage_id', $pipelineStageId)
                ->where('status', 'open')
                ->whereHas('items', function ($query) use (
                    $mappingIds
                ) {

                    $query->whereIn(
                        'candidate_pipeline_mapping_id',
                        $mappingIds
                    );

                })
                ->with('items')
                ->lockForUpdate()
                ->get();

            $prefill = null;

            if ($openRequests->isNotEmpty()) {

                $existing = $openRequests->first();

                $existingIds = $existing->items
                    ->pluck('candidate_pipeline_mapping_id')
                    ->sort()
                    ->values()
                    ->all();

                if (
                    $openRequests->count() !== 1
                    || $existingIds !== $mappingIds
                        ->sort()->values()->all()
                ) {

                    throw ValidationException::withMessages([
                        'candidate_pipeline_mapping_ids' => 'Some candidates already belong to another open prefill request.',
                    ]);
                }

                $prefill = $existing;

                if (collect($prefill->selected_fields)->sort()->values()->all() !== collect($selectedFields)->sort()->values()->all()) {
                    throw ValidationException::withMessages(['selected_fields' => 'Preparation fields are locked.']);
                }
            }

            if (! $prefill) {

                $prefill = AtsEmailPrefillRequest::create([
                    'organization_id' => $user->organization_id,

                    'company_id' => $jobSnapshot['company_id'],

                    'job_id' => $first->job_id,

                    'job_source' => $first->job_source,

                    'external_job_id' => $first->external_job_id,

                    'pipeline_id' => $first->pipeline_id,

                    'pipeline_stage_id' => $pipelineStageId,

                    'selected_fields' => $selectedFields,

                    'requested_by' => $user->id,

                    'requested_at' => now(),

                    'status' => 'open',
                ]);
            }

            $pendingRecruiters = [];
            $hasPending = false;

            foreach ($mappings as $mapping) {

                $mappingId = (int) $mapping->id;

                $sourcing =
                    $sourcingResolver($mapping);

                $sourcedBy = (int) (
                    $sourcing['id'] ?? 0
                );

                if (
                    $sourcedBy <= 0
                    || ! User::query()
                        ->whereKey($sourcedBy)
                        ->where(
                            'organization_id',
                            $user->organization_id
                        )->exists()
                ) {

                    throw ValidationException::withMessages([
                        'candidates.'.$mappingId => 'Valid sourcing recruiter not found.',
                    ]);
                }

                $item = $prefill->items()
                    ->where(
                        'candidate_pipeline_mapping_id',
                        $mappingId
                    )
                    ->lockForUpdate()
                    ->first();

                $incomingValues =
                    $this->validateManualValues(
                        $manualValues[$mappingId] ?? [],
                        $selectedFields
                    );

                $savedValues = array_replace(
                    array_intersect_key($item?->manual_values ?? [], array_flip($selectedFields)),
                    $incomingValues
                );

                $readiness =
                    $this->getCandidateReadiness(
                        $mapping,
                        $selectedFields,
                        $savedValues,
                        $resumeResolver
                    );

                $hasPending = $hasPending || ! $readiness['is_ready'];
                $shouldNotify =
                    ! $readiness['is_ready']
                    && (
                        ! $item
                        || ! $item->requested_at
                        || (int) $item->sourced_by !== $sourcedBy
                    );

                if (! $item) {

                    $item = $prefill->items()->create([
                        'candidate_pipeline_mapping_id' => $mappingId,

                        'sourced_by' => $sourcedBy,

                        'manual_values' => $savedValues,

                        'initial_missing_fields' => array_column(
                            $readiness['missing_fields'],
                            'key'
                        ),

                        'initial_resume_missing' => ! $readiness['resume_available'],

                        'requested_at' => $shouldNotify ? now() : null,

                        'updated_by' => $user->id,
                    ]);

                } else {

                    $item->update([
                        'sourced_by' => $sourcedBy,

                        'manual_values' => $savedValues,

                        'requested_at' => $shouldNotify
                                ? now()
                                : $item->requested_at,

                        'updated_by' => $user->id,
                    ]);
                }

                if ($shouldNotify) {

                    $pendingRecruiters[$sourcedBy][] =
                        $mappingId;
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Recruiter-wise Consolidated Notification
            |--------------------------------------------------------------------------
            */

            if (! $hasPending && ! $openRequests->count()) {
                throw ValidationException::withMessages(['candidates' => 'All candidates are ready; no missing data request is needed.']);
            }

            foreach (
                $pendingRecruiters as $recruiterId => $ids
            ) {

                $count = count($ids);

                $notification = AtsNotificationService::send(
                    userId: (int) $recruiterId,

                    module: 'email_approval',

                    process: 'email_prefill',

                    type: 'missing_data_request',

                    title: 'Email Prefill Request',

                    message: $count
                        .' candidate(s) require missing data for '
                        .$jobSnapshot['job_title'].'.',

                    entityType: 'email_prefill_request',

                    entityId: (int) $prefill->id,

                    data: [
                        'prefill_request_id' => (int) $prefill->id,

                        'job_id' => (int) $prefill->job_id,

                        'pending_candidates_count' => $count,

                        'candidate_pipeline_mapping_ids' => $ids,

                        'is_reminder' => false,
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
                        'notification' => 'Unable to notify sourcing recruiter.',
                    ]);
                }
            }

            return $prefill->fresh([
                'items',
                'requester',
            ]);

        }, 3);
    }

    /*
    |--------------------------------------------------------------------------
    | My Email Prefill Query
    |--------------------------------------------------------------------------
    */

    public function myRequestsQuery(User $user)
    {
        return AtsEmailPrefillRequest::query()
            ->where(
                'organization_id',
                $user->organization_id
            )
            ->whereHas('items', function ($query) use (
                $user
            ) {

                $query
                    ->where('sourced_by', $user->id)
                    ->whereNotNull('requested_at');

            })
            ->with([
                'requester',

                'items' => function ($query) use ($user) {

                    $query
                        ->where('sourced_by', $user->id)
                        ->whereNotNull('requested_at');
                },
            ])
            ->latest('id');
    }

    /*
    |--------------------------------------------------------------------------
    | Save Recruiter Manual Values
    |--------------------------------------------------------------------------
    */
    public function submittedMappingIds(
        AtsEmailPrefillRequest $prefill
    ): array {

        if (! $prefill->email_approval_batch_id) {
            return [];
        }

        return AtsEmailApprovalBatchItem::query()
            ->where(
                'batch_id',
                $prefill->email_approval_batch_id
            )
            ->pluck('candidate_pipeline_mapping_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function updateManualValues(
        User $user,
        int $requestId,
        int $mappingId,
        array $manualValues,
        array $trackerValues = []
    ): AtsEmailPrefillRequestItem {

        return DB::transaction(function () use (
            $user,
            $requestId,
            $mappingId,
            $manualValues,
            $trackerValues
        ) {

            $prefill = AtsEmailPrefillRequest::query()
                ->where(
                    'organization_id',
                    $user->organization_id
                )
                ->where('status', 'open')
                ->lockForUpdate()
                ->findOrFail($requestId);

            $item = $prefill->items()
                ->where(
                    'candidate_pipeline_mapping_id',
                    $mappingId
                )
                ->lockForUpdate()
                ->firstOrFail();

            $canManage =
                AtsJobInternalRecruiterResponsibility::canSendEmailApproval(
                    $user,
                    (int) $prefill->job_id
                );

            $isAssignedRecruiter =
                (int) $item->sourced_by === (int) $user->id
                && $item->requested_at !== null;

            if (! $canManage && ! $isAssignedRecruiter) {

                throw new AuthorizationException(
                    'You are not authorized to update this candidate.'
                );
            }

            if (in_array(
                $mappingId,
                $this->submittedMappingIds($prefill),
                true
            )) {
                throw ValidationException::withMessages([
                    'candidate_pipeline_mapping_id' => 'This candidate has already been submitted for email approval.',
                ]);
            }
            $manualValues =
                $this->validateManualValues(
                    $manualValues,
                    $prefill->selected_fields
                );
            if ($trackerValues !== []) {

                $mapping = $item->mapping()
                    ->where('job_id', $prefill->job_id)
                    ->firstOrFail();

                app(CandidateJobTrackerService::class)
                    ->fillMissingEmailPrefillProfile(
                        $user,
                        $mapping,
                        $prefill->selected_fields,
                        $trackerValues
                    );
            }

            $item->update([
                'manual_values' => array_replace(
                    $item->manual_values ?? [],
                    $manualValues
                ),

                'updated_by' => $user->id,
            ]);

            return $item->fresh();

        }, 3);
    }
}
