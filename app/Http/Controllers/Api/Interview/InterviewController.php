<?php

namespace App\Http\Controllers\Api\Interview;

use App\Http\Controllers\Controller;
use App\Models\Approval\AtsEmailApproval;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\GoogleCalendarCredential;
use App\Models\Interview\AtsInterview;
use App\Models\Interview\AtsInterviewFeedback;
use App\Models\Interview\AtsInterviewInterviewer;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Services\UserAvatarService;
use App\Services\CandidateApplicationService;
use App\Models\Job\JobBasicDetail;
use App\Models\Pipeline\JobPipelineMapping;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use App\Services\AtsNotificationService;
use App\Services\AuditLogService;
use App\Services\CandidateActivityLogger;
use App\Services\GoogleMeetService;
use App\Services\Pipeline\CandidateRecruitmentStatusService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class InterviewController extends Controller
{
    private function lockInterviewRecruitmentMapping(int $id, Request $request): CandidatePipelineMapping
    {
        $user = $request->user();
        $mapping = CandidatePipelineMapping::query()
            ->whereKey($id)
            ->whereHas('pipeline', fn ($q) => $q->where('organization_id', $user->organization_id ?? 1))
            ->lockForUpdate()->first();
        if (! $user || ! $mapping || $mapping->status !== 'active' || $mapping->is_process_completed) {
            throw ValidationException::withMessages([
                'recruitment_status' => 'Recruitment mapping is unavailable, inactive or completed.',
            ]);
        }

        return $mapping;
    }

    private function syncInterviewRecruitmentStatus(AtsInterview $interview, Request $request): void
    {
        CandidateRecruitmentStatusService::syncFromInterview($interview->fresh(), $request->user());
    }

    private function validateInterviewProcessStage(
        CandidatePipelineMapping $mapping,
        PipelineStage $stage,
        bool $isCurrentStage
    ): bool {
        $isEmailStage = $stage->is_email_approval_stage
            || $stage->requires_email_approval
            || $stage->requires_email_approval_completion
            || $stage->slug === 'email_approval';

        $isOfferStage = $stage->is_offer_stage
            || $stage->requires_offer_completion;

        if (! $isEmailStage && ! $isOfferStage) {
            return true;
        }

        if (! $isCurrentStage && ! $stage->is_required) {
            $hasApproval = $isEmailStage && AtsEmailApproval::query()
                ->where('organization_id', $mapping->pipeline->organization_id)
                ->where('candidate_pipeline_mapping_id', $mapping->id)
                ->where('pipeline_id', $mapping->pipeline_id)
                ->where('pipeline_stage_id', $stage->id)
                ->exists();

            $hasOffer = $isOfferStage && $mapping->offers()
                ->where('pipeline_stage_id', $stage->id)
                ->exists();

            if (! $hasApproval && ! $hasOffer) {
                return true;
            }
        }

        return CandidateRecruitmentStatusService::getStageRequirements(
            $mapping,
            $stage
        )['is_allowed'];
    }

    public function store(
        Request $request,
        GoogleMeetService $googleMeetService
    ) {
        $newPreparationPath = null;
        $oldPreparationPath = null;
        $preparationCommitted = false;

        DB::beginTransaction();

        try {
            $validator = $this->interviewValidator(
                $request,
                true
            );

            if ($validator->fails()) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        Config::get('api_messages.invalid'),
                        $validator->errors()
                    ),
                    422
                );
            }

            $user = $request->user();

            if (! $user) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        401,
                        'Unauthenticated. Please send a valid Bearer token.',
                        null
                    ),
                    401
                );
            }

            $userId = (int) $user->id;

            $mapping = CandidatePipelineMapping::with([
                'pipeline',
                'pipelineStage',
            ])
                ->where(
                    'id',
                    $request->candidate_pipeline_mapping_id
                )
                ->first();

            if (! $mapping || ! $mapping->pipeline) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        404,
                        'Candidate pipeline mapping not found.',
                        null
                    ),
                    404
                );
            }

            $mapping = $this->lockInterviewRecruitmentMapping((int) $mapping->id, $request);

            if ($mapping->status !== 'active') {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'Candidate pipeline mapping is not active.',
                        null
                    ),
                    422
                );
            }

            $stage = $this->resolveInterviewStage(
                $mapping,
                (int) $request->pipeline_stage_id
            );

            if (! $stage) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'Selected stage does not belong to the candidate job pipeline or is inactive.',
                        null
                    ),
                    422
                );
            }

            if (! $stage->requires_interview_schedule) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'Interview can only be scheduled for an interview-enabled pipeline stage.',
                        [
                            'pipeline_stage_id' => $stage->id,

                            'stage_name' => $stage->name,

                            'requires_interview_schedule' => false,
                        ]
                    ),
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Candidate Movement Validation
            |--------------------------------------------------------------------------
            */

            $currentStage = $mapping->pipelineStage;

            if (
                $currentStage &&
                (int) $currentStage->id !== (int) $stage->id
            ) {
                /*
                |--------------------------------------------------------------------------
                | Current interview stage must be completed before leaving
                |--------------------------------------------------------------------------
                */

                $currentInterview =
                        AtsInterview::query()
                            ->where(
                                'candidate_pipeline_mapping_id',
                                $mapping->id
                            )
                            ->where(
                                'pipeline_stage_id',
                                $currentStage->id
                            )
                            ->latest('id')
                            ->first();

                if ($currentInterview || ($currentStage->is_required && ($currentStage->requires_interview_schedule || $currentStage->requires_interview_completion))) {

                    if (! $currentInterview) {
                        DB::rollBack();

                        return response()->json(
                            data_res(
                                422,
                                'Schedule and complete the current stage interview before moving the candidate.',
                                [
                                    'action_required' => 'schedule_interview',

                                    'current_stage_id' => $currentStage->id,

                                    'current_stage_name' => $currentStage->name,
                                ]
                            ),
                            422
                        );
                    }

                    if (
                        $currentInterview->status !== 'completed'
                    ) {
                        DB::rollBack();

                        return response()->json(
                            data_res(
                                422,
                                'Complete the current stage interview before moving the candidate.',
                                [
                                    'action_required' => 'complete_interview',

                                    'interview_id' => $currentInterview->id,

                                    'interview_status' => $currentInterview->status,
                                ]
                            ),
                            422
                        );
                    }

                    if (
                        $currentInterview->result === 'pending'
                    ) {
                        DB::rollBack();

                        return response()->json(
                            data_res(
                                422,
                                'Record the interview decision before moving the candidate.',
                                [
                                    'action_required' => 'record_interview_result',

                                    'interview_id' => $currentInterview->id,
                                ]
                            ),
                            422
                        );
                    }

                    if (
                        $currentInterview->result === 'on_hold'
                    ) {
                        DB::rollBack();

                        return response()->json(
                            data_res(
                                422,
                                'Candidate is on hold and cannot be moved until the interview result is updated.',
                                null
                            ),
                            422
                        );
                    }

                    if (
                        $currentInterview->result === 'rejected' &&
                        ! $stage->is_rejection_stage
                    ) {
                        DB::rollBack();

                        return response()->json(
                            data_res(
                                422,
                                'Rejected candidate can only be moved to the rejection stage.',
                                [
                                    'required_target' => 'rejection_stage',
                                ]
                            ),
                            422
                        );
                    }

                    if (
                        in_array(
                            $currentInterview->result,
                            [
                                'selected',
                                'next_round',
                            ],
                            true
                        ) &&
                        $stage->is_rejection_stage
                    ) {
                        DB::rollBack();

                        return response()->json(
                            data_res(
                                422,
                                'Selected or next-round candidate cannot be moved to the rejection stage.',
                                null
                            ),
                            422
                        );
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | Required stage skipping validation
                |--------------------------------------------------------------------------
                */

                if (! $this->validateInterviewProcessStage($mapping, $currentStage, true)) {
                    throw ValidationException::withMessages([
                        'pipeline_stage_id' => 'Complete the current stage process before moving the candidate: '.$currentStage->name,
                    ]);
                }

                if (
                    (int) $stage->sort_order >
                    (int) $currentStage->sort_order
                ) {
                    $requiredStages =
                        PipelineStage::query()
                            ->where(
                                'pipeline_id',
                                $mapping->pipeline_id
                            )
                            ->where(
                                'status',
                                'active'
                            )
                            ->where(
                                'sort_order',
                                '>',
                                $currentStage->sort_order
                            )
                            ->where(
                                'sort_order',
                                '<',
                                $stage->sort_order
                            )
                            ->orderBy('sort_order')
                            ->get();

                    if ($requiredStages->isNotEmpty()) {
                        $visitedStageIds =
                            DB::table(
                                'ats_candidate_activities'
                            )
                                ->where(
                                    'candidate_pipeline_mapping_id',
                                    $mapping->id
                                )
                                ->whereNotNull(
                                    'to_stage_id'
                                )
                                ->pluck(
                                    'to_stage_id'
                                )
                                ->map(
                                    fn ($id) => (int) $id
                                )
                                ->unique()
                                ->values();

                        $visitedStageIds->push(
                            (int) $currentStage->id
                        );

                        $visitedStageIds =
                            $visitedStageIds
                                ->unique()
                                ->values();

                        $missingRequiredStages =
                            $requiredStages
                                ->filter(
                                    function ($requiredStage) use ($visitedStageIds, $mapping) {
                                        if (! $this->validateInterviewProcessStage($mapping, $requiredStage, false)) {
                                            return true;
                                        }

                                        $stageInterview = AtsInterview::query()
                                            ->where('candidate_pipeline_mapping_id', $mapping->id)
                                            ->where('pipeline_stage_id', $requiredStage->id)
                                            ->latest('id')
                                            ->first();

                                        if ($stageInterview) {
                                            return $stageInterview->status !== 'completed'
                                                || ! in_array($stageInterview->result, ['selected', 'next_round'], true);
                                        }

                                        if ($requiredStage->requires_interview_schedule || $requiredStage->requires_interview_completion) {
                                            return (bool) $requiredStage->is_required;
                                        }

                                        return $requiredStage->is_required
                                            && ! $visitedStageIds->contains((int) $requiredStage->id);
                                    }
                                )
                                ->values();

                        if (
                            $missingRequiredStages
                                ->isNotEmpty()
                        ) {
                            DB::rollBack();

                            return response()->json(
                                data_res(
                                    422,
                                    'Candidate cannot skip required pipeline stages.',
                                    [
                                        'action_required' => 'complete_required_stage',

                                        'current_stage' => [
                                            'id' => $currentStage->id,

                                            'name' => $currentStage->name,

                                            'sort_order' => $currentStage->sort_order,
                                        ],

                                        'target_stage' => [
                                            'id' => $stage->id,

                                            'name' => $stage->name,

                                            'sort_order' => $stage->sort_order,
                                        ],

                                        'required_stages' => $missingRequiredStages
                                            ->map(
                                                function (
                                                    $requiredStage
                                                ) {
                                                    return [
                                                        'id' => $requiredStage->id,

                                                        'name' => $requiredStage->name,

                                                        'slug' => $requiredStage->slug,

                                                        'sort_order' => $requiredStage->sort_order,

                                                        'is_required' => (bool)
                                                            $requiredStage->is_required,

                                                        'requires_interview_schedule' => (bool)
                                                            $requiredStage->requires_interview_schedule,

                                                        'requires_interview_completion' => (bool)
                                                            $requiredStage->requires_interview_completion,
                                                    ];
                                                }
                                            )
                                            ->values(),
                                    ]
                                ),
                                422
                            );
                        }
                    }
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Duplicate active interview
            |--------------------------------------------------------------------------
            */

            $duplicateInterview =
    AtsInterview::query()
        ->where(
            'candidate_pipeline_mapping_id',
            $mapping->id
        )
        ->where(
            'pipeline_stage_id',
            $stage->id
        )
        ->exists();

            if ($duplicateInterview) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'An interview already exists for this candidate and stage.',
                        null
                    ),
                    422
                );
            }

            [
                $startTime,
                $endTime
            ] = $this->buildTimes(
                $request->start_time,
                (int) $request->duration_minutes
            );

            $meeting =
                $this->prepareMeetingDetails(
                    $request
                );

            $location =
                $this->prepareLocationDetails(
                    $request
                );

            $shouldAutoGenerateMeet =
                $request->interview_type === 'video_call'
                && $request->meeting_link_type === 'auto_generate';

            if ($shouldAutoGenerateMeet) {
                $googleCredential =
                    GoogleCalendarCredential::query()
                        ->where(
                            'user_id',
                            $userId
                        )
                        ->whereNotNull(
                            'access_token'
                        )
                        ->first();

                if (! $googleCredential) {
                    DB::rollBack();

                    Log::warning(
                        'Google Calendar credential not found for interview store.',
                        [
                            'authenticated_user_id' => $userId,

                            'credential_user_ids' => GoogleCalendarCredential::query()
                                ->pluck('user_id')
                                ->toArray(),
                        ]
                    );

                    return response()->json(
                        data_res(
                            422,
                            'Google Calendar is not connected. Please connect Google Calendar first.',
                            [
                                'google_calendar_connected' => false,

                                'connect_api' => '/api/google/calendar/connect',

                                'authenticated_user_id' => $userId,
                            ]
                        ),
                        422
                    );
                }
            }

            $newPreparationPath = $this->storePreparationAttachment(
                $request,
                (int) ($user->organization_id ?? 1)
            );

            $interview = AtsInterview::create([
                'candidate_id' => $mapping->candidate_id,

                'candidate_source' => $mapping->candidate_source,

                'external_candidate_id' => $mapping->external_candidate_id,

                'job_id' => $mapping->job_id,

                'job_source' => $mapping->job_source,

                'external_job_id' => $mapping->external_job_id,

                'candidate_pipeline_mapping_id' => $mapping->id,

                'pipeline_id' => $mapping->pipeline_id,

                'pipeline_stage_id' => $stage->id,

                'interview_title' => $request->interview_title,

                'description' => $request->description,

                'interview_type' => $request->interview_type,

                'interview_date' => $request->interview_date,

                'start_time' => $startTime,

                'end_time' => $endTime,

                'duration_minutes' => $request->duration_minutes,

                'time_zone' => $request->time_zone
                    ?? 'Asia/Kolkata',

                'interviewer_added' => $request->boolean(
                    'interviewer_added'
                ),

                'meeting_link_added' => $meeting[
                        'meeting_link_added'
                    ],

                'meeting_link_type' => $meeting[
                        'meeting_link_type'
                    ],

                'meeting_link' => $meeting[
                        'meeting_link'
                    ],

                'google_calendar_event_id' => null,

                'google_meet_conference_id' => null,

                'google_calendar_event_link' => null,

                'location_added' => $location[
                        'location_added'
                    ],

                'location' => $location['location'],

                'candidate_calendar_invite' => $request->boolean(
                    'candidate_calendar_invite'
                ),

                'interviewer_calendar_invite' => $request->boolean(
                    'interviewer_calendar_invite'
                ),

                'candidate_note' => $request->candidate_note,

                'preparation_instructions' => $request->input('preparation_instructions'),
                'preparation_attachment' => $newPreparationPath,

                /*
            |--------------------------------------------------------------------------
            | Interview starts in progress immediately
            |--------------------------------------------------------------------------
            */

                'status' => 'in_progress',

                'result' => 'pending',

                'created_by' => $userId,
            ]);

            if (
                $request->boolean(
                    'interviewer_added'
                )
            ) {
                $this->saveInterviewers(
                    $interview,
                    $request->input(
                        'interviewers',
                        []
                    )
                );
            }

            if ($shouldAutoGenerateMeet) {
                $googleMeeting =
                    $googleMeetService
                        ->createMeeting(
                            $userId,
                            [
                                'title' => $interview->interview_title
                                    ?: 'Candidate Interview',

                                'description' => $interview->description,

                                'interview_date' => $request->interview_date,

                                'start_time' => $startTime,

                                'end_time' => $endTime,

                                'time_zone' => $interview->time_zone
                                    ?: 'Asia/Kolkata',

                                'attendees' => $this->prepareGoogleAttendees(
                                    $request
                                ),
                            ]
                        );

                $interview->update([
                    'meeting_link_added' => true,

                    'meeting_link_type' => 'auto_generate',

                    'meeting_link' => $googleMeeting[
                            'meeting_link'
                        ]
                        ?? null,

                    'google_calendar_event_id' => $googleMeeting[
                            'google_calendar_event_id'
                        ]
                        ?? null,

                    'google_meet_conference_id' => $googleMeeting[
                            'google_meet_conference_id'
                        ]
                        ?? null,

                    'google_calendar_event_link' => $googleMeeting[
                            'calendar_event_link'
                        ]
                        ?? null,
                ]);

                $interview->refresh();
            }

            /*
            |--------------------------------------------------------------------------
            | Auto move candidate to interview stage
            |--------------------------------------------------------------------------
            */

                    $mapping->update([
                'pipeline_stage_id' => $stage->id,

                'stage' => $stage->slug
                    ?: $stage->name,
            ]);

            $mapping->refresh();

            // Synchronize application with interview stage.
            app(CandidateApplicationService::class)->sync($mapping);

            $this->syncInterviewRecruitmentStatus($interview, $request);

            CandidateActivityLogger::log(
                $mapping,
                'interview_scheduled',
                'Interview scheduled',
                (
                    $interview->interview_title
                    ?: $stage->name
                ).' was scheduled.',
                [
                    'pipeline_stage_id' => $stage->id,

                    'subject_type' => 'interview',

                    'subject_id' => $interview->id,

                    'actor_id' => $userId,

                    'metadata' => [
                        'interview_status' => $interview->status,

                        'interview_type' => $interview->interview_type,

                        'interview_date' => $interview->interview_date,

                        'start_time' => $interview->start_time,

                        'end_time' => $interview->end_time,

                        'interviewer_added' => $interview->interviewer_added,

                        'meeting_link_added' => $interview->meeting_link_added,

                        'meeting_link_type' => $interview->meeting_link_type,

                        'google_calendar_event_id' => $interview->google_calendar_event_id,

                        'google_meet_conference_id' => $interview->google_meet_conference_id,

                        'location_added' => $interview->location_added,
                    ],
                ]
            );

            AuditLogService::log(
                module: 'interviews',
                entityType: 'interview',
                entityId: $interview->id,
                action: 'created',
                actor: $user,
                data: [
                    'interview' => $this->getInterviewAuditSnapshot(
                        $interview->id
                    ),

                    'owner_user_id' => (int) $interview->created_by,

                    'edited_on_behalf_of' => false,
                ],
                organizationId: $user->organization_id ?? 1
            );

            DB::commit();
            $preparationCommitted = true;

            $interviewNotificationUserIds =
                $this->jobFlowNotificationUserIds(
                    $mapping,
                    $user->organization_id ?? 1,
                    $userId
                );

            if (! empty($interviewNotificationUserIds)) {
                AtsNotificationService::sendToUsers(
                    userIds: $interviewNotificationUserIds,

                    module: 'interviews',

                    process: 'interview_scheduled',

                    type: 'interview_scheduled',

                    title: 'Interview Scheduled',

                    message: ($interview->interview_title ?: 'Candidate Interview').
                        ' has been scheduled.',

                    entityType: 'interview',

                    entityId: (int) $interview->id,

                    data: [
                        'interview_id' => (int) $interview->id,
                        'candidate_pipeline_mapping_id' => (int) $mapping->id,
                        'pipeline_id' => (int) $mapping->pipeline_id,
                        'pipeline_stage_id' => (int) $interview->pipeline_stage_id,
                        'job_id' => $mapping->job_id ? (int) $mapping->job_id : null,
                        'external_job_id' => $mapping->external_job_id ? (int) $mapping->external_job_id : null,
                        'job_source' => $mapping->job_source,
                        'interview_date' => $interview->interview_date,
                        'start_time' => $interview->start_time,
                    ],

                    redirectData: [
                        'module' => 'interviews',
                        'screen' => 'interview_details',
                        'interview_id' => (int) $interview->id,
                        'candidate_pipeline_mapping_id' => (int) $mapping->id,
                        'pipeline_id' => (int) $mapping->pipeline_id,
                        'pipeline_stage_id' => (int) $interview->pipeline_stage_id,
                        'job_id' => $mapping->job_id ? (int) $mapping->job_id : null,
                        'external_job_id' => $mapping->external_job_id ? (int) $mapping->external_job_id : null,
                        'job_source' => $mapping->job_source,
                    ],

                    organizationId: $user->organization_id ?? 1,

                    createdBy: $userId
                );
            }

            return response()->json(
                data_res(
                    200,
                    'Interview scheduled successfully.',
                    $this->getInterviewDetails(
                        $interview->id
                    )
                ),
                200
            );

        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json(data_res(422, $e->getMessage(), $e->errors()), 422);
        } catch (RuntimeException $e) {
            DB::rollBack();

            Log::error(
                'Interview Google Meet store error: '.
                $e->getMessage(),
                [
                    'user_id' => $request->user()?->id,

                    'line' => $e->getLine(),

                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    422,
                    $e->getMessage(),
                    null
                ),
                422
            );

        } catch (Exception $e) {
            DB::rollBack();

            Log::error(
                'Interview store error: '.
                $e->getMessage(),
                [
                    'user_id' => $request->user()?->id,

                    'line' => $e->getLine(),

                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    Config::get(
                        'api_messages.went_wrong'
                    ),
                    null
                ),
                500
            );
        } finally {
            if ($newPreparationPath !== null) {
                $this->deletePreparationAttachment(
                    $preparationCommitted ? $oldPreparationPath : $newPreparationPath
                );
            }
        }
    }

    public function status(Request $request)
    {
        try {
            $user = $request->user();

            if (! $user) {
                return response()->json(
                    data_res(
                        401,
                        'Unauthenticated.',
                        null
                    ),
                    401
                );
            }

            $credential = GoogleCalendarCredential::query()
                ->where('user_id', $user->id)
                ->first();

            return response()->json(
                data_res(
                    200,
                    'Google Calendar status fetched successfully.',
                    [
                        'connected' => (bool) $credential,
                        'google_calendar_connected' => (bool) $credential,
                        'user_id' => $user->id,
                        'connected_at' => optional($credential)->created_at,
                        'last_updated_at' => optional($credential)->updated_at,
                    ]
                ),
                200
            );

        } catch (Exception $e) {

            Log::error('Google Calendar status error: '.$e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json(
                data_res(
                    500,
                    config('api_messages.went_wrong'),
                    null
                ),
                500
            );
        }
    }

    public function update(
        Request $request,
        $id,
        GoogleMeetService $googleMeetService
    ) {
        $newPreparationPath = null;
        $oldPreparationPath = null;
        $preparationCommitted = false;

        DB::beginTransaction();

        try {
            $validator =
                $this->interviewValidator(
                    $request,
                    false
                );

            if ($validator->fails()) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        Config::get(
                            'api_messages.invalid'
                        ),
                        $validator->errors()
                    ),
                    422
                );
            }

            $user = $request->user();

            if (! $user) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        401,
                        'Unauthenticated. Please send a valid Bearer token.',
                        null
                    ),
                    401
                );
            }

            $userId =
                (int) $user->id;

            $interview =
                AtsInterview::with([
                    'pipelineMapping',
                    'pipelineMapping.pipelineStage',
                ])
                    ->find($id);

            if (
                ! $interview ||
                ! $interview->pipelineMapping
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        404,
                        'Interview not found.',
                        null
                    ),
                    404
                );
            }

            $lockedMapping = $this->lockInterviewRecruitmentMapping((int) $interview->candidate_pipeline_mapping_id, $request);
            $interview = AtsInterview::query()->whereKey($interview->id)->lockForUpdate()->first();
            if (! $interview || (int) $interview->candidate_pipeline_mapping_id !== (int) $lockedMapping->id) {
                throw ValidationException::withMessages(['interview' => 'Interview is no longer available.']);
            }
            $interview->setRelation('pipelineMapping', $lockedMapping);

            $isSuperAdmin =
                method_exists($user, 'hasRole')
                &&
                $user->hasRole('super-admin');

            $interviewOwnerUserId =
                (int) (
                    $interview->created_by
                    ?: $userId
                );

            $isEditedOnBehalfOf =
                $isSuperAdmin
                &&
                $interviewOwnerUserId !== $userId;

            $calendarOwnerUserId =
                $isEditedOnBehalfOf
                    ? $interviewOwnerUserId
                    : $userId;

            $auditOldInterview =
                $this->getInterviewAuditSnapshot(
                    $interview->id
                );

            if (
                in_array(
                    $interview->status,
                    [
                        'completed',
                        'cancelled',
                    ],
                    true
                )
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'Completed or cancelled interview cannot be edited.',
                        null
                    ),
                    422
                );
            }

            $mapping =
                $interview->pipelineMapping;

            $stage =
                $this->resolveInterviewStage(
                    $mapping,
                    (int)
                    $request->pipeline_stage_id
                );

            if (
                ! $stage ||
                ! $stage->requires_interview_schedule
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'Invalid interview stage for this candidate pipeline.',
                        null
                    ),
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Candidate Movement Validation
            |--------------------------------------------------------------------------
            */

            $currentStage =
                $mapping->pipelineStage;

            if (
                $currentStage &&
                (int) $currentStage->id !==
                    (int) $stage->id
            ) {
                $currentInterview =
                        AtsInterview::query()
                            ->where(
                                'candidate_pipeline_mapping_id',
                                $mapping->id
                            )
                            ->where(
                                'pipeline_stage_id',
                                $currentStage->id
                            )
                            ->latest('id')
                            ->first();

                if ($currentInterview || ($currentStage->is_required && ($currentStage->requires_interview_schedule || $currentStage->requires_interview_completion))) {

                    if (! $currentInterview) {
                        DB::rollBack();

                        return response()->json(
                            data_res(
                                422,
                                'Schedule and complete the current stage interview before moving the candidate.',
                                [
                                    'action_required' => 'schedule_interview',

                                    'current_stage_id' => $currentStage->id,

                                    'current_stage_name' => $currentStage->name,
                                ]
                            ),
                            422
                        );
                    }

                    if (
                        $currentInterview->status !==
                        'completed'
                    ) {
                        DB::rollBack();

                        return response()->json(
                            data_res(
                                422,
                                'Complete the current stage interview before moving the candidate.',
                                [
                                    'action_required' => 'complete_interview',

                                    'interview_id' => $currentInterview->id,

                                    'interview_status' => $currentInterview->status,
                                ]
                            ),
                            422
                        );
                    }

                    if (
                        $currentInterview->result ===
                        'pending'
                    ) {
                        DB::rollBack();

                        return response()->json(
                            data_res(
                                422,
                                'Record the interview decision before moving the candidate.',
                                [
                                    'action_required' => 'record_interview_result',

                                    'interview_id' => $currentInterview->id,
                                ]
                            ),
                            422
                        );
                    }

                    if (
                        $currentInterview->result ===
                        'on_hold'
                    ) {
                        DB::rollBack();

                        return response()->json(
                            data_res(
                                422,
                                'Candidate is on hold and cannot be moved until the interview result is updated.',
                                null
                            ),
                            422
                        );
                    }

                    if (
                        $currentInterview->result ===
                        'rejected' &&
                        ! $stage->is_rejection_stage
                    ) {
                        DB::rollBack();

                        return response()->json(
                            data_res(
                                422,
                                'Rejected candidate can only be moved to the rejection stage.',
                                [
                                    'required_target' => 'rejection_stage',
                                ]
                            ),
                            422
                        );
                    }
                }

                if (! $this->validateInterviewProcessStage($mapping, $currentStage, true)) {
                    throw ValidationException::withMessages([
                        'pipeline_stage_id' => 'Complete the current stage process before moving the candidate: '.$currentStage->name,
                    ]);
                }

                if (
                    (int) $stage->sort_order >
                    (int) $currentStage->sort_order
                ) {
                    $requiredStages =
                        PipelineStage::query()
                            ->where(
                                'pipeline_id',
                                $mapping->pipeline_id
                            )
                            ->where(
                                'status',
                                'active'
                            )
                            ->where(
                                'sort_order',
                                '>',
                                $currentStage->sort_order
                            )
                            ->where(
                                'sort_order',
                                '<',
                                $stage->sort_order
                            )
                            ->orderBy(
                                'sort_order'
                            )
                            ->get();

                    if (
                        $requiredStages->isNotEmpty()
                    ) {
                        $visitedStageIds =
                            DB::table(
                                'ats_candidate_activities'
                            )
                                ->where(
                                    'candidate_pipeline_mapping_id',
                                    $mapping->id
                                )
                                ->whereNotNull(
                                    'to_stage_id'
                                )
                                ->pluck(
                                    'to_stage_id'
                                )
                                ->map(
                                    fn ($stageId) => (int) $stageId
                                )
                                ->unique()
                                ->values();

                        $visitedStageIds->push(
                            (int)
                            $currentStage->id
                        );

                        $visitedStageIds =
                            $visitedStageIds
                                ->unique()
                                ->values();

                        $missingRequiredStages =
                            $requiredStages
                                ->filter(
                                    function ($requiredStage) use ($visitedStageIds, $mapping) {
                                        if (! $this->validateInterviewProcessStage($mapping, $requiredStage, false)) {
                                            return true;
                                        }

                                        $stageInterview = AtsInterview::query()
                                            ->where('candidate_pipeline_mapping_id', $mapping->id)
                                            ->where('pipeline_stage_id', $requiredStage->id)
                                            ->latest('id')
                                            ->first();

                                        if ($stageInterview) {
                                            return $stageInterview->status !== 'completed'
                                                || ! in_array($stageInterview->result, ['selected', 'next_round'], true);
                                        }

                                        if ($requiredStage->requires_interview_schedule || $requiredStage->requires_interview_completion) {
                                            return (bool) $requiredStage->is_required;
                                        }

                                        return $requiredStage->is_required
                                            && ! $visitedStageIds->contains((int) $requiredStage->id);
                                    }
                                )
                                ->values();

                        if (
                            $missingRequiredStages
                                ->isNotEmpty()
                        ) {
                            DB::rollBack();

                            return response()->json(
                                data_res(
                                    422,
                                    'Candidate cannot skip required pipeline stages.',
                                    [
                                        'action_required' => 'complete_required_stage',

                                        'current_stage' => [
                                            'id' => $currentStage->id,

                                            'name' => $currentStage->name,

                                            'sort_order' => $currentStage->sort_order,
                                        ],

                                        'target_stage' => [
                                            'id' => $stage->id,

                                            'name' => $stage->name,

                                            'sort_order' => $stage->sort_order,
                                        ],

                                        'required_stages' => $missingRequiredStages
                                            ->map(
                                                function (
                                                    $requiredStage
                                                ) {
                                                    return [
                                                        'id' => $requiredStage->id,

                                                        'name' => $requiredStage->name,

                                                        'slug' => $requiredStage->slug,

                                                        'sort_order' => $requiredStage->sort_order,

                                                        'is_required' => (bool)
                                                            $requiredStage->is_required,

                                                        'requires_interview_schedule' => (bool)
                                                            $requiredStage->requires_interview_schedule,

                                                        'requires_interview_completion' => (bool)
                                                            $requiredStage->requires_interview_completion,
                                                    ];
                                                }
                                            )
                                            ->values(),
                                    ]
                                ),
                                422
                            );
                        }
                    }
                }
            }

            [
                $startTime,
                $endTime
            ] = $this->buildTimes(
                $request->start_time,
                (int) $request->duration_minutes
            );

            $meeting =
                $this->prepareMeetingDetails(
                    $request
                );

            $location =
                $this->prepareLocationDetails(
                    $request
                );

            $oldGoogleEventId =
                $interview->google_calendar_event_id;

            $oldMeetingLink =
                $interview->meeting_link;

            $oldConferenceId =
                $interview->google_meet_conference_id;

            $oldCalendarEventLink =
                $interview->google_calendar_event_link;

            $shouldAutoGenerateMeet =
                $request->interview_type === 'video_call'
                && $request->meeting_link_type === 'auto_generate';

            if ($shouldAutoGenerateMeet) {
                $googleCredential =
                    $this->getGoogleCalendarCredential(
                        $calendarOwnerUserId
                    );

                if (! $googleCredential) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            422,
                            'Google Calendar is not connected. Please connect Google Calendar first.',
                            [
                                'google_calendar_connected' => false,

                                'connect_api' => '/api/google/calendar/connect',
                            ]
                        ),
                        422
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Existing interview status remains unchanged here
            |--------------------------------------------------------------------------
            */

            $oldPreparationPath = $interview->preparation_attachment;

            if ($request->hasFile('preparation_attachment')) {
                $newPreparationPath = $this->storePreparationAttachment(
                    $request,
                    (int) ($user->organization_id ?? 1)
                );
            } elseif (empty($oldPreparationPath) || ! Storage::disk('local')->exists($oldPreparationPath)) {
                throw ValidationException::withMessages([
                    'preparation_attachment' => 'An interview preparation attachment is required.',
                ]);
            }

            $interview->update([
                'pipeline_stage_id' => $stage->id,

                'interview_title' => $request->interview_title,

                'description' => $request->description,

                'interview_type' => $request->interview_type,

                'interview_date' => $request->interview_date,

                'start_time' => $startTime,

                'end_time' => $endTime,

                'duration_minutes' => $request->duration_minutes,

                'time_zone' => $request->time_zone
                    ?? $interview->time_zone
                    ?? 'Asia/Kolkata',

                'interviewer_added' => $request->boolean(
                    'interviewer_added'
                ),

                'meeting_link_added' => $meeting[
                        'meeting_link_added'
                    ],

                'meeting_link_type' => $meeting[
                        'meeting_link_type'
                    ],

                'meeting_link' => $meeting[
                        'meeting_link'
                    ],

                'location_added' => $location[
                        'location_added'
                    ],

                'location' => $location['location'],

                'candidate_calendar_invite' => $request->boolean(
                    'candidate_calendar_invite'
                ),

                'interviewer_calendar_invite' => $request->boolean(
                    'interviewer_calendar_invite'
                ),

                'candidate_note' => $request->candidate_note,

                'preparation_instructions' => $request->input('preparation_instructions'),
                'preparation_attachment' => $newPreparationPath ?? $oldPreparationPath,

                'updated_by' => $userId,
            ]);

            AtsInterviewInterviewer::where(
                'interview_id',
                $interview->id
            )->delete();

            if (
                $request->boolean(
                    'interviewer_added'
                )
            ) {
                $this->saveInterviewers(
                    $interview,
                    $request->input(
                        'interviewers',
                        []
                    )
                );
            }

            $googleMeetingPayload = [
                'title' => $interview->interview_title
                    ?: 'Candidate Interview',

                'description' => $interview->description,

                'interview_date' => $request->interview_date,

                'start_time' => $startTime,

                'end_time' => $endTime,

                'time_zone' => $interview->time_zone
                    ?: 'Asia/Kolkata',

                'attendees' => $this->prepareGoogleAttendees(
                    $request
                ),
            ];

            if ($shouldAutoGenerateMeet) {
                if (! empty($oldGoogleEventId)) {
                    $googleMeeting =
                        $googleMeetService->updateMeeting(
                            $calendarOwnerUserId,
                            $oldGoogleEventId,
                            $googleMeetingPayload
                        );
                } else {
                    $googleMeeting =
                        $googleMeetService->createMeeting(
                            $calendarOwnerUserId,
                            $googleMeetingPayload
                        );
                }

                $interview->update([
                    'meeting_link_added' => true,

                    'meeting_link_type' => 'auto_generate',

                    'meeting_link' => $googleMeeting[
                            'meeting_link'
                        ]
                        ?? $oldMeetingLink,

                    'google_calendar_event_id' => $googleMeeting[
                            'google_calendar_event_id'
                        ]
                        ?? $oldGoogleEventId,

                    'google_meet_conference_id' => $googleMeeting[
                            'google_meet_conference_id'
                        ]
                        ?? $oldConferenceId,

                    'google_calendar_event_link' => $googleMeeting[
                            'calendar_event_link'
                        ]
                        ?? $oldCalendarEventLink,
                ]);

            } elseif (
                $request->interview_type ===
                'video_call'
            ) {
                if (! empty($oldGoogleEventId)) {
                    $googleMeetService->deleteMeeting(
                        $calendarOwnerUserId,
                        $oldGoogleEventId
                    );
                }

                $interview->update([
                    'meeting_link_added' => ! empty(
                        $meeting[
                            'meeting_link'
                        ]
                    ),

                    'meeting_link_type' => $meeting[
                            'meeting_link_type'
                        ],

                    'meeting_link' => $meeting[
                            'meeting_link'
                        ],

                    'google_calendar_event_id' => null,

                    'google_meet_conference_id' => null,

                    'google_calendar_event_link' => null,
                ]);

            } else {
                if (! empty($oldGoogleEventId)) {
                    $googleMeetService->deleteMeeting(
                        $calendarOwnerUserId,
                        $oldGoogleEventId
                    );
                }

                $interview->update([
                    'meeting_link_added' => false,

                    'meeting_link_type' => null,

                    'meeting_link' => null,

                    'google_calendar_event_id' => null,

                    'google_meet_conference_id' => null,

                    'google_calendar_event_link' => null,
                ]);
            }

            $interview->refresh();

            /*
            |--------------------------------------------------------------------------
            | Candidate mapping remains on selected interview stage
            |--------------------------------------------------------------------------
            */

            $mapping->refresh();

            // Synchronize recruitment status
            $this->syncInterviewRecruitmentStatus(
                $interview,
                $request
            );

            CandidateActivityLogger::log(
                $mapping,
                'interview_updated',
                'Interview details updated',
                (
                    $interview->interview_title
                    ?: $stage->name
                ).' details were updated.',
                [
                    'pipeline_stage_id' => $stage->id,

                    'subject_type' => 'interview',

                    'subject_id' => $interview->id,

                    'actor_id' => $userId,

                    'metadata' => [
                        'interview_type' => $interview->interview_type,

                        'interview_date' => $interview->interview_date,

                        'start_time' => $interview->start_time,

                        'end_time' => $interview->end_time,

                        'duration_minutes' => $interview->duration_minutes,

                        'meeting_link_added' => $interview->meeting_link_added,

                        'meeting_link_type' => $interview->meeting_link_type,

                        'google_calendar_event_id' => $interview->google_calendar_event_id,

                        'google_meet_conference_id' => $interview->google_meet_conference_id,
                    ],
                ]
            );

            $auditNewInterview =
                $this->getInterviewAuditSnapshot(
                    $interview->id
                );

            $auditChangedFields =
                $this->getInterviewAuditChangedFields(
                    $auditOldInterview,
                    $auditNewInterview
                );

            if (! empty($auditChangedFields)) {
                AuditLogService::log(
                    module: 'interviews',
                    entityType: 'interview',
                    entityId: $interview->id,
                    action: 'updated',
                    actor: $user,
                    data: [
                        'interview' => $auditNewInterview,

                        'changed_fields' => $auditChangedFields,

                        'owner_user_id' => $interviewOwnerUserId,

                        'edited_on_behalf_of' => $isEditedOnBehalfOf,
                    ],
                    organizationId: $user->organization_id ?? 1
                );
            }

            DB::commit();
            $preparationCommitted = true;

            $interviewNotificationUserIds =
                $this->jobFlowNotificationUserIds(
                    $mapping,
                    $user->organization_id ?? 1,
                    $userId
                );

            if (
                ! empty($auditChangedFields)
                &&
                ! empty($interviewNotificationUserIds)
            ) {
                AtsNotificationService::sendToUsers(
                    userIds: $interviewNotificationUserIds,
                    module: 'interviews',
                    process: 'interview_updated',
                    type: 'interview_updated',
                    title: 'Interview Updated',
                    message: ($interview->interview_title ?: 'Candidate Interview').' has been updated.',
                    entityType: 'interview',
                    entityId: (int) $interview->id,
                    data: [
                        'interview_id' => (int) $interview->id,
                        'candidate_pipeline_mapping_id' => (int) $mapping->id,
                        'pipeline_id' => (int) $mapping->pipeline_id,
                        'pipeline_stage_id' => (int) $interview->pipeline_stage_id,
                        'job_id' => $mapping->job_id ? (int) $mapping->job_id : null,
                        'external_job_id' => $mapping->external_job_id ? (int) $mapping->external_job_id : null,
                        'job_source' => $mapping->job_source,
                        'changed_fields' => $auditChangedFields,
                    ],
                    redirectData: [
                        'module' => 'interviews',
                        'screen' => 'interview_details',
                        'interview_id' => (int) $interview->id,
                        'candidate_pipeline_mapping_id' => (int) $mapping->id,
                        'pipeline_id' => (int) $mapping->pipeline_id,
                        'pipeline_stage_id' => (int) $interview->pipeline_stage_id,
                        'job_id' => $mapping->job_id ? (int) $mapping->job_id : null,
                        'external_job_id' => $mapping->external_job_id ? (int) $mapping->external_job_id : null,
                        'job_source' => $mapping->job_source,
                    ],
                    organizationId: $user->organization_id ?? 1,
                    createdBy: $userId
                );
            }

            return response()->json(
                data_res(
                    200,
                    'Interview updated successfully.',
                    $this->getInterviewDetails(
                        $interview->id
                    )
                ),
                200
            );

        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json(data_res(422, $e->getMessage(), $e->errors()), 422);
        } catch (RuntimeException $e) {
            DB::rollBack();

            Log::error(
                'Interview Google Meet update error: '.
                $e->getMessage(),
                [
                    'user_id' => $request->user()?->id,

                    'interview_id' => $id,

                    'line' => $e->getLine(),

                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    422,
                    $e->getMessage(),
                    null
                ),
                422
            );

        } catch (Exception $e) {
            DB::rollBack();

            Log::error(
                'Interview update error: '.
                $e->getMessage(),
                [
                    'user_id' => $request->user()?->id,

                    'interview_id' => $id,

                    'line' => $e->getLine(),

                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    Config::get(
                        'api_messages.went_wrong'
                    ),
                    null
                ),
                500
            );
        } finally {
            if ($newPreparationPath !== null) {
                $this->deletePreparationAttachment(
                    $preparationCommitted ? $oldPreparationPath : $newPreparationPath
                );
            }
        }
    }

    /**
     * Resolve the authenticated ATS user's Google Calendar credential.
     *
     * The google_calendar_credentials table has no organization_id column,
     * therefore the credential must be matched only through user_id.
     */
    private function getGoogleCalendarCredential(int $userId): ?GoogleCalendarCredential
    {
        return GoogleCalendarCredential::query()
            ->where('user_id', $userId)
            ->whereNotNull('access_token')
            ->first();
    }

    private function prepareGoogleAttendees(Request $request): array
    {
        $attendees = [];

        if (
            $request->boolean('candidate_calendar_invite')
            && ! empty($request->candidate_email)
            && filter_var($request->candidate_email, FILTER_VALIDATE_EMAIL)
        ) {
            $attendees[] = [
                'email' => $request->candidate_email,
                'name' => $request->candidate_name ?? null,
            ];
        }

        if (
            $request->boolean('interviewer_calendar_invite')
            && $request->boolean('interviewer_added')
        ) {
            foreach ($request->input('interviewers', []) as $interviewer) {
                if (
                    is_array($interviewer)
                    && ! empty($interviewer['email'])
                    && filter_var($interviewer['email'], FILTER_VALIDATE_EMAIL)
                ) {
                    $attendees[] = [
                        'email' => $interviewer['email'],
                        'name' => $interviewer['name'] ?? null,
                    ];
                }
            }
        }

        return collect($attendees)
            ->filter(fn ($attendee) => ! empty($attendee['email']))
            ->unique('email')
            ->values()
            ->all();
    }

    public function index(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'status' => 'nullable|in:scheduled,in_progress,completed,cancelled,rescheduled,no_show',
                'result' => 'nullable|in:pending,selected,rejected,on_hold,next_round',

                'job_id' => 'nullable|integer',
                'external_job_id' => 'nullable|integer',
                'company_id' => 'nullable|integer|min:1',
                'location' => 'nullable|string|max:255',
                'page' => 'nullable|integer|min:1',

                'candidate_id' => 'nullable|integer',
                'external_candidate_id' => 'nullable|integer',

                'candidate_source' => 'nullable|in:ats_candidate,workassist_candidate',
                'job_source' => 'nullable|in:ats_jobs_only,ats_posted_workassist_job,workassist_job',

                'pipeline_id' => 'nullable|integer',
                'pipeline_stage_id' => 'nullable|integer',

                'interview_type' => 'nullable|in:video_call,phone_call,on_site,other',
                'interviewer_id' => 'nullable|integer',

                'interview_date' => 'nullable|date',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date|after_or_equal:from_date',

                'search' => 'nullable|string|max:255',

                'sort_by' => 'nullable|in:new_to_old,old_to_new,a_to_z,z_to_a',

                'per_page' => 'nullable|integer|min:1|max:100',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    data_res(
                        422,
                        Config::get('api_messages.invalid'),
                        $validator->errors()
                    ),
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Workassist search resolution
            |--------------------------------------------------------------------------
            |
            | Workassist candidate/job names local relation me nahi hain.
            | Search text ke basis par matching external ids resolve karenge.
            |
            */

            $matchedExternalCandidateIds = [];
            $matchedExternalJobIds = [];

            if ($request->filled('search')) {
                $search = trim($request->search);

                $allExternalCandidateIds = AtsInterview::query()
                    ->where('candidate_source', 'workassist_candidate')
                    ->whereNotNull('external_candidate_id')
                    ->pluck('external_candidate_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->toArray();

                $allExternalJobIds = AtsInterview::query()
                    ->whereIn('job_source', [
                        'workassist_job',
                        'ats_posted_workassist_job',
                    ])
                    ->whereNotNull('external_job_id')
                    ->pluck('external_job_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->toArray();

                $workassistSearchCandidates = $this->fetchWorkassistCandidates(
                    $allExternalCandidateIds
                );

                $workassistSearchJobs = $this->fetchWorkassistJobs(
                    $allExternalJobIds
                );

                $matchedExternalCandidateIds = $workassistSearchCandidates
                    ->filter(function ($candidate) use ($search) {
                        $candidateName = strtolower(
                            trim((string) data_get($candidate, 'full_name'))
                        );

                        $candidateEmail = strtolower(
                            trim((string) data_get($candidate, 'email'))
                        );

                        $searchValue = strtolower($search);

                       $mobileNumber = trim(
    (string) data_get($candidate, 'mobile_number')
);

$mobileParts = preg_split('/\s+/', $mobileNumber);
$mobileNumber = end($mobileParts);

$mobileMatch =
    preg_match('/^[0-9]{10}$/D', $search) === 1
    && $mobileNumber === $search;

return str_contains($candidateName, $searchValue)
    || str_contains($candidateEmail, $searchValue)
    || $mobileMatch;
                    })
                    ->pluck('id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->toArray();

                $matchedExternalJobIds = $workassistSearchJobs
                    ->filter(function ($job) use ($search) {
                        $jobTitle = strtolower(
                            trim((string) data_get($job, 'job_title'))
                        );

                        $searchValue = strtolower($search);

                        return str_contains($jobTitle, $searchValue);
                    })
                    ->map(function ($job) {
                        return data_get($job, 'external_job_id')
                            ?? data_get($job, 'id');
                    })
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->toArray();
            }

            $query = AtsInterview::query()
                ->with([
                    'candidate',
                    'job',
                    'pipelineMapping',
                    'pipeline',
                    'pipelineStage',
                    'interviewers.interviewer',
                    'feedbacks',
                    'creator',
                    'updater',
                    'decisionMaker',
                ]);

            /*
|--------------------------------------------------------------------------
| Organization Wise Interview Visibility
|--------------------------------------------------------------------------
*/

            $user = $request->user();

            if (! $user) {
                return response()->json(
                    data_res(401, 'Unauthenticated.', null),
                    401
                );
            }

          $this->applyInterviewVisibility($query, $user);
            /*
            |--------------------------------------------------------------------------
            | Direct filters
            |--------------------------------------------------------------------------
            */

            foreach ([
                'status',
                'result',
                'job_id',
                'external_job_id',
                'candidate_id',
                'external_candidate_id',
                'candidate_source',
                'job_source',
                'pipeline_id',
                'pipeline_stage_id',
                'interview_type',
            ] as $field) {
                if ($request->filled($field)) {
                    $query->where($field, $request->{$field});
                }
            }
            /*
|--------------------------------------------------------------------------
| Company and Job Location Filters
|--------------------------------------------------------------------------
*/

            if ($request->filled('company_id')) {
                $query->whereHas(
                    'job.companyDetail',
                    function ($companyQuery) use ($request) {
                        $companyQuery->where(
                            'company_id',
                            (int) $request->company_id
                        );
                    }
                );
            }

            if ($request->filled('location')) {
                $location = trim((string) $request->location);

                $query->whereHas(
                    'job.jobLocation',
                    function ($locationQuery) use ($location) {
                        $locationQuery->whereRaw(
                            'LOWER(TRIM(city_name)) = ?',
                            [mb_strtolower($location)]
                        );
                    }
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Interviewer filter
            |--------------------------------------------------------------------------
            */

            if ($request->filled('interviewer_id')) {
                $query->whereHas(
                    'interviewers',
                    function ($q) use ($request) {
                        $q->where(
                            'interviewer_id',
                            $request->interviewer_id
                        );
                    }
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Date filters
            |--------------------------------------------------------------------------
            */

            if ($request->filled('interview_date')) {
                $query->whereDate(
                    'interview_date',
                    $request->interview_date
                );
            }

            if ($request->filled('from_date')) {
                $query->whereDate(
                    'interview_date',
                    '>=',
                    $request->from_date
                );
            }

            if ($request->filled('to_date')) {
                $query->whereDate(
                    'interview_date',
                    '<=',
                    $request->to_date
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Search
            |--------------------------------------------------------------------------
            |
            | Search only by:
            | candidate name
            | candidate email
            | job title
            |
            */

            if ($request->filled('search')) {
                $search = trim($request->search);

                $query->where(function ($q) use (
                    $search,
                    $matchedExternalCandidateIds,
                    $matchedExternalJobIds
                ) {
                  $q->whereHas(
    'candidate',
    function ($candidateQuery) use ($search) {
        $candidateQuery
            ->where('full_name', 'like', "%{$search}%")
            ->orWhere('email', 'like', "%{$search}%")
            ->when(
                preg_match('/^[0-9]{10}$/D', $search) === 1,
                function ($mobileQuery) use ($search) {
                    $mobileQuery->orWhere(
                        'mobile_number',
                        '=',
                        $search
                    );
                }
            );
    }
)
                        ->orWhereHas(
                            'job',
                            function ($jobQuery) use ($search) {
                                $jobQuery->where(
                                    'job_title',
                                    'like',
                                    "%{$search}%"
                                );
                            }
                        );

                    /*
|--------------------------------------------------------------------------
| Search By Interview, Job and Candidate IDs
|--------------------------------------------------------------------------
*/

                    if (ctype_digit($search)) {
                        $searchId = (int) $search;

                        $q->orWhere('ats_interviews.id', $searchId)
                            ->orWhere('ats_interviews.job_id', $searchId)
                            ->orWhere('ats_interviews.external_job_id', $searchId)
                            ->orWhere('ats_interviews.candidate_id', $searchId)
                            ->orWhere('ats_interviews.external_candidate_id', $searchId);
                    }
                    /*
                    |--------------------------------------------------------------------------
                    | Search By Company ID and Company Name
                    |--------------------------------------------------------------------------
                    */

                    $q->orWhereHas(
                        'job.companyDetail',
                        function ($companyQuery) use ($search) {
                            $companyQuery->where(function ($companyFilter) use ($search) {

                                $companyFilter->whereHas(
                                    'company',
                                    function ($company) use ($search) {
                                        $company->where(
                                            'company_name',
                                            'like',
                                            "%{$search}%"
                                        );
                                    }
                                );

                                if (ctype_digit($search)) {
                                    $companyFilter->orWhere(
                                        'company_id',
                                        (int) $search
                                    );
                                }
                            });
                        }
                    );
                    if (! empty($matchedExternalCandidateIds)) {
                        $q->orWhere(function ($externalCandidateQuery) use (
                            $matchedExternalCandidateIds
                        ) {
                            $externalCandidateQuery
                                ->where(
                                    'candidate_source',
                                    'workassist_candidate'
                                )
                                ->whereIn(
                                    'external_candidate_id',
                                    $matchedExternalCandidateIds
                                );
                        });
                    }

                    if (! empty($matchedExternalJobIds)) {
                        $q->orWhere(function ($externalJobQuery) use (
                            $matchedExternalJobIds
                        ) {
                            $externalJobQuery
                                ->whereIn('job_source', [
                                    'workassist_job',
                                    'ats_posted_workassist_job',
                                ])
                                ->whereIn(
                                    'external_job_id',
                                    $matchedExternalJobIds
                                );
                        });
                    }
                });
            }

            /*
            |--------------------------------------------------------------------------
            | Summary
            |--------------------------------------------------------------------------
            */

            $summaryBase = clone $query;

            $summary = [
                'total_interviews' => (clone $summaryBase)->count(),

                'scheduled' => (clone $summaryBase)
                    ->where('status', 'scheduled')
                    ->count(),

                'in_progress' => (clone $summaryBase)
                    ->where('status', 'in_progress')
                    ->count(),

                'completed' => (clone $summaryBase)
                    ->where('status', 'completed')
                    ->count(),

                'cancelled' => (clone $summaryBase)
                    ->where('status', 'cancelled')
                    ->count(),

                'rescheduled' => (clone $summaryBase)
                    ->where('status', 'rescheduled')
                    ->count(),

                'no_show' => (clone $summaryBase)
                    ->where('status', 'no_show')
                    ->count(),
            ];

            /*
            |--------------------------------------------------------------------------
            | Sorting
            |--------------------------------------------------------------------------
            |
            | A-Z/Z-A candidate name ke according apply hoga for ATS candidates.
            | Workassist candidates final response collection me reorder honge.
            |
            */

            match ($request->sort_by ?? 'new_to_old') {
                'old_to_new' => $query
                    ->orderBy('created_at', 'asc')
                    ->orderBy('id', 'asc'),

                'a_to_z' => $query
                    ->orderByRaw(
                        '
                    CASE
                        WHEN candidate_source = ?
                        THEN 0
                        ELSE 1
                    END ASC
                    ',
                        ['ats_candidate']
                    )
                    ->orderBy('created_at', 'desc')
                    ->orderBy('id', 'desc'),

                'z_to_a' => $query
                    ->orderByRaw(
                        '
                    CASE
                        WHEN candidate_source = ?
                        THEN 0
                        ELSE 1
                    END ASC
                    ',
                        ['ats_candidate']
                    )
                    ->orderBy('created_at', 'desc')
                    ->orderBy('id', 'desc'),

                default => $query
                    ->orderBy('created_at', 'desc')
                    ->orderBy('id', 'desc'),
            };

            /** @var LengthAwarePaginator $interviews */
            $interviews = $query->paginate(
                $request->get('per_page', 10)
            );

            /*
            |--------------------------------------------------------------------------
            | Current page Workassist jobs
            |--------------------------------------------------------------------------
            */

            $externalJobIds = $interviews
                ->getCollection()
                ->whereIn('job_source', [
                    'workassist_job',
                    'ats_posted_workassist_job',
                ])
                ->pluck('external_job_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();

            $workassistJobsById = $this
                ->fetchWorkassistJobs($externalJobIds)
                ->keyBy(function ($job) {
                    return (int) (
                        data_get($job, 'external_job_id')
                        ?? data_get($job, 'id')
                    );
                });

            /*
            |--------------------------------------------------------------------------
            | Current page Workassist candidates
            |--------------------------------------------------------------------------
            */

            $externalCandidateIds = $interviews
                ->getCollection()
                ->where('candidate_source', 'workassist_candidate')
                ->pluck('external_candidate_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();

            $workassistCandidatesById = $this
                ->fetchWorkassistCandidates($externalCandidateIds)
                ->keyBy(fn ($candidate) => (int) data_get($candidate, 'id'));

            /*
            |--------------------------------------------------------------------------
            | Format interview response
            |--------------------------------------------------------------------------
            */

            $formattedInterviews = $interviews
                ->getCollection()
                ->map(function ($interview) use (
                    $workassistJobsById,
                    $workassistCandidatesById
                ) {
                    $workassistCandidate = $interview->external_candidate_id
                        ? $workassistCandidatesById->get(
                            (int) $interview->external_candidate_id
                        )
                        : null;

                    $workassistJob = $interview->external_job_id
                        ? $workassistJobsById->get(
                            (int) $interview->external_job_id
                        )
                        : null;

                    if (
                        $interview->candidate_source ===
                        'workassist_candidate'
                    ) {
                        $candidateName = data_get(
                            $workassistCandidate,
                            'full_name'
                        );

                        $candidateEmail = data_get(
                            $workassistCandidate,
                            'email'
                        );

                        $candidateMobile = data_get(
                            $workassistCandidate,
                            'mobile_number'
                        );

                        $candidateCountryCode = data_get(
                            $workassistCandidate,
                            'country_code'
                        ) ?? data_get(
                            $workassistCandidate,
                            'mobile_country_code'
                        );

                        $candidateProfileImage = data_get(
                            $workassistCandidate,
                            'profile_image.file_path'
                        ) ?? data_get(
                            $workassistCandidate,
                            'profile_image'
                        );
                    } else {
                        $candidateName = $interview->candidate?->full_name;
                        $candidateEmail = $interview->candidate?->email;
                        $candidateMobile = $interview->candidate?->mobile_number;
                        $candidateCountryCode =
                            $interview->candidate?->mobile_country_code;

                        $candidateProfileImage = data_get(
                            $interview->candidate,
                            'profileImage.file_path'
                        ) ?? data_get(
                            $interview->candidate,
                            'profile_image'
                        );
                    }

                    if (
                        in_array(
                            $interview->job_source,
                            [
                                'workassist_job',
                                'ats_posted_workassist_job',
                            ],
                            true
                        )
                    ) {
                        $jobTitle = data_get(
                            $workassistJob,
                            'job_title'
                        ) ?? $interview->job?->job_title;

                        $jobSlug = data_get(
                            $workassistJob,
                            'slug'
                        ) ?? $interview->job?->slug;

                        $jobDisplayId = $interview->job_id
                            ?? $interview->external_job_id;
                    } else {
                        $jobTitle = $interview->job?->job_title;
                        $jobSlug = $interview->job?->slug;
                        $jobDisplayId = $interview->job_id;
                    }

                    $interviewerList = $interview
                        ->interviewers
                        ->map(function ($assignedInterviewer) {
                            $internalUser =
                                $assignedInterviewer->interviewer;

                            $name =
                                $assignedInterviewer->interviewer_name
                                ?: (
                                    $internalUser
                                        ? trim(
                                            ($internalUser->first_name ?? '').
                                            ' '.
                                            ($internalUser->last_name ?? '')
                                        )
                                        : null
                                );

                            $email =
                                $assignedInterviewer->interviewer_email
                                ?: $internalUser?->email;

                            return [
                                'id' => $assignedInterviewer->id,
                                'interviewer_id' => $assignedInterviewer->interviewer_id,
                                'interviewer_type' => $assignedInterviewer->interviewer_type,
                                'name' => $name,
                                'email' => $email,
                              'profile_image' => $internalUser
    ? app(UserAvatarService::class)->cachedAvatarUrl($internalUser)
    : null,
                                'company' => $assignedInterviewer->company,
                                'designation' => $assignedInterviewer->designation,
                                'role_in_interview' => $assignedInterviewer->role_in_interview,
                                'status' => $assignedInterviewer->status,
                            ];
                        })
                        ->values();

                    $startTime = $interview->start_time
                        ? Carbon::parse($interview->start_time)
                            ->format('h:i A')
                        : null;

                    $endTime = $interview->end_time
                        ? Carbon::parse($interview->end_time)
                            ->format('h:i A')
                        : null;

                    return [
                        'id' => $interview->id,

                        'candidate' => [
                            'id' => $interview->candidate_id
                                ?? $interview->external_candidate_id,
                            'candidate_id' => $interview->candidate_id,
                            'external_candidate_id' => $interview->external_candidate_id,
                            'candidate_source' => $interview->candidate_source,
                            'name' => $candidateName,
                            'email' => $candidateEmail,
                            'mobile_country_code' => $candidateCountryCode,
                            'mobile_number' => $candidateMobile,
                            'profile_image' => $candidateProfileImage,
                        ],

                        'job' => [
                            'id' => $jobDisplayId,
                            'job_id' => $interview->job_id,
                            'external_job_id' => $interview->external_job_id,
                            'job_source' => $interview->job_source,
                            'job_title' => $jobTitle,
                            'slug' => $jobSlug,
                        ],

                        'stage' => $interview->pipelineStage
                            ? [
                                'id' => $interview->pipelineStage->id,
                                'pipeline_id' => $interview->pipelineStage->pipeline_id,
                                'name' => $interview->pipelineStage->name,
                                'slug' => $interview->pipelineStage->slug,
                                'sort_order' => $interview->pipelineStage->sort_order,
                            ]
                            : null,

                        'interview_date' => optional($interview->interview_date)
                            ->format('Y-m-d'),

                        'interview_date_display' => optional($interview->interview_date)
                            ->format('M d, Y'),

                        'start_time' => $interview->start_time,
                        'end_time' => $interview->end_time,

                        'time_display' => $startTime && $endTime
                                ? "{$startTime} - {$endTime}"
                                : $startTime,

                        'duration_minutes' => $interview->duration_minutes,

                        'time_zone' => $interview->time_zone,

                        'interviewers_count' => $interviewerList->count(),

                        'interviewers' => $interviewerList,

                        'status' => $interview->status,

                        'status_name' => match ($interview->status) {
                            'scheduled' => 'Scheduled',
                            'in_progress' => 'In Progress',
                            'completed' => 'Completed',
                            'cancelled' => 'Cancelled',
                            'rescheduled' => 'Rescheduled',
                            'no_show' => 'No Show',
                            default => ucfirst(
                                str_replace(
                                    '_',
                                    ' ',
                                    $interview->status
                                )
                            ),
                        },

                        'result' => $interview->result,

                        'interview_type' => $interview->interview_type,

                        'interview_type_name' => match (
                            $interview->interview_type
                        ) {
                            'video_call' => 'Video Call',
                            'phone_call' => 'Phone Call',
                            'on_site' => 'On-site',
                            'other' => 'Other',
                            default => ucfirst(
                                str_replace(
                                    '_',
                                    ' ',
                                    $interview->interview_type
                                )
                            ),
                        },

                        'interview_title' => $interview->interview_title,

                        'description' => $interview->description,

                        'meeting_link_added' => $interview->meeting_link_added,

                        'meeting_link' => $interview->meeting_link,

                        'location_added' => $interview->location_added,

                        'location' => $interview->location,

                        'candidate_note' => $interview->candidate_note,

                        'preparation_instructions' => $interview->preparation_instructions,
                        'preparation_attachment' => $interview->preparation_attachment,
                        'preparation_attachment_name' => $interview->preparation_attachment_name,
                        'preparation_attachment_url' => $interview->preparation_attachment_url,

                        'candidate_pipeline_mapping_id' => $interview->candidate_pipeline_mapping_id,

                        'pipeline_id' => $interview->pipeline_id,

                        'pipeline' => $interview->pipeline
                            ? [
                                'id' => $interview->pipeline->id,
                                'name' => $interview->pipeline->name,
                            ]
                            : null,

                        'actions' => [
                            'can_view' => true,

                            'can_edit' => in_array(
                                $interview->status,
                                ['scheduled', 'rescheduled'],
                                true
                            ),

                            'can_reschedule' => in_array(
                                $interview->status,
                                ['scheduled', 'rescheduled'],
                                true
                            ),

                            'can_start' => in_array(
                                $interview->status,
                                ['scheduled', 'rescheduled'],
                                true
                            ),

                            'can_complete' => $interview->status === 'in_progress',

                            'can_cancel' => in_array(
                                $interview->status,
                                [
                                    'scheduled',
                                    'rescheduled',
                                    'in_progress',
                                ],
                                true
                            ),

                            'can_add_feedback' => in_array(
                                $interview->status,
                                ['in_progress', 'completed'],
                                true
                            ),
                        ],

                        'created_at' => $interview->created_at,

                        'updated_at' => $interview->updated_at,
                    ];
                });

            /*
            |--------------------------------------------------------------------------
            | Candidate name A-Z/Z-A
            |--------------------------------------------------------------------------
            */

            if ($request->sort_by === 'a_to_z') {
                $formattedInterviews = $formattedInterviews
                    ->sortBy(
                        fn ($item) => strtolower(
                            (string) data_get(
                                $item,
                                'candidate.name',
                                ''
                            )
                        ),
                        SORT_NATURAL
                    )
                    ->values();
            }

            if ($request->sort_by === 'z_to_a') {
                $formattedInterviews = $formattedInterviews
                    ->sortByDesc(
                        fn ($item) => strtolower(
                            (string) data_get(
                                $item,
                                'candidate.name',
                                ''
                            )
                        ),
                        SORT_NATURAL
                    )
                    ->values();
            }

            $interviews->setCollection($formattedInterviews);

            /*
            |--------------------------------------------------------------------------
            | Master data
            |--------------------------------------------------------------------------
            */

            $masterData = $this->getInterviewMasterData($request);

            return response()->json(
                data_res(
                    200,
                    'Interviews fetched successfully.',
                    [
                        'summary' => $summary,

                        // Newly appended. Existing response untouched.
                        'master_data' => $masterData,

                        'interviews' => $interviews,
                    ]
                ),
                200
            );
        } catch (Exception $e) {
            Log::error(
                'Interview list error: '.$e->getMessage(),
                [
                    'line' => $e->getLine(),
                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    Config::get('api_messages.went_wrong'),
                    [
                        'error' => $e->getMessage(),
                        'line' => $e->getLine(),
                    ]
                ),
                500
            );
        }
    }

    public function show($id)
    {
        try {
           $user = request()->user();

if (! $user) {
    return response()->json(
        data_res(401, 'Unauthenticated.', null),
        401
    );
}

$hasAccess = $this->applyInterviewVisibility(
    AtsInterview::query(),
    $user
)->whereKey($id)->exists();

if (! $hasAccess) {
    return response()->json(
        data_res(404, 'Interview not found.', null),
        404
    );
}

$interview = $this->getInterviewDetails($id);

if (! $interview) {
    return response()->json(
        data_res(404, 'Interview not found.', null),
        404
    );
}
            $interview->setAttribute(
                'audit_log',
                null
            );

            if (
                $user
                &&
                method_exists($user, 'hasRole')
                &&
                $user->hasRole('super-admin')
            ) {
                $interview->setAttribute(
                    'audit_log',
                    AuditLogService::getEntityLog(
                        organizationId: $user->organization_id ?? 1,

                        module: 'interviews',

                        entityType: 'interview',

                        entityId: $interview->id
                    )
                );
            }

            return response()->json(
                data_res(200, 'Interview details fetched successfully.', $interview),
                200
            );
        } catch (Exception $e) {
            Log::error('Interview show error: '.$e->getMessage());

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

    public function destroy(
        Request $request,
        $id,
        GoogleMeetService $googleMeetService
    ) {
        DB::beginTransaction();

        try {
            $user = $request->user();

            if (! $user) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        401,
                        'Unauthenticated. Please send a valid Bearer token.',
                        null
                    ),
                    401
                );
            }

            $userId = (int) $user->id;

            $interview = AtsInterview::with([
                'pipelineMapping',
                'pipelineStage',
            ])->find($id);

            if (! $interview || ! $interview->pipelineMapping) {
                DB::rollBack();

                return response()->json(
                    data_res(404, 'Interview not found.', null),
                    404
                );
            }

            $lockedMapping = $this->lockInterviewRecruitmentMapping((int) $interview->candidate_pipeline_mapping_id, $request);
            $interview = AtsInterview::query()->whereKey($interview->id)->lockForUpdate()->first();
            if (! $interview || (int) $interview->candidate_pipeline_mapping_id !== (int) $lockedMapping->id) {
                throw ValidationException::withMessages(['interview' => 'Interview is no longer available.']);
            }
            $interview->setRelation('pipelineMapping', $lockedMapping);

            $isSuperAdmin =
                method_exists($user, 'hasRole')
                &&
                $user->hasRole('super-admin');

            $interviewOwnerUserId =
                (int) (
                    $interview->created_by
                    ?: $userId
                );

            $isEditedOnBehalfOf =
                $isSuperAdmin
                &&
                $interviewOwnerUserId !== $userId;

            $auditDeletedInterview =
                $this->getInterviewAuditSnapshot(
                    $interview->id
                );

            $mapping = $interview->pipelineMapping;

            $interviewNotificationUserIds =
                $this->jobFlowNotificationUserIds(
                    $mapping,
                    $user->organization_id ?? 1,
                    $userId
                );

            $currentInterviewStage = $interview->pipelineStage;
            $affectsCurrentStage = (int) $mapping->pipeline_stage_id === (int) $interview->pipeline_stage_id
                && (int) $mapping->interviews()->where('pipeline_stage_id', $interview->pipeline_stage_id)->orderByDesc('id')->value('id') === (int) $interview->id;
            if ($mapping->offers()->exists() && $affectsCurrentStage) {
                throw ValidationException::withMessages(['interview' => 'Delete the dependent offer before deleting this interview.']);
            }
            $remainingInStage = $mapping->interviews()->where('pipeline_stage_id', $interview->pipeline_stage_id)->where('id', '<>', $interview->id)->exists();

            /*
             * Current interview stage se immediately previous active stage
             * find karenge. Delete ke baad candidate isi stage par jayega.
             */
            $previousStage = null;

            if ($currentInterviewStage && $affectsCurrentStage && ! $remainingInStage) {
                $previousStage = PipelineStage::query()
                    ->where('pipeline_id', $interview->pipeline_id)
                    ->where('status', 'active')
                    ->where('sort_order', '<', $currentInterviewStage->sort_order)
                    ->orderByDesc('sort_order')
                    ->orderByDesc('id')
                    ->first();
            }

            /*
             * Google Calendar event available ho to remote event bhi delete hoga.
             * Credential missing hone par local interview deletion block nahi hogi.
             */
            if (! empty($interview->google_calendar_event_id)) {
                /*
                 * Google event usi user ke credential se delete hoga
                 * jisne interview/calendar event create kiya tha.
                 */
                $calendarOwnerUserId = (int) (
                    $interview->created_by ?: $userId
                );

                $googleCredential = $this->getGoogleCalendarCredential(
                    $calendarOwnerUserId
                );

                if ($googleCredential) {
                    $googleMeetService->deleteMeeting(
                        $calendarOwnerUserId,
                        $interview->google_calendar_event_id
                    );
                } else {
                    Log::warning(
                        'Google Calendar credential missing while deleting interview.',
                        [
                            'interview_id' => $interview->id,
                            'deleted_by_user_id' => $userId,
                            'calendar_owner_user_id' => $calendarOwnerUserId,
                            'google_calendar_event_id' => $interview->google_calendar_event_id,
                        ]
                    );
                }
            }

            $deletedInterviewId = $interview->id;
            $deletedInterviewTitle = $interview->interview_title;
            $deletedInterviewStageId = $interview->pipeline_stage_id;

                     if ($previousStage) {
                $mapping->update([
                    'pipeline_stage_id' => $previousStage->id,
                    'stage' => $previousStage->slug ?: $previousStage->name,
                ]);

                $mapping->refresh();

                // Synchronize application with restored pipeline stage.
                app(CandidateApplicationService::class)->sync($mapping);
            }

            CandidateActivityLogger::log(
                $mapping,
                'interview_deleted',
                'Interview deleted',
                ($deletedInterviewTitle ?: 'Interview').' was deleted.',
                [
                    'pipeline_stage_id' => $previousStage?->id,
                    'subject_type' => 'interview',
                    'subject_id' => $deletedInterviewId,
                    'actor_id' => $userId,
                    'metadata' => [
                        'deleted_interview_stage_id' => $deletedInterviewStageId,
                        'previous_pipeline_stage_id' => $previousStage?->id,
                        'previous_pipeline_stage_name' => $previousStage?->name,
                        'google_calendar_event_deleted' => ! empty($interview->google_calendar_event_id),
                    ],
                ]
            );

            /*
            |--------------------------------------------------------------------------
            | Permanently delete interview and child records
            |--------------------------------------------------------------------------
            */

            AtsInterviewFeedback::where('interview_id', $interview->id)->forceDelete();

            AtsInterviewInterviewer::where('interview_id', $interview->id)->forceDelete();

            $interview->forceDelete();

            if ($affectsCurrentStage && ! $mapping->offers()->exists()) {
                $remaining = $mapping->interviews()->where('pipeline_stage_id', $mapping->pipeline_stage_id)->orderByDesc('id')->first();
                if ($remaining) {
                    $this->syncInterviewRecruitmentStatus($remaining, $request);
                } else {
                    CandidateRecruitmentStatusService::updateStatus($mapping, 'in_progress', $user, null, 'interview', (int) $deletedInterviewId);
                }
            }

            AuditLogService::log(
                module: 'interviews',
                entityType: 'interview',
                entityId: $deletedInterviewId,
                action: 'deleted',
                actor: $user,
                data: [
                    'interview' => $auditDeletedInterview,

                    'owner_user_id' => $interviewOwnerUserId,

                    'edited_on_behalf_of' => $isEditedOnBehalfOf,
                ],
                organizationId: $user->organization_id ?? 1
            );

            DB::commit();

            if (! empty($interviewNotificationUserIds)) {
                AtsNotificationService::sendToUsers(
                    userIds: $interviewNotificationUserIds,
                    module: 'interviews',
                    process: 'interview_deleted',
                    type: 'interview_deleted',
                    title: 'Interview Deleted',
                    message: ($deletedInterviewTitle ?: 'Interview').' has been deleted.',
                    entityType: 'interview',
                    entityId: (int) $deletedInterviewId,
                    data: [
                        'interview_id' => (int) $deletedInterviewId,
                        'candidate_pipeline_mapping_id' => (int) $mapping->id,
                        'pipeline_id' => (int) $mapping->pipeline_id,
                        'pipeline_stage_id' => $previousStage?->id,
                        'job_id' => $mapping->job_id ? (int) $mapping->job_id : null,
                        'external_job_id' => $mapping->external_job_id ? (int) $mapping->external_job_id : null,
                        'job_source' => $mapping->job_source,
                    ],
                    redirectData: [
                        'module' => 'pipeline',
                        'screen' => 'pipeline_board',
                        'mapping_id' => (int) $mapping->id,
                        'pipeline_id' => (int) $mapping->pipeline_id,
                        'pipeline_stage_id' => $previousStage?->id,
                        'job_id' => $mapping->job_id ? (int) $mapping->job_id : null,
                        'external_job_id' => $mapping->external_job_id ? (int) $mapping->external_job_id : null,
                        'job_source' => $mapping->job_source,
                    ],
                    organizationId: $user->organization_id ?? 1,
                    createdBy: $userId
                );
            }

            return response()->json(
                data_res(
                    200,
                    'Interview deleted successfully.',
                    [
                        'interview_id' => $deletedInterviewId,
                        'candidate_pipeline_mapping_id' => $mapping->id,
                        'pipeline_stage_reverted' => (bool) $previousStage,
                        'previous_stage' => $previousStage
                            ? [
                                'id' => $previousStage->id,
                                'pipeline_id' => $previousStage->pipeline_id,
                                'name' => $previousStage->name,
                                'slug' => $previousStage->slug,
                                'sort_order' => $previousStage->sort_order,
                            ]
                            : null,
                    ]
                ),
                200
            );
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json(data_res(422, $e->getMessage(), $e->errors()), 422);
        } catch (RuntimeException $e) {
            DB::rollBack();

            Log::error(
                'Interview Google Calendar delete error: '.$e->getMessage(),
                [
                    'user_id' => $request->user()?->id,
                    'interview_id' => $id,
                    'line' => $e->getLine(),
                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(422, $e->getMessage(), null),
                422
            );
        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Interview delete error: '.$e->getMessage(), [
                'user_id' => $request->user()?->id,
                'interview_id' => $id,
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json(
                data_res(
                    500,
                    Config::get('api_messages.went_wrong'),
                    null
                ),
                500
            );
        }
    }

    public function changeStatus(Request $request, $id)
    {
        DB::beginTransaction();

        try {
            $validator = Validator::make($request->all(), [
                'status' => 'required|in:scheduled,in_progress,completed,cancelled,no_show',
                'result' => 'nullable|in:selected,rejected,on_hold,next_round',
                'decision_note' => 'nullable|string|max:2000',
            ]);

            if ($validator->fails()) {
                DB::rollBack();

                return response()->json(
                    data_res(422, Config::get('api_messages.invalid'), $validator->errors()),
                    422
                );
            }

            $interview = AtsInterview::with('pipelineMapping')->find($id);

            if (! $interview || ! $interview->pipelineMapping) {
                DB::rollBack();

                return response()->json(data_res(404, 'Interview not found.', null), 404);
            }

            $lockedMapping = $this->lockInterviewRecruitmentMapping((int) $interview->candidate_pipeline_mapping_id, $request);
            $interview = AtsInterview::query()->whereKey($interview->id)->lockForUpdate()->first();
            if (! $interview || (int) $interview->candidate_pipeline_mapping_id !== (int) $lockedMapping->id) {
                throw ValidationException::withMessages(['interview' => 'Interview is no longer available.']);
            }
            $interview->setRelation('pipelineMapping', $lockedMapping);

            $allowedTransitions = [
                'scheduled' => ['in_progress', 'cancelled', 'no_show'],
                'rescheduled' => ['in_progress', 'cancelled', 'no_show'],
                'in_progress' => ['completed', 'cancelled', 'no_show'],
                'completed' => [],
                'cancelled' => [],
                'no_show' => [],
            ];

            if ($request->status === $interview->status) {
                DB::rollBack();

                return response()->json(
                    data_res(422, 'Interview is already in the requested status.', [
                        'interview_id' => $interview->id,
                        'current_status' => $interview->status,
                    ]),
                    422
                );
            }

            if (! in_array($request->status, $allowedTransitions[$interview->status] ?? [], true)) {
                DB::rollBack();

                return response()->json(
                    data_res(422, 'Invalid interview status transition.', [
                        'interview_id' => $interview->id,
                        'current_status' => $interview->status,
                        'requested_status' => $request->status,
                        'allowed_status' => $allowedTransitions[$interview->status] ?? [],
                    ]),
                    422
                );
            }

            if ($request->status === 'completed' && ! $request->filled('result')) {
                DB::rollBack();

                return response()->json(
                    data_res(422, 'Interview result is required when completing an interview.', null),
                    422
                );
            }

            $oldStatus = $interview->status;
            $oldResult = $interview->result;
            $actorId = $request->user()->id ?? auth()->id();

            $actorUser = $request->user();

            $isSuperAdmin =
                $actorUser
                &&
                method_exists($actorUser, 'hasRole')
                &&
                $actorUser->hasRole('super-admin');

            $interviewOwnerUserId =
                (int) (
                    $interview->created_by
                    ?: $actorId
                );

            $isEditedOnBehalfOf =
                $isSuperAdmin
                &&
                $interviewOwnerUserId !== (int) $actorId;

            $auditOldInterview =
                $this->getInterviewAuditSnapshot(
                    $interview->id
                );

            $payload = [
                'status' => $request->status,
                'updated_by' => $actorId,
            ];

            if ($request->status === 'completed') {
                $payload['result'] = $request->result;
                $payload['decision_note'] = $request->decision_note;
                $payload['decision_by'] = $actorId;
                $payload['decision_at'] = now();
            } else {
                $payload['result'] = 'pending';
                $payload['decision_note'] = null;
                $payload['decision_by'] = null;
                $payload['decision_at'] = null;
            }

            $interview->update($payload);

            // Synchronize recruitment status
            $this->syncInterviewRecruitmentStatus(
                $interview,
                $request
            );

            CandidateActivityLogger::log(
                $interview->pipelineMapping,
                $request->status === 'completed' ? 'interview_completed' : 'interview_status_changed',
                $request->status === 'completed' ? 'Interview completed' : 'Interview status changed',
                'Interview status changed from '.$oldStatus.' to '.$request->status.'.',
                [
                    'pipeline_stage_id' => $interview->pipeline_stage_id,
                    'subject_type' => 'interview',
                    'subject_id' => $interview->id,
                    'actor_id' => $actorId,
                    'metadata' => [
                        'old_status' => $oldStatus,
                        'new_status' => $request->status,
                        'old_result' => $oldResult,
                        'new_result' => $interview->result,
                        'decision_note' => $interview->decision_note,
                    ],
                ]
            );

            $auditNewInterview =
                $this->getInterviewAuditSnapshot(
                    $interview->id
                );

            $auditChangedFields =
                $this->getInterviewAuditChangedFields(
                    $auditOldInterview,
                    $auditNewInterview
                );

            if (
                ! empty($auditChangedFields)
                &&
                $actorUser
            ) {
                AuditLogService::log(
                    module: 'interviews',
                    entityType: 'interview',
                    entityId: $interview->id,
                    action: 'status_updated',
                    actor: $actorUser,
                    data: [
                        'interview' => $auditNewInterview,

                        'changed_fields' => $auditChangedFields,

                        'owner_user_id' => $interviewOwnerUserId,

                        'edited_on_behalf_of' => $isEditedOnBehalfOf,
                    ],
                    organizationId: $actorUser->organization_id ?? 1
                );
            }

            DB::commit();

            $interviewNotificationUserIds =
                $this->jobFlowNotificationUserIds(
                    $interview->pipelineMapping,
                    $actorUser->organization_id ?? 1,
                    (int) $actorUser->id
                );

            if (
                ! empty($auditChangedFields)
                &&
                ! empty($interviewNotificationUserIds)
            ) {
                AtsNotificationService::sendToUsers(
                    userIds: $interviewNotificationUserIds,
                    module: 'interviews',
                    process: 'interview_status_changed',
                    type: 'interview_status_changed',
                    title: 'Interview Status Updated',
                    message: ($interview->interview_title ?: 'Candidate Interview').' status has been updated to '.$interview->status.'.',
                    entityType: 'interview',
                    entityId: (int) $interview->id,
                    data: [
                        'interview_id' => (int) $interview->id,
                        'candidate_pipeline_mapping_id' => (int) $interview->pipelineMapping->id,
                        'pipeline_id' => (int) $interview->pipelineMapping->pipeline_id,
                        'pipeline_stage_id' => (int) $interview->pipeline_stage_id,
                        'job_id' => $interview->pipelineMapping->job_id ? (int) $interview->pipelineMapping->job_id : null,
                        'external_job_id' => $interview->pipelineMapping->external_job_id ? (int) $interview->pipelineMapping->external_job_id : null,
                        'job_source' => $interview->pipelineMapping->job_source,
                        'status' => $interview->status,
                        'result' => $interview->result,
                        'changed_fields' => $auditChangedFields,
                    ],
                    redirectData: [
                        'module' => 'interviews',
                        'screen' => 'interview_details',
                        'interview_id' => (int) $interview->id,
                        'candidate_pipeline_mapping_id' => (int) $interview->pipelineMapping->id,
                        'pipeline_id' => (int) $interview->pipelineMapping->pipeline_id,
                        'pipeline_stage_id' => (int) $interview->pipeline_stage_id,
                        'job_id' => $interview->pipelineMapping->job_id ? (int) $interview->pipelineMapping->job_id : null,
                        'external_job_id' => $interview->pipelineMapping->external_job_id ? (int) $interview->pipelineMapping->external_job_id : null,
                        'job_source' => $interview->pipelineMapping->job_source,
                    ],
                    organizationId: $actorUser->organization_id ?? 1,
                    createdBy: (int) $actorUser->id
                );
            }

            return response()->json(
                data_res(200, 'Interview status updated successfully.', $this->getInterviewDetails($interview->id)),
                200
            );
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json(data_res(422, $e->getMessage(), $e->errors()), 422);
        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Interview change status error: '.$e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

    public function reschedule(
        Request $request,
        $id,
        GoogleMeetService $googleMeetService
    ) {
        $newPreparationPath = null;
        $oldPreparationPath = null;
        $preparationCommitted = false;

        DB::beginTransaction();

        try {
            $user = $request->user();

            if (! $user) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        401,
                        'Unauthenticated. Please send a valid Bearer token.',
                        null
                    ),
                    401
                );
            }

            $actorId = (int) $user->id;

            $interview = AtsInterview::with('pipelineMapping')->find($id);

            if (! $interview || ! $interview->pipelineMapping) {
                DB::rollBack();

                return response()->json(
                    data_res(404, 'Interview not found.', null),
                    404
                );
            }

            $lockedMapping = $this->lockInterviewRecruitmentMapping((int) $interview->candidate_pipeline_mapping_id, $request);
            $interview = AtsInterview::query()->whereKey($interview->id)->lockForUpdate()->first();
            if (! $interview || (int) $interview->candidate_pipeline_mapping_id !== (int) $lockedMapping->id) {
                throw ValidationException::withMessages(['interview' => 'Interview is no longer available.']);
            }
            $interview->setRelation('pipelineMapping', $lockedMapping);

            $isSuperAdmin =
                method_exists($user, 'hasRole')
                &&
                $user->hasRole('super-admin');

            $interviewOwnerUserId =
                (int) (
                    $interview->created_by
                    ?: $actorId
                );

            $isEditedOnBehalfOf =
                $isSuperAdmin
                &&
                $interviewOwnerUserId !== $actorId;

            $calendarOwnerUserId =
                $isEditedOnBehalfOf
                    ? $interviewOwnerUserId
                    : $actorId;

            $auditOldInterview =
                $this->getInterviewAuditSnapshot(
                    $interview->id
                );

            if (! in_array($interview->status, ['scheduled', 'rescheduled'], true)) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'Only scheduled or rescheduled interviews can be rescheduled.',
                        [
                            'interview_id' => $interview->id,
                            'current_status' => $interview->status,
                        ]
                    ),
                    422
                );
            }

            $validator = Validator::make($request->all(), [
                'interview_date' => 'required|date',
                'start_time' => 'required|date_format:H:i',
                'duration_minutes' => 'required|integer|min:1|max:1440',
                'time_zone' => 'nullable|string|max:100',
                'meeting_link_added' => 'nullable|boolean',
                'meeting_link_type' => 'nullable|in:auto_generate,manual',
                'meeting_link' => 'nullable|url|max:2000',
                'location_added' => 'nullable|boolean',
                'location' => 'nullable|string|max:1000',
                'candidate_note' => 'nullable|string|max:2000',
                'preparation_instructions' => 'sometimes|required|string|max:5000',
                'preparation_attachment' => 'sometimes|required|file|mimes:pdf,doc,docx,ppt,pptx|min:1|max:5120',
                'candidate_calendar_invite' => 'nullable|boolean',
                'interviewer_calendar_invite' => 'nullable|boolean',
                'candidate_email' => 'nullable|email|max:255',
                'candidate_name' => 'nullable|string|max:255',
                'interviewers' => 'nullable|array',
                'interviewers.*.email' => 'nullable|email|max:255',
                'interviewers.*.name' => 'nullable|string|max:255',
            ]);

            $validator->after(function ($validator) use ($request, $interview) {
                if ($interview->interview_type === 'video_call') {
                    if (! $request->has('meeting_link_added')) {
                        $validator->errors()->add(
                            'meeting_link_added',
                            'Please confirm whether the meeting link is available.'
                        );
                    }

                    if ($request->boolean('meeting_link_added')) {
                        if (! $request->filled('meeting_link_type')) {
                            $validator->errors()->add(
                                'meeting_link_type',
                                'Meeting link type is required.'
                            );
                        }

                        if (
                            $request->meeting_link_type === 'manual'
                            && ! $request->filled('meeting_link')
                        ) {
                            $validator->errors()->add(
                                'meeting_link',
                                'Meeting link is required for manual link type.'
                            );
                        }
                    }
                }

                if ($interview->interview_type === 'on_site') {
                    if (! $request->has('location_added')) {
                        $validator->errors()->add(
                            'location_added',
                            'Please confirm whether the interview location is available.'
                        );
                    }

                    if (
                        $request->boolean('location_added')
                        && ! $request->filled('location')
                    ) {
                        $validator->errors()->add(
                            'location',
                            'Location is required when location_added is true.'
                        );
                    }
                }
            });

            if ($validator->fails()) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        Config::get('api_messages.invalid'),
                        $validator->errors()
                    ),
                    422
                );
            }

            [$startTime, $endTime] = $this->buildTimes(
                $request->start_time,
                (int) $request->duration_minutes
            );

            $oldSchedule = [
                'interview_date' => $interview->interview_date,
                'start_time' => $interview->start_time,
                'end_time' => $interview->end_time,
                'time_zone' => $interview->time_zone,
                'status' => $interview->status,
                'meeting_link' => $interview->meeting_link,
                'meeting_link_type' => $interview->meeting_link_type,
                'google_calendar_event_id' => $interview->google_calendar_event_id,

                'duration_minutes' => $interview->duration_minutes,
                'candidate_note' => $interview->candidate_note,
                'location' => $interview->location,
                'candidate_calendar_invite' => $interview->candidate_calendar_invite,
                'interviewer_calendar_invite' => $interview->interviewer_calendar_invite,
            ];

            $oldGoogleEventId = $interview->google_calendar_event_id;
            $oldMeetingLink = $interview->meeting_link;
            $oldConferenceId = $interview->google_meet_conference_id;
            $oldCalendarEventLink = $interview->google_calendar_event_link;

            $shouldAutoGenerateMeet =
                $interview->interview_type === 'video_call'
                && $request->boolean('meeting_link_added')
                && $request->meeting_link_type === 'auto_generate';

            if ($shouldAutoGenerateMeet) {
                $googleCredential = $this->getGoogleCalendarCredential($calendarOwnerUserId);

                if (! $googleCredential) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            422,
                            'Google Calendar is not connected. Please connect Google Calendar first.',
                            [
                                'google_calendar_connected' => false,
                                'connect_api' => '/api/google/calendar/connect',
                            ]
                        ),
                        422
                    );
                }
            }

            $payload = [
                'interview_date' => $request->interview_date,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'duration_minutes' => $request->duration_minutes,
                'time_zone' => $request->time_zone
                    ?? $interview->time_zone
                    ?? 'Asia/Kolkata',
                'candidate_note' => $request->has('candidate_note')
                    ? $request->candidate_note
                    : $interview->candidate_note,
                'candidate_calendar_invite' => $request->has('candidate_calendar_invite')
                    ? $request->boolean('candidate_calendar_invite')
                    : $interview->candidate_calendar_invite,
                'interviewer_calendar_invite' => $request->has('interviewer_calendar_invite')
                    ? $request->boolean('interviewer_calendar_invite')
                    : $interview->interviewer_calendar_invite,
                'status' => 'rescheduled',
                'result' => 'pending',
                'decision_by' => null,
                'decision_at' => null,
                'decision_note' => null,
                'updated_by' => $actorId,
            ];

            if ($interview->interview_type === 'video_call') {
                $payload['meeting_link_added'] = $request->boolean('meeting_link_added');
                $payload['meeting_link_type'] = $request->boolean('meeting_link_added')
                    ? $request->meeting_link_type
                    : null;
                $payload['meeting_link'] =
                    $request->boolean('meeting_link_added')
                    && $request->meeting_link_type === 'manual'
                        ? $request->meeting_link
                        : null;
                $payload['location_added'] = false;
                $payload['location'] = null;
            } elseif ($interview->interview_type === 'on_site') {
                $payload['location_added'] = $request->boolean('location_added');
                $payload['location'] = $request->boolean('location_added')
                    ? $request->location
                    : null;
                $payload['meeting_link_added'] = false;
                $payload['meeting_link_type'] = null;
                $payload['meeting_link'] = null;
            } else {
                $payload['meeting_link_added'] = false;
                $payload['meeting_link_type'] = null;
                $payload['meeting_link'] = null;
                $payload['location_added'] = false;
                $payload['location'] = null;
            }

            if ($request->has('preparation_instructions')) {
                $payload['preparation_instructions'] = $request->input('preparation_instructions');
            }

            if ($request->hasFile('preparation_attachment')) {
                $oldPreparationPath = $interview->preparation_attachment;
                $newPreparationPath = $this->storePreparationAttachment(
                    $request,
                    (int) ($user->organization_id ?? 1)
                );
                $payload['preparation_attachment'] = $newPreparationPath;
            }

            $interview->update($payload);
            $interview->refresh();

            $googleMeetingPayload = [
                'title' => $interview->interview_title ?: 'Candidate Interview',
                'description' => $interview->description,
                'interview_date' => $interview->interview_date->format('Y-m-d'),
                'start_time' => $startTime,
                'end_time' => $endTime,
                'time_zone' => $interview->time_zone ?: 'Asia/Kolkata',
                'attendees' => $this->prepareGoogleAttendees($request),
            ];

            if ($shouldAutoGenerateMeet) {
                if (! empty($oldGoogleEventId)) {
                    $googleMeeting = $googleMeetService->updateMeeting(
                        $calendarOwnerUserId,
                        $oldGoogleEventId,
                        $googleMeetingPayload
                    );
                } else {
                    $googleMeeting = $googleMeetService->createMeeting(
                        $calendarOwnerUserId,
                        $googleMeetingPayload
                    );
                }

                $interview->update([
                    'meeting_link_added' => true,
                    'meeting_link_type' => 'auto_generate',
                    'meeting_link' => $googleMeeting['meeting_link']
                        ?? $oldMeetingLink,
                    'google_calendar_event_id' => $googleMeeting['google_calendar_event_id']
                        ?? $oldGoogleEventId,
                    'google_meet_conference_id' => $googleMeeting['google_meet_conference_id']
                        ?? $oldConferenceId,
                    'google_calendar_event_link' => $googleMeeting['calendar_event_link']
                        ?? $oldCalendarEventLink,
                ]);
            } elseif ($interview->interview_type === 'video_call') {
                if (! empty($oldGoogleEventId)) {
                    $googleMeetService->deleteMeeting(
                        $calendarOwnerUserId,
                        $oldGoogleEventId
                    );
                }

                $interview->update([
                    'meeting_link_added' => $request->boolean('meeting_link_added'),
                    'meeting_link_type' => $request->boolean('meeting_link_added')
                        ? $request->meeting_link_type
                        : null,
                    'meeting_link' => $request->boolean('meeting_link_added')
                        && $request->meeting_link_type === 'manual'
                            ? $request->meeting_link
                            : null,
                    'google_calendar_event_id' => null,
                    'google_meet_conference_id' => null,
                    'google_calendar_event_link' => null,
                ]);
            } else {
                if (! empty($oldGoogleEventId)) {
                    $googleMeetService->deleteMeeting(
                        $calendarOwnerUserId,
                        $oldGoogleEventId
                    );
                }

                $interview->update([
                    'meeting_link_added' => false,
                    'meeting_link_type' => null,
                    'meeting_link' => null,
                    'google_calendar_event_id' => null,
                    'google_meet_conference_id' => null,
                    'google_calendar_event_link' => null,
                ]);
            }

            $interview->refresh();

            // Synchronize recruitment status
            $this->syncInterviewRecruitmentStatus(
                $interview,
                $request
            );

            CandidateActivityLogger::log(
                $interview->pipelineMapping,
                'interview_rescheduled',
                'Interview rescheduled',
                'Interview date or time was rescheduled.',
                [
                    'pipeline_stage_id' => $interview->pipeline_stage_id,
                    'subject_type' => 'interview',
                    'subject_id' => $interview->id,
                    'actor_id' => $actorId,
                    'metadata' => [
                        'old_schedule' => $oldSchedule,
                        'new_schedule' => [
                            'interview_date' => $interview->interview_date,
                            'start_time' => $interview->start_time,
                            'end_time' => $interview->end_time,
                            'time_zone' => $interview->time_zone,
                            'status' => $interview->status,
                            'meeting_link' => $interview->meeting_link,
                            'meeting_link_type' => $interview->meeting_link_type,
                            'google_calendar_event_id' => $interview->google_calendar_event_id,

                            'duration_minutes' => $interview->duration_minutes,
                            'candidate_note' => $interview->candidate_note,
                            'location' => $interview->location,
                            'candidate_calendar_invite' => $interview->candidate_calendar_invite,
                            'interviewer_calendar_invite' => $interview->interviewer_calendar_invite,
                        ],
                    ],
                ]
            );

            $auditNewInterview =
                $this->getInterviewAuditSnapshot(
                    $interview->id
                );

            $auditChangedFields =
                $this->getInterviewAuditChangedFields(
                    $auditOldInterview,
                    $auditNewInterview
                );

            AuditLogService::log(
                module: 'interviews',
                entityType: 'interview',
                entityId: $interview->id,
                action: 'rescheduled',
                actor: $user,
                data: [
                    'interview' => $auditNewInterview,

                    'changed_fields' => $auditChangedFields,
                    'owner_user_id' => $interviewOwnerUserId,
                    'edited_on_behalf_of' => $isEditedOnBehalfOf,

                    'old_schedule' => $oldSchedule,

                    'new_schedule' => [
                        'interview_date' => $interview->interview_date,
                        'start_time' => $interview->start_time,
                        'end_time' => $interview->end_time,
                        'time_zone' => $interview->time_zone,
                        'status' => $interview->status,
                        'meeting_link' => $interview->meeting_link,
                        'meeting_link_type' => $interview->meeting_link_type,
                        'google_calendar_event_id' => $interview->google_calendar_event_id,
                        'duration_minutes' => $interview->duration_minutes,
                        'candidate_note' => $interview->candidate_note,
                        'location' => $interview->location,
                        'candidate_calendar_invite' => $interview->candidate_calendar_invite,
                        'interviewer_calendar_invite' => $interview->interviewer_calendar_invite,
                    ],

                    'rescheduled_by' => $actorId,
                    'rescheduled_at' => now()->toDateTimeString(),
                ],
                organizationId: $user->organization_id ?? 1
            );

            DB::commit();
            $preparationCommitted = true;

            $interviewNotificationUserIds =
                $this->jobFlowNotificationUserIds(
                    $interview->pipelineMapping,
                    $user->organization_id ?? 1,
                    $actorId
                );

            if (
                ! empty($auditChangedFields)
                &&
                ! empty($interviewNotificationUserIds)
            ) {
                AtsNotificationService::sendToUsers(
                    userIds: $interviewNotificationUserIds,
                    module: 'interviews',
                    process: 'interview_rescheduled',
                    type: 'interview_rescheduled',
                    title: 'Interview Rescheduled',
                    message: ($interview->interview_title ?: 'Candidate Interview').' has been rescheduled.',
                    entityType: 'interview',
                    entityId: (int) $interview->id,
                    data: [
                        'interview_id' => (int) $interview->id,
                        'candidate_pipeline_mapping_id' => (int) $interview->pipelineMapping->id,
                        'pipeline_id' => (int) $interview->pipelineMapping->pipeline_id,
                        'pipeline_stage_id' => (int) $interview->pipeline_stage_id,
                        'job_id' => $interview->pipelineMapping->job_id ? (int) $interview->pipelineMapping->job_id : null,
                        'external_job_id' => $interview->pipelineMapping->external_job_id ? (int) $interview->pipelineMapping->external_job_id : null,
                        'job_source' => $interview->pipelineMapping->job_source,
                        'interview_date' => $interview->interview_date,
                        'start_time' => $interview->start_time,
                    ],
                    redirectData: [
                        'module' => 'interviews',
                        'screen' => 'interview_details',
                        'interview_id' => (int) $interview->id,
                        'candidate_pipeline_mapping_id' => (int) $interview->pipelineMapping->id,
                        'pipeline_id' => (int) $interview->pipelineMapping->pipeline_id,
                        'pipeline_stage_id' => (int) $interview->pipeline_stage_id,
                        'job_id' => $interview->pipelineMapping->job_id ? (int) $interview->pipelineMapping->job_id : null,
                        'external_job_id' => $interview->pipelineMapping->external_job_id ? (int) $interview->pipelineMapping->external_job_id : null,
                        'job_source' => $interview->pipelineMapping->job_source,
                    ],
                    organizationId: $user->organization_id ?? 1,
                    createdBy: $actorId
                );
            }

            return response()->json(
                data_res(
                    200,
                    'Interview rescheduled successfully.',
                    $this->getInterviewDetails($interview->id)
                ),
                200
            );
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json(data_res(422, $e->getMessage(), $e->errors()), 422);
        } catch (RuntimeException $e) {
            DB::rollBack();

            Log::error(
                'Interview Google Meet reschedule error: '.$e->getMessage(),
                [
                    'user_id' => $request->user()?->id,
                    'interview_id' => $id,
                    'line' => $e->getLine(),
                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(422, $e->getMessage(), null),
                422
            );
        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Interview reschedule error: '.$e->getMessage(), [
                'user_id' => $request->user()?->id,
                'interview_id' => $id,
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        } finally {
            if ($newPreparationPath !== null) {
                $this->deletePreparationAttachment(
                    $preparationCommitted ? $oldPreparationPath : $newPreparationPath
                );
            }
        }
    }

    public function feedback(Request $request, $id)
    {
        DB::beginTransaction();

        try {
            $validator = Validator::make($request->all(), [
                'interview_interviewer_id' => 'required|integer',
                'rating' => 'nullable|integer|min:1|max:5',
                'recommendation' => 'nullable|in:selected,rejected,on_hold,next_round',
                'feedback' => 'nullable|string|max:5000',
            ]);

            $validator->after(function ($validator) use ($request) {
                if (
                    ! $request->filled('rating')
                    && ! $request->filled('recommendation')
                    && ! $request->filled('feedback')
                ) {
                    $validator->errors()->add(
                        'feedback',
                        'At least one of rating, recommendation or feedback is required.'
                    );
                }
            });

            if ($validator->fails()) {
                DB::rollBack();

                return response()->json(
                    data_res(422, Config::get('api_messages.invalid'), $validator->errors()),
                    422
                );
            }

            $interview = AtsInterview::with('pipelineMapping')->find($id);

            if (! $interview || ! $interview->pipelineMapping) {
                DB::rollBack();

                return response()->json(data_res(404, 'Interview not found.', null), 404);
            }

            if (! in_array($interview->status, ['in_progress', 'completed'], true)) {
                DB::rollBack();

                return response()->json(
                    data_res(422, 'Feedback can only be submitted for an in-progress or completed interview.', [
                        'interview_id' => $interview->id,
                        'interview_status' => $interview->status,
                    ]),
                    422
                );
            }

            $assigned = AtsInterviewInterviewer::query()
                ->where('id', $request->interview_interviewer_id)
                ->where('interview_id', $interview->id)
                ->where('feedback_access', true)
                ->whereNotIn('status', ['declined', 'cancelled'])
                ->first();

            if (! $assigned) {
                DB::rollBack();

                return response()->json(
                    data_res(422, 'Interviewer is not assigned or does not have feedback permission.', null),
                    422
                );
            }

            $existingFeedback =
                AtsInterviewFeedback::query()
                    ->where(
                        'interview_id',
                        $interview->id
                    )
                    ->where(
                        'interview_interviewer_id',
                        $assigned->id
                    )
                    ->first();

            if (
                $interview->status === 'completed'
                && $existingFeedback
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'Submitted feedback cannot be edited after interview completion.',
                        null
                    ),
                    422
                );
            }
            $auditOldFeedback =
                $existingFeedback
                    ? [
                        'id' => $existingFeedback->id,

                        'interview_id' => $existingFeedback->interview_id,

                        'interview_interviewer_id' => $existingFeedback->interview_interviewer_id,

                        'interviewer_id' => $existingFeedback->interviewer_id,

                        'rating' => $existingFeedback->rating,

                        'recommendation' => $existingFeedback->recommendation,

                        'feedback' => $existingFeedback->feedback,
                    ]
                    : null;

            $feedback = AtsInterviewFeedback::updateOrCreate(
                [
                    'interview_id' => $interview->id,
                    'interview_interviewer_id' => $assigned->id,
                ],
                [
                    'interviewer_id' => $assigned->interviewer_id,

                    'rating' => $request->has('rating')
                        ? $request->rating
                        : $existingFeedback?->rating,

                    'recommendation' => $request->has('recommendation')
                        ? $request->recommendation
                        : $existingFeedback?->recommendation,

                    'feedback' => $request->has('feedback')
                        ? $request->feedback
                        : $existingFeedback?->feedback,

                    'submitted_at' => now(),
                ]
            );

            $actorId = $request->user()->id ?? auth()->id();

            CandidateActivityLogger::log(
                $interview->pipelineMapping,
                'interview_feedback_submitted',
                'Interview feedback submitted',
                'Feedback was submitted by '.($assigned->interviewer_name ?: 'an interviewer').'.',
                [
                    'pipeline_stage_id' => $interview->pipeline_stage_id,
                    'subject_type' => 'interview_feedback',
                    'subject_id' => $feedback->id,
                    'actor_id' => $actorId,
                    'metadata' => [
                        'interview_id' => $interview->id,
                        'interview_interviewer_id' => $assigned->id,
                        'interviewer_name' => $assigned->interviewer_name,
                        'rating' => $feedback->rating,
                        'recommendation' => $feedback->recommendation,
                    ],
                ]
            );

            $auditNewFeedback = [
                'id' => $feedback->id,

                'interview_id' => $feedback->interview_id,

                'interview_interviewer_id' => $feedback->interview_interviewer_id,

                'interviewer_id' => $feedback->interviewer_id,

                'rating' => $feedback->rating,

                'recommendation' => $feedback->recommendation,

                'feedback' => $feedback->feedback,
            ];

            $auditFeedbackChangedFields =
                $this->getInterviewAuditChangedFields(
                    $auditOldFeedback ?? [],
                    $auditNewFeedback
                );

            $actorUser = $request->user();

            $isSuperAdmin =
                $actorUser
                &&
                method_exists($actorUser, 'hasRole')
                &&
                $actorUser->hasRole('super-admin');

            $interviewOwnerUserId =
                (int) (
                    $interview->created_by
                    ?: $actorId
                );

            if (
                $actorUser
                &&
                (
                    $feedback->wasRecentlyCreated
                    ||
                    ! empty(
                        $auditFeedbackChangedFields
                    )
                )
            ) {
                AuditLogService::log(
                    module: 'interviews',
                    entityType: 'interview',
                    entityId: $interview->id,
                    action: 'feedback_submitted',
                    actor: $actorUser,
                    data: [
                        'interview' => $this->getInterviewAuditSnapshot(
                            $interview->id
                        ),

                        'feedback' => $auditNewFeedback,

                        'changed_fields' => $auditFeedbackChangedFields,

                        'owner_user_id' => $interviewOwnerUserId,

                        'edited_on_behalf_of' => $isSuperAdmin
                            &&
                            $interviewOwnerUserId !==
                                (int) $actorId,
                    ],
                    organizationId: $actorUser->organization_id ?? 1
                );
            }

            DB::commit();

            $interviewNotificationUserIds =
                $this->jobFlowNotificationUserIds(
                    $interview->pipelineMapping,
                    $actorUser->organization_id ?? 1,
                    (int) $actorId
                );

            if (
                (
                    $feedback->wasRecentlyCreated
                    ||
                    ! empty($auditFeedbackChangedFields)
                )
                &&
                ! empty($interviewNotificationUserIds)
            ) {
                AtsNotificationService::sendToUsers(
                    userIds: $interviewNotificationUserIds,
                    module: 'interviews',
                    process: 'interview_feedback_submitted',
                    type: 'interview_feedback_submitted',
                    title: 'Interview Feedback Submitted',
                    message: 'Interview feedback has been submitted by '.($assigned->interviewer_name ?: 'an interviewer').'.',
                    entityType: 'interview',
                    entityId: (int) $interview->id,
                    data: [
                        'interview_id' => (int) $interview->id,
                        'feedback_id' => (int) $feedback->id,
                        'candidate_pipeline_mapping_id' => (int) $interview->pipelineMapping->id,
                        'pipeline_id' => (int) $interview->pipelineMapping->pipeline_id,
                        'pipeline_stage_id' => (int) $interview->pipeline_stage_id,
                        'job_id' => $interview->pipelineMapping->job_id ? (int) $interview->pipelineMapping->job_id : null,
                        'external_job_id' => $interview->pipelineMapping->external_job_id ? (int) $interview->pipelineMapping->external_job_id : null,
                        'job_source' => $interview->pipelineMapping->job_source,
                        'recommendation' => $feedback->recommendation,
                        'rating' => $feedback->rating,
                    ],
                    redirectData: [
                        'module' => 'interviews',
                        'screen' => 'interview_details',
                        'interview_id' => (int) $interview->id,
                        'candidate_pipeline_mapping_id' => (int) $interview->pipelineMapping->id,
                        'pipeline_id' => (int) $interview->pipelineMapping->pipeline_id,
                        'pipeline_stage_id' => (int) $interview->pipeline_stage_id,
                        'job_id' => $interview->pipelineMapping->job_id ? (int) $interview->pipelineMapping->job_id : null,
                        'external_job_id' => $interview->pipelineMapping->external_job_id ? (int) $interview->pipelineMapping->external_job_id : null,
                        'job_source' => $interview->pipelineMapping->job_source,
                        'tab' => 'feedback',
                    ],
                    organizationId: $actorUser->organization_id ?? 1,
                    createdBy: (int) $actorId
                );
            }

            return response()->json(
                data_res(
                    200,
                    'Interview feedback submitted successfully.',
                    $feedback->fresh()->load('interviewInterviewer')
                ),
                200
            );
        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Interview feedback error: '.$e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

    private function getInterviewAuditSnapshot($id): array
    {
        $interview =
            AtsInterview::with([
                'interviewers.interviewer',
                'feedbacks',
            ])
                ->find($id);

        if (! $interview) {
            return [];
        }

        return [
            'id' => $interview->id,

            'candidate_id' => $interview->candidate_id,

            'candidate_source' => $interview->candidate_source,

            'external_candidate_id' => $interview->external_candidate_id,

            'job_id' => $interview->job_id,

            'job_source' => $interview->job_source,

            'external_job_id' => $interview->external_job_id,

            'candidate_pipeline_mapping_id' => $interview->candidate_pipeline_mapping_id,

            'pipeline_id' => $interview->pipeline_id,

            'pipeline_stage_id' => $interview->pipeline_stage_id,

            'interview_title' => $interview->interview_title,

            'description' => $interview->description,

            'interview_type' => $interview->interview_type,

            'interview_date' => $interview->interview_date
                    ? Carbon::parse(
                        $interview->interview_date
                    )->format('Y-m-d')
                    : null,

            'start_time' => $interview->start_time,

            'end_time' => $interview->end_time,

            'duration_minutes' => $interview->duration_minutes,

            'time_zone' => $interview->time_zone,

            'interviewer_added' => (bool) $interview->interviewer_added,

            'meeting_link_added' => (bool) $interview->meeting_link_added,

            'meeting_link_type' => $interview->meeting_link_type,

            'meeting_link' => $interview->meeting_link,

            'google_calendar_event_id' => $interview->google_calendar_event_id,

            'google_meet_conference_id' => $interview->google_meet_conference_id,

            'google_calendar_event_link' => $interview->google_calendar_event_link,

            'location_added' => (bool) $interview->location_added,

            'location' => $interview->location,

            'candidate_calendar_invite' => (bool) $interview->candidate_calendar_invite,

            'interviewer_calendar_invite' => (bool) $interview->interviewer_calendar_invite,

            'candidate_note' => $interview->candidate_note,

            'preparation_instructions' => $interview->preparation_instructions,
            'preparation_attachment' => $interview->preparation_attachment,

            'status' => $interview->status,

            'result' => $interview->result,

            'decision_note' => $interview->decision_note,

            'decision_by' => $interview->decision_by,

            'decision_at' => $interview->decision_at
                    ? Carbon::parse(
                        $interview->decision_at
                    )->format('Y-m-d H:i:s')
                    : null,

            'created_by' => $interview->created_by,

            'updated_by' => $interview->updated_by,

            'interviewers' => $interview->interviewers
                ->map(
                    function (
                        $assignedInterviewer
                    ) {
                        return [
                            'id' => $assignedInterviewer->id,

                            'interviewer_id' => $assignedInterviewer->interviewer_id,

                            'interviewer_type' => $assignedInterviewer->interviewer_type,

                            'interviewer_name' => $assignedInterviewer->interviewer_name,

                            'interviewer_email' => $assignedInterviewer->interviewer_email,

                            'company' => $assignedInterviewer->company,

                            'designation' => $assignedInterviewer->designation,

                            'role_in_interview' => $assignedInterviewer->role_in_interview,

                            'calendar_invite' => (bool) $assignedInterviewer->calendar_invite,

                            'meeting_link_access' => (bool) $assignedInterviewer->meeting_link_access,

                            'resume_access' => (bool) $assignedInterviewer->resume_access,

                            'candidate_contact_access' => (bool) $assignedInterviewer->candidate_contact_access,

                            'feedback_access' => (bool) $assignedInterviewer->feedback_access,

                            'status' => $assignedInterviewer->status,
                        ];
                    }
                )
                ->sortBy('id')
                ->values()
                ->toArray(),

            'feedbacks' => $interview->feedbacks
                ->map(
                    function ($feedback) {
                        return [
                            'id' => $feedback->id,

                            'interview_interviewer_id' => $feedback->interview_interviewer_id,

                            'interviewer_id' => $feedback->interviewer_id,

                            'rating' => $feedback->rating,

                            'recommendation' => $feedback->recommendation,

                            'feedback' => $feedback->feedback,
                        ];
                    }
                )
                ->sortBy('id')
                ->values()
                ->toArray(),
        ];
    }

    private function getInterviewAuditChangedFields(
        array $oldData,
        array $newData
    ): array {
        $changedFields = [];

        $fields =
            array_unique(
                array_merge(
                    array_keys($oldData),
                    array_keys($newData)
                )
            );

        foreach ($fields as $field) {
            $oldValue =
                $oldData[$field]
                ?? null;

            $newValue =
                $newData[$field]
                ?? null;

            if ($oldValue !== $newValue) {
                $changedFields[$field] = [
                    'old' => $oldValue,

                    'new' => $newValue,
                ];
            }
        }

        return $changedFields;
    }

    private function interviewValidator(Request $request, bool $isStore)
    {
        $rules = [
            'candidate_pipeline_mapping_id' => $isStore
                ? 'required|integer|exists:ats_candidate_pipeline_mappings,id'
                : 'nullable|integer',
            'pipeline_stage_id' => 'required|integer|exists:ats_pipeline_stages,id',
            'interview_title' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:5000',
            'interview_type' => 'required|in:video_call,phone_call,on_site,other',
            'interview_date' => 'required|date',
            'start_time' => 'required|date_format:H:i',
            'duration_minutes' => 'required|integer|min:1|max:1440',
            'time_zone' => 'nullable|string|max:100',
            'interviewer_added' => 'required|boolean',
            'interviewers' => 'nullable|array',
            'interviewers.*.id' => 'nullable|integer',
            'interviewers.*.type' => 'nullable|in:internal,external',
            'interviewers.*.name' => 'nullable|string|max:255',
            'interviewers.*.email' => 'nullable|email|max:255',
            'interviewers.*.phone_country_code' => 'nullable|string|max:10',
            'interviewers.*.phone_number' => 'nullable|string|max:25',
            'interviewers.*.company' => 'nullable|string|max:255',
            'interviewers.*.designation' => 'nullable|string|max:255',
            'interviewers.*.role_in_interview' => 'nullable|string|max:255',
            'interviewers.*.calendar_invite' => 'nullable|boolean',
            'interviewers.*.meeting_link_access' => 'nullable|boolean',
            'interviewers.*.resume_access' => 'nullable|boolean',
            'interviewers.*.candidate_contact_access' => 'nullable|boolean',
            'interviewers.*.feedback_access' => 'nullable|boolean',
            'meeting_link_added' => 'nullable|boolean',
            'meeting_link_type' => 'nullable|in:auto_generate,manual',
            'meeting_link' => 'nullable|url|max:2000',
            'location_added' => 'nullable|boolean',
            'location' => 'nullable|string|max:1000',
            'candidate_calendar_invite' => 'nullable|boolean',
            'interviewer_calendar_invite' => 'nullable|boolean',
            'candidate_note' => 'nullable|string|max:2000',
            'preparation_instructions' => 'required|string|max:5000',
            'preparation_attachment' => $isStore
                ? 'required|file|mimes:pdf,doc,docx,ppt,pptx|min:1|max:5120'
                : 'sometimes|required|file|mimes:pdf,doc,docx,ppt,pptx|min:1|max:5120',
        ];

        $validator = Validator::make($request->all(), $rules);

        $validator->after(function ($validator) use ($request) {
            if ($request->boolean('interviewer_added')) {
                $interviewers = $request->input('interviewers', []);

                if (! is_array($interviewers) || count($interviewers) === 0) {
                    $validator->errors()->add(
                        'interviewers',
                        'At least one interviewer is required when interviewer_added is true.'
                    );
                }

                foreach ($interviewers as $index => $interviewer) {
                    $type = $interviewer['type'] ?? (! empty($interviewer['id']) ? 'internal' : 'external');

                    if ($type === 'internal' && empty($interviewer['id'])) {
                        $validator->errors()->add(
                            "interviewers.{$index}.id",
                            'Internal interviewer id is required.'
                        );
                    }

                    if ($type === 'external') {
                        if (empty(trim((string) ($interviewer['name'] ?? '')))) {
                            $validator->errors()->add("interviewers.{$index}.name", 'External interviewer name is required.');
                        }

                        if (empty(trim((string) ($interviewer['email'] ?? '')))) {
                            $validator->errors()->add("interviewers.{$index}.email", 'External interviewer email is required.');
                        }
                    }
                }
            }

            if ($request->interview_type === 'video_call') {
                if (! $request->has('meeting_link_added')) {
                    $validator->errors()->add('meeting_link_added', 'Please confirm whether the meeting link is available.');
                }

                if ($request->boolean('meeting_link_added')) {
                    if (! $request->filled('meeting_link_type')) {
                        $validator->errors()->add('meeting_link_type', 'Meeting link type is required.');
                    }

                    if ($request->meeting_link_type === 'manual' && ! $request->filled('meeting_link')) {
                        $validator->errors()->add('meeting_link', 'Meeting link is required for manual link type.');
                    }
                }
            }

            if ($request->interview_type === 'on_site') {
                if (! $request->has('location_added')) {
                    $validator->errors()->add('location_added', 'Please confirm whether the interview location is available.');
                }

                if ($request->boolean('location_added') && ! $request->filled('location')) {
                    $validator->errors()->add('location', 'Location is required when location_added is true.');
                }
            }
        });

        return $validator;
    }
private function applyInterviewVisibility($query, User $user)
{
    $organizationId = (int) ($user->organization_id ?? 1);
    $userId = (int) $user->id;

    $query->whereHas('pipeline', function ($pipelineQuery) use ($organizationId) {
        $pipelineQuery->where('organization_id', $organizationId);
    });

    if (! $user->hasRole('super-admin')) {

        $query->where(function ($visibilityQuery) use ($userId, $organizationId) {

            // Interviews belonging to the user's own ATS jobs.
            $visibilityQuery->where(function ($ownJobQuery) use ($userId) {

                $ownJobQuery->whereIn('job_source', [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ])->whereHas('job', function ($jobQuery) use ($userId) {
                    $jobQuery->where('recruiter_id', $userId);
                });

            })

            // CVs sourced by the user in their own or another user's job.
            ->orWhereHas(
                'pipelineMapping.atsApplication',
                function ($applicationQuery) use ($userId, $organizationId) {

                    $applicationQuery
                        ->where('organization_id', $organizationId)
                        ->where(function ($sourceQuery) use ($userId) {

                            $sourceQuery->where('sourced_by', $userId)

                                ->orWhere(function ($approvalQuery) use ($userId) {

                                    $approvalQuery->whereNull('sourced_by')
                                        ->whereHas('cvApproval', function ($cvQuery) use ($userId) {
                                            $cvQuery->where('requested_by', $userId)
                                                ->where('status', 'Approved');
                                        });

                                });

                        });

                }
            );

        });
    }

    return $query;
}
    /**
     * Store interview preparation files outside public storage.
     * The download endpoint enforces existing interview visibility.
     */
    private function storePreparationAttachment(Request $request, int $organizationId): string
    {
        $file = $request->file('preparation_attachment');

        if (! $file || ! $file->isValid()) {
            throw ValidationException::withMessages([
                'preparation_attachment' => 'A valid interview preparation attachment is required.',
            ]);
        }

        $baseName = substr(
            Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)),
            0,
            120
        ) ?: 'preparation';

        $extension = strtolower($file->extension() ?: '');

        // The shared validator checks MIME content. Only a supported suffix is stored.
        if (! in_array($extension, ['pdf', 'doc', 'docx', 'ppt', 'pptx'], true)) {
            throw ValidationException::withMessages([
                'preparation_attachment' => 'Please upload a PDF, DOC, DOCX, PPT or PPTX file.',
            ]);
        }

        $path = $file->storeAs(
            'interview-preparation/'.$organizationId.'/'.Str::uuid(),
            $baseName.'.'.$extension,
            'local'
        );

        if (! $path) {
            throw new RuntimeException('Unable to save the interview preparation attachment.');
        }

        return $path;
    }

    private function deletePreparationAttachment(?string $path): void
    {
        if (! $path || ! str_starts_with($path, 'interview-preparation/')) {
            return;
        }

        try {
            if (! Storage::disk('local')->delete($path)) {
                Log::warning('Interview preparation attachment cleanup failed.', ['path' => $path]);
            }
        } catch (\Throwable $e) {
            Log::warning('Interview preparation attachment cleanup failed.', [
                'path' => $path,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function downloadPreparationAttachment(Request $request, $id)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(data_res(401, 'Unauthenticated.', null), 401);
        }

        $interview = $this->applyInterviewVisibility(AtsInterview::query(), $user)
            ->find($id);

        $path = $interview?->preparation_attachment;

        if (! $path || ! str_starts_with($path, 'interview-preparation/'.($user->organization_id ?? 1).'/')
            || ! Storage::disk('local')->exists($path)) {
            return response()->json(data_res(404, 'Interview preparation attachment not found.', null), 404);
        }

        return Storage::disk('local')->download($path, basename($path));
    }

    private function getInterviewMasterData(Request $request): array
    {
       $user = $request->user();

$interviewJobs = $this->applyInterviewVisibility(
    AtsInterview::query(),
    $user
)
            ->when(
                $request->filled('job_source'),
                fn ($query) => $query->where(
                    'job_source',
                    $request->job_source
                )
                        )
            ->when(
                $request->filled('interviewer_id'),
                function ($query) use ($request) {
                    $query->whereHas(
                        'interviewers',
                        function ($interviewerQuery) use ($request) {
                            $interviewerQuery->where(
                                'interviewer_id',
                                $request->interviewer_id
                            );
                        }
                    );
                }
            )
            ->select([
                'job_id',
                'external_job_id',
                'job_source',
            ])
            ->with([
                'job:id,job_title,slug',
                'job.companyDetail.company',
                'job.jobLocation',
            ])
            ->distinct()
            ->get();
        $externalJobIds = $interviewJobs
            ->whereIn('job_source', [
                'workassist_job',
                'ats_posted_workassist_job',
            ])
            ->pluck('external_job_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();

        $workassistJobsById = $this
            ->fetchWorkassistJobs($externalJobIds)
            ->keyBy(function ($job) {
                return (int) (
                    data_get($job, 'external_job_id')
                    ?? data_get($job, 'id')
                );
            });

        $jobs = $interviewJobs
            ->map(function ($interview) use ($workassistJobsById) {

                $workassistJob = $interview->external_job_id
                    ? $workassistJobsById->get(
                        (int) $interview->external_job_id
                    )
                    : null;

                $job = $interview->job;

                $companyId = $job?->companyDetail?->company_id;

                $companyName = $job?->companyDetail?->company?->company_name;

                $locations = collect($job?->jobLocation ?? [])
                    ->pluck('city_name')
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray();

                return [
                    'id' => $interview->job_id
                        ?? $interview->external_job_id,

                    'job_id' => $interview->job_id,

                    'external_job_id' => $interview->external_job_id,

                    'job_source' => $interview->job_source,

                    'name' => data_get(
                        $workassistJob,
                        'job_title'
                    ) ?? $job?->job_title,

                    'job_title' => data_get(
                        $workassistJob,
                        'job_title'
                    ) ?? $job?->job_title,

                    'slug' => data_get(
                        $workassistJob,
                        'slug'
                    ) ?? $job?->slug,

                    'company_id' => $companyId,

                    'company_name' => $companyName,

                    'locations' => $locations,
                ];
            })
            ->filter(fn ($job) => ! empty($job['name']))
            ->unique(function ($job) {
                return implode('|', [
                    $job['job_source'],
                    $job['job_id'] ?? 'null',
                    $job['external_job_id'] ?? 'null',
                ]);
            })
            ->sortBy(fn ($job) => strtolower((string) $job['name']))
            ->values();

        $companies = $jobs
            ->filter(fn ($job) => ! empty($job['company_id']))
            ->unique('company_id')
            ->map(fn ($job) => [
                'id' => $job['company_id'],
                'name' => $job['company_name'],
            ])
            ->sortBy('name')
            ->values();

        $companyJobs = $jobs;

        if ($request->filled('company_id')) {
            $companyJobs = $companyJobs->filter(
                fn ($job) => (int) $job['company_id']
                    === (int) $request->company_id
            );
        }

        $locations = $companyJobs
            ->flatMap(fn ($job) => $job['locations'])
            ->filter()
            ->unique(fn ($name) => mb_strtolower($name))
            ->sort()
            ->values()
            ->map(fn ($name) => [
                'name' => $name,
                'value' => $name,
            ]);

        if ($request->filled('location')) {

            $location = mb_strtolower(
                trim((string) $request->location)
            );

            $companyJobs = $companyJobs->filter(
                fn ($job) => collect($job['locations'])
                    ->contains(
                        fn ($name) => mb_strtolower(trim($name))
                            === $location
                    )
            );
        }

        return [
            'companies' => $companies,

            'locations' => $locations,

            'jobs' => $companyJobs->values(),

            'status' => [
                [
                    'id' => 'scheduled',
                    'name' => 'Scheduled',
                ],
                [
                    'id' => 'in_progress',
                    'name' => 'In Progress',
                ],
                [
                    'id' => 'completed',
                    'name' => 'Completed',
                ],
                [
                    'id' => 'cancelled',
                    'name' => 'Cancelled',
                ],
                [
                    'id' => 'rescheduled',
                    'name' => 'Rescheduled',
                ],
                [
                    'id' => 'no_show',
                    'name' => 'No Show',
                ],
            ],

            'sort_by' => [
                [
                    'id' => 'new_to_old',
                    'name' => 'New to Old',
                ],
                [
                    'id' => 'old_to_new',
                    'name' => 'Old to New',
                ],
                [
                    'id' => 'a_to_z',
                    'name' => 'A to Z',
                ],
                [
                    'id' => 'z_to_a',
                    'name' => 'Z to A',
                ],
            ],
        ];
    }

    private function fetchWorkassistJobs(array $externalJobIds)
    {
        if (empty($externalJobIds)) {
            return collect();
        }

        try {
            $response = Http::withHeaders([
                'authkey' => env(
                    'WORKASSIST_ATS_AUTH_KEY',
                    'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                ),
                'Accept' => 'application/json',
            ])
                ->timeout(20)
                ->post(
                    'https://dev-api.workassist.tech/api/v1/ats/job-status-details',
                    [
                        'external_job_ids' => array_values(
                            array_unique($externalJobIds)
                        ),
                    ]
                );

            if (
                $response->successful()
                && (($response->json()['status'] ?? null) == 200)
            ) {
                return collect(
                    data_get(
                        $response->json(),
                        'data.jobs',
                        []
                    )
                );
            }
        } catch (Exception $e) {
            Log::warning(
                'Interview Workassist jobs fetch error: '.
                $e->getMessage()
            );
        }

        return collect();
    }

    private function fetchWorkassistCandidates(
        array $externalCandidateIds
    ) {
        if (empty($externalCandidateIds)) {
            return collect();
        }
        try {
            $response = Http::withHeaders([
                'authkey' => env(
                    'WORKASSIST_ATS_AUTH_KEY',
                    'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                ),
                'Accept' => 'application/json',
            ])
                ->timeout(20)
                ->post(
                    'https://dev-api.workassist.tech/api/v1/ats/job-seekers-details',
                    [
                        'job_seeker_ids' => array_values(
                            array_unique($externalCandidateIds)
                        ),
                    ]
                );

            if (
                $response->successful()
                && (($response->json()['status'] ?? null) == 200)
            ) {
                return collect(
                    $response->json()['data'] ?? []
                );
            }
        } catch (Exception $e) {
            Log::warning(
                'Interview Workassist candidates fetch error: '.
                $e->getMessage()
            );
        }

        return collect();
    }

    private function resolveInterviewStage(CandidatePipelineMapping $mapping, int $stageId): ?PipelineStage
    {
        return PipelineStage::query()
            ->where('id', $stageId)
            ->where('pipeline_id', $mapping->pipeline_id)
            ->where('status', 'active')
            ->first();
    }

    private function buildTimes(string $startTime, int $durationMinutes): array
    {
        $start = Carbon::createFromFormat('H:i', $startTime);
        $end = $start->copy()->addMinutes($durationMinutes);

        return [$start->format('H:i:s'), $end->format('H:i:s')];
    }

    private function prepareMeetingDetails(Request $request): array
    {
        if ($request->interview_type !== 'video_call') {
            return [
                'meeting_link_added' => false,
                'meeting_link_type' => null,
                'meeting_link' => null,
            ];
        }

        if (! $request->boolean('meeting_link_added')) {
            return [
                'meeting_link_added' => false,
                'meeting_link_type' => null,
                'meeting_link' => null,
            ];
        }

        return [
            'meeting_link_added' => true,
            'meeting_link_type' => $request->meeting_link_type,
            'meeting_link' => $request->meeting_link_type === 'manual'
                ? $request->meeting_link
                : null,
        ];
    }

    private function prepareLocationDetails(Request $request): array
    {
        if ($request->interview_type !== 'on_site') {
            return [
                'location_added' => false,
                'location' => null,
            ];
        }

        if (! $request->boolean('location_added')) {
            return [
                'location_added' => false,
                'location' => null,
            ];
        }

        return [
            'location_added' => true,
            'location' => $request->location,
        ];
    }

    private function saveInterviewers(AtsInterview $interview, array $interviewers): void
    {
        foreach ($interviewers as $item) {
            $type = $item['type'] ?? (! empty($item['id']) ? 'internal' : 'external');

            AtsInterviewInterviewer::create([
                'interview_id' => $interview->id,
                'interviewer_id' => $type === 'internal' ? ($item['id'] ?? null) : null,
                'interviewer_type' => $type,
                'interviewer_name' => $item['name'] ?? null,
                'interviewer_email' => $item['email'] ?? null,
                'phone_country_code' => $item['phone_country_code'] ?? null,
                'phone_number' => $item['phone_number'] ?? null,
                'company' => $item['company'] ?? null,
                'designation' => $item['designation'] ?? null,
                'role_in_interview' => $item['role_in_interview'] ?? null,
                'calendar_invite' => (bool) ($item['calendar_invite'] ?? false),
                'meeting_link_access' => (bool) ($item['meeting_link_access'] ?? true),
                'resume_access' => (bool) ($item['resume_access'] ?? false),
                'candidate_contact_access' => (bool) ($item['candidate_contact_access'] ?? false),
                'feedback_access' => (bool) ($item['feedback_access'] ?? true),
                'status' => 'assigned',
            ]);
        }
    }

    private function getInterviewDetails($id)
    {
        $interview = AtsInterview::with([
            'candidate',
            'job',
            'pipelineMapping',
            'pipeline',
            'pipelineStage',
            'interviewers.interviewer',
            'feedbacks.interviewInterviewer',
            'creator',
            'updater',
            'decisionMaker',
        ])->find($id);

        if ($interview) {
            $interview->setAttribute(
                'stage_action',
                $this->getInterviewStageAction($interview)
            );
        }

        return $interview;
    }

    private function getInterviewStageAction(AtsInterview $interview): array
    {
        $mapping = $interview->pipelineMapping;
        $user = request()->user();
        $decision = [
            'can_move' => false,
            'can_skip' => false,
            'can_continue' => false,
            'can_move_to_next_stage' => false,
            'action_required' => 'movement_blocked',
            'message' => 'Interview movement eligibility is unavailable.',
        ];

        if (! $mapping || ! $user) {
            return array_merge($decision, [
                'is_process_completed' => (bool) ($mapping?->is_process_completed),
            ]);
        }

        $mapping->loadMissing(['pipeline', 'pipelineStage']);

        if (! $mapping->pipeline || (int) $mapping->pipeline->organization_id !== (int) ($user->organization_id ?? 1)) {
            return array_merge($decision, [
                'is_process_completed' => (bool) $mapping->is_process_completed,
            ]);
        }

        $current = (int) $mapping->pipeline_id === (int) $interview->pipeline_id
            && (int) $mapping->pipeline_stage_id === (int) $interview->pipeline_stage_id;

        $latestId = $current ? AtsInterview::query()
            ->where('candidate_pipeline_mapping_id', $mapping->id)
            ->where('pipeline_id', $mapping->pipeline_id)
            ->where('pipeline_stage_id', $mapping->pipeline_stage_id)
            ->latest('id')->value('id') : null;

        if ($current && (int) $latestId === (int) $interview->id) {
            if (in_array($interview->status, ['scheduled', 'rescheduled', 'in_progress'], true)) {
                $decision['can_continue'] = true;
                $decision['action_required'] = 'complete_interview';
                $decision['message'] = 'Manage the existing interview.';
            } elseif ($interview->status === 'completed' && in_array($interview->result, ['selected', 'next_round'], true)) {
                $decision['action_required'] = 'check_move_candidate';
                $decision['message'] = 'Interview completed. Check the target stage using Move Candidate API.';
            } else {
                $decision['message'] = 'Interview is not eligible for direct movement. Check the pipeline board.';
            }
        } else {
            $decision['action_required'] = 'check_move_candidate';
            $decision['message'] = 'Refresh the pipeline board and check the current candidate stage.';
        }

        return CandidateRecruitmentStatusService::getStageAction($mapping, null, $decision);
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
}
