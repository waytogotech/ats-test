<?php

namespace App\Services\Mis;

use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\AtsDailyMisReport;
use App\Models\AtsMisReportRecipient;
use App\Models\Audit\AtsAuditLog;
use App\Models\Candidates\AtsCandidateActivity;
use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Candidates\ResumeImportBatch;
use App\Models\Candidates\ResumeImportItem;
use App\Models\Company\AtsCompany;
use App\Models\Company\AtsCompanyHrContact;
use App\Models\Corphive\AtsCorphiveJob;
use App\Models\Interview\AtsInterview;
use App\Models\Job\JobBasicDetail;
use App\Models\Offer\AtsOffer;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AtsDailyMisService
{
    public function generate(
        int $organizationId,
        CarbonInterface|string|null $reportDate = null
    ): array {
        [$reportDateValue, $from, $to] =
            $this->resolveDateRange($reportDate);

        $organizationUserIds =
            $this->organizationUserIds(
                $organizationId
            );

        $users =
            $this->userMetrics(
                $organizationId,
                $from,
                $to
            );

        $jobs =
            $this->jobMetrics(
                $organizationId,
                $organizationUserIds,
                $from,
                $to
            );

        $jobApprovals =
            $this->jobApprovalMetrics(
                $organizationId,
                $from,
                $to
            );

        $candidates =
            $this->candidateMetrics(
                $organizationId,
                $from,
                $to
            );

        $cvApprovals =
            $this->cvApprovalMetrics(
                $organizationId,
                $from,
                $to
            );

        $applications =
            $this->applicationMetrics(
                $organizationId,
                $organizationUserIds,
                $reportDateValue
            );

        $pipeline =
            $this->pipelineMetrics(
                $organizationId,
                $from,
                $to
            );

        $interviews =
            $this->interviewMetrics(
                $organizationId,
                $organizationUserIds,
                $from,
                $to
            );

        $offers =
            $this->offerMetrics(
                $organizationId,
                $organizationUserIds,
                $from,
                $to
            );

        $resumeImport =
            $this->resumeImportMetrics(
                $organizationId,
                $from,
                $to
            );

        $companies =
            $this->companyMetrics(
                $organizationUserIds,
                $from,
                $to
            );

        $corphive =
            $this->corphiveMetrics(
                $organizationId,
                $from,
                $to
            );

        return [
            'organization_id' =>
                $organizationId,

            'report_date' =>
                $reportDateValue,

            'timezone' =>
                $this->timezone(),

            'from_datetime' =>
                $from->format('Y-m-d H:i:s'),

            'to_datetime' =>
                $to->format('Y-m-d H:i:s'),

            'generated_at' =>
                now($this->timezone())
                    ->format('Y-m-d H:i:s'),

            'summary' => [
                'users_added' =>
                    $users['added'],

                'jobs_created' =>
                    $jobs['ats_jobs_created'],

                'jobs_approved' =>
                    $jobApprovals['approved'],

                'jobs_rejected' =>
                    $jobApprovals['rejected'],

                'candidates_created' =>
                    $candidates['created'],

                'candidates_sourced' =>
                    $pipeline['candidates_mapped'],

                'cv_approval_requested' =>
                    $cvApprovals['requested'],

                'cv_approved' =>
                    $cvApprovals['approved'],

                'cv_rejected' =>
                    $cvApprovals['rejected'],

                'applications_received' =>
                    $applications['total_applications'],

                'pipeline_stage_movements' =>
                    $pipeline['stage_movements'],

                'interviews_scheduled' =>
                    $interviews['scheduled'],

                'interviews_completed' =>
                    $interviews['completed'],

                'offers_created' =>
                    $offers['created'],

                'offers_sent' =>
                    $offers['sent'],

                'offers_accepted' =>
                    $offers['accepted'],

                'resume_candidates_saved' =>
                    $resumeImport['saved'],

                'companies_created' =>
                    $companies['created'],

                'corphive_jobs_created' =>
                    $corphive['created'],
            ],

            'modules' => [
                'users' =>
                    $users,

                'jobs' =>
                    $jobs,

                'job_approvals' =>
                    $jobApprovals,

                'candidates' =>
                    $candidates,

                'cv_approvals' =>
                    $cvApprovals,

                'applications' =>
                    $applications,

                'pipeline' =>
                    $pipeline,

                'interviews' =>
                    $interviews,

                'offers' =>
                    $offers,

                'resume_import' =>
                    $resumeImport,

                'companies' =>
                    $companies,

                'corphive' =>
                    $corphive,
            ],
        ];
    }

    public function generateAndStore(
        int $organizationId,
        CarbonInterface|string|null $reportDate = null
    ): AtsDailyMisReport {
        $metrics =
            $this->generate(
                $organizationId,
                $reportDate
            );

        $recipients =
            $this->resolveRecipients(
                $organizationId
            );

        return AtsDailyMisReport::query()
            ->updateOrCreate(
                [
                    'organization_id' =>
                        $organizationId,

                    'report_date' =>
                        $metrics['report_date'],
                ],
                [
                    'from_datetime' =>
                        $metrics['from_datetime'],

                    'to_datetime' =>
                        $metrics['to_datetime'],

                    'metrics' =>
                        $metrics,

                    'recipients' =>
                        $recipients,

                    'status' =>
                        'generated',

                    'generated_at' =>
                        now($this->timezone()),

                    'error_message' =>
                        null,
                ]
            );
    }

    public function resolveRecipients(
        int $organizationId
    ): array {
        $configuredRecipients =
            AtsMisReportRecipient::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'is_active',
                    true
                )
                ->get([
                    'name',
                    'email',
                ])
                ->map(
                    function ($recipient) {
                        return [
                            'name' =>
                                $recipient->name,

                            'email' =>
                                strtolower(
                                    trim(
                                        (string) $recipient->email
                                    )
                                ),

                            'source' =>
                                'configured',
                        ];
                    }
                );

        $superAdminRecipients =
            User::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->whereNotNull(
                    'email'
                )
                ->role(
                    'super-admin'
                )
                ->get([
                    'id',
                    'first_name',
                    'last_name',
                    'email',
                    'status',
                ])
                ->filter(
                    function ($user) {
                        return strtolower(
                            (string) $user->status
                        ) === 'active';
                    }
                )
                ->map(
                    function ($user) {
                        return [
                            'name' =>
                                trim(
                                    ($user->first_name ?? '') .
                                    ' ' .
                                    ($user->last_name ?? '')
                                ),

                            'email' =>
                                strtolower(
                                    trim(
                                        (string) $user->email
                                    )
                                ),

                            'source' =>
                                'super_admin',
                        ];
                    }
                );

        return $configuredRecipients
            ->merge(
                $superAdminRecipients
            )
            ->filter(
                fn ($recipient) =>
                    ! empty(
                        $recipient['email']
                    )
            )
            ->unique(
                'email'
            )
            ->values()
            ->all();
    }

    private function userMetrics(
        int $organizationId,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $query =
            User::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->whereBetween(
                    'created_at',
                    [
                        $from,
                        $to,
                    ]
                );

        return [
            'added' =>
                (clone $query)->count(),

            'active_added' =>
                (clone $query)
                    ->where(
                        'status',
                        'active'
                    )
                    ->count(),

            'inactive_added' =>
                (clone $query)
                    ->where(
                        'status',
                        'inactive'
                    )
                    ->count(),
        ];
    }

    private function jobMetrics(
        int $organizationId,
        array $organizationUserIds,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $createdJobsQuery =
            JobBasicDetail::query()
                ->whereIn(
                    'recruiter_id',
                    $organizationUserIds
                )
                ->whereBetween(
                    'created_at',
                    [
                        $from,
                        $to,
                    ]
                );

        $createdJobIds =
            (clone $createdJobsQuery)
                ->pluck(
                    'id'
                )
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->all();

        $workassistMappedCreatedJobIds =
            AtsJobMapping::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'external_platform',
                    'workassist'
                )
                ->where(
                    'sync_status',
                    'published'
                )
                ->whereIn(
                    'ats_job_id',
                    ! empty($createdJobIds)
                        ? $createdJobIds
                        : [-1]
                )
                ->pluck(
                    'ats_job_id'
                )
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values();

        $publishedToday =
            AtsJobMapping::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'external_platform',
                    'workassist'
                )
                ->where(
                    'sync_status',
                    'published'
                )
                ->whereBetween(
                    'published_at',
                    [
                        $from,
                        $to,
                    ]
                )
                ->count();

        return [
            'ats_jobs_created' =>
                count($createdJobIds),

            'ats_only_jobs_created' =>
                max(
                    0,
                    count($createdJobIds) -
                    $workassistMappedCreatedJobIds->count()
                ),

            'ats_posted_workassist_jobs_created' =>
                $workassistMappedCreatedJobIds
                    ->count(),

            'workassist_jobs_published' =>
                $publishedToday,
        ];
    }

    private function jobApprovalMetrics(
        int $organizationId,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $events =
            $this->auditEvents(
                organizationId:
                    $organizationId,

                module:
                    'job_approvals',

                from:
                    $from,

                to:
                    $to
            );

        $approvalActions =
            $events
                ->filter(
                    fn ($event) =>
                        strtolower(
                            (string) (
                                $event['action']
                                ?? ''
                            )
                        ) === 'updated'
                )
                ->map(
                    fn ($event) =>
                        strtolower(
                            trim(
                                (string) data_get(
                                    $event,
                                    'data.approval.action',
                                    ''
                                )
                            )
                        )
                );

        return [
            'approved' =>
                $approvalActions
                    ->filter(
                        fn ($action) =>
                            $action === 'approved'
                    )
                    ->count(),

            'rejected' =>
                $approvalActions
                    ->filter(
                        fn ($action) =>
                            $action === 'rejected'
                    )
                    ->count(),

            'status_changes' =>
                $approvalActions
                    ->filter()
                    ->count(),
        ];
    }

    private function candidateMetrics(
        int $organizationId,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $query =
            Candidate::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->whereBetween(
                    'created_at',
                    [
                        $from,
                        $to,
                    ]
                );

        $sourceBreakdown =
            (clone $query)
                ->selectRaw(
                    'COALESCE(source, "unknown") as source_name, COUNT(*) as total'
                )
                ->groupBy(
                    'source_name'
                )
                ->pluck(
                    'total',
                    'source_name'
                )
                ->map(
                    fn ($value) =>
                        (int) $value
                )
                ->toArray();

        return [
            'created' =>
                (clone $query)->count(),

            'source_breakdown' =>
                $sourceBreakdown,
        ];
    }

    private function cvApprovalMetrics(
        int $organizationId,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $requested =
            AtsCandidateCvApproval::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->whereBetween(
                    'requested_at',
                    [
                        $from,
                        $to,
                    ]
                )
                ->count();

        $reviewedQuery =
            AtsCandidateCvApproval::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->whereBetween(
                    'reviewed_at',
                    [
                        $from,
                        $to,
                    ]
                );

        return [
            'requested' =>
                $requested,

            'approved' =>
                (clone $reviewedQuery)
                    ->where(
                        'status',
                        'Approved'
                    )
                    ->count(),

            'rejected' =>
                (clone $reviewedQuery)
                    ->where(
                        'status',
                        'Rejected'
                    )
                    ->count(),

            'reviewed' =>
                (clone $reviewedQuery)
                    ->count(),
        ];
    }

    private function applicationMetrics(
        int $organizationId,
        array $organizationUserIds,
        string $reportDate
    ): array {
        $mappedAtsJobIds =
            AtsJobMapping::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'external_platform',
                    'workassist'
                )
                ->pluck(
                    'ats_job_id'
                )
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values()
                ->all();

        $atsOnlyApplicationsQuery =
            CandidatePipelineMapping::query()
                ->where(
                    'job_source',
                    'ats_jobs_only'
                )
                ->whereNotNull(
                    'job_id'
                )
                ->whereDate(
                    'created_at',
                    $reportDate
                )
                ->whereHas(
                    'job',
                    function ($jobQuery) use (
                        $organizationUserIds,
                        $mappedAtsJobIds
                    ) {
                        $jobQuery
                            ->whereIn(
                                'recruiter_id',
                                $organizationUserIds
                            );

                        if (! empty($mappedAtsJobIds)) {
                            $jobQuery
                                ->whereNotIn(
                                    'id',
                                    $mappedAtsJobIds
                                );
                        }
                    }
                );

        $atsOnlyApplications =
            (clone $atsOnlyApplicationsQuery)
                ->count();

        $workassist =
            $this->workassistApplicationMetrics(
                $organizationId,
                $reportDate
            );

        return [
            'total_applications' =>
                $atsOnlyApplications +
                $workassist['total_applications'],

            'ats_only_applications' =>
                $atsOnlyApplications,

            'workassist_applications' =>
                $workassist['total_applications'],

            'workassist_counts' =>
                $workassist['counts'],

            'workassist_fetch_status' =>
                $workassist['fetch_status'],

            'workassist_error' =>
                $workassist['error'],
        ];
    }

    private function workassistApplicationMetrics(
        int $organizationId,
        string $reportDate
    ): array {
        try {
            $mappings =
                AtsUserRecruiterMapping::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'external_platform',
                        'workassist'
                    )
                    ->where(
                        'is_active',
                        true
                    )
                    ->whereNotNull(
                        'external_recruiter_id'
                    )
                    ->get();

            $externalRecruiterIds =
                $mappings
                    ->pluck(
                        'external_recruiter_id'
                    )
                    ->filter()
                    ->map(
                        fn ($id) =>
                            (int) $id
                    )
                    ->unique()
                    ->values()
                    ->all();

            if (empty($externalRecruiterIds)) {
                return [
                    'fetch_status' =>
                        'not_available',

                    'error' =>
                        'No active Workassist recruiter mappings found.',

                    'total_applications' =>
                        0,

                    'counts' =>
                        [],
                ];
            }

            $superAdminIds =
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
                    )
                    ->map(
                        fn ($id) =>
                            (int) $id
                    )
                    ->all();

            $authMapping =
                $mappings
                    ->first(
                        function ($mapping) use ($superAdminIds) {
                            return in_array(
                                (int) $mapping->ats_user_id,
                                $superAdminIds,
                                true
                            )
                            &&
                            ! empty(
                                $mapping->external_auth_key
                            );
                        }
                    );

            if (! $authMapping) {
                $authMapping =
                    $mappings
                        ->first(
                            fn ($mapping) =>
                                ! empty(
                                    $mapping->external_auth_key
                                )
                        );
            }

            if (! $authMapping) {
                return [
                    'fetch_status' =>
                        'not_available',

                    'error' =>
                        'Workassist auth key not found.',

                    'total_applications' =>
                        0,

                    'counts' =>
                        [],
                ];
            }

            $baseUrl =
                rtrim(
                    (string) env(
                        'WORKASSIST_API_URL'
                    ),
                    '/'
                );

            if ($baseUrl === '') {
                return [
                    'fetch_status' =>
                        'not_available',

                    'error' =>
                        'WORKASSIST_API_URL is not configured.',

                    'total_applications' =>
                        0,

                    'counts' =>
                        [],
                ];
            }

            $response =
                Http::connectTimeout(10)
                    ->timeout(60)
                    ->withHeaders([
                        'authkey' =>
                            $authMapping
                                ->external_auth_key,

                        'Accept' =>
                            'application/json',
                    ])
                    ->post(
                        $baseUrl .
                        '/api/v1/ats/job-applications',
                        [
                            'external_recruiter_ids' =>
                                $externalRecruiterIds,

                            'external_job_ids' =>
                                null,

                            'exclude_external_job_ids' =>
                                null,

                            'from_date' =>
                                $reportDate,

                            'to_date' =>
                                $reportDate,

                            'per_page' =>
                                1,

                            'page' =>
                                1,
                        ]
                    );

            if (! $response->successful()) {
                Log::error(
                    'ATS MIS Workassist applications fetch failed.',
                    [
                        'organization_id' =>
                            $organizationId,

                        'report_date' =>
                            $reportDate,

                        'http_status' =>
                            $response->status(),

                        'response' =>
                            $response->body(),
                    ]
                );

                return [
                    'fetch_status' =>
                        'failed',

                    'error' =>
                        'Unable to fetch applications from Workassist.',

                    'total_applications' =>
                        0,

                    'counts' =>
                        [],
                ];
            }

            $responseData =
                $response->json();

            $counts =
                data_get(
                    $responseData,
                    'data.counts',
                    data_get(
                        $responseData,
                        'data.summary',
                        []
                    )
                );

            if (! is_array($counts)) {
                $counts = [];
            }

            $totalApplications =
                (int) (
                    $counts['total_applications']
                    ?? data_get(
                        $responseData,
                        'data.applications.total',
                        0
                    )
                );

            $normalizedCounts = [];

            foreach ($counts as $key => $value) {
                if (is_numeric($value)) {
                    $normalizedCounts[$key] =
                        (int) $value;
                }
            }

            return [
                'fetch_status' =>
                    'success',

                'error' =>
                    null,

                'total_applications' =>
                    $totalApplications,

                'counts' =>
                    $normalizedCounts,
            ];

        } catch (\Throwable $e) {
            Log::error(
                'ATS MIS Workassist applications error.',
                [
                    'organization_id' =>
                        $organizationId,

                    'report_date' =>
                        $reportDate,

                    'error' =>
                        $e->getMessage(),

                    'file' =>
                        $e->getFile(),

                    'line' =>
                        $e->getLine(),
                ]
            );

            return [
                'fetch_status' =>
                    'failed',

                'error' =>
                    $e->getMessage(),

                'total_applications' =>
                    0,

                'counts' =>
                    [],
            ];
        }
    }

    private function pipelineMetrics(
        int $organizationId,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $activityQuery =
            AtsCandidateActivity::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->whereBetween(
                    'occurred_at',
                    [
                        $from,
                        $to,
                    ]
                );

        $candidateMappedQuery =
            (clone $activityQuery)
                ->where(
                    'activity_type',
                    'candidate_mapped'
                );

        $stageMoves =
            (clone $activityQuery)
                ->where(
                    'activity_type',
                    'stage_moved'
                )
                ->get([
                    'id',
                    'to_stage_id',
                ]);

        $stageIds =
            $stageMoves
                ->pluck(
                    'to_stage_id'
                )
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values()
                ->all();

        $stages =
            PipelineStage::query()
                ->whereIn(
                    'id',
                    ! empty($stageIds)
                        ? $stageIds
                        : [-1]
                )
                ->get([
                    'id',
                    'name',
                    'slug',
                    'is_rejection_stage',
                ])
                ->keyBy(
                    'id'
                );

        $stageBreakdown = [];
        $rejectionStageMoves = 0;

        foreach ($stageMoves as $move) {
            $stage =
                $stages->get(
                    (int) $move->to_stage_id
                );

            if (! $stage) {
                $stageName =
                    'Unknown Stage';
            } else {
                $stageName =
                    $stage->name;

                if ($stage->is_rejection_stage) {
                    $rejectionStageMoves++;
                }
            }

            $stageBreakdown[$stageName] =
                ($stageBreakdown[$stageName] ?? 0) + 1;
        }

        ksort($stageBreakdown);

        return [
            'candidates_mapped' =>
                (clone $candidateMappedQuery)
                    ->count(),

            'unique_candidates_mapped' =>
                (clone $candidateMappedQuery)
                    ->get([
                        'candidate_source',
                        'candidate_id',
                        'external_candidate_id',
                    ])
                    ->unique(
                        function ($activity) {
                            return $activity->candidate_source .
                                ':' .
                                (
                                    $activity->candidate_source ===
                                    'ats_candidate'
                                        ? $activity->candidate_id
                                        : $activity->external_candidate_id
                                );
                        }
                    )
                    ->count(),

            'stage_movements' =>
                $stageMoves->count(),

            'rejection_stage_movements' =>
                $rejectionStageMoves,

            'stage_breakdown' =>
                $stageBreakdown,
        ];
    }

    private function interviewMetrics(
        int $organizationId,
        array $organizationUserIds,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $activityQuery =
            AtsCandidateActivity::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->whereBetween(
                    'occurred_at',
                    [
                        $from,
                        $to,
                    ]
                );

        $resultBreakdown =
            AtsInterview::query()
                ->whereIn(
                    'created_by',
                    $organizationUserIds
                )
                ->whereNotNull(
                    'decision_at'
                )
                ->whereBetween(
                    'decision_at',
                    [
                        $from,
                        $to,
                    ]
                )
                ->selectRaw(
                    'COALESCE(result, "unknown") as result_name, COUNT(*) as total'
                )
                ->groupBy(
                    'result_name'
                )
                ->pluck(
                    'total',
                    'result_name'
                )
                ->map(
                    fn ($value) =>
                        (int) $value
                )
                ->toArray();

        return [
            'scheduled' =>
                (clone $activityQuery)
                    ->where(
                        'activity_type',
                        'interview_scheduled'
                    )
                    ->count(),

            'updated' =>
                (clone $activityQuery)
                    ->where(
                        'activity_type',
                        'interview_updated'
                    )
                    ->count(),

            'rescheduled' =>
                (clone $activityQuery)
                    ->where(
                        'activity_type',
                        'interview_rescheduled'
                    )
                    ->count(),

            'completed' =>
                (clone $activityQuery)
                    ->where(
                        'activity_type',
                        'interview_completed'
                    )
                    ->count(),

            'status_changed' =>
                (clone $activityQuery)
                    ->where(
                        'activity_type',
                        'interview_status_changed'
                    )
                    ->count(),

            'feedback_submitted' =>
                (clone $activityQuery)
                    ->where(
                        'activity_type',
                        'interview_feedback_submitted'
                    )
                    ->count(),

            'deleted' =>
                (clone $activityQuery)
                    ->where(
                        'activity_type',
                        'interview_deleted'
                    )
                    ->count(),

            'result_breakdown' =>
                $resultBreakdown,
        ];
    }

    private function offerMetrics(
        int $organizationId,
        array $organizationUserIds,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $created =
            AtsOffer::query()
                ->whereIn(
                    'created_by',
                    $organizationUserIds
                )
                ->whereBetween(
                    'created_at',
                    [
                        $from,
                        $to,
                    ]
                )
                ->count();

        $events =
            $this->auditEvents(
                organizationId:
                    $organizationId,

                module:
                    'offers',

                from:
                    $from,

                to:
                    $to
            );

        $statusUpdates =
            $events
                ->filter(
                    fn ($event) =>
                        strtolower(
                            (string) (
                                $event['action']
                                ?? ''
                            )
                        ) === 'status_updated'
                );

        $resultUpdates =
            $events
                ->filter(
                    fn ($event) =>
                        strtolower(
                            (string) (
                                $event['action']
                                ?? ''
                            )
                        ) === 'result_updated'
                );

        $sent =
            $statusUpdates
                ->filter(
                    function ($event) {
                        return strtolower(
                            (string) data_get(
                                $event,
                                'data.changed_fields.status.new',
                                ''
                            )
                        ) === 'sent';
                    }
                )
                ->count();

        $resultCounts = [
            'accepted' => 0,
            'declined' => 0,
            'withdrawn' => 0,
            'expired' => 0,
            'pending' => 0,
        ];

        foreach ($resultUpdates as $event) {
            $result =
                strtolower(
                    trim(
                        (string) data_get(
                            $event,
                            'data.changed_fields.result.new',
                            ''
                        )
                    )
                );

            if ($result === '') {
                continue;
            }

            if (! array_key_exists($result, $resultCounts)) {
                $resultCounts[$result] = 0;
            }

            $resultCounts[$result]++;
        }

        return [
            'created' =>
                $created,

            'sent' =>
                $sent,

            'accepted' =>
                $resultCounts['accepted']
                ?? 0,

            'declined' =>
                $resultCounts['declined']
                ?? 0,

            'withdrawn' =>
                $resultCounts['withdrawn']
                ?? 0,

            'expired' =>
                $resultCounts['expired']
                ?? 0,

            'result_breakdown' =>
                $resultCounts,
        ];
    }

    private function resumeImportMetrics(
        int $organizationId,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $batchQuery =
            ResumeImportBatch::query()
                ->where(
                    'organization_id',
                    $organizationId
                );

        $batchesCreated =
            (clone $batchQuery)
                ->whereBetween(
                    'created_at',
                    [
                        $from,
                        $to,
                    ]
                )
                ->count();

        $batchesCompleted =
            (clone $batchQuery)
                ->whereNotNull(
                    'completed_at'
                )
                ->whereBetween(
                    'completed_at',
                    [
                        $from,
                        $to,
                    ]
                )
                ->count();

        $itemsQuery =
            ResumeImportItem::query()
                ->where(
                    'organization_id',
                    $organizationId
                );

        $parsed =
            (clone $itemsQuery)
                ->whereNotNull(
                    'parsed_at'
                )
                ->whereBetween(
                    'parsed_at',
                    [
                        $from,
                        $to,
                    ]
                )
                ->count();

        $saved =
            (clone $itemsQuery)
                ->where(
                    'parse_status',
                    'saved'
                )
                ->whereNotNull(
                    'saved_at'
                )
                ->whereBetween(
                    'saved_at',
                    [
                        $from,
                        $to,
                    ]
                )
                ->count();

        $finalizedItemsQuery =
            (clone $itemsQuery)
                ->whereBetween(
                    'updated_at',
                    [
                        $from,
                        $to,
                    ]
                );

        return [
            'batches_created' =>
                $batchesCreated,

            'batches_completed' =>
                $batchesCompleted,

            'parsed' =>
                $parsed,

            'saved' =>
                $saved,

            'errors' =>
                (clone $finalizedItemsQuery)
                    ->where(
                        'classification',
                        'error'
                    )
                    ->where(
                        'parse_status',
                        'error'
                    )
                    ->count(),

            'existing' =>
                (clone $finalizedItemsQuery)
                    ->where(
                        'classification',
                        'existing'
                    )
                    ->where(
                        'parse_status',
                        'existing'
                    )
                    ->count(),

            'duplicates' =>
                (clone $finalizedItemsQuery)
                    ->where(
                        'classification',
                        'duplicate'
                    )
                    ->where(
                        'parse_status',
                        'duplicate'
                    )
                    ->count(),

            'skipped' =>
                (clone $finalizedItemsQuery)
                    ->where(
                        'parse_status',
                        'skipped'
                    )
                    ->count(),
        ];
    }

    private function companyMetrics(
        array $organizationUserIds,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        return [
            'created' =>
                AtsCompany::query()
                    ->whereIn(
                        'created_by',
                        $organizationUserIds
                    )
                    ->whereBetween(
                        'created_at',
                        [
                            $from,
                            $to,
                        ]
                    )
                    ->count(),

            'hr_contacts_created' =>
                AtsCompanyHrContact::query()
                    ->whereIn(
                        'created_by',
                        $organizationUserIds
                    )
                    ->whereBetween(
                        'created_at',
                        [
                            $from,
                            $to,
                        ]
                    )
                    ->count(),
        ];
    }

    private function corphiveMetrics(
        int $organizationId,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $createdQuery =
            AtsCorphiveJob::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->whereBetween(
                    'created_at',
                    [
                        $from,
                        $to,
                    ]
                );

        return [
            'created' =>
                (clone $createdQuery)->count(),

            'created_synced' =>
                (clone $createdQuery)
                    ->where(
                        'sync_status',
                        'synced'
                    )
                    ->count(),

            'created_failed' =>
                (clone $createdQuery)
                    ->where(
                        'sync_status',
                        'failed'
                    )
                    ->count(),

            'synced_today' =>
                AtsCorphiveJob::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->whereNotNull(
                        'last_synced_at'
                    )
                    ->whereBetween(
                        'last_synced_at',
                        [
                            $from,
                            $to,
                        ]
                    )
                    ->count(),
        ];
    }

    private function auditEvents(
        int $organizationId,
        string $module,
        CarbonInterface $from,
        CarbonInterface $to
    ): Collection {
        return AtsAuditLog::query()
            ->where(
                'organization_id',
                $organizationId
            )
            ->where(
                'module',
                $module
            )
            ->get([
                'id',
                'activity_logs',
            ])
            ->flatMap(
                function ($auditLog) {
                    return collect(
                        $auditLog->activity_logs
                        ?? []
                    );
                }
            )
            ->filter(
                function ($event) use ($from, $to) {
                    $datetime =
                        $event['datetime']
                        ?? null;

                    if (! $datetime) {
                        return false;
                    }

                    try {
                        $eventDate =
                            Carbon::parse(
                                $datetime,
                                $this->timezone()
                            );

                        return $eventDate
                            ->betweenIncluded(
                                $from,
                                $to
                            );

                    } catch (\Throwable $e) {
                        return false;
                    }
                }
            )
            ->values();
    }

    private function organizationUserIds(
        int $organizationId
    ): array {
        return User::query()
            ->where(
                'organization_id',
                $organizationId
            )
            ->pluck(
                'id'
            )
            ->map(
                fn ($id) =>
                    (int) $id
            )
            ->values()
            ->all();
    }

    private function resolveDateRange(
        CarbonInterface|string|null $reportDate
    ): array {
        if ($reportDate instanceof CarbonInterface) {
            $date =
                Carbon::instance(
                    $reportDate
                )
                    ->timezone(
                        $this->timezone()
                    );
        } elseif ($reportDate) {
            $date =
                Carbon::parse(
                    $reportDate,
                    $this->timezone()
                );
        } else {
            $date =
                now(
                    $this->timezone()
                )
                    ->subDay();
        }

        $from =
            $date
                ->copy()
                ->startOfDay();

        $to =
            $date
                ->copy()
                ->endOfDay();

        return [
            $date->format('Y-m-d'),
            $from,
            $to,
        ];
    }

    private function timezone(): string
    {
        return config(
            'app.timezone',
            'Asia/Kolkata'
        );
    }
}
