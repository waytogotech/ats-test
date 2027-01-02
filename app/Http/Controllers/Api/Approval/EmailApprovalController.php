<?php

namespace App\Http\Controllers\Api\Approval;

use App\Http\Controllers\Api\Pipeline\PipelineController;
use App\Http\Controllers\Controller;
use App\Mail\AtsEmailApprovalMail;
use App\Models\Approval\AtsEmailApproval;
use App\Models\Approval\AtsEmailApprovalRecipient;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Candidates\CandidateResume;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\Job\JobBasicDetail;
use App\Models\Pipeline\JobPipelineMapping;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use App\Services\AtsNotificationService;
use App\Services\AuditLogService;
use App\Services\CandidateActivityLogger;
use App\Services\Pipeline\CandidateRecruitmentStatusService;
use App\Services\CandidateApplicationService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EmailApprovalController extends Controller
{
    private function resolveResumeAttachment($mapping): array
    {
        abort_unless(
            $mapping->candidate_source === 'ats_candidate',
            422,
            'Resume attachment source is not configured for this candidate.'
        );

        $resume = CandidateResume::query()
            ->where('candidate_id', $mapping->candidate_id)
            ->latest('id')
            ->first();

        abort_unless(
            $resume && $resume->file_path,
            422,
            'Candidate resume not found.'
        );

        $relativePath = parse_url(
            $resume->file_path,
            PHP_URL_PATH
        );

        $relativePath = ltrim((string) $relativePath, '/');

        while (str_starts_with($relativePath, 'storage/')) {
            $relativePath = substr(
                $relativePath,
                strlen('storage/')
            );
        }

        $expectedPrefix = 'candidate-resumes/'
            .$mapping->pipeline->organization_id.'/'
            .$mapping->candidate_id.'/';

        abort_unless(
            str_starts_with($relativePath, $expectedPrefix)
            && ! str_contains($relativePath, '..')
            && ! str_contains($relativePath, '\\'),
            422,
            'Invalid candidate resume path.'
        );

        abort_unless(
            Storage::disk('public')->exists($relativePath),
            422,
            'Candidate resume file not found in storage.'
        );

        return [
            'path' => Storage::disk('public')->path($relativePath),
            'name' => basename(
                $resume->file_name ?: $relativePath
            ),
        ];
    }

    public function recipients(Request $request)
    {
        try {
            $user = $request->user();

            $validator = Validator::make(
                $request->all(),
                [
                    'candidate_pipeline_mapping_id' => 'required|integer|min:1',
                    'pipeline_stage_id' => 'required|integer|min:1',
                ]
            );

            if ($validator->fails()) {
                return response()->json(
                    data_res(
                        422,
                        'Invalid data provided.',
                        $validator->errors()
                    ),
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Candidate Pipeline Mapping
            |--------------------------------------------------------------------------
            */

            $mapping = CandidatePipelineMapping::query()
                ->with([
                    'pipeline',
                    'job.companyDetail.company.internalOwners',
                    'job.companyDetail.company.hrContacts',
                ])
                ->whereHas('pipeline', function ($query) use ($user) {
                    $query->where(
                        'organization_id',
                        $user->organization_id
                    );
                })
                ->where('status', 'active')
                ->find($request->candidate_pipeline_mapping_id);

            if (! $mapping) {
                return response()->json(
                    data_res(
                        404,
                        'Candidate pipeline mapping not found.',
                        null
                    ),
                    404
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Completed Recruitment Validation
            |--------------------------------------------------------------------------
            */

            if ($mapping->is_process_completed) {
                return response()->json(
                    data_res(
                        422,
                        'This recruitment process is already completed.',
                        null
                    ),
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Email Approval Stage
            |--------------------------------------------------------------------------
            */

            $stage = PipelineStage::query()
                ->where('id', $request->pipeline_stage_id)
                ->where('pipeline_id', $mapping->pipeline_id)
                ->where('status', 'active')
                ->where(function ($q) {
                    $q->where('is_email_approval_stage', true)->orWhere('requires_email_approval', true)->orWhere('requires_email_approval_completion', true)->orWhere('slug', 'email_approval');
                })
                ->first();

            if (! $stage) {
                return response()->json(
                    data_res(
                        422,
                        'Invalid email approval stage.',
                        null
                    ),
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve Job
            |--------------------------------------------------------------------------
            */

            if (! in_array(
                $mapping->job_source,
                [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ],
                true
            )) {
                return response()->json(
                    data_res(
                        422,
                        'ATS company mapping is required for email approval.',
                        null
                    ),
                    422
                );
            }

            $job = $mapping->job;

            if (! $job) {
                return response()->json(
                    data_res(
                        404,
                        'Job not found.',
                        null
                    ),
                    404
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Job Access Validation
            |--------------------------------------------------------------------------
            */

            if (! $user->hasRole('super-admin')) {

                $hasAccess = in_array(
                    (int) $job->recruiter_id,
                    array_map('intval', $user->visibleUserIds()),
                    true
                ) || (int) $mapping->created_by === (int) $user->id;

                if (! $hasAccess) {
                    return response()->json(
                        data_res(
                            403,
                            'You are not authorized to access this email approval.',
                            null
                        ),
                        403
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve Company
            |--------------------------------------------------------------------------
            */

            $company = $job->companyDetail?->company;

            if (! $company) {
                return response()->json(
                    data_res(
                        422,
                        'Company is not mapped with this job.',
                        null
                    ),
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Internal Owners
            |--------------------------------------------------------------------------
            */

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

                        'mobile_number' => $owner->mobile_number,

                        'profile_image' => $owner->avatar_url,

                        'status' => $owner->status,
                    ];
                })
                ->unique('id')
                ->sortBy('name')
                ->values();

            /*
            |--------------------------------------------------------------------------
            | External HR Contacts
            |--------------------------------------------------------------------------
            */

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

                        'profile_image' => $hr->profile_photo_path
                            ? asset(
                                'storage/'.$hr->profile_photo_path
                            )
                            : null,

                        'status' => $hr->status,
                    ];
                })
                ->unique('id')
                ->sortBy('name')
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Response
            |--------------------------------------------------------------------------
            */

            return response()->json(
                data_res(
                    200,
                    'Email approval recipients fetched successfully.',
                    [
                        'candidate_pipeline_mapping_id' => $mapping->id,

                        'candidate_id' => $mapping->candidate_id,

                        'external_candidate_id' => $mapping->external_candidate_id,

                        'candidate_source' => $mapping->candidate_source,

                        'job_id' => $mapping->job_id,

                        'external_job_id' => $mapping->external_job_id,

                        'job_source' => $mapping->job_source,

                        'job_title' => $job->job_title,

                        'pipeline_id' => $mapping->pipeline_id,

                        'pipeline_stage' => [
                            'id' => $stage->id,
                            'name' => $stage->name,
                            'is_required' => (bool) $stage->is_required,
                            'is_email_approval_stage' => true,
                        ],

                        'company' => [
                            'id' => $company->id,
                            'name' => $company->company_name,
                        ],

                        'internal_owners' => $internalOwners,

                        'external_hr' => $externalHr,

                        'internal_owners_count' => $internalOwners->count(),

                        'external_hr_count' => $externalHr->count(),

                        'total_recipients' => $internalOwners->count()
                            + $externalHr->count(),

                        'can_skip' => $this->canSkipEmailApproval($mapping, $stage),

                        'can_send_email' => $internalOwners->isNotEmpty()
                            || $externalHr->isNotEmpty(),
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'Email approval recipients error: '.$e->getMessage()
            );

            return response()->json(
                data_res(
                    500,
                    'Unable to fetch email approval recipients.',
                    null
                ),
                500
            );
        }
    }

    public function context(Request $request)
    {
        try {

            // Bulk items are read first; unsent/legacy single records fall back below.
            $bulkResponse = app(BulkEmailApprovalController::class)
                ->pipelineCandidateContext($request);

            if ($bulkResponse !== null) {
                return $bulkResponse;
            }

            /*
            |--------------------------------------------------------------------------
            | Existing Recipient and Access Validation
            |--------------------------------------------------------------------------
            */

            $response = $this->recipients($request);

            if ($response->getStatusCode() !== 200) {
                return $response;
            }

            $data = $response->getData(true)['data'];

            $user = $request->user();

            $mapping = CandidatePipelineMapping::with([
                'candidate',
                'pipelineStage',
            ])->findOrFail(
                $data['candidate_pipeline_mapping_id']
            );

            $stage = PipelineStage::where(
                'pipeline_id',
                $mapping->pipeline_id
            )->findOrFail(
                $request->pipeline_stage_id
            );

            /*
            |--------------------------------------------------------------------------
            | Existing Email Approval
            |--------------------------------------------------------------------------
            */

            $approval = AtsEmailApproval::with('recipients')
                ->where('organization_id', $user->organization_id)
                ->where('candidate_pipeline_mapping_id', $mapping->id)
                ->where('pipeline_stage_id', $stage->id)
                ->first();

            $status = $approval?->status ?? 'not_started';

            $isStarted = $approval !== null;

            $isCompleted = $status === 'completed';

            $isSkipped = $status === 'skipped';

            $isRequired = (bool) $stage->is_required;

            $isRejected = $status === 'rejected';

            $isFinalized = $isCompleted || $isSkipped || $isRejected;

            /*
            |--------------------------------------------------------------------------
            | Approval Counts
            |--------------------------------------------------------------------------
            */

            $recipients = $approval
                ? $approval->recipients
                : collect();

            $totalRecipients = $recipients->count();

            $approvedCount = $recipients
                ->where('status', 'approved')
                ->count();

            $rejectedCount = $recipients
                ->where('status', 'rejected')
                ->count();

            $pendingCount = $recipients
                ->where('status', 'pending')
                ->count();
            $condition = $approval
                ? $this->emailApprovalCondition($approval->id)
                : [
                    'mandatory_approval_count' => 0,
                    'mandatory_approved_count' => 0,
                    'mandatory_pending_count' => 0,
                    'mandatory_rejected_count' => 0,
                    'is_approval_condition_met' => false,
                ];

            $requiredCount = $condition['mandatory_approval_count'];

            $conditionMet = ! $isSkipped && ! $isRejected
                && $condition['is_approval_condition_met'];

            /*
            |--------------------------------------------------------------------------
            | Stage and Popup Validation
            |--------------------------------------------------------------------------
            */

            $isCurrentStage =
                (int) $mapping->pipeline_stage_id
                === (int) $stage->id;

            $currentStage = $mapping->pipelineStage;

            $nextStage = $currentStage
                ? PipelineStage::query()
                    ->where('pipeline_id', $mapping->pipeline_id)
                    ->where('status', 'active')
                    ->where('sort_order', '>', $currentStage->sort_order)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->first()
                : null;

            $isNextStage = $nextStage
                && (int) $nextStage->id === (int) $stage->id;

            $canEnterFromCurrentStage = $currentStage
    && CandidateRecruitmentStatusService::getStageRequirements(
        $mapping,
        $currentStage
    )['is_allowed']
    && app(PipelineController::class)->getMissingRequiredStagesForMove($mapping, $stage)->isEmpty();

            $isEditable = (
                $isCurrentStage
                || (
                    $isNextStage
                    && ! $isStarted
                    && $canEnterFromCurrentStage
                )
            )
                && $mapping->status === 'active'
                && ! $mapping->is_process_completed
                && ! $isFinalized;

            // New preparations use the bulk workflow; preserve legacy actions
            // only when an actual single-approval record already exists.
            $isNewBulkContext = ! $isStarted;
            $prefill = null;
            $canManageNewBulk = (int) $user->id === 1
                || $user->hasRole('super-admin')
                || (int) ($mapping->job?->recruiter_id ?? 0) === (int) $user->id;

            if ($isNewBulkContext) {
                $isEditable = $isEditable && $canManageNewBulk;

                $prefill = \App\Models\Approval\AtsEmailPrefillRequestItem::query()
                    ->where('candidate_pipeline_mapping_id', $mapping->id)
                    ->whereHas('request', function ($query) use ($user, $mapping, $stage) {
                        $query->where('organization_id', $user->organization_id)
                            ->where('job_id', $mapping->job_id)
                            ->where('pipeline_id', $mapping->pipeline_id)
                            ->where('pipeline_stage_id', $stage->id)
                            ->where('status', 'open');
                    })
                    ->with('request')
                    ->latest('id')
                    ->first();
            }

            $canSkip = $isEditable
                && ! $isStarted
                && $this->canSkipEmailApproval($mapping, $stage)
                && (! $isNewBulkContext || ! $isRequired);

            // Do not bypass a partially submitted preparation via Skip.
            if ($canSkip && $prefill?->request?->email_approval_batch_id) {
                $canSkip = ! app(\App\Services\Approval\BulkEmailApprovalDeliveryService::class)
                    ->isPartialBatch((int) $prefill->request->email_approval_batch_id);
            }

            $canContinue = $isEditable;

            /*
            |--------------------------------------------------------------------------
            | Existing and New Recipient Status
            |--------------------------------------------------------------------------
            */

            foreach (['internal_owners', 'external_hr'] as $key) {

                $data[$key] = collect($data[$key])
                    ->map(function ($item) use (
                        $recipients,
                        $isEditable
                    ) {

                        $existing = $recipients->first(
                            function ($recipient) use ($item) {

                                return $recipient->recipient_type
                                    === $item['recipient_type']
                                    && (int) $recipient->recipient_id
                                    === (int) $item['id'];
                            }
                        );

                        $item['approval_recipient_id'] =
                            $existing?->id;
                        $item['mandatory_approval'] =
    (int) ($existing?->mandatory_approval ?? 0);

                        $item['is_existing_recipient'] =
                            $existing !== null;

                        $item['email_status'] =
                            $existing?->email_status ?? 'not_sent';

                        $item['approval_status'] =
                            $existing?->status ?? 'not_started';

                        $item['send_count'] =
                            (int) ($existing?->send_count ?? 0);

                        $item['can_select'] =
                            $isEditable
                            && (
                                ! $existing
                                || $existing->status === 'pending'
                            );

                        $item['can_resend'] =
                            $isEditable
                            && $existing !== null
                            && $existing->status === 'pending'
                            && (int) $existing->send_count > 0;

                        return $item;

                    })->values()->all();
            }

            $hasSelectableRecipients = collect(
                array_merge(
                    $data['internal_owners'],
                    $data['external_hr']
                )
            )->contains('can_select', true);

            // Bulk approval requires at least one External HR. This is a
            // preview/permission flag, not a guarantee that tracker data is ready.
            if ($isNewBulkContext) {
                $hasSelectableRecipients = collect($data['external_hr'])
                    ->contains('can_select', true);
            }

            $data['approval_mode'] = $isNewBulkContext ? 'bulk' : 'single';
            $data['batch_id'] = null;
            $data['batch_item_id'] = null;
            $data['prefill_request_id'] = $prefill?->request_id;
            $data['prefill_status'] = $prefill?->request?->status;
            $data['selected_fields'] = $prefill?->request?->selected_fields ?? [];
            $data['can_open_tracker_preview'] = $isNewBulkContext && $isEditable;

            if ($isNewBulkContext) {
                $data['can_view_details'] = false;
                $data['can_manual_respond'] = false;
                $data['can_resend'] = false;
            }

            /*
            |--------------------------------------------------------------------------
            | Candidate Information
            |--------------------------------------------------------------------------
            */

            $data['candidate'] = [
                'id' => $mapping->candidate_id,

                'external_candidate_id' => $mapping->external_candidate_id,

                'candidate_source' => $mapping->candidate_source,

                'name' => $mapping->candidate_source === 'ats_candidate'
                        ? $mapping->candidate?->full_name
                        : null,
            ];

            /*
            |--------------------------------------------------------------------------
            | Email Approval Context
            |--------------------------------------------------------------------------
            */

            $data['email_approval_details'] = [

                'email_approval_id' => $approval?->id,

                'approval_mode' => $data['approval_mode'],
                'batch_id' => null,
                'batch_item_id' => null,
                'prefill_request_id' => $data['prefill_request_id'],

                'status' => $status,

                'is_required' => $isRequired,

                'is_current_stage' => $isCurrentStage,

                'is_email_approval_stage' => true,

                'requires_email_approval' => ! $isFinalized
                    && (! $isNewBulkContext || $canManageNewBulk),

                'requires_email_approval_completion' => ! $isFinalized,

                'is_email_approval_started' => $isStarted && ! $isSkipped,

                'is_email_approval_completed' => $isCompleted,

                'is_email_approval_rejected' => $isRejected
                    || (! $isFinalized && $condition['mandatory_rejected_count'] > 0),

                'is_email_approval_skipped' => $isSkipped,

                'show_popup' => $isEditable && ! $isStarted,

                'show_manage_popup' => $isEditable && $isStarted,

                'can_skip' => $canSkip,

                'can_continue' => $canContinue,

                'can_send_email' => $isEditable && $hasSelectableRecipients,
                'can_mark_completed' => false,

                'can_move_to_next_stage' => ($isCompleted || $isSkipped) && $isCurrentStage
                    && $this->canMoveAfterEmailApproval($mapping, $stage),

                'total_recipients' => $totalRecipients,

                'required_approval_count' => $requiredCount,
                'mandatory_approval_count' => $condition['mandatory_approval_count'],

                'mandatory_approved_count' => $condition['mandatory_approved_count'],

                'mandatory_pending_count' => $condition['mandatory_pending_count'],

                'mandatory_rejected_count' => $condition['mandatory_rejected_count'],

                'approved_count' => $approvedCount,

                'rejected_count' => $rejectedCount,

                'pending_count' => $pendingCount,

                'is_approval_condition_met' => $conditionMet,

                'validity_days' => (int) ($approval?->validity_days ?? 7),

                'approval_condition_note' => $approval?->approval_condition_note,

                'email_subject' => $approval?->email_subject,

                'email_message' => $approval?->email_message,
            ];

            /*
            |--------------------------------------------------------------------------
            | Master Data
            |--------------------------------------------------------------------------
            */

            $data['validity_days_master'] = [
                ['id' => 1, 'name' => '1 Day'],
                ['id' => 3, 'name' => '3 Days'],
                ['id' => 7, 'name' => '7 Days'],
                ['id' => 15, 'name' => '15 Days'],
                ['id' => 30, 'name' => '30 Days'],
            ];

            $data['can_skip'] = $canSkip;

            $data['can_continue'] = $canContinue;

            $data['can_send_email'] =
                $isEditable && $hasSelectableRecipients;

            // Reuse the existing context decisions; do not grant movement
            // permission for an arbitrary target from this read-only API.
            $canMoveNext = (bool) $data['email_approval_details']['can_move_to_next_stage'];
            $action = 'movement_blocked';
            $message = 'Email approval stage is not currently actionable.';

            if ($canContinue) {
                $action = $isStarted
                    ? 'manage_email_approval'
                    : 'email_approval_required';
                $message = $isStarted
                    ? 'Manage the existing email approval.'
                    : 'Continue or skip email approval if allowed.';
            } elseif ($canMoveNext) {
                $action = 'none';
                $message = 'The immediate next stage is eligible.';
            } elseif ($isFinalized) {
                $message = 'Email approval is finalized. Check the current pipeline stage and next-stage requirements.';
            }

            $data['stage_action'] = CandidateRecruitmentStatusService::getStageAction(
                $mapping,
                $stage,
                [
                    'can_move' => false,
                    'can_skip' => (bool) $canSkip,
                    'can_continue' => (bool) $canContinue,
                    'can_move_to_next_stage' => $canMoveNext,
                    'action_required' => $action,
                    'message' => $message,
                ]
            );

            return response()->json(
                data_res(
                    200,
                    'Email approval context fetched successfully.',
                    $data
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'Email approval context error: '
                .$e->getMessage()
            );

            return response()->json(
                data_res(
                    500,
                    'Unable to fetch email approval context.',
                    null
                ),
                500
            );
        }
    }

  private function runAction(callable $callback)
{
    try {
        return $callback();
    } catch (ValidationException $e) {
        return response()->json(
            data_res(
                422,
                'Invalid data provided.',
                $e->errors()
            ),
            422
        );
    } catch (HttpExceptionInterface $e) {
        return response()->json(
            data_res(
                $e->getStatusCode(),
                $e->getMessage(),
                null
            ),
            $e->getStatusCode()
        );
    } catch (\Throwable $e) {
        Log::error('Email approval action failed: '.get_class($e));

        return response()->json(
            data_res(500, 'Email approval action failed.', null),
            500
        );
    }
}

    private function ok($data, $message = 'Success')
    {
        return response()->json(data_res(200, $message, $data));
    }

    private function tokenRecipient(string $token)
    {
        return AtsEmailApprovalRecipient::where(
            'approval_token_hash',
            hash('sha256', $token)
        )->first();
    }

    private function tokenIsValid($recipient, $approval): bool
    {
        return $recipient
            && $approval
            && $recipient->status === 'pending'
            && ! $recipient->token_used_at
            && $recipient->token_expires_at
            && $recipient->token_expires_at->isFuture()
            && in_array(
                $approval->status,
                ['pending', 'in_progress'],
                true
            );
    }

    public function showResponsePage(
        Request $request,
        string $token
    ) {
        $recipient = $this->tokenRecipient($token);

        $action = $request->query('action');

        if (
            ! $this->tokenIsValid(
                $recipient,
                $recipient?->emailApproval
            )
            || ! in_array(
                $action,
                ['approved', 'rejected'],
                true
            )
        ) {
            return $this->approvalResult(
                false,
                'This approval link is invalid, expired or already used.'
            );
        }

        return response()->view(
            'email-approval.respond',
            compact('recipient', 'action', 'token')
        )
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function submitResponse(
        Request $request,
        string $token
    ) {
        $v = $request->validate([
            'status' => 'required|in:approved,rejected',

            'remarks' => 'required_if:status,rejected|nullable|string|max:4000',
        ]);

        return DB::transaction(function () use ($token, $v) {

            $initial = $this->tokenRecipient($token);

            if (! $initial) {
                return $this->approvalResult(
                    false,
                    'Invalid approval link.'
                );
            }

            $approval = AtsEmailApproval::whereKey(
                $initial->email_approval_id
            )->lockForUpdate()->first();

            $recipient = AtsEmailApprovalRecipient::whereKey(
                $initial->id
            )
                ->where(
                    'approval_token_hash',
                    hash('sha256', $token)
                )
                ->lockForUpdate()
                ->first();

            if (! $this->tokenIsValid($recipient, $approval)) {
                return $this->approvalResult(
                    false,
                    'This approval link is expired, already used or finalized.'
                );
            }

            $mapping = CandidatePipelineMapping::whereKey(
                $approval->candidate_pipeline_mapping_id
            )->first();

            if (
                ! $mapping
                || $mapping->status !== 'active'
                || $mapping->is_process_completed
                || (int) $mapping->pipeline_stage_id
                    !== (int) $approval->pipeline_stage_id
                || (int) $mapping->pipeline_id
                    !== (int) $approval->pipeline_id
            ) {
                return $this->approvalResult(
                    false,
                    'This approval stage is no longer active.'
                );
            }

            $recipient->update([
                'status' => $v['status'],

                'remarks' => $v['remarks'] ?? null,

                'reviewed_by' => null,

                'reviewed_at' => now(),

                'token_used_at' => now(),

                'response_source' => 'email',
            ]);

            $this->recordEmailApprovalEvent(
                $approval->id,
                null,
                'recipient_status_changed',
                'Email approval recipient responded',
                [
                    'recipient_row_id' => (int) $recipient->id,
                    'recipient_type' => $recipient->recipient_type,
                    'old_status' => 'pending',
                    'new_status' => $v['status'],
                    'response_source' => 'email',
                ]
            );

            /*
            |--------------------------------------------------------------------------
            | Automatic Email Approval Completion
            |--------------------------------------------------------------------------
            */

            $this->syncEmailApprovalCompletion(
                $approval->id,
                null
            );

            return $this->approvalResult(
                true,
                'Your response has been recorded successfully.',
                $v['status']
            );

        });
    }

    private function approvalResult(
        bool $success,
        string $message,
        ?string $status = null
    ) {
        return response()->view(
            'email-approval.result',
            compact('success', 'message', 'status'),
            $success ? 200 : 422
        )
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function approvals()
    {
        return DB::table('ats_email_approvals');
    }

    private function recipientRows($id)
    {
        return DB::table('ats_email_approval_recipients')->where('email_approval_id', $id);
    }

    private function emailApprovalCondition($id): array
    {
        $query = $this->recipientRows($id);

        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        $recipients = $query->get();

        $mandatoryRecipients = $recipients
            ->where('mandatory_approval', 1);

        $mandatoryCount = $mandatoryRecipients->count();

        $mandatoryApprovedCount = $mandatoryRecipients
            ->where('status', 'approved')
            ->count();

        $mandatoryPendingCount = $mandatoryRecipients
            ->where('status', 'pending')
            ->count();

        $mandatoryRejectedCount = $mandatoryRecipients
            ->where('status', 'rejected')
            ->count();

        $allEmailsSent = $recipients->isNotEmpty()
            && $recipients->every(
                fn ($recipient) => (int) $recipient->send_count > 0
            );

        $conditionMet = $recipients->isNotEmpty()
            && (
                $mandatoryCount > 0
                    ? $mandatoryApprovedCount === $mandatoryCount
                    : $allEmailsSent
            );

        return [
            'mandatory_approval_count' => $mandatoryCount,

            'mandatory_approved_count' => $mandatoryApprovedCount,

            'mandatory_pending_count' => $mandatoryPendingCount,

            'mandatory_rejected_count' => $mandatoryRejectedCount,

            'is_approval_condition_met' => $conditionMet,
        ];
    }

    private function isAutomaticEmailApprovalTarget(
        PipelineStage $stage,
        CandidatePipelineMapping $mapping
    ): bool {

        if ($stage->is_hired_stage || $stage->is_rejection_stage) {
            return false;
        }

        $requirements =
            CandidateRecruitmentStatusService::getStageRequirements(
                $mapping,
                $stage,
                false
            );

        return $requirements['is_allowed'];
    }

    private function canMoveAfterEmailApproval(
        $mapping,
        $stage
    ): bool {

        if (
            ! $mapping
            || ! $stage
            || $mapping->status !== 'active'
            || $mapping->is_process_completed
            || (int) $mapping->pipeline_stage_id !== (int) $stage->id
        ) {
            return false;
        }

        $currentRequirements =
            CandidateRecruitmentStatusService::getStageRequirements(
                $mapping,
                $stage
            );

        if (! $currentRequirements['is_allowed']) {
            return false;
        }

        $nextStage =
            CandidateRecruitmentStatusService::getNextActiveStage(
                $mapping,
                $stage
            );

        return $nextStage
            && $this->isAutomaticEmailApprovalTarget(
                $nextStage,
                $mapping
            );
    }

    private function canSkipEmailApproval(
        $mapping,
        PipelineStage $stage
    ): bool {

        if (
            $mapping->status !== 'active'
            || $mapping->is_process_completed
        ) {
            return false;
        }

        if (
            $this->approvals()
                ->where(
                    'candidate_pipeline_mapping_id',
                    $mapping->id
                )
                ->where('pipeline_stage_id', $stage->id)
                ->exists()
        ) {
            return false;
        }

        if (
            (int) $mapping->pipeline_stage_id
            === (int) $stage->id
        ) {
            return true;
        }

        $current = PipelineStage::where(
            'pipeline_id',
            $mapping->pipeline_id
        )->find($mapping->pipeline_stage_id);

        if (! $current) {
            return false;
        }

        $requirements =
            CandidateRecruitmentStatusService::getStageRequirements(
                $mapping,
                $current
            );

        if (! $requirements['is_allowed']) {
            return false;
        }

        $next =
            CandidateRecruitmentStatusService::getNextActiveStage(
                $mapping,
                $current
            );

        return $next
            && (int) $next->id === (int) $stage->id
            && app(PipelineController::class)->getMissingRequiredStagesForMove($mapping, $stage)->isEmpty();
    }

    private function moveEmailApprovalCandidate(
        $approval,
        $actor = null,
        bool $moveToNext = false
    ): bool {

        $mapping = CandidatePipelineMapping::query()
            ->whereKey($approval->candidate_pipeline_mapping_id)
            ->where('pipeline_id', $approval->pipeline_id)
            ->whereHas('pipeline', function ($query) use ($approval) {
                $query->where(
                    'organization_id',
                    $approval->organization_id
                );
            })
            ->lockForUpdate()
            ->first();

        abort_unless(
            $mapping
            && $mapping->status === 'active'
            && ! $mapping->is_process_completed,
            422,
            'Candidate pipeline is not active.'
        );

        $currentStage = PipelineStage::query()
            ->where('pipeline_id', $mapping->pipeline_id)
            ->find($mapping->pipeline_stage_id);

        $approvalStage = PipelineStage::query()
            ->where('pipeline_id', $mapping->pipeline_id)
            ->where('status', 'active')
            ->where(function ($q) {
                $q->where('is_email_approval_stage', true)->orWhere('requires_email_approval', true)->orWhere('requires_email_approval_completion', true)->orWhere('slug', 'email_approval');
            })
            ->find($approval->pipeline_stage_id);

        abort_unless(
            $currentStage && $approvalStage,
            422,
            'Invalid email approval pipeline stage.'
        );

        if ($moveToNext) {

            if (
                (int) $currentStage->id
                    !== (int) $approvalStage->id
                || ! in_array(
                    $approval->status,
                    ['completed', 'skipped'],
                    true
                )
            ) {
                return false;
            }

            $updatedMapping =
                CandidateRecruitmentStatusService::moveToNextStage(
                    $mapping,
                    (int) $approvalStage->id,
                    $actor,
                    null,
                    'email_approval',
                    (int) $approval->id
                );

            return (int) $updatedMapping->pipeline_stage_id
                !== (int) $approvalStage->id;

        } else {

            $targetStage = $approvalStage;

            if ((int) $currentStage->id === (int) $targetStage->id) {
                return false;
            }

            $nextStage = PipelineStage::query()
                ->where('pipeline_id', $mapping->pipeline_id)
                ->where('status', 'active')
                ->where('sort_order', '>', $currentStage->sort_order)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->first();

            abort_unless(
                $nextStage
                && (int) $nextStage->id === (int) $targetStage->id,
                422,
                'Email approval must be the next active stage.'
            );

            abort_if(app(PipelineController::class)->getMissingRequiredStagesForMove($mapping, $targetStage)->isNotEmpty(), 422, 'Candidate cannot skip required pipeline stages.');

            $currentRequirements =
    CandidateRecruitmentStatusService::getStageRequirements(
        $mapping,
        $currentStage
    );

            abort_if(
                ! $currentRequirements['is_allowed'],
                422,
                'Complete the current stage process before creating email approval.'
            );
        }

        $fromStageId = (int) $currentStage->id;

            $mapping->update([
            'pipeline_stage_id' => $targetStage->id,
            'stage' => $targetStage->slug,
        ]);

        // Synchronize ATS application after stage movement.
        app(CandidateApplicationService::class)->sync($mapping);

        CandidateActivityLogger::log(
            $mapping,
            'stage_moved',
            'Candidate stage moved',
            'Candidate automatically moved from '
                .$currentStage->name.' to '.$targetStage->name.'.',
            [
                'pipeline_stage_id' => $targetStage->id,
                'from_stage_id' => $fromStageId,
                'to_stage_id' => (int) $targetStage->id,
                'subject_type' => 'email_approval',
                'subject_id' => (int) $approval->id,
                'actor_id' => $actor?->id,
                'metadata' => [
                    'movement_type' => 'automatic',
                    'email_approval_id' => (int) $approval->id,
                    'from_stage_id' => $fromStageId,
                    'to_stage_id' => (int) $targetStage->id,
                ],
            ]
        );

        return true;
    }

    private function rejectEmailApprovalCandidate($approval, $actor, string $remarks): int
    {
        $mapping = CandidatePipelineMapping::query()
            ->whereKey($approval->candidate_pipeline_mapping_id)
            ->where('pipeline_id', $approval->pipeline_id)
            ->whereHas('pipeline', function ($query) use ($approval) {
                $query->where('organization_id', $approval->organization_id);
            })
            ->lockForUpdate()
            ->first();

        abort_unless(
            $mapping
            && $mapping->status === 'active'
            && ! $mapping->is_process_completed
            && (int) $mapping->pipeline_stage_id === (int) $approval->pipeline_stage_id,
            422,
            'Email approval stage is no longer active.'
        );

        $currentStage = $mapping->pipelineStage;

        abort_unless(
            $currentStage && $this->isEmailApprovalStage($currentStage),
            422,
            'Invalid email approval pipeline stage.'
        );

        $rejectionStage = PipelineStage::query()
            ->where('pipeline_id', $mapping->pipeline_id)
            ->where('status', 'active')
            ->where('is_rejection_stage', true)
            ->where('id', '!=', $currentStage->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();

        abort_unless(
            $rejectionStage,
            422,
            'Active rejection stage not found in this pipeline.'
        );

        $mapping->update([
            'pipeline_stage_id' => $rejectionStage->id,
            'stage' => $rejectionStage->slug ?: $rejectionStage->name,
        ]);

                $mapping = CandidateRecruitmentStatusService::updateStatus(
            $mapping,
            'rejected',
            $actor,
            $remarks,
            'email_approval',
            (int) $approval->id
        );

        // Synchronize rejected application.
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
            'email_approval_id' => (int) $approval->id,
            'from_stage_id' => (int) $currentStage->id,
            'from_stage_name' => $currentStage->name,
            'to_stage_id' => (int) $rejectionStage->id,
            'to_stage_name' => $rejectionStage->name,
            'recruitment_status' => 'rejected',
            'automatic_movement' => true,
            'remarks' => $remarks,
        ];

        CandidateActivityLogger::log(
            $mapping,
            'stage_moved',
            'Moved to '.$rejectionStage->name,
            'Candidate automatically moved to rejection stage after mandatory email approval rejection.',
            [
                'actor_id' => $actor?->id,
                'pipeline_stage_id' => $rejectionStage->id,
                'from_stage_id' => $currentStage->id,
                'to_stage_id' => $rejectionStage->id,
                'subject_type' => 'email_approval',
                'subject_id' => (int) $approval->id,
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
            organizationId: (int) $approval->organization_id
        );

        return (int) $rejectionStage->id;
    }

    private function syncEmailApprovalCompletion(
        $id,
        $actor = null
    ): bool {

        $approval = $this->approvals()
            ->where('id', $id)
            ->lockForUpdate()
            ->first();

        abort_unless(
            $approval,
            404,
            'Email approval not found.'
        );

        if ($approval->status === 'completed') {
            return true;
        }

        if (! in_array(
            $approval->status,
            ['pending', 'in_progress'],
            true
        )) {
            return false;
        }

        $condition = $this->emailApprovalCondition($id);

        /*
        |--------------------------------------------------------------------------
        | Synchronize Mandatory Approval Count
        |--------------------------------------------------------------------------
        */

        $requiredCount = $condition['mandatory_approval_count'];

        if (
            (int) $approval->required_approval_count
            !== $requiredCount
        ) {

            $this->approvals()
                ->where('id', $id)
                ->update([
                    'required_approval_count' => $requiredCount,
                    'updated_at' => now(),
                ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Check Automatic Completion Condition
        |--------------------------------------------------------------------------
        */

        if ($condition['mandatory_rejected_count'] > 0) {
            $rejectedRecipient = $this->recipientRows($id)
                ->where('mandatory_approval', 1)
                ->where('status', 'rejected')
                ->orderByDesc('reviewed_at')
                ->orderByDesc('id')
                ->first();

            $remarks = trim((string) ($rejectedRecipient?->remarks ?? ''));
            if ($remarks === '') {
                $remarks = 'Mandatory email approval rejected.';
            }

            $this->approvals()
                ->where('id', $id)
                ->update([
                    'status' => 'rejected',
                    'completed_by' => $actor?->id,
                    'completed_at' => now(),
                    'updated_at' => now(),
                ]);

            $rejectionStageId = $this->rejectEmailApprovalCandidate(
                $approval,
                $actor,
                $remarks
            );

            $this->recordEmailApprovalEvent(
                $id,
                $actor,
                'rejected',
                'Email approval automatically rejected',
                array_merge($condition, [
                    'completion_type' => 'automatic',
                    'rejection_stage_id' => $rejectionStageId,
                    'remarks' => $remarks,
                ])
            );

            return false;
        }

        if (! $condition['is_approval_condition_met']) {
            return false;
        }

        /*
        |--------------------------------------------------------------------------
        | Automatically Complete Email Approval
        |--------------------------------------------------------------------------
        */

        $this->approvals()
            ->where('id', $id)
            ->update([
                'status' => 'completed',

                'completed_by' => $actor?->id,

                'completed_at' => now(),

                'updated_at' => now(),
            ]);
        $approval = $this->approvals()
            ->where('id', $id)
            ->first();

        $this->moveEmailApprovalCandidate(
            $approval,
            $actor,
            true
        );

        /*
        |--------------------------------------------------------------------------
        | Activity Log, Audit Log and Notification
        |--------------------------------------------------------------------------
        */

        $this->recordEmailApprovalEvent(
            $id,
            $actor,
            'completed',
            'Email approval automatically completed',
            array_merge($condition, [
                'completion_type' => 'automatic',
            ])
        );

        return true;
    }

    private function isEmailApprovalStage(PipelineStage $stage): bool
    {
        return $stage->status === 'active' && ((bool) $stage->is_email_approval_stage || (bool) $stage->requires_email_approval || (bool) $stage->requires_email_approval_completion || $stage->slug === 'email_approval');
    }

    private function access(Request $request, $mappingId, $stageId, $editable = false)
    {
        $mapping = CandidatePipelineMapping::with(['pipeline', 'job'])->find($mappingId);
        $user = $request->user();
        abort_unless($mapping && $mapping->pipeline && (int) $mapping->pipeline->organization_id === (int) $user->organization_id, 404, 'Candidate pipeline mapping not found.');
        abort_unless($mapping->job && ($user->hasRole('super-admin') || in_array((int) $mapping->job->recruiter_id, array_map('intval', $user->visibleUserIds()), true) || (int) $mapping->created_by === (int) $user->id), 403, 'Access denied.');
        $stage = PipelineStage::where('pipeline_id', $mapping->pipeline_id)->find($stageId);
        abort_unless($stage && $this->isEmailApprovalStage($stage), 422, 'Invalid email approval stage.');
        if ($editable) {
            abort_unless($mapping->status === 'active' && ! $mapping->is_process_completed && (int) $mapping->pipeline_stage_id === (int) $stageId && $stage->status === 'active', 422, 'Stage is not editable.');
        }

        return [$mapping, $stage];
    }

    private function lockedApproval(Request $request, $id, $editable = true)
    {
        $a = $this->approvals()->where('organization_id', $request->user()->organization_id)->where('id', $id)->lockForUpdate()->first();
        abort_unless($a, 404, 'Email approval not found.');
        $this->access($request, $a->candidate_pipeline_mapping_id, $a->pipeline_stage_id, $editable);
        if ($editable) {
            abort_unless(in_array($a->status, ['pending', 'in_progress'], true), 422, 'Approval is finalized.');
        }

        return $a;
    }

    private function transaction(callable $fn)
    {
        return DB::transaction($fn);
    }

    private function details($id)
    {
        $a = $this->approvals()
            ->where('id', $id)
            ->first();

        $a->recipients = $this->recipientRows($id)
            ->get()
            ->map(function ($r) {
                unset($r->approval_token_hash);

                return $r;
            });

        $isFinalized = in_array(
            $a->status,
            ['completed', 'skipped', 'rejected'],
            true
        );

        $a->is_email_approval_stage = true;

        $a->requires_email_approval = ! $isFinalized;

        $a->requires_email_approval_completion = ! $isFinalized;

        $condition = $this->emailApprovalCondition($id);

        $a->is_email_approval_completed = $a->status === 'completed';
        $a->is_email_approval_rejected = $a->status === 'rejected'
            || (! $isFinalized && $condition['mandatory_rejected_count'] > 0);
        $a->is_email_approval_skipped = $a->status === 'skipped';
        $a->is_approval_condition_met = ! in_array($a->status, ['skipped', 'rejected'], true)
            && $condition['is_approval_condition_met'];

        /*
        |--------------------------------------------------------------------------
        | Latest Candidate Pipeline Stage
        |--------------------------------------------------------------------------
        */

        $mapping = CandidatePipelineMapping::query()
            ->with('pipelineStage')
            ->find($a->candidate_pipeline_mapping_id);

        $currentStage = $mapping?->pipelineStage;

        $isCurrentEmailApprovalStage =
            $currentStage && $this->isEmailApprovalStage($currentStage);

        $currentApproval = null;

        if ($isCurrentEmailApprovalStage && $mapping) {

            $currentApproval = $this->approvals()
                ->where(
                    'candidate_pipeline_mapping_id',
                    $mapping->id
                )
                ->where('pipeline_id', $mapping->pipeline_id)
                ->where('pipeline_stage_id', $currentStage->id)
                ->first();
        }

        $currentStageFinalized = in_array(
            $currentApproval?->status,
            ['completed', 'skipped', 'rejected'],
            true
        );

        $currentCondition = $currentApproval
            ? $this->emailApprovalCondition($currentApproval->id)
            : null;

        $a->is_current_stage = $mapping
            && (int) $mapping->pipeline_stage_id
                === (int) $a->pipeline_stage_id;

        $a->recruitment_status = $mapping?->recruitment_status;
        $a->is_process_completed = (bool) ($mapping?->is_process_completed ?? false);
        $a->is_rejected = $mapping?->recruitment_status === 'rejected';

        $a->can_mark_completed = false;

        $a->can_move_to_next_stage =
            in_array($a->status, ['completed', 'skipped'], true) && $a->is_current_stage
            && $this->canMoveAfterEmailApproval($mapping, $currentStage);

        $a->current_pipeline_stage = $currentStage
            ? [
                'id' => (int) $currentStage->id,

                'name' => $currentStage->name,

                'sort_order' => (int) $currentStage->sort_order,

                'is_required' => (bool) $currentStage->is_required,

                'is_rejection_stage' => (bool) $currentStage->is_rejection_stage,

                'is_email_approval_stage' => $isCurrentEmailApprovalStage,

                'requires_email_approval' => $isCurrentEmailApprovalStage
                    && ! $currentStageFinalized,

                'requires_email_approval_completion' => $isCurrentEmailApprovalStage
                    && ! $currentStageFinalized,

                'is_email_approval_completed' => $isCurrentEmailApprovalStage
                    && $currentApproval?->status === 'completed',

                'is_email_approval_rejected' => $isCurrentEmailApprovalStage
                    && ($currentApproval?->status === 'rejected'
                        || (! $currentStageFinalized
                            && ($currentCondition['mandatory_rejected_count'] ?? 0) > 0)),

                'is_email_approval_skipped' => $isCurrentEmailApprovalStage
                    && $currentApproval?->status === 'skipped',

                'is_approval_condition_met' => $isCurrentEmailApprovalStage
                    && ! in_array($currentApproval?->status, ['skipped', 'rejected'], true)
                    && ($currentCondition['is_approval_condition_met'] ?? false),

                'email_approval_status' => $isCurrentEmailApprovalStage
                        ? ($currentApproval?->status ?? 'not_started')
                        : null,
            ]
            : null;

        return $a;
    }

    public function master(Request $request)
    {
        return $this->context($request);
    }

    private function selectedRecipients(Request $request, $mappingId, $stageId)
    {
        $request->validate(['recipients' => 'required|array|min:1|max:100', 'recipients.*.mandatory_approval' => 'sometimes|integer|in:0,1', 'recipients.*.recipient_type' => 'required|in:internal_owner,external_hr', 'recipients.*.recipient_id' => 'required|integer|min:1']);
        $copy = $request->duplicate(['candidate_pipeline_mapping_id' => $mappingId, 'pipeline_stage_id' => $stageId], ['candidate_pipeline_mapping_id' => $mappingId, 'pipeline_stage_id' => $stageId]);
        $copy->setUserResolver($request->getUserResolver());
        $response = $this->recipients($copy);
        abort_unless($response->getStatusCode() === 200, $response->getStatusCode(), $response->getData(true)['message']);
        $data = $response->getData(true)['data'];
        $master = collect(array_merge($data['internal_owners'], $data['external_hr']));
        $selected = collect($request->input('recipients'))->map(function ($item) use ($master) {
            $r = $master->first(fn ($m) => $m['recipient_type'] === $item['recipient_type'] && (int) $m['id'] === (int) $item['recipient_id']);
            abort_unless($r, 422, 'Invalid recipient.');

            $r['mandatory_approval'] = (int) ($item['mandatory_approval'] ?? 0);

            return $r;
        });
        abort_unless($selected->unique(fn ($r) => strtolower($r['email']))->count() === $selected->count(), 422, 'Duplicate recipient email.');

        return $selected;
    }

    private function insertRecipients($id, $selected, $days)
    {
        foreach ($selected as $r) {
            abort_if(
                $this->recipientRows($id)->where(function ($q) use ($r) {
                    $q->where('email', $r['email'])
                        ->orWhere(fn ($q) => $q
                            ->where('recipient_type', $r['recipient_type'])
                            ->where('recipient_id', $r['id']));
                })->exists(),
                422,
                'Recipient already exists.'
            );

            $this->recipientRows($id)->insert([
                'email_approval_id' => $id,
                'recipient_type' => $r['recipient_type'],
                'recipient_id' => $r['id'],
                'mandatory_approval' => (int) ($r['mandatory_approval'] ?? 0),
                'name' => $r['name'],
                'email' => $r['email'],
                'validity_days' => $days,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function store(Request $request)
    {
        return $this->runAction(function () use ($request) {

            abort_unless(
                app()->environment('local')
                || $request->user()->hasRole('super-admin'),
                403,
                'Test email delivery is restricted.'
            );

            $id = $this->transaction(function () use ($request) {

                $v = $request->validate([
                    'candidate_pipeline_mapping_id' => 'required|integer',
                    'pipeline_stage_id' => 'required|integer',
                    'validity_days' => 'required|in:1,3,7,15,30',
                    'email_subject' => 'required|string|max:255',
                    'email_message' => 'required|string',
                    'approval_condition_note' => 'nullable|string',
                ]);

                CandidatePipelineMapping::whereKey(
                    $v['candidate_pipeline_mapping_id']
                )->lockForUpdate()->first();

                [$m, $s] = $this->access(
                    $request,
                    $v['candidate_pipeline_mapping_id'],
                    $v['pipeline_stage_id'],
                    false
                );

                abort_unless(
                    $m->status === 'active'
                    && ! $m->is_process_completed
                    && $s->status === 'active'
                    && in_array($m->job_source, ['ats_jobs_only', 'ats_posted_workassist_job'], true),
                    422,
                    'Stage is not editable.'
                );

                abort_if(
                    $this->approvals()
                        ->where('candidate_pipeline_mapping_id', $m->id)
                        ->where('pipeline_stage_id', $s->id)
                        ->exists(),
                    422,
                    'Approval already exists.'
                );

                $selected = $this->selectedRecipients(
                    $request,
                    $m->id,
                    $s->id
                );

                $v['required_approval_count'] = $selected
                    ->where('mandatory_approval', 1)
                    ->count();

                /*
                |--------------------------------------------------------------------------
                | Validate Candidate Resume Before Saving
                |--------------------------------------------------------------------------
                */

                $this->resolveResumeAttachment($m);

                /*
                |--------------------------------------------------------------------------
                | Create Email Approval
                |--------------------------------------------------------------------------
                */

                $id = $this->approvals()->insertGetId(
                    array_merge($v, [
                        'organization_id' => $request->user()->organization_id,
                        'pipeline_id' => $m->pipeline_id,
                        'created_by' => $request->user()->id,
                        'status' => 'pending',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ])
                );

                /*
                |--------------------------------------------------------------------------
                | Save Selected Recipients
                |--------------------------------------------------------------------------
                */

                $this->insertRecipients(
                    $id,
                    $selected,
                    $v['validity_days']
                );
                $approval = $this->approvals()
                    ->where('id', $id)
                    ->first();

                $this->moveEmailApprovalCandidate(
                    $approval,
                    $request->user(),
                    false
                );

                $this->recordEmailApprovalEvent($id, $request->user(), 'created', 'Email approval created', ['recipient_count' => $selected->count()]);

                return $id;
            });

            /*
            |--------------------------------------------------------------------------
            | Automatically Send Email After Database Commit
            |--------------------------------------------------------------------------
            */

            $sendRequest = Request::create(
                $request->url(),
                'POST'
            );

            $sendRequest->setUserResolver(
                $request->getUserResolver()
            );

            $delivery = $this->send(
                $sendRequest,
                $id
            );

            $result = $delivery->getData(true);

            /*
            |--------------------------------------------------------------------------
            | Handle Email Delivery Error
            |--------------------------------------------------------------------------
            */

            if ($delivery->getStatusCode() !== 200) {

                $data = $this->details($id);

                $data->delivery_error =
                    $result['message'] ?? 'Email delivery failed.';

                return response()->json(
                    data_res(
                        $delivery->getStatusCode(),
                        'Email approval saved, but email delivery could not be completed. Use the Send API to retry.',
                        $data
                    ),
                    $delivery->getStatusCode()
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Return Updated Approval Details
            |--------------------------------------------------------------------------
            */

            $data = $result['data']['approval'];

            $data['sent'] = (int) $result['data']['sent'];

            $data['failed'] = (int) $result['data']['failed'];

            $message = $data['failed'] === 0
                ? 'Email approval created and emails sent successfully.'
                : 'Email approval saved. Some or all emails failed. Please retry failed recipients.';

            return $this->ok(
                $data,
                $message
            );
        });
    }

    public function skip(Request $request)
    {
        return $this->runAction(fn () => $this->transaction(function () use ($request) {
            $v = $request->validate(['candidate_pipeline_mapping_id' => 'required|integer', 'pipeline_stage_id' => 'required|integer']);
            CandidatePipelineMapping::whereKey($v['candidate_pipeline_mapping_id'])->lockForUpdate()->first();
            [$m,$s] = $this->access($request, $v['candidate_pipeline_mapping_id'], $v['pipeline_stage_id'], false);
            abort_unless($m->status === 'active' && ! $m->is_process_completed && $s->status === 'active' && in_array($m->job_source, ['ats_jobs_only', 'ats_posted_workassist_job'], true), 422, 'Stage is not editable.');
            abort_if($this->approvals()->where('candidate_pipeline_mapping_id', $m->id)->where('pipeline_stage_id', $s->id)->exists(), 422, 'Skip is not allowed.');
            abort_unless($this->canSkipEmailApproval($m, $s), 422, 'Skip is not allowed.');
            $id = $this->approvals()->insertGetId(array_merge($v, ['organization_id' => $request->user()->organization_id, 'pipeline_id' => $m->pipeline_id, 'created_by' => $request->user()->id, 'status' => 'skipped', 'created_at' => now(), 'updated_at' => now()]));

            $this->recordEmailApprovalEvent($id, $request->user(), 'skipped', 'Email approval skipped', []);
            $approval = $this->approvals()
                ->where('id', $id)
                ->first();

            $this->moveEmailApprovalCandidate($approval, $request->user(), false);
            $this->moveEmailApprovalCandidate($approval, $request->user(), true);

            return $this->ok($this->details($id));
        }));
    }

    public function addRecipients(Request $request, $id)
    {
        return $this->runAction(
            fn () => $this->transaction(
                function () use ($request, $id) {

                    $a = $this->lockedApproval(
                        $request,
                        $id
                    );

                    $this->insertRecipients(
                        $id,
                        $this->selectedRecipients(
                            $request,
                            $a->candidate_pipeline_mapping_id,
                            $a->pipeline_stage_id
                        ),
                        $a->validity_days
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Synchronize Mandatory Approval Count
                    |--------------------------------------------------------------------------
                    */

                    $requiredCount = $this->recipientRows($id)
                        ->where('mandatory_approval', 1)
                        ->count();

                    $this->approvals()
                        ->where('id', $id)
                        ->update([
                            'required_approval_count' => $requiredCount,
                            'updated_at' => now(),
                        ]);

                    $this->recordEmailApprovalEvent(
                        $id,
                        $request->user(),
                        'recipients_added',
                        'Email approval recipients added',
                        []
                    );

                    $this->syncEmailApprovalCompletion(
                        $id,
                        $request->user()
                    );

                    return $this->ok(
                        $this->details($id)
                    );

                }
            )
        );
    }

    private function deliver(Request $request, $id, $resend)
    {
        return $this->runAction(function () use (
            $request,
            $id,
            $resend
        ) {
            abort_unless(
                app()->environment('local')
                || $request->user()->hasRole('super-admin'),
                403,
                'Test email delivery is restricted.'
            );

            $request->validate([
                'recipient_ids' => 'sometimes|array|min:1',
                'recipient_ids.*' => 'integer|distinct',
            ]);

            return $this->transaction(function () use (
                $request,
                $id,
                $resend
            ) {
                $a = $this->lockedApproval($request, $id);

                [$mapping, $stage] = $this->access(
                    $request,
                    $a->candidate_pipeline_mapping_id,
                    $a->pipeline_stage_id,
                    true
                );

                $mapping->loadMissing([
                    'candidate',
                    'job.companyDetail.company',
                    'pipeline',
                ]);

                $resume = $this->resolveResumeAttachment($mapping);

                $q = $this->recipientRows($id)
                    ->where('status', 'pending')
                    ->where(
                        'send_count',
                        $resend ? '>' : '=',
                        0
                    );

                if ($request->has('recipient_ids')) {
                    $q->whereIn(
                        'id',
                        $request->input('recipient_ids')
                    );
                }

                $rows = $q->lockForUpdate()->get();

                abort_if(
                    $rows->isEmpty(),
                    422,
                    'No eligible recipients.'
                );

                $sent = 0;
                $failed = 0;

                foreach ($rows as $r) {
                    try {
                        $token = Str::random(64);

                        $tokenHash = hash('sha256', $token);

                        $validityDays = (int) $a->validity_days;

                        $expiresAt = now()->addDays($validityDays);

                        $approveUrl = route(
                            'email-approval.respond',
                            [
                                'token' => $token,
                                'action' => 'approved',
                            ]
                        );

                        $rejectUrl = route(
                            'email-approval.respond',
                            [
                                'token' => $token,
                                'action' => 'rejected',
                            ]
                        );

                        $mailData = [
                            'subject' => '[TEST] '.$a->email_subject,

                            'message' => $a->email_message,

                            'recipient_name' => $r->name,

                            'candidate_name' => $mapping->candidate?->full_name,

                            'job_title' => $mapping->job?->job_title,

                            'company_name' => $mapping->job?->companyDetail
                                ?->company?->company_name,

                            'requested_by' => $request->user()->full_name,

                            'stage_name' => $stage->name,

                            'validity_days' => $validityDays,

                            'expires_at' => $expiresAt->copy()
                                ->timezone('Asia/Kolkata')
                                ->format('d M Y, h:i A'),

                            'condition_note' => $a->approval_condition_note,

                            'resume_name' => $resume['name'],

                            'approve_url' => $approveUrl,

                            'reject_url' => $rejectUrl,
                        ];

                        /*
                        | Production recipient disabled for testing.
                        */

                        $destination = $r->email;

                        // $destination = 'shashank.mor@workassist.in';

                        Mail::to($destination)->send(
                            new AtsEmailApprovalMail(
                                $mailData,
                                $resume['path'],
                                $resume['name']
                            )
                        );

                        $this->recipientRows($id)
                            ->where('id', $r->id)
                            ->update([
                                'approval_token_hash' => $tokenHash,

                                'token_expires_at' => $expiresAt,

                                'token_used_at' => null,

                                'validity_days' => $validityDays,

                                'email_status' => 'sent',

                                'email_sent_at' => now(),

                                'last_sent_at' => now(),

                                'send_count' => $r->send_count + 1,

                                'updated_at' => now(),
                            ]);

                        $sent++;

                    } catch (\Throwable $e) {

                        Log::error(
                            'Email approval delivery failed.',
                            [
                                'approval_id' => $id,
                                'recipient_id' => $r->id,
                                'exception' => get_class($e),
                            ]
                        );

                        $this->recipientRows($id)
                            ->where('id', $r->id)
                            ->update([
                                'email_status' => 'failed',
                                'updated_at' => now(),
                            ]);

                        $failed++;
                    }
                }

                if ($sent) {
                    $this->approvals()
                        ->where('id', $id)
                        ->update([
                            'status' => 'in_progress',
                            'updated_at' => now(),
                        ]);
                }

                $this->recordEmailApprovalEvent($id, $request->user(), $resend ? 'resend_processed' : 'send_processed', $resend ? 'Email approval resend processed' : 'Email approval send processed', ['sent' => $sent, 'failed' => $failed]);
                /*
                |--------------------------------------------------------------------------
                | Automatic Email Approval Completion
                |--------------------------------------------------------------------------
                */

                $this->syncEmailApprovalCompletion(
                    $id,
                    $request->user()
                );

              if ($sent === 0 && $failed > 0) {
    return response()->json(
        data_res(
            502,
            'All emails failed to send. Please retry failed recipients.',
            [
                'sent' => $sent,
                'failed' => $failed,
                'approval' => $this->details($id),
            ]
        ),
        502
    );
}

return $this->ok(
    [
        'sent' => $sent,
        'failed' => $failed,
        'approval' => $this->details($id),
    ],
    'Test email delivery processed.'
);
            });
        });
    }

    public function send(Request $request, $id)
    {
        return $this->deliver($request, $id, false);
    }

    public function resend(Request $request, $id)
    {
        return $this->runAction(function () use ($request, $id) {
            $v = $request->validate([
                'approval_recipient_ids' => 'required|array|min:1',
                'approval_recipient_ids.*' => 'required|integer|min:1|distinct',
                'recipient_ids' => 'prohibited',
            ]);

            $request->merge([
                'recipient_ids' => $v['approval_recipient_ids'],
            ]);

            return $this->deliver($request, $id, true);
        });
    }

    public function updateRecipientStatus(
        Request $request,
        $id,
        $recipientId
    ) {
        return $this->runAction(
            fn () => $this->transaction(
                function () use ($request, $id, $recipientId) {

                    $v = $request->validate([
                        'status' => 'required|in:approved,rejected',
                        'remarks' => 'nullable|string',
                    ]);

                    $this->lockedApproval($request, $id);

                    $r = $this->recipientRows($id)
                        ->where('id', $recipientId)
                        ->lockForUpdate()
                        ->first();

                    abort_unless(
                        $r
                        && $r->status === 'pending'
                        && $r->send_count > 0,
                        422,
                        'Recipient is not eligible.'
                    );

                    $this->recipientRows($id)
                        ->where('id', $recipientId)
                        ->update(array_merge($v, [
                            'reviewed_by' => $request->user()->id,
                            'reviewed_at' => now(),
                            'response_source' => 'manual',
                            'updated_at' => now(),
                        ]));

                    $this->recordEmailApprovalEvent(
                        $id,
                        $request->user(),
                        'recipient_status_changed',
                        'Email approval recipient status changed',
                        [
                            'recipient_row_id' => (int) $recipientId,
                            'old_status' => $r->status,
                            'new_status' => $v['status'],
                            'response_source' => 'manual',
                        ]
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Automatic Email Approval Completion
                    |--------------------------------------------------------------------------
                    */

                    $this->syncEmailApprovalCompletion(
                        $id,
                        $request->user()
                    );

                    return $this->ok(
                        $this->details($id)
                    );

                }
            )
        );
    }

    public function complete(Request $request, $id)
    {
        return $this->runAction(
            fn () => $this->transaction(
                function () use ($request, $id) {

                    $a = $this->lockedApproval(
                        $request,
                        $id,
                        false
                    );

                    if ($a->status === 'completed') {

                        return $this->ok(
                            $this->details($id)
                        );
                    }

                    if ($a->status === 'rejected') {
                        return response()->json(
                            data_res(422, 'Email approval is rejected.', $this->details($id)),
                            422
                        );
                    }

                    $this->lockedApproval(
                        $request,
                        $id
                    );

                    $completed = $this->syncEmailApprovalCompletion(
                        $id,
                        $request->user()
                    );

                    if (! $completed && $this->approvals()->where('id', $id)->value('status') === 'rejected') {
                        return response()->json(
                            data_res(422, 'Email approval is rejected.', $this->details($id)),
                            422
                        );
                    }

                    abort_unless(
                        $completed,
                        422,
                        'Required email approval condition not met.'
                    );

                    return $this->ok(
                        $this->details($id)
                    );

                }
            )
        );
    }

    public function addNote(Request $request, $id)
    {
        return $this->runAction(fn () => $this->transaction(function () use ($request, $id) {
            $v = $request->validate(['note' => 'required|string|max:4000']);
            $a = $this->lockedApproval($request, $id);
            $this->approvals()->where('id', $id)->update(['remarks' => trim(($a->remarks ?? '')."\n".now().' User '.$request->user()->id.': '.$v['note']), 'updated_at' => now()]);

            $this->recordEmailApprovalEvent($id, $request->user(), 'note_added', 'Email approval note added', []);

            return $this->ok($this->details($id));
        }));
    }

    private function listQuery(Request $request)
    {
        $u = $request->user();

        $q = $this->approvals()
            ->from('ats_email_approvals as a')
            ->join(
                'ats_candidate_pipeline_mappings as m',
                'm.id',
                '=',
                'a.candidate_pipeline_mapping_id'
            )
            ->join(
                'ats_job_basic_details as j',
                'j.id',
                '=',
                'm.job_id'
            )
            ->where('a.organization_id', $u->organization_id)
            ->whereIn('m.job_source', [
                'ats_jobs_only',
                'ats_posted_workassist_job',
            ]);

        /*
        |--------------------------------------------------------------------------
        | User Visibility
        |--------------------------------------------------------------------------
        */

        if (! $u->hasRole('super-admin')) {
            $q->where(fn ($q) => $q
                ->whereIn('j.recruiter_id', $u->visibleUserIds())
                ->orWhere('m.created_by', $u->id)
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Filters
        |--------------------------------------------------------------------------
        */

        foreach ([
            'job_id' => 'm.job_id',
            'pipeline_id' => 'a.pipeline_id',
            'pipeline_stage_id' => 'a.pipeline_stage_id',
            'user_id' => 'a.created_by',
            'status' => 'a.status',
        ] as $key => $col) {

            if ($request->filled($key)) {
                $q->where($col, $request->input($key));
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Company ID and Company Name Filters
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled('company_id')
            || $request->filled('company_name')
        ) {
            $q->whereIn(
                'm.job_id',
                JobBasicDetail::query()
                    ->whereHas('companyDetail', function ($companyDetail) use ($request) {

                        if ($request->filled('company_id')) {
                            $companyDetail->where(
                                'company_id',
                                (int) $request->input('company_id')
                            );
                        }

                        if ($request->filled('company_name')) {
                            $companyDetail->whereHas(
                                'company',
                                function ($company) use ($request) {
                                    $company->where(
                                        'company_name',
                                        'like',
                                        '%'.trim($request->input('company_name')).'%'
                                    );
                                }
                            );
                        }
                    })
                    ->select('id')
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Common Search
        |--------------------------------------------------------------------------
        */

        if ($request->filled('search')) {

            $search = trim((string) $request->input('search'));

            if ($search !== '') {

                $like = '%'.$search.'%';

                $q->where(function ($searchQuery) use ($search, $like, $u) {

                    /*
                    | Job Title
                    */

                    $searchQuery->where(
                        'j.job_title',
                        'like',
                        $like
                    );

                    /*
                    | Candidate ID and Job ID
                    */

                    if (ctype_digit($search)) {

                        $searchQuery
                            ->orWhere('m.candidate_id', (int) $search)
                            ->orWhere('m.external_candidate_id', (int) $search)
                            ->orWhere('m.job_id', (int) $search)
                            ->orWhere('m.external_job_id', (int) $search);
                    }

                    /*
                    | ATS Candidate Name, Email and Mobile Number
                    */

                    $searchQuery->orWhere(function ($candidateQuery) use ($like, $u) {

                        $candidateQuery
                            ->where('m.candidate_source', 'ats_candidate')
                            ->whereExists(function ($candidate) use ($like, $u) {

                                $candidate
                                    ->selectRaw('1')
                                    ->from('ats_candidates as c')
                                    ->whereColumn('c.id', 'm.candidate_id')
                                    ->where('c.organization_id', $u->organization_id)
                                    ->where(function ($details) use ($like) {

                                        $details
                                            ->where('c.full_name', 'like', $like)
                                            ->orWhere('c.email', 'like', $like)
                                            ->orWhere('c.mobile_number', 'like', $like);
                                    });
                            });
                    });

                    /*
                    | Company ID and Company Name
                    */

                    $searchQuery->orWhereIn(
                        'm.job_id',
                        JobBasicDetail::query()
                            ->whereHas(
                                'companyDetail',
                                function ($companyDetail) use ($search, $like) {

                                    $companyDetail->where(
                                        function ($companyQuery) use ($search, $like) {

                                            $companyQuery->whereHas(
                                                'company',
                                                function ($company) use ($like) {
                                                    $company->where(
                                                        'company_name',
                                                        'like',
                                                        $like
                                                    );
                                                }
                                            );

                                            if (ctype_digit($search)) {
                                                $companyQuery->orWhere(
                                                    'company_id',
                                                    (int) $search
                                                );
                                            }
                                        }
                                    );
                                }
                            )
                            ->select('id')
                    );
                });
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Date Filters
        |--------------------------------------------------------------------------
        */

        if ($request->filled('from_date')) {
            $q->whereDate(
                'a.created_at',
                '>=',
                $request->input('from_date')
            );
        }

        if ($request->filled('to_date')) {
            $q->whereDate(
                'a.created_at',
                '<=',
                $request->input('to_date')
            );
        }

        foreach (['candidate_id' => 'm.candidate_id', 'external_candidate_id' => 'm.external_candidate_id', 'job_source' => 'm.job_source'] as $key => $column) {
            if ($request->filled($key)) {
                $q->where($column, $request->input($key));
            }
        }

        if ($request->filled('job_title')) {
            $q->where('j.job_title', 'like', '%'.$request->input('job_title').'%');
        }

        if ($request->filled('location')) {
            $q->whereIn('m.job_id', JobBasicDetail::query()
                ->whereHas('jobLocation', fn ($location) => $location->where('city_name', $request->input('location')))
                ->select('id'));
        }

        foreach (['candidate_name' => 'full_name', 'mobile_number' => 'mobile_number', 'candidate_mobile' => 'mobile_number'] as $key => $column) {
            if ($request->filled($key)) {
                $q->where('m.candidate_source', 'ats_candidate')
                    ->whereExists(function ($candidate) use ($request, $key, $column, $u) {
                        $candidate->selectRaw('1')->from('ats_candidates as c')
                            ->whereColumn('c.id', 'm.candidate_id')
                            ->where('c.organization_id', $u->organization_id)
                            ->where('c.'.$column, 'like', '%'.$request->input($key).'%');
                    });
            }
        }

        // Date filter applies to approval creation date, like from_date/to_date.
        $today = now()->toDateString();
        switch ($request->input('date_filter')) {
            case 'today': $q->whereDate('a.created_at', $today);
                break;
            case 'yesterday': $q->whereDate('a.created_at', now()->subDay()->toDateString());
                break;
            case 'last_7_days': $q->whereBetween('a.created_at', [now()->subDays(6)->startOfDay(), now()->endOfDay()]);
                break;
            case 'last_30_days': $q->whereBetween('a.created_at', [now()->subDays(29)->startOfDay(), now()->endOfDay()]);
                break;
            case 'this_month': $q->whereBetween('a.created_at', [now()->startOfMonth(), now()->endOfMonth()]);
                break;
        }

        return $q;
    }

    private function emailApprovalListMaster(Request $request): array
    {
        // Use the same visibility rules, without listing filters.
        $base = $request->duplicate([], []);
        $base->setUserResolver($request->getUserResolver());
        $scope = $this->listQuery($base);
        $jobIds = (clone $scope)->distinct()->pluck('m.job_id');
        $userIds = (clone $scope)->distinct()->pluck('a.created_by');
        $users = User::query()->where('organization_id', $request->user()->organization_id)
            ->whereIn('id', $userIds)->get()->map(fn ($user) => [
                'id' => $user->id, 'name' => $user->full_name,
            ])->sortBy('name')->values();
        $jobs = JobBasicDetail::query()->whereIn('id', $jobIds)
            ->with(['companyDetail.company', 'jobLocation'])->get()->map(fn ($job) => [
                'id' => $job->id, 'job_id' => $job->id,
                'name' => $job->job_title, 'job_title' => $job->job_title,
                'company_id' => $job->companyDetail?->company_id,
                'company_name' => $job->companyDetail?->company?->company_name,
                'locations' => collect($job->jobLocation)->pluck('city_name')->filter()->unique()->values(),
            ])->sortBy('name')->values();
        if ($request->filled('user_id')) {
            $selectedJobIds = (clone $scope)->where('a.created_by', $request->input('user_id'))->distinct()->pluck('m.job_id');
            $jobs = $jobs->whereIn('id', $selectedJobIds)->values();
        }
        $companies = $jobs->whereNotNull('company_id')->unique('company_id')->map(fn ($job) => [
            'id' => $job['company_id'], 'name' => $job['company_name'],
        ])->sortBy('name')->values();
        if ($request->filled('company_id')) {
            $jobs = $jobs->where('company_id', $request->input('company_id'))->values();
        }
        $locations = $jobs->flatMap(fn ($job) => $job['locations'])->unique()->sort()->values()
            ->map(fn ($name) => ['name' => $name, 'value' => $name]);
        if ($request->filled('location')) {
            $jobs = $jobs->filter(fn ($job) => $job['locations']->contains($request->input('location')))->values();
        }

        return [
            'users' => $users, 'companies' => $companies, 'locations' => $locations, 'jobs' => $jobs,
            'status' => collect(['pending', 'in_progress', 'completed', 'skipped', 'rejected'])->map(fn ($id) => ['id' => $id, 'name' => ucwords(str_replace('_', ' ', $id))]),
            'sort_by' => collect(['new_to_old', 'old_to_new', 'a_to_z', 'z_to_a'])->map(fn ($id) => ['id' => $id, 'name' => ucwords(str_replace('_', ' ', $id))]),
            'date_filter' => collect(['all', 'today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'custom'])->map(fn ($id) => ['id' => $id, 'name' => ucwords(str_replace('_', ' ', $id))]),
        ];
    }

    public function summary(Request $request)
    {
        return $this->runAction(fn () => $this->ok($this->listQuery($request)->selectRaw('a.status, COUNT(*) as total')->groupBy('a.status')->get()));
    }

    public function index(Request $request)
    {
        return $this->runAction(function () use ($request) {

            $q = $this->listQuery($request)->select(
                'a.*',
                'm.job_id',
                'm.candidate_id',
                'm.external_candidate_id',
                'm.candidate_source',
                'm.external_job_id',
                'm.job_source',
                'j.job_title'
            );

            switch ($request->input('sort_by', 'new_to_old')) {
                case 'old_to_new':
                    $q->orderBy('a.created_at')->orderBy('a.id');
                    break;

                case 'a_to_z':
                case 'z_to_a':
                    $q->orderByRaw(
                        '(SELECT c.full_name FROM ats_candidates c
                    WHERE c.id = m.candidate_id
                    AND c.organization_id = a.organization_id
                    AND m.candidate_source = ?) '.
                        ($request->input('sort_by') === 'a_to_z' ? 'ASC' : 'DESC'),
                        ['ats_candidate']
                    )->orderByDesc('a.id');
                    break;

                default:
                    $q->orderByDesc('a.created_at')->orderByDesc('a.id');
            }

            /*
            |--------------------------------------------------------------------------
            | Pagination
            |--------------------------------------------------------------------------
            */

            /** @var LengthAwarePaginator $page */
            $page = $q->paginate(
                max(1, min(100, (int) $request->input('per_page', 10)))
            );

            $page->appends($request->query());

            $mappings = CandidatePipelineMapping::query()
                ->whereIn(
                    'id',
                    $page->getCollection()->pluck('candidate_pipeline_mapping_id')
                )
                ->with([
                    'candidate',
                    'job.companyDetail.company',
                    'job.jobLocation',
                    'pipeline',
                    'pipelineStage',
                ])
                ->get()
                ->keyBy('id');

            $users = User::query()
                ->where(
                    'organization_id',
                    $request->user()->organization_id
                )
                ->whereIn(
                    'id',
                    $page->getCollection()
                        ->pluck('created_by')
                        ->merge(
                            $page->getCollection()->pluck('completed_by')
                        )
                        ->filter()
                        ->unique()
                )
                ->get()
                ->keyBy('id');

            /*
            |--------------------------------------------------------------------------
            | Format Paginated Records
            |--------------------------------------------------------------------------
            */

            $page->through(function ($row) use ($mappings, $users) {

                $mapping = $mappings->get(
                    $row->candidate_pipeline_mapping_id
                );

                $candidate = $row->candidate_source === 'ats_candidate'
                    ? $mapping?->candidate
                    : null;

                $job = $mapping?->job;

                $row->candidate_name = $candidate?->full_name;

                $row->candidate_mobile = $candidate?->mobile_number;

                $row->candidate_email = $candidate?->email;

                $row->company_id = $job?->companyDetail?->company_id;

                $row->company_name =
                    $job?->companyDetail?->company?->company_name;

                $row->job_locations = collect($job?->jobLocation ?? [])
                    ->pluck('city_name')
                    ->filter()
                    ->unique()
                    ->values();

                $row->pipeline_name = $mapping?->pipeline?->name;

                $row->pipeline_stage_name = $mapping?->pipelineStage?->name;

                $row->created_by_details = $users->has($row->created_by)
                    ? [
                        'id' => $row->created_by,
                        'name' => $users->get($row->created_by)->full_name,
                    ]
                    : null;

                $row->completed_by_details = $users->has($row->completed_by)
                    ? [
                        'id' => $row->completed_by,
                        'name' => $users->get($row->completed_by)->full_name,
                    ]
                    : null;

                return $row;
            });

            return $this->ok([
                'master_data' => $this->emailApprovalListMaster($request),
                'email_approvals' => $page,
            ]);
        });
    }

    public function show(Request $request, $id)
    {
        return $this->runAction(fn () => $this->transaction(function () use ($request, $id) {
            $this->lockedApproval($request, $id, false);

            return $this->ok($this->details($id));
        }));
    }

    private function jobFlowNotificationUserIds(
        CandidatePipelineMapping $mapping,
        int $organizationId,
        ?int $excludeUserId = null
    ): array {
        $jobPipelineMappingQuery =
            JobPipelineMapping::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'pipeline_id',
                    $mapping->pipeline_id
                )
                ->where(
                    'job_source',
                    $mapping->job_source
                )
                ->where(
                    'status',
                    'active'
                );

        if (
            in_array(
                $mapping->job_source,
                [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ],
                true
            )
        ) {
            $jobPipelineMappingQuery
                ->where(
                    'job_id',
                    $mapping->job_id
                );
        } else {
            $jobPipelineMappingQuery
                ->where(
                    'external_job_id',
                    $mapping->external_job_id
                );
        }

        $jobPipelineMapping =
            $jobPipelineMappingQuery
                ->first();

        if (! $jobPipelineMapping) {
            return [];
        }

        $notificationUserIds =
            User::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->role(
                    'super-admin'
                )
                ->pluck(
                    'id'
                );

        if (
            in_array(
                $mapping->job_source,
                [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ],
                true
            )
            &&
            $mapping->job_id
        ) {
            $job =
                JobBasicDetail::query()
                    ->where(
                        'id',
                        $mapping->job_id
                    )
                    ->first();

            if ($job) {
                if ($job->recruiter_id) {
                    $notificationUserIds->push(
                        (int) $job->recruiter_id
                    );
                }

                $sourcingUserIds =
                    AtsJobInternalRecruiterResponsibility::query()
                        ->where(
                            'job_basic_detail_id',
                            $job->id
                        )
                        ->where(
                            'sourcing',
                            true
                        )
                        ->pluck(
                            'user_id'
                        );

                $notificationUserIds =
                    $notificationUserIds
                        ->merge(
                            $sourcingUserIds
                        );
            }
        }

        return $notificationUserIds
            ->filter()
            ->map(
                fn ($userId) => (int) $userId
            )
            ->when(
                $excludeUserId !== null,
                fn ($userIds) => $userIds->reject(
                    fn ($userId) => (int) $userId ===
                        (int) $excludeUserId
                )
            )
            ->unique()
            ->values()
            ->all();
    }

    private function recordEmailApprovalEvent($id, $actor, string $action, string $title, array $metadata = []): void
    {
        try {
            // Capture the event state now; dispatch only after the transaction commits.
            $approval = $this->approvals()->where('id', $id)->first();
            if (! $approval) {
                return;
            }
            $mapping = CandidatePipelineMapping::find($approval->candidate_pipeline_mapping_id);
            if (! $mapping) {
                return;
            }
            $event = 'email_approval_'.$action;
            $actorId = $actor?->id;
            $data = array_merge([
                'email_approval_id' => (int) $id,
                'candidate_pipeline_mapping_id' => (int) $mapping->id,
                'pipeline_id' => (int) $approval->pipeline_id,
                'pipeline_stage_id' => (int) $approval->pipeline_stage_id,
                'job_id' => $mapping->job_id,
                'external_job_id' => $mapping->external_job_id,
                'job_source' => $mapping->job_source,
                'status' => $approval->status,
                'required_approval_count' => $approval->required_approval_count,
                'actor_source' => $actor ? 'ats_user' : 'email_recipient',
            ], $metadata);
            $dispatch = function () use ($approval, $mapping, $actor, $actorId, $id, $action, $event, $title, $data) {
                $message = $title.'.';
                $operations = [
                    'activity' => fn () => CandidateActivityLogger::log($mapping, $event, $title, $message, [
                        'pipeline_stage_id' => $approval->pipeline_stage_id,
                        'subject_type' => 'email_approval',
                        'subject_id' => (int) $id,
                        'actor_id' => $actorId,
                        'metadata' => $data,
                    ]),
                    'audit' => function () use ($approval, $actor, $id, $action, $data) {
                        AuditLogService::log(
                            module: 'email_approvals', entityType: 'email_approval', entityId: (int) $id,
                            action: $action, actor: $actor, data: $data,
                            organizationId: (int) $approval->organization_id
                        );
                    },
                    'notification' => function () use ($approval, $mapping, $actorId, $id, $event, $title, $message, $data) {
                        $ids = $this->jobFlowNotificationUserIds($mapping, (int) $approval->organization_id, $actorId);
                        $ids = User::where('organization_id', $approval->organization_id)->whereIn('id', $ids)->pluck('id')->all();
                        if ($ids) {
                            AtsNotificationService::sendToUsers(
                                userIds: $ids, module: 'email_approvals', process: $event, type: $event,
                                title: $title, message: $message, entityType: 'email_approval', entityId: (int) $id,
                                data: $data, redirectData: array_merge($data, ['module' => 'email_approvals', 'screen' => 'email_approval_details']),
                                organizationId: (int) $approval->organization_id, createdBy: $actorId
                            );
                        }
                    },
                ];
                foreach ($operations as $service => $operation) {
                    try {
                        $operation();
                    } catch (\Throwable $e) {
                        Log::error('Email approval event logging failed.', ['approval_id' => $id, 'event' => $event, 'service' => $service, 'exception' => get_class($e)]);
                    }
                }
            };
            DB::afterCommit($dispatch);
        } catch (\Throwable $e) {
            Log::error('Email approval event registration failed.', ['approval_id' => $id, 'exception' => get_class($e)]);
        }
    }
}
