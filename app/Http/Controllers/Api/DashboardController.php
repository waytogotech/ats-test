<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Interview\AtsInterview;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\Job\JobBasicDetail;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        try {
            $user = $request->user();

            if (! $user) {
                return response()->json(
                    data_res(401, 'Unauthenticated.', null),
                    401
                );
            }

            $organizationId = (int) ($user->organization_id ?? 1);
            $isSuperAdmin = (int) $user->id === 1 || $user->hasRole('super-admin');

            $visibleUserIds = method_exists($user, 'visibleUserIds')
                ? collect($user->visibleUserIds())
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all()
                : [(int) $user->id];

            /*
            |--------------------------------------------------------------------------
            | Dashboard User Scope
            |--------------------------------------------------------------------------
            |
            | Super Admin: overall organization data.
            | Other users: only logged-in user's own Workassist scoped data.
            |--------------------------------------------------------------------------
            */

            $dashboardUserIds = $isSuperAdmin
                ? $visibleUserIds
                : [(int) $user->id];

            /*
            |--------------------------------------------------------------------------
            | Visible ATS Jobs
            |--------------------------------------------------------------------------
            */
            $visibleJobsQuery = JobBasicDetail::query();

            if ($isSuperAdmin) {
                $visibleJobsQuery->whereIn('recruiter_id', $dashboardUserIds);
            } else {
                $visibleJobsQuery->where(function ($query) use ($user) {
                    $query
                        ->where('recruiter_id', $user->id)
                        ->orWhereHas('visibilityUsers', function ($visibilityQuery) use ($user) {
                            $visibilityQuery->where('users.id', $user->id);
                        });
                });
            }

            $visibleAtsJobIds = (clone $visibleJobsQuery)
                ->pluck('id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            /*
            |--------------------------------------------------------------------------
            | Workassist Context
            |--------------------------------------------------------------------------
            */
            $externalRecruiterIds = AtsUserRecruiterMapping::query()
                ->whereIn('ats_user_id', $dashboardUserIds)
                ->where('external_platform', 'workassist')
                ->where('is_active', true)
                ->whereNotNull('external_recruiter_id')
                ->pluck('external_recruiter_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $atsMappedExternalJobIds = AtsJobMapping::query()
                ->whereIn('ats_job_id', ! empty($visibleAtsJobIds) ? $visibleAtsJobIds : [-1])
                ->whereIn('external_platform', ['workassist', 'workasssit'])
                ->where('sync_status', 'published')
                ->whereNotNull('external_job_id')
                ->pluck('external_job_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $mappedAtsJobIds = AtsJobMapping::query()
                ->whereIn('ats_job_id', ! empty($visibleAtsJobIds) ? $visibleAtsJobIds : [-1])
                ->whereIn('external_platform', ['workassist', 'workasssit'])
                ->where('sync_status', 'published')
                ->pluck('ats_job_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $workassist = $this->getWorkassistDashboardData(
                $user,
                $externalRecruiterIds,
                $atsMappedExternalJobIds
            );

            /*
            |--------------------------------------------------------------------------
            | Periods For Growth Percentage
            |--------------------------------------------------------------------------
            */
            $currentMonthStart = now()->copy()->startOfMonth();
            $currentMonthEnd = now()->copy()->endOfMonth();
            $previousMonthStart = now()->copy()->subMonthNoOverflow()->startOfMonth();
            $previousMonthEnd = now()->copy()->subMonthNoOverflow()->endOfMonth();

            /*
            |--------------------------------------------------------------------------
            | Jobs Summary
            |--------------------------------------------------------------------------
            */
            $atsJobsTotal = (clone $visibleJobsQuery)->count();

            $atsActiveJobs = (clone $visibleJobsQuery)
                ->whereHas('status', function ($query) {
                    $query->whereRaw('LOWER(name) = ?', ['active']);
                })
                ->count();

            $atsClosedJobs = (clone $visibleJobsQuery)
                ->whereHas('status', function ($query) {
                    $query->whereRaw('LOWER(name) = ?', ['closed']);
                })
                ->count();

            $atsCurrentMonthJobs = $this->countJobsForPeriod(
                clone $visibleJobsQuery,
                $currentMonthStart,
                $currentMonthEnd
            );

            $atsPreviousMonthJobs = $this->countJobsForPeriod(
                clone $visibleJobsQuery,
                $previousMonthStart,
                $previousMonthEnd
            );

            $currentMonthJobs =
                $atsCurrentMonthJobs +
                (int) $workassist['current_month_jobs_total'];

            $previousMonthJobs =
                $atsPreviousMonthJobs +
                (int) $workassist['previous_month_jobs_total'];

            /*
            |--------------------------------------------------------------------------
            | Candidates Summary
            |--------------------------------------------------------------------------
            */
            $atsCandidateQuery = Candidate::query()
                ->where('organization_id', $organizationId)
                ->whereIn('created_by', ! empty($dashboardUserIds) ? $dashboardUserIds : [-1]);

            $atsCandidatesTotal = (clone $atsCandidateQuery)->count();

            $atsCurrentMonthCandidates = (clone $atsCandidateQuery)
                ->whereBetween('created_at', [$currentMonthStart, $currentMonthEnd])
                ->count();

            $atsPreviousMonthCandidates = (clone $atsCandidateQuery)
                ->whereBetween('created_at', [$previousMonthStart, $previousMonthEnd])
                ->count();

            $candidatePipelineQuery = CandidatePipelineMapping::query()
                ->where('status', 'active')
                ->where(function ($query) use ($visibleAtsJobIds, $dashboardUserIds) {
                    $query
                        ->where(function ($atsQuery) use ($visibleAtsJobIds) {
                            $atsQuery
                                ->whereIn('job_source', [
                                    'ats_jobs_only',
                                    'ats_posted_workassist_job',
                                ])
                                ->whereIn(
                                    'job_id',
                                    ! empty($visibleAtsJobIds) ? $visibleAtsJobIds : [-1]
                                );
                        })
                        ->orWhere(function ($workassistQuery) use ($dashboardUserIds) {
                            $workassistQuery
                                ->where('job_source', 'workassist_job')
                                ->whereIn(
                                    'created_by',
                                    ! empty($dashboardUserIds) ? $dashboardUserIds : [-1]
                                );
                        });
                });

            $inPipeline = (int) (clone $candidatePipelineQuery)
                ->selectRaw(
                    "COUNT(DISTINCT CONCAT(candidate_source, ':', COALESCE(candidate_id, external_candidate_id))) AS total"
                )
                ->value('total');

            $currentMonthCandidates =
                $atsCurrentMonthCandidates +
                (int) $workassist['current_month_candidates_total'];

            $previousMonthCandidates =
                $atsPreviousMonthCandidates +
                (int) $workassist['previous_month_candidates_total'];

            /*
            |--------------------------------------------------------------------------
            | Applications Summary
            |--------------------------------------------------------------------------
            */
            $atsOnlyApplicationQuery = CandidatePipelineMapping::query()
                ->where('job_source', 'ats_jobs_only')
                ->whereNotNull('job_id')
                ->whereIn(
                    'job_id',
                    ! empty($visibleAtsJobIds) ? $visibleAtsJobIds : [-1]
                );

            if (! empty($mappedAtsJobIds)) {
                $atsOnlyApplicationQuery->whereNotIn('job_id', $mappedAtsJobIds);
            }

            $atsOnlyApplicationsTotal = (clone $atsOnlyApplicationQuery)->count();

            $atsCurrentMonthApplications = (clone $atsOnlyApplicationQuery)
                ->whereBetween('created_at', [$currentMonthStart, $currentMonthEnd])
                ->count();

            $atsPreviousMonthApplications = (clone $atsOnlyApplicationQuery)
                ->whereBetween('created_at', [$previousMonthStart, $previousMonthEnd])
                ->count();

            $currentMonthApplications =
                $atsCurrentMonthApplications +
                (int) $workassist['current_month_applications_total'];

            $previousMonthApplications =
                $atsPreviousMonthApplications +
                (int) $workassist['previous_month_applications_total'];

            /*
            |--------------------------------------------------------------------------
            | Interviews Summary
            |--------------------------------------------------------------------------
            |
            | Interview model has no organization_id. Existing interview records are
            | scoped through their ATS pipeline, which belongs to the organization.
            |--------------------------------------------------------------------------
            */
            $interviewBaseQuery = AtsInterview::query()
                ->whereHas('pipeline', function ($query) use ($organizationId) {
                    $query->where('organization_id', $organizationId);
                });

            if (! $isSuperAdmin) {
                $interviewBaseQuery->where(
                    'created_by',
                    $user->id
                );
            }

            $scheduledThisMonth = (clone $interviewBaseQuery)
                ->whereIn('status', ['scheduled', 'rescheduled'])
                ->whereBetween('interview_date', [
                    $currentMonthStart->toDateString(),
                    $currentMonthEnd->toDateString(),
                ])
                ->count();

            $scheduledPreviousMonth = (clone $interviewBaseQuery)
                ->whereIn('status', ['scheduled', 'rescheduled'])
                ->whereBetween('interview_date', [
                    $previousMonthStart->toDateString(),
                    $previousMonthEnd->toDateString(),
                ])
                ->count();

            /*
            |--------------------------------------------------------------------------
            | Summary - Only Data Visible On Dashboard Cards
            |--------------------------------------------------------------------------
            */
            $summary = [
                'jobs' => [
                    'total' =>
                        $atsJobsTotal +
                        (int) $workassist['pure_workassist_jobs_total'],

                    'growth_percentage' =>
                        $this->growthPercentage(
                            $currentMonthJobs,
                            $previousMonthJobs
                        ),

                    'active' =>
                        $atsActiveJobs +
                        (int) $workassist['active_jobs_total'],

                    'closed' =>
                        $atsClosedJobs +
                        (int) $workassist['closed_jobs_total'],
                ],

                'candidates' => [
                    'total' =>
                        $atsCandidatesTotal +
                        (int) $workassist['candidates_total'],

                    'growth_percentage' =>
                        $this->growthPercentage(
                            $currentMonthCandidates,
                            $previousMonthCandidates
                        ),

                    'in_pipeline' =>
                        $inPipeline,
                ],

                'applications' => [
                    'total' =>
                        $atsOnlyApplicationsTotal +
                        (int) $workassist['applications_total'],

                    'growth_percentage' =>
                        $this->growthPercentage(
                            $currentMonthApplications,
                            $previousMonthApplications
                        ),
                ],

                'interviews' => [
                    'total' =>
                        $scheduledThisMonth,

                    'growth_percentage' =>
                        $this->growthPercentage(
                            $scheduledThisMonth,
                            $scheduledPreviousMonth
                        ),
                ],
            ];

            /*
            |--------------------------------------------------------------------------
            | Recent Jobs
            |--------------------------------------------------------------------------
            */
            $recentAtsJobs = (clone $visibleJobsQuery)
                ->with([
                    'status:id,name',
                    'companyDetail:id,job_basic_detail_id,company_id',
                    'companyDetail.company:id,company_name',
                ])
                ->select([
                    'id',
                    'recruiter_id',
                    'job_title',
                    'status_id',
                    'job_post_date',
                    'created_at',
                ])
                ->latest('id')
                ->limit(5)
                ->get();

            $recentAtsJobIds = $recentAtsJobs
                ->pluck('id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            $applicationCountsByJob = CandidatePipelineMapping::query()
                ->whereIn(
                    'job_id',
                    ! empty($recentAtsJobIds) ? $recentAtsJobIds : [-1]
                )
                ->selectRaw('job_id, COUNT(*) AS application_count')
                ->groupBy('job_id')
                ->pluck('application_count', 'job_id');

            $recentJobs = $recentAtsJobs
                ->toBase()
                ->map(function ($job) use ($applicationCountsByJob) {
                    $date = $job->job_post_date ?? $job->created_at;

                    return [
                        'id' => (int) $job->id,
                        'job_title' => $job->job_title,
                        'company' => $job->companyDetail?->company?->company_name,
                        'applications' => (int) ($applicationCountsByJob[$job->id] ?? 0),
                        'status' => $job->status?->name,
                        'posted_on' => $date
                            ? Carbon::parse($date)->format('M d, Y')
                            : null,
                        '_sort_date' => $date
                            ? Carbon::parse($date)->timestamp
                            : 0,
                    ];
                })
                ->merge(
                    collect($workassist['recent_jobs'])
                        ->map(function ($job) {
                            $date = $job['job_post_date']
                                ?? $job['created_at']
                                ?? $job['posted_on']
                                ?? null;

                            return [
                                'id' => (int) (
                                    $job['id']
                                    ?? $job['external_job_id']
                                    ?? 0
                                ),

                                'job_title' =>
                                    $job['job_title']
                                    ?? $job['title']
                                    ?? null,

                                'company' =>
                                    $job['company_name']
                                    ?? data_get($job, 'company.name')
                                    ?? data_get($job, 'recruiter.company_name'),

                                'applications' => (int) (
                                    $job['application_count']
                                    ?? $job['applications_count']
                                    ?? $job['total_applications']
                                    ?? 0
                                ),

                                'status' =>
                                    data_get($job, 'status.name')
                                    ?? $job['status_name']
                                    ?? $job['status']
                                    ?? null,

                                'posted_on' => $date
                                    ? Carbon::parse($date)->format('M d, Y')
                                    : null,

                                '_sort_date' => $date
                                    ? Carbon::parse($date)->timestamp
                                    : 0,
                            ];
                        })
                )
                ->sortByDesc('_sort_date')
                ->take(5)
                ->map(function ($job) {
                    unset($job['_sort_date']);
                    return $job;
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Upcoming Interviews
            |--------------------------------------------------------------------------
            */
            $upcomingInterviewRows = (clone $interviewBaseQuery)
                ->with([
                    'candidate:id,full_name',
                    'job:id,job_title',
                ])
                ->select([
                    'id',
                    'candidate_id',
                    'candidate_source',
                    'external_candidate_id',
                    'job_id',
                    'job_source',
                    'external_job_id',
                    'pipeline_id',
                    'interview_date',
                    'start_time',
                    'interview_type',
                    'status',
                ])
                ->whereIn('status', ['scheduled', 'rescheduled'])
                ->where(function ($query) {
                    $query
                        ->whereDate('interview_date', '>', now()->toDateString())
                        ->orWhere(function ($todayQuery) {
                            $todayQuery
                                ->whereDate('interview_date', now()->toDateString())
                                ->whereTime('start_time', '>=', now()->format('H:i:s'));
                        });
                })
                ->orderBy('interview_date')
                ->orderBy('start_time')
                ->limit(5)
                ->get();

            $workassistInterviewCandidateIds = $upcomingInterviewRows
                ->where('candidate_source', 'workassist_candidate')
                ->pluck('external_candidate_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $workassistInterviewJobIds = $upcomingInterviewRows
                ->where('job_source', 'workassist_job')
                ->pluck('external_job_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $workassistInterviewCandidates =
                $this->getWorkassistCandidatesByIds(
                    $workassistInterviewCandidateIds
                );

            $workassistInterviewJobs =
                $this->getWorkassistJobsByIds(
                    $workassistInterviewJobIds
                );

            $upcomingInterviews = $upcomingInterviewRows
                ->toBase()
                ->map(function ($interview) use (
                    $workassistInterviewCandidates,
                    $workassistInterviewJobs
                ) {
                    $candidateName = $interview->candidate?->full_name;
                    $jobTitle = $interview->job?->job_title;

                    if (
                        $interview->candidate_source === 'workassist_candidate'
                        && $interview->external_candidate_id
                    ) {
                        $candidateName =
                            $workassistInterviewCandidates[
                                (int) $interview->external_candidate_id
                            ]
                            ?? null;
                    }

                    if (
                        $interview->job_source === 'workassist_job'
                        && $interview->external_job_id
                    ) {
                        $jobTitle =
                            $workassistInterviewJobs[
                                (int) $interview->external_job_id
                            ]
                            ?? null;
                    }

                    return [
                        'id' => (int) $interview->id,
                        'candidate_name' => $candidateName,
                        'job_title' => $jobTitle,
                        'interview_date' => $interview->interview_date
                            ? Carbon::parse($interview->interview_date)->format('M d, Y')
                            : null,
                        'interview_time' => $this->formatTime($interview->start_time),
                        'interview_type' => $this->formatLabel($interview->interview_type),
                    ];
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Recent Applications
            |--------------------------------------------------------------------------
            */
            $recentAtsApplications = (clone $atsOnlyApplicationQuery)
                ->with([
                    'candidate:id,full_name',
                    'job:id,job_title',
                    'pipelineStage:id,name',
                ])
                ->select([
                    'id',
                    'candidate_id',
                    'job_id',
                    'pipeline_stage_id',
                    'created_at',
                ])
                ->latest('id')
                ->limit(5)
                ->get()
                ->toBase()
                ->map(function ($mapping) {
                    return [
                        'id' => (int) $mapping->id,
                        'candidate_name' => $mapping->candidate?->full_name,
                        'job_title' => $mapping->job?->job_title,
                        'applied_on' => $mapping->created_at
                            ? Carbon::parse($mapping->created_at)->format('M d, Y')
                            : null,
                        'status' => $mapping->pipelineStage?->name,
                        '_sort_date' => $mapping->created_at
                            ? Carbon::parse($mapping->created_at)->timestamp
                            : 0,
                    ];
                });

            $recentApplications = $recentAtsApplications
                ->merge(
                    collect($workassist['recent_applications'])
                        ->map(function ($application) {
                            $appliedAt =
                                $application['applied_at']
                                ?? $application['applied_on']
                                ?? $application['created_at']
                                ?? null;

                            $candidateName =
                                data_get($application, 'candidate.name')
                                ?? data_get($application, 'candidate.full_name')
                                ?? $application['candidate_name']
                                ?? trim(
                                    ($application['first_name'] ?? '') . ' ' .
                                    ($application['middle_name'] ?? '') . ' ' .
                                    ($application['last_name'] ?? '')
                                );

                            $candidateName = trim((string) $candidateName);
                            $candidateName = $candidateName !== ''
                                ? preg_replace('/\s+/u', ' ', $candidateName)
                                : null;

                            $jobTitle =
                                data_get($application, 'job.job_title')
                                ?? data_get($application, 'job.title')
                                ?? $application['job_title']
                                ?? null;

                            $status =
                                data_get($application, 'stage.name')
                                ?? data_get($application, 'pipeline_stage.name')
                                ?? $application['stage_name']
                                ?? $application['application_status_name']
                                ?? data_get($application, 'application_status.name')
                                ?? null;

                            return [
                                'id' => (int) (
                                    $application['application_id']
                                    ?? $application['id']
                                    ?? 0
                                ),
                                'candidate_name' => $candidateName,
                                'job_title' => $jobTitle,
                                'applied_on' => $appliedAt
                                    ? Carbon::parse($appliedAt)->format('M d, Y')
                                    : null,
                                'status' => $status,
                                '_sort_date' => $appliedAt
                                    ? Carbon::parse($appliedAt)->timestamp
                                    : 0,
                            ];
                        })
                )
                ->sortByDesc('_sort_date')
                ->take(5)
                ->map(function ($application) {
                    unset($application['_sort_date']);
                    return $application;
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Recent Approvals
            |--------------------------------------------------------------------------
            */
            $recentJobApprovals =
                $this->recentJobApprovals(
                    $user,
                    $isSuperAdmin
                );

            $recentCvApprovals =
                $this->recentCvApprovals(
                    $user,
                    $organizationId,
                    $isSuperAdmin
                );

            $recentApprovals = $recentJobApprovals
                ->merge($recentCvApprovals)
                ->sortByDesc('_sort_date')
                ->take(5)
                ->map(function ($approval) {
                    unset($approval['_sort_date']);
                    return $approval;
                })
                ->values();

            return response()->json(
                data_res(
                    200,
                    'Dashboard data fetched successfully.',
                    [
                        'summary' => $summary,
                        'recent_jobs' => $recentJobs,
                        'upcoming_interviews' => $upcomingInterviews,
                        'recent_applications' => $recentApplications,
                        'recent_approvals' => $recentApprovals,
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {
            Log::error(
                'Dashboard fetch error: ' . $e->getMessage(),
                [
                    'line' => $e->getLine(),
                    'file' => $e->getFile(),
                    'user_id' => $request->user()?->id,
                ]
            );

            return response()->json(
                data_res(
                    500,
                    'Oops! Something went wrong. Please try again later.',
                    null
                ),
                500
            );
        }
    }

    private function getWorkassistDashboardData(
        $user,
        array $externalRecruiterIds,
        array $atsMappedExternalJobIds
    ): array {
        $default = [
            'pure_workassist_jobs_total' => 0,
            'active_jobs_total' => 0,
            'closed_jobs_total' => 0,
            'current_month_jobs_total' => 0,
            'previous_month_jobs_total' => 0,

            'candidates_total' => 0,
            'current_month_candidates_total' => 0,
            'previous_month_candidates_total' => 0,

            'applications_total' => 0,
            'current_month_applications_total' => 0,
            'previous_month_applications_total' => 0,

            'recent_jobs' => [],
            'recent_applications' => [],
        ];

        if (empty($externalRecruiterIds)) {
            return $default;
        }

        $currentMonthStart = now()->copy()->startOfMonth()->toDateString();
        $currentMonthEnd = now()->copy()->endOfMonth()->toDateString();
        $previousMonthStart = now()->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $previousMonthEnd = now()->copy()->subMonthNoOverflow()->endOfMonth()->toDateString();

        $cacheKey = 'ats:dashboard:workassist:v2:' . md5(json_encode([
            'user_id' => (int) $user->id,
            'external_recruiter_ids' => $externalRecruiterIds,
            'mapped_external_job_ids' => $atsMappedExternalJobIds,
            'current_month' => [$currentMonthStart, $currentMonthEnd],
            'previous_month' => [$previousMonthStart, $previousMonthEnd],
        ]));

        return Cache::remember(
            $cacheKey,
            now()->addSeconds(60),
            function () use (
                $user,
                $externalRecruiterIds,
                $atsMappedExternalJobIds,
                $default,
                $currentMonthStart,
                $currentMonthEnd,
                $previousMonthStart,
                $previousMonthEnd
            ) {
                $result = $default;

                $baseJobPayload = [
                    'external_recruiter_ids' => $externalRecruiterIds,
                    'exclude_external_job_ids' => ! empty($atsMappedExternalJobIds)
                        ? $atsMappedExternalJobIds
                        : null,
                    'per_page' => 1,
                    'page' => 1,
                ];

                $candidateBasePayload = [
                    'external_recruiter_ids' => $externalRecruiterIds,
                    'per_page' => 1,
                    'page' => 1,
                ];

                $recruiterMapping = null;

                try {
                    $recruiterMapping =
                        $user->workassistRecruiterMapping()->first();
                } catch (\Throwable $e) {
                    Log::warning(
                        'Dashboard Workassist applications fetch failed: ' .
                        $e->getMessage()
                    );
                }

                $baseUrl = rtrim(
                    env('WORKASSIST_API_URL'),
                    '/'
                );

                $defaultAuthKey =
                    env('WORKASSIST_ATS_AUTH_KEY');

                $responses = Http::pool(
                    function (\Illuminate\Http\Client\Pool $pool) use (
                        $baseUrl,
                        $defaultAuthKey,
                        $baseJobPayload,
                        $candidateBasePayload,
                        $currentMonthStart,
                        $currentMonthEnd,
                        $previousMonthStart,
                        $previousMonthEnd,
                        $recruiterMapping
                    ) {
                        $requests = [
                            $pool->as('jobs')
                                ->connectTimeout(5)
                                ->timeout(20)
                                ->withHeaders([
                                    'authkey' => $defaultAuthKey,
                                    'Accept' => 'application/json',
                                ])
                                ->post(
                                    $baseUrl . '/api/v1/ats/recruiter/jobs',
                                    array_merge(
                                        $baseJobPayload,
                                        [
                                            'sort_by' => 'new_to_old',
                                            'per_page' => 5,
                                        ]
                                    )
                                ),

                            $pool->as('active_jobs')
                                ->connectTimeout(5)
                                ->timeout(20)
                                ->withHeaders([
                                    'authkey' => $defaultAuthKey,
                                    'Accept' => 'application/json',
                                ])
                                ->post(
                                    $baseUrl . '/api/v1/ats/recruiter/jobs',
                                    array_merge($baseJobPayload, [
                                        'status_name' => 'Active',
                                    ])
                                ),

                            $pool->as('closed_jobs')
                                ->connectTimeout(5)
                                ->timeout(20)
                                ->withHeaders([
                                    'authkey' => $defaultAuthKey,
                                    'Accept' => 'application/json',
                                ])
                                ->post(
                                    $baseUrl . '/api/v1/ats/recruiter/jobs',
                                    array_merge($baseJobPayload, [
                                        'status_name' => 'Closed',
                                    ])
                                ),

                            $pool->as('current_jobs')
                                ->connectTimeout(5)
                                ->timeout(20)
                                ->withHeaders([
                                    'authkey' => $defaultAuthKey,
                                    'Accept' => 'application/json',
                                ])
                                ->post(
                                    $baseUrl . '/api/v1/ats/recruiter/jobs',
                                    array_merge($baseJobPayload, [
                                        'from_date' => $currentMonthStart,
                                        'to_date' => $currentMonthEnd,
                                    ])
                                ),

                            $pool->as('previous_jobs')
                                ->connectTimeout(5)
                                ->timeout(20)
                                ->withHeaders([
                                    'authkey' => $defaultAuthKey,
                                    'Accept' => 'application/json',
                                ])
                                ->post(
                                    $baseUrl . '/api/v1/ats/recruiter/jobs',
                                    array_merge($baseJobPayload, [
                                        'from_date' => $previousMonthStart,
                                        'to_date' => $previousMonthEnd,
                                    ])
                                ),

                            $pool->as('candidates')
                                ->connectTimeout(5)
                                ->timeout(20)
                                ->withHeaders([
                                    'authkey' => $defaultAuthKey,
                                    'Accept' => 'application/json',
                                ])
                                ->post(
                                    $baseUrl . '/api/v1/ats/job-seekers',
                                    $candidateBasePayload
                                ),

                            $pool->as('current_candidates')
                                ->connectTimeout(5)
                                ->timeout(20)
                                ->withHeaders([
                                    'authkey' => $defaultAuthKey,
                                    'Accept' => 'application/json',
                                ])
                                ->post(
                                    $baseUrl . '/api/v1/ats/job-seekers',
                                    array_merge($candidateBasePayload, [
                                        'from_date' => $currentMonthStart,
                                        'to_date' => $currentMonthEnd,
                                    ])
                                ),

                            $pool->as('previous_candidates')
                                ->connectTimeout(5)
                                ->timeout(20)
                                ->withHeaders([
                                    'authkey' => $defaultAuthKey,
                                    'Accept' => 'application/json',
                                ])
                                ->post(
                                    $baseUrl . '/api/v1/ats/job-seekers',
                                    array_merge($candidateBasePayload, [
                                        'from_date' => $previousMonthStart,
                                        'to_date' => $previousMonthEnd,
                                    ])
                                ),
                        ];

                        if (
                            $recruiterMapping
                            && $recruiterMapping->external_auth_key
                        ) {
                            $applicationBasePayload = [
                                'external_recruiter_ids' => $baseJobPayload['external_recruiter_ids'],
                                'per_page' => 1,
                                'page' => 1,
                            ];

                            $requests[] =
                                $pool->as('applications')
                                    ->connectTimeout(5)
                                    ->timeout(20)
                                    ->withHeaders([
                                        'authkey' => $recruiterMapping->external_auth_key,
                                        'Accept' => 'application/json',
                                    ])
                                    ->post(
                                        $baseUrl . '/api/v1/ats/job-applications',
                                        array_merge($applicationBasePayload, [
                                            'sort_by' => 'new_to_old',
                                            'per_page' => 5,
                                        ])
                                    );

                            $requests[] =
                                $pool->as('current_applications')
                                    ->connectTimeout(5)
                                    ->timeout(20)
                                    ->withHeaders([
                                        'authkey' => $recruiterMapping->external_auth_key,
                                        'Accept' => 'application/json',
                                    ])
                                    ->post(
                                        $baseUrl . '/api/v1/ats/job-applications',
                                        array_merge($applicationBasePayload, [
                                            'from_date' => $currentMonthStart,
                                            'to_date' => $currentMonthEnd,
                                        ])
                                    );

                            $requests[] =
                                $pool->as('previous_applications')
                                    ->connectTimeout(5)
                                    ->timeout(20)
                                    ->withHeaders([
                                        'authkey' => $recruiterMapping->external_auth_key,
                                        'Accept' => 'application/json',
                                    ])
                                    ->post(
                                        $baseUrl . '/api/v1/ats/job-applications',
                                        array_merge($applicationBasePayload, [
                                            'from_date' => $previousMonthStart,
                                            'to_date' => $previousMonthEnd,
                                        ])
                                    );
                        }

                        return $requests;
                    }
                );

                $responseJson = function ($response, string $path): ?array {
                    if (! $response) {
                        return null;
                    }

                    if ($response instanceof \Throwable) {
                        Log::warning(
                            'Dashboard Workassist API exception: ' .
                            $response->getMessage(),
                            [
                                'path' => $path,
                            ]
                        );

                        return null;
                    }

                    if (! $response->successful()) {
                        Log::warning(
                            'Dashboard Workassist API request failed.',
                            [
                                'path' => $path,
                                'status' => $response->status(),
                            ]
                        );

                        return null;
                    }

                    return $response->json();
                };

                /* Jobs total + recent 5. */
                $jobsJson = $responseJson(
                    $responses['jobs'] ?? null,
                    '/api/v1/ats/recruiter/jobs'
                );

                if ($jobsJson) {
                    $result['pure_workassist_jobs_total'] =
                        $this->extractWorkassistJobsTotal($jobsJson);

                    $result['recent_jobs'] =
                        data_get($jobsJson, 'data.jobs.data', []);
                }

                $activeJobsJson = $responseJson(
                    $responses['active_jobs'] ?? null,
                    '/api/v1/ats/recruiter/jobs'
                );

                if ($activeJobsJson) {
                    $result['active_jobs_total'] =
                        $this->extractWorkassistJobsTotal($activeJobsJson);
                }

                $closedJobsJson = $responseJson(
                    $responses['closed_jobs'] ?? null,
                    '/api/v1/ats/recruiter/jobs'
                );

                if ($closedJobsJson) {
                    $result['closed_jobs_total'] =
                        $this->extractWorkassistJobsTotal($closedJobsJson);
                }

                $currentJobsJson = $responseJson(
                    $responses['current_jobs'] ?? null,
                    '/api/v1/ats/recruiter/jobs'
                );

                if ($currentJobsJson) {
                    $result['current_month_jobs_total'] =
                        $this->extractWorkassistJobsTotal($currentJobsJson);
                }

                $previousJobsJson = $responseJson(
                    $responses['previous_jobs'] ?? null,
                    '/api/v1/ats/recruiter/jobs'
                );

                if ($previousJobsJson) {
                    $result['previous_month_jobs_total'] =
                        $this->extractWorkassistJobsTotal($previousJobsJson);
                }

                /* Candidate totals only. No candidate listing required. */
                $candidatesJson = $responseJson(
                    $responses['candidates'] ?? null,
                    '/api/v1/ats/job-seekers'
                );

                if ($candidatesJson) {
                    $result['candidates_total'] =
                        $this->extractWorkassistCandidatesTotal($candidatesJson);
                }

                $currentCandidatesJson = $responseJson(
                    $responses['current_candidates'] ?? null,
                    '/api/v1/ats/job-seekers'
                );

                if ($currentCandidatesJson) {
                    $result['current_month_candidates_total'] =
                        $this->extractWorkassistCandidatesTotal($currentCandidatesJson);
                }

                $previousCandidatesJson = $responseJson(
                    $responses['previous_candidates'] ?? null,
                    '/api/v1/ats/job-seekers'
                );

                if ($previousCandidatesJson) {
                    $result['previous_month_candidates_total'] =
                        $this->extractWorkassistCandidatesTotal($previousCandidatesJson);
                }

                /* Applications total + latest 5 + growth periods. */
                try {
                    if (
                        $recruiterMapping
                        && $recruiterMapping->external_auth_key
                    ) {
                        $applicationsJson = $responseJson(
                            $responses['applications'] ?? null,
                            '/api/v1/ats/job-applications'
                        );

                        if ($applicationsJson) {
                            $result['applications_total'] =
                                $this->extractWorkassistApplicationsTotal(
                                    $applicationsJson
                                );

                            $result['recent_applications'] =
                                data_get(
                                    $applicationsJson,
                                    'data.applications.data',
                                    []
                                );
                        }

                        $currentApplicationsJson = $responseJson(
                            $responses['current_applications'] ?? null,
                            '/api/v1/ats/job-applications'
                        );

                        if ($currentApplicationsJson) {
                            $result['current_month_applications_total'] =
                                $this->extractWorkassistApplicationsTotal(
                                    $currentApplicationsJson
                                );
                        }

                        $previousApplicationsJson = $responseJson(
                            $responses['previous_applications'] ?? null,
                            '/api/v1/ats/job-applications'
                        );

                        if ($previousApplicationsJson) {
                            $result['previous_month_applications_total'] =
                                $this->extractWorkassistApplicationsTotal(
                                    $previousApplicationsJson
                                );
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning(
                        'Dashboard Workassist applications fetch failed: ' .
                        $e->getMessage()
                    );
                }

                return $result;
            }
        );
    }

    private function postWorkassist(
        string $path,
        array $payload,
        ?string $authKey = null
    ): ?array {
        try {
            $response = Http::connectTimeout(5)
                ->timeout(20)
                ->withHeaders([
                    'authkey' =>
                        $authKey
                        ?? env('WORKASSIST_ATS_AUTH_KEY'),
                    'Accept' => 'application/json',
                ])
                ->post(
                    rtrim(
                        env(
                            'WORKASSIST_API_URL'
                        ),
                        '/'
                    ) . $path,
                    $payload
                );

            if (! $response->successful()) {
                Log::warning(
                    'Dashboard Workassist API request failed.',
                    [
                        'path' => $path,
                        'status' => $response->status(),
                    ]
                );

                return null;
            }

            return $response->json();

        } catch (\Throwable $e) {
            Log::warning(
                'Dashboard Workassist API exception: ' .
                $e->getMessage(),
                [
                    'path' => $path,
                ]
            );

            return null;
        }
    }

    private function extractWorkassistJobsTotal(array $json): int
    {
        return (int) (
            data_get($json, 'data.jobs.total')
            ?? data_get($json, 'data.total')
            ?? 0
        );
    }

    private function extractWorkassistCandidatesTotal(array $json): int
    {
        return (int) (
            data_get($json, 'data.job_seekers.total')
            ?? data_get($json, 'data.candidates.total')
            ?? data_get($json, 'data.total')
            ?? 0
        );
    }

    private function extractWorkassistApplicationsTotal(array $json): int
    {
        return (int) (
            data_get($json, 'data.summary.total_applications')
            ?? data_get($json, 'data.counts.total_applications')
            ?? data_get($json, 'data.applications.total')
            ?? 0
        );
    }

    private function getWorkassistCandidatesByIds(array $candidateIds): array
    {
        if (empty($candidateIds)) {
            return [];
        }

        $json = $this->postWorkassist(
            '/api/v1/ats/job-seekers-details',
            [
                'job_seeker_ids' => $candidateIds,
            ]
        );

        if (! $json) {
            return [];
        }

        $data = data_get($json, 'data', []);

        if (isset($data['job_seekers'])) {
            $data = data_get(
                $data,
                'job_seekers.data',
                $data['job_seekers']
            );
        }

        if (isset($data['data']) && is_array($data['data'])) {
            $data = $data['data'];
        }

        return collect($data)
            ->filter(fn ($candidate) => is_array($candidate))
            ->mapWithKeys(function ($candidate) {
                $id = (int) (
                    $candidate['id']
                    ?? $candidate['job_seeker_id']
                    ?? 0
                );

                $name = trim(
                    ($candidate['first_name'] ?? '') . ' ' .
                    ($candidate['middle_name'] ?? '') . ' ' .
                    ($candidate['last_name'] ?? '')
                );

                if ($name === '') {
                    $name =
                        $candidate['full_name']
                        ?? $candidate['name']
                        ?? null;
                }

                $name = $name
                    ? preg_replace('/\s+/u', ' ', trim($name))
                    : null;

                return $id > 0
                    ? [$id => $name]
                    : [];
            })
            ->all();
    }

    private function getWorkassistJobsByIds(array $jobIds): array
    {
        if (empty($jobIds)) {
            return [];
        }

        $json = $this->postWorkassist(
            '/api/v1/ats/job-status-details',
            [
                'external_job_ids' => $jobIds,
            ]
        );

        if (! $json) {
            return [];
        }

        return collect(
            data_get($json, 'data.jobs', [])
        )
            ->filter(fn ($job) => is_array($job))
            ->mapWithKeys(function ($job) {
                $id = (int) (
                    $job['external_job_id']
                    ?? $job['id']
                    ?? 0
                );

                $title =
                    $job['job_title']
                    ?? $job['title']
                    ?? null;

                return $id > 0
                    ? [$id => $title]
                    : [];
            })
            ->all();
    }

    private function recentJobApprovals($user, bool $isSuperAdmin)
    {
        $hasJobApprovalModulePermission =
            $user->can('approvals.job_approval');

        $query = JobBasicDetail::query()
            ->whereIn(
                'status_id',
                [24, 25, 26, 28, 29, 30, 31, 32]
            )
            ->where(
                'recruiter_id',
                '!=',
                $user->id
            );

        if (! $isSuperAdmin) {
            $query->where(
                function ($accessQuery) use (
                    $user,
                    $hasJobApprovalModulePermission
                ) {
                    if ($hasJobApprovalModulePermission) {
                        $accessQuery->where(
                            function ($noCompanyQuery) {
                                $noCompanyQuery
                                    ->whereDoesntHave('companyDetail')
                                    ->orWhereHas(
                                        'companyDetail',
                                        function ($companyQuery) {
                                            $companyQuery
                                                ->whereNull('company_id');
                                        }
                                    );
                            }
                        );
                    }

                    $accessQuery->orWhere(
                        function ($companyJobQuery) use ($user) {
                            $companyJobQuery
                                ->where(
                                    'recruiter_id',
                                    '!=',
                                    $user->id
                                )
                                ->whereHas(
                                    'companyDetail',
                                    function ($companyQuery) {
                                        $companyQuery
                                            ->whereNotNull('company_id');
                                    }
                                )
                                ->whereHas(
                                    'internalRecruiterResponsibilities',
                                    function ($responsibilityQuery) use ($user) {
                                        $responsibilityQuery
                                            ->where('user_id', $user->id)
                                            ->where('job_approval', true);
                                    }
                                )
                                ->where(
                                    function ($visibilityQuery) use ($user) {
                                        $visibilityQuery
                                            ->whereHas(
                                                'companyDetail',
                                                function ($companyQuery) {
                                                    $companyQuery
                                                        ->where(
                                                            'visibility_type',
                                                            'all'
                                                        );
                                                }
                                            )
                                            ->orWhere(
                                                function ($selectedQuery) use ($user) {
                                                    $selectedQuery
                                                        ->whereHas(
                                                            'companyDetail',
                                                            function ($companyQuery) {
                                                                $companyQuery
                                                                    ->where(
                                                                        'visibility_type',
                                                                        'selected'
                                                                    );
                                                            }
                                                        )
                                                        ->whereHas(
                                                            'visibilityUsers',
                                                            function ($userQuery) use ($user) {
                                                                $userQuery
                                                                    ->where(
                                                                        'users.id',
                                                                        $user->id
                                                                    );
                                                            }
                                                        );
                                                }
                                            );
                                    }
                                );
                        }
                    );
                }
            );
        }

        return $query
            ->with([
                'status:id,name',
                'atsRecruiter:id,first_name,last_name',
            ])
            ->select([
                'id',
                'recruiter_id',
                'job_title',
                'status_id',
                'job_post_date',
                'created_at',
            ])
            ->latest('id')
            ->limit(5)
            ->get()
            ->toBase()
            ->map(function ($job) {
                $requestedAt =
                    $job->job_post_date
                    ?? $job->created_at;

                return [
                    'id' => (int) $job->id,
                    'type' => 'Job',
                    'title' => $job->job_title,
                    'requested_by' => $job->atsRecruiter
                        ? trim(
                            ($job->atsRecruiter->first_name ?? '') . ' ' .
                            ($job->atsRecruiter->last_name ?? '')
                        )
                        : null,
                    'requested_on' => $requestedAt
                        ? Carbon::parse($requestedAt)->format('M d, Y')
                        : null,
                    'status' => $job->status?->name,
                    '_sort_date' => $requestedAt
                        ? Carbon::parse($requestedAt)->timestamp
                        : 0,
                ];
            });
    }

    private function recentCvApprovals(
        $user,
        int $organizationId,
        bool $isSuperAdmin
    ) {
        $query = AtsCandidateCvApproval::query()
            ->where('organization_id', $organizationId);

        if (! $isSuperAdmin) {
            $allowedJobIds = AtsJobInternalRecruiterResponsibility::query()
                ->where('user_id', $user->id)
                ->where('cv_approval', true)
                ->whereNotNull('job_basic_detail_id')
                ->pluck('job_basic_detail_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $query->whereIn(
                'job_id',
                ! empty($allowedJobIds) ? $allowedJobIds : [-1]
            );
        }

        $rows = $query
            ->with([
                'candidate:id,full_name',
                'requester:id,first_name,last_name',
            ])
            ->select([
                'id',
                'candidate_source',
                'candidate_id',
                'external_candidate_id',
                'status',
                'requested_by',
                'requested_at',
            ])
            ->orderByDesc('requested_at')
            ->limit(5)
            ->get();

        $externalCandidateIds = $rows
            ->where('candidate_source', 'workassist_candidate')
            ->pluck('external_candidate_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $workassistCandidates =
            $this->getWorkassistCandidatesByIds(
                $externalCandidateIds
            );

        return $rows
            ->toBase()
            ->map(function ($approval) use ($workassistCandidates) {
                $title = $approval->candidate?->full_name;

                if (
                    $approval->candidate_source === 'workassist_candidate'
                    && $approval->external_candidate_id
                ) {
                    $title =
                        $workassistCandidates[
                            (int) $approval->external_candidate_id
                        ]
                        ?? null;
                }

                return [
                    'id' => (int) $approval->id,
                    'type' => 'CV',
                    'title' => $title,
                    'requested_by' => $approval->requester
                        ? trim(
                            ($approval->requester->first_name ?? '') . ' ' .
                            ($approval->requester->last_name ?? '')
                        )
                        : null,
                    'requested_on' => $approval->requested_at
                        ? Carbon::parse($approval->requested_at)->format('M d, Y')
                        : null,
                    'status' => $approval->status,
                    '_sort_date' => $approval->requested_at
                        ? Carbon::parse($approval->requested_at)->timestamp
                        : 0,
                ];
            });
    }

    private function countJobsForPeriod(
        $query,
        Carbon $from,
        Carbon $to
    ): int {
        return (int) $query
            ->whereRaw(
                'COALESCE(job_post_date, created_at) BETWEEN ? AND ?',
                [
                    $from->format('Y-m-d H:i:s'),
                    $to->format('Y-m-d H:i:s'),
                ]
            )
            ->count();
    }

    private function growthPercentage(
        int $current,
        int $previous
    ): float|int {
        if ($previous <= 0) {
            return $current > 0 ? 100 : 0;
        }

        $percentage =
            (($current - $previous) / $previous) * 100;

        $rounded = round($percentage, 2);

        return fmod($rounded, 1.0) === 0.0
            ? (int) $rounded
            : $rounded;
    }

    private function formatTime($time): ?string
    {
        if (empty($time)) {
            return null;
        }

        try {
            return Carbon::parse($time)->format('h:i A');
        } catch (\Throwable $e) {
            return (string) $time;
        }
    }

    private function formatLabel(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return ucwords(
            str_replace('_', ' ', $value)
        );
    }
public function dashboardOverview(Request $request)
{
    try {
        $user = $request->user();

        if (!$user) {
            return response()->json(
                data_res(401, 'Unauthenticated.', null),
                401
            );
        }

        $organizationId = (int) ($user->organization_id ?? 1);

        $isSuperAdmin = (int) $user->id === 1
            || $user->hasRole('super-admin');

        $validator = \Illuminate\Support\Facades\Validator::make(
            $request->all(),
            [
                'source' => 'nullable|in:all,ats,workassist,corphive',
                'from_date' => 'nullable|date_format:Y-m-d|required_with:to_date',
                'to_date' => 'nullable|date_format:Y-m-d|required_with:from_date|after_or_equal:from_date',
                'user_id' => 'nullable|integer|min:1',
                'department_id' => 'nullable|integer|min:1',
                'company_id' => 'nullable|integer|min:1',
                'job_id' => 'nullable|integer|min:1',
                'location_id' => 'nullable|integer|min:1',
                'task_status' => 'nullable|in:all,interested,call_later,not_interested,scheduled,called,follow_up',
                'tasks_page' => 'nullable|integer|min:1',
                'tasks_per_page' => 'nullable|integer|min:1|max:100',
                'interview_day' => 'nullable|in:all,today,tomorrow',
                'interviews_page' => 'nullable|integer|min:1',
                'assigned_jobs_status' => 'nullable|in:all,active,under_review,expired',
                'assigned_jobs_page' => 'nullable|integer|min:1',
                'assigned_jobs_per_page' => 'nullable|integer|min:1|max:100',
                'recruiters_page' => 'nullable|integer|min:1',
                'recruiters_per_page' => 'nullable|integer|min:1|max:100',
                'approvals_page' => 'nullable|integer|min:1',
                'approvals_per_page' => 'nullable|integer|min:1|max:100',
                'activity_limit' => 'nullable|integer|min:1|max:100',
                'interviews_per_page' => 'nullable|integer|min:1|max:100',
            ]
        );

        if ($validator->fails()) {
            return response()->json(
                data_res(
                    422,
                    'Invalid dashboard filters.',
                    $validator->errors()
                ),
                422
            );
        }

        if (
            !$isSuperAdmin
            && (
                $request->filled('user_id')
                || $request->filled('department_id')
            )
        ) {
            return response()->json(
                data_res(403, 'Unauthorized dashboard filters.', null),
                403
            );
        }

        $source = $request->input('source') ?? 'all';
        if (!$isSuperAdmin && $source === 'corphive') {
            return response()->json(data_res(403, 'Unauthorized dashboard source.', null), 403);
        }

        $today = Carbon::now('Asia/Kolkata');

        $fromDate = $request->filled('from_date')
            ? Carbon::parse($request->from_date, 'Asia/Kolkata')
                ->startOfDay()
            : null;

        $toDate = $request->filled('to_date')
            ? Carbon::parse($request->to_date, 'Asia/Kolkata')
                ->endOfDay()
            : null;

        $db = \Illuminate\Support\Facades\DB::class;

        /*
        |--------------------------------------------------------------------------
        | Organization And User Scope
        |--------------------------------------------------------------------------
        */

        $organizationUsers = $db::table('users')
            ->where('organization_id', $organizationId)
            ->select('id');

      // START: DASHBOARD USER SELECTION

$isSuperAdmin = $user->hasRole('super-admin');

$selectedUserId = $isSuperAdmin
    ? ($request->filled('user_id')
        ? (int) $request->user_id
        : null)
    : (int) $user->id;

$dashboardUsers = clone $organizationUsers;

if ($selectedUserId !== null) {
    $dashboardUsers->where('id', $selectedUserId);
}

// END: DASHBOARD USER SELECTION

        if ($isSuperAdmin && $request->filled('department_id')) {
            $dashboardUsers->whereIn(
                'id',
                $db::table('department_user')
                    ->where(
                        'department_id',
                        (int) $request->department_id
                    )
                    ->select('user_id')
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Reusable Date Filter
        |--------------------------------------------------------------------------
        */

        // START: DASHBOARD DATE FILTER

$applyDateFilter = function ($query, string $column)
    use ($fromDate, $toDate) {

    if ($fromDate) {
        $query->where(
            $column,
            '>=',
            $fromDate->copy()->startOfDay()->utc()
        );
    }

    if ($toDate) {
        $query->where(
            $column,
            '<',
            $toDate->copy()->startOfDay()->addDay()->utc()
        );
    }

    return $query;
};

// END: DASHBOARD DATE FILTER
        /*
        |--------------------------------------------------------------------------
        | Visible ATS Jobs
        |--------------------------------------------------------------------------
        */

        $jobsQuery = JobBasicDetail::query()
            ->whereIn(
                'recruiter_id',
                clone $organizationUsers
            );

        if ($isSuperAdmin) {
            $jobsQuery->whereIn(
                'recruiter_id',
                clone $dashboardUsers
            );
        } else {
            $jobsQuery->where(function ($query) use ($user) {
                $query
                    ->where('recruiter_id', $user->id)
                    ->orWhereHas('companyDetail', fn ($q) => $q->where('visibility_type', 'all'))
                    ->orWhereHas(
                        'visibilityUsers',
                        function ($visibilityQuery) use ($user) {
                            $visibilityQuery->where(
                                'users.id',
                                $user->id
                            );
                        }
                    )
                    ->orWhereHas(
                        'internalRecruiterResponsibilities',
                        function ($responsibilityQuery) use ($user) {
                            $responsibilityQuery
                                ->where('user_id', $user->id)
                                ->where(function ($permissionQuery) {
                                    $permissionQuery
                                        ->where('sourcing', true)
                                        ->orWhere('job_approval', true)
                                        ->orWhere('cv_approval', true);
                                });
                        }
                    );
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Job Filters
        |--------------------------------------------------------------------------
        */

        if ($source === 'workassist') {
            $jobsQuery->whereHas('workassistMapping', fn ($q) => $q->whereNotNull('external_job_id'));
        } elseif ($source === 'corphive') {
            $jobsQuery->whereRaw('1 = 0');
        }
        $masterBaseJobs = clone $jobsQuery;

        if ($request->filled('company_id')) {
            $jobsQuery->whereHas(
                'companyDetail',
                function ($query) use ($request) {
                    $query->where(
                        'company_id',
                        (int) $request->company_id
                    );
                }
            );
        }

        if ($request->filled('job_id')) {
            $jobsQuery->where(
                'ats_job_basic_details.id',
                (int) $request->job_id
            );
        }

        if ($request->filled('location_id')) {
            $jobsQuery->whereExists(
                function ($query) use ($request) {
                    $query
                        ->selectRaw('1')
                        ->from('ats_job_locations')
                        ->whereColumn(
                            'ats_job_locations.job_basic_detail_id',
                            'ats_job_basic_details.id'
                        )
                        ->where(
                            'ats_job_locations.job_location_id',
                            (int) $request->location_id
                        );
                }
            );
        }

        $visibleJobIds = (clone $jobsQuery)
            ->select('ats_job_basic_details.id');

        /*
        |--------------------------------------------------------------------------
        | Jobs Summary
        |--------------------------------------------------------------------------
        */

        $jobSummaryQuery = (clone $jobsQuery)
    ->whereIn(
        'ats_job_basic_details.recruiter_id',
        clone $dashboardUsers
    );

        $applyDateFilter(
            $jobSummaryQuery,
            'ats_job_basic_details.created_at'
        );

        $jobSummary = $jobSummaryQuery
            ->selectRaw("
                COUNT(*) AS total_jobs,
                COALESCE(
                    SUM(CASE WHEN status_id = 26 THEN 1 ELSE 0 END),
                    0
                ) AS active_jobs,
                COALESCE(SUM(CASE WHEN status_id = 24 THEN 1 ELSE 0 END), 0) AS draft_jobs,
                COALESCE(SUM(CASE WHEN status_id = 25 THEN 1 ELSE 0 END), 0) AS under_review_jobs,
                COALESCE(SUM(CASE WHEN status_id = 28 THEN 1 ELSE 0 END), 0) AS rejected_jobs,
                COALESCE(SUM(CASE WHEN status_id = 29 THEN 1 ELSE 0 END), 0) AS inactive_jobs,
                COALESCE(SUM(CASE WHEN status_id = 30 THEN 1 ELSE 0 END), 0) AS expired_jobs,
                COALESCE(SUM(CASE WHEN status_id = 31 THEN 1 ELSE 0 END), 0) AS approved_jobs,
                COALESCE(SUM(CASE WHEN status_id = 32 THEN 1 ELSE 0 END), 0) AS repost_jobs
            ")
            ->first();

        $totalJobs = (int) ($jobSummary->total_jobs ?? 0);

        $activeJobs = (int) ($jobSummary->active_jobs ?? 0);

        /*
        |--------------------------------------------------------------------------
        | ATS Job Sources
        |--------------------------------------------------------------------------
        */

        $atsJobSources = [
            'ats_jobs_only',
            'ats_posted_workassist_job',
        ];

        /*
        |--------------------------------------------------------------------------
        | Applications Query
        |--------------------------------------------------------------------------
        */

      // START: DASHBOARD APPLICATIONS QUERY

$activityJobsQuery = JobBasicDetail::query()
    ->whereIn('recruiter_id', clone $organizationUsers);

if ($source === 'workassist') {
    $activityJobsQuery->whereHas(
        'workassistMapping',
        fn ($q) => $q->whereNotNull('external_job_id')
    );
} elseif ($source === 'corphive') {
    $activityJobsQuery->whereRaw('1 = 0');
}

if ($request->filled('company_id')) {
    $activityJobsQuery->whereHas(
        'companyDetail',
        fn ($q) => $q->where(
            'company_id',
            (int) $request->company_id
        )
    );
}

if ($request->filled('job_id')) {
    $activityJobsQuery->where(
        'ats_job_basic_details.id',
        (int) $request->job_id
    );
}

if ($request->filled('location_id')) {
    $activityJobsQuery->whereExists(function ($query) use ($request) {
        $query->selectRaw('1')
            ->from('ats_job_locations')
            ->whereColumn(
                'ats_job_locations.job_basic_detail_id',
                'ats_job_basic_details.id'
            )
            ->where(
                'ats_job_locations.job_location_id',
                (int) $request->location_id
            );
    });
}

$activityJobIds = (clone $activityJobsQuery)
    ->select('ats_job_basic_details.id');

$applicationsQuery = CandidatePipelineMapping::query()
    ->where('status', 'active')
    ->whereIn('job_source', $atsJobSources)
    ->whereIn('created_by', clone $dashboardUsers)
    ->whereIn('job_id', clone $activityJobIds);

// END: DASHBOARD APPLICATIONS QUERY

        $applicationCountQuery = clone $applicationsQuery;

        $applyDateFilter(
            $applicationCountQuery,
            'created_at'
        );

        $totalApplications = (int) $applicationCountQuery
            ->count();

        /*
        |--------------------------------------------------------------------------
        | Candidates Summary
        |--------------------------------------------------------------------------
        */

        $candidatesQuery = Candidate::query()
            ->where('organization_id', $organizationId)
            ->whereIn(
                'created_by',
                clone $dashboardUsers
            );

        if (
            $request->filled('company_id')
            || $request->filled('job_id')
            || $request->filled('location_id')
        ) {
            $candidatesQuery->whereIn(
                'id',
                (clone $applicationsQuery)
                    ->where('candidate_source', 'ats_candidate')
                    ->whereNotNull('candidate_id')
                    ->select('candidate_id')
            );
        }

        if ($source === 'corphive') { $candidatesQuery->whereRaw('1 = 0'); }
        $applyDateFilter(
            $candidatesQuery,
            'created_at'
        );

        $totalCandidates = (int) $candidatesQuery->count();

        /*
        |--------------------------------------------------------------------------
        | Interviews This Week
        |--------------------------------------------------------------------------
        */

        $weekStart = $today->copy()->startOfWeek();
        $weekEnd = $today->copy()->endOfWeek();

        $interviewsQuery = AtsInterview::query()
            ->whereIn('created_by', clone $dashboardUsers)
            ->whereIn('job_source', $atsJobSources)
           ->whereIn('job_id', clone $activityJobIds)
            ->whereBetween(
                'interview_date',
                [
                    $weekStart->toDateString(),
                    $weekEnd->toDateString(),
                ]
            );
if ($fromDate) {
    $interviewsQuery->where(
        'interview_date',
        '>=',
        $fromDate->toDateString()
    );
}

if ($toDate) {
    $interviewsQuery->where(
        'interview_date',
        '<',
        $toDate->copy()->addDay()->toDateString()
    );
}

        $interviewsThisWeek = (int) $interviewsQuery->count();

        /*
        |--------------------------------------------------------------------------
        | Pending Job Approvals
        |--------------------------------------------------------------------------
        */

        $pendingJobsQuery = (clone $jobsQuery)
            ->where('status_id', 25)
            ->whereIn(
                'recruiter_id',
                clone $dashboardUsers
            );

        $applyDateFilter(
            $pendingJobsQuery,
            'created_at'
        );

        $pendingJobApprovals = (int) $pendingJobsQuery
            ->count();

        /*
        |--------------------------------------------------------------------------
        | Pending CV Approvals
        |--------------------------------------------------------------------------
        */
$pendingCvQuery = AtsCandidateCvApproval::query()
    ->where('organization_id', $organizationId)
    ->where('status', 'Pending')
    ->whereIn('job_source', $atsJobSources)
    ->whereIn('requested_by', clone $dashboardUsers)
    ->whereIn('job_id', clone $activityJobIds);

        $applyDateFilter(
            $pendingCvQuery,
            'requested_at'
        );

        $pendingCvApprovals = (int) $pendingCvQuery->count();

        // Review queues are separate from the logged-in user's own requests.
        $reviewJobs = (clone $jobsQuery)->where('status_id', 25);
        $reviewCvs = AtsCandidateCvApproval::query()
            ->where('organization_id', $organizationId)
            ->where('status', 'Pending')->whereIn('job_source', $atsJobSources)
            ->whereIn('job_id', clone $visibleJobIds);
        if (!$isSuperAdmin) {
            $reviewJobs->where('recruiter_id', '!=', $user->id)
                ->whereHas('internalRecruiterResponsibilities', fn ($q) => $q->where('user_id', $user->id)->where('job_approval', true));
            $cvReviewJobs = (clone $jobsQuery)->where('recruiter_id', '!=', $user->id)
                ->whereHas('internalRecruiterResponsibilities', fn ($q) => $q->where('user_id', $user->id)->where('cv_approval', true));
            $reviewCvs->where('requested_by', '!=', $user->id)
                ->whereIn('job_id', $cvReviewJobs->select('ats_job_basic_details.id'));
        } else {
            $reviewCvs->whereIn('requested_by', clone $dashboardUsers);
        }
        $applyDateFilter($reviewJobs, 'ats_job_basic_details.created_at');
        $applyDateFilter($reviewCvs, 'requested_at');
        $reviewCounts = ['pending_job_approvals' => (int) $reviewJobs->count(), 'pending_cv_approvals' => (int) $reviewCvs->count()];
        $pendingApprovals =
            $pendingJobApprovals + $pendingCvApprovals;

        /*
        |--------------------------------------------------------------------------
        | Section 1 - Summary Cards
        |--------------------------------------------------------------------------
        */

        if ($isSuperAdmin) {
            $summaryCards = [
                'total_jobs' => $totalJobs,
                'total_jobs_growth_percentage' => null,

                'active_jobs' => $activeJobs,
                'active_jobs_growth_percentage' => null,

                'total_candidates' => $totalCandidates,
                'total_candidates_growth_percentage' => null,

                'total_applications' => $totalApplications,
                'applications_growth_percentage' => null,

                'interviews_this_week' => $interviewsThisWeek,
                'interviews_growth_percentage' => null,

                'pending_approvals' => $pendingApprovals,
                'pending_approvals_growth_percentage' => null,

                'pending_job_approvals' => $pendingJobApprovals,
                'pending_cv_approvals' => $pendingCvApprovals,
            ];
        } else {

            /*
            |--------------------------------------------------------------------------
            | Follow-ups Due Today
            |--------------------------------------------------------------------------
            */

            $followUpsQuery = $db::table(
                'ats_work_manage_task_candidates as candidate'
            )
                ->join(
                    'ats_work_manage_tasks as task',
                    'task.id',
                    '=',
                    'candidate.work_manage_task_id'
                )
                ->where(
                    'task.organization_id',
                    $organizationId
                )
                ->where('task.user_id', $user->id)
                ->whereIn('task.job_source', $atsJobSources)
                ->whereIn('task.job_id', clone $visibleJobIds)
                ->where('candidate.calling_status', 'Call Later')
                ->whereBetween(
                    'candidate.reminder_at',
                    [
                        $today->copy()->startOfDay()
                            ->toDateTimeString(),

                        $today->copy()->endOfDay()
                            ->toDateTimeString(),
                    ]
                );

            $applyDateFilter(
                $followUpsQuery,
                'candidate.reminder_at'
            );

            $followUpsDueToday = (int) $followUpsQuery->count();

            $summaryCards = [
                'assigned_active_jobs' => $activeJobs,
                'my_candidates' => $totalCandidates,
                'applications_submitted' => $totalApplications,
                'interviews_this_week' => $interviewsThisWeek,
                'follow_ups_due_today' => $followUpsDueToday,
                'my_pending_approvals' => $pendingApprovals,
                'my_pending_job_approvals' => $pendingJobApprovals,
                'my_pending_cv_approvals' => $pendingCvApprovals,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Complete Dashboard Response
        |--------------------------------------------------------------------------
        */

        /*
        |--------------------------------------------------------------------------
        | Section 2 - Needs Attention
        |--------------------------------------------------------------------------
        */

        $attentionTasks = $db::table('ats_work_manage_task_candidates as candidate')
            ->join('ats_work_manage_tasks as task', 'task.id', '=', 'candidate.work_manage_task_id')
            ->where('task.organization_id', $organizationId)
            ->whereIn('task.user_id', clone $dashboardUsers)
            ->whereIn('task.job_source', $atsJobSources)
            ->whereIn('task.job_id', clone $visibleJobIds)
            ->where('candidate.calling_status', 'Call Later');

        $overdueQuery = (clone $attentionTasks)
            ->where('candidate.reminder_at', '<', $today->copy()->startOfDay()->toDateTimeString());
        $applyDateFilter($overdueQuery, 'candidate.reminder_at');
        $overdueFollowUps = (int) $overdueQuery->count();

        $awaitingFeedbackQuery = AtsInterview::query()
            ->whereIn('created_by', clone $dashboardUsers)
            ->whereIn('job_source', $atsJobSources)
            ->whereIn('job_id', clone $visibleJobIds)
            ->where('status', 'completed')
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from((new \App\Models\Interview\AtsInterviewInterviewer)->getTable() . ' as interviewer')
                    ->whereColumn('interviewer.interview_id', 'ats_interviews.id')
                    ->where('interviewer.feedback_access', true)
                    ->whereNotIn('interviewer.status', ['declined', 'cancelled'])
                    ->whereNotExists(function ($feedback) {
                        $feedback->selectRaw('1')
                            ->from((new \App\Models\Interview\AtsInterviewFeedback)->getTable() . ' as feedback')
                            ->whereColumn('feedback.interview_id', 'interviewer.interview_id')
                            ->whereColumn('feedback.interview_interviewer_id', 'interviewer.id');
                    });
            });
        if ($fromDate && $toDate) {
            $awaitingFeedbackQuery->whereBetween('interview_date', [
                $fromDate->toDateString(), $toDate->toDateString(),
            ]);
        }
        $interviewsAwaitingFeedback = (int) $awaitingFeedbackQuery->count();

        if ($isSuperAdmin) {
            $needsAttention = [
                'pending_job_approvals' => $pendingJobApprovals,
                'pending_cv_approvals' => $pendingCvApprovals,
                'interviews_awaiting_feedback' => $interviewsAwaitingFeedback,
                'overdue_follow_ups' => $overdueFollowUps,
            ];
        } else {
            $returnedCvQuery = AtsCandidateCvApproval::query()
                ->where('organization_id', $organizationId)
                ->where('status', 'Rejected')
                ->whereIn('job_source', $atsJobSources)
                ->whereIn('requested_by', clone $dashboardUsers)
                ->whereIn('job_id', clone $visibleJobIds);
            $applyDateFilter($returnedCvQuery, 'requested_at');

            $needsAttention = [
                'overdue_follow_ups' => $overdueFollowUps,
                'callbacks_due_today' => $followUpsDueToday,
                'interviews_awaiting_feedback' => $interviewsAwaitingFeedback,
                'cvs_returned_for_changes' => (int) $returnedCvQuery->count(),
            ];
        }

        // Filter masters: retain parent choices when a child is selected.
        $companyJobs = clone $masterBaseJobs;
        $locationJobs = clone $masterBaseJobs;
        if ($request->filled('company_id')) {
            $locationJobs->whereHas('companyDetail', function ($q) use ($request) {
                $q->where('company_id', (int) $request->company_id);
            });
        }
        $jobOptionsQuery = clone $locationJobs;
        if ($request->filled('location_id')) {
            $jobOptionsQuery->whereHas('jobLocation', function ($q) use ($request) {
                $q->where('ats_job_locations.job_location_id', (int) $request->location_id);
            });
        }
        $options = static function ($items) {
            return collect($items)->filter(fn ($item) => $item && $item['id'] !== null && filled($item['name']))
                ->unique('id')->sortBy('name')->values()->all();
        };
        $companyRows = $companyJobs->select('ats_job_basic_details.id')
            ->with('companyDetail.company:id,company_name')->get();
        $locationRows = $locationJobs->select('ats_job_basic_details.id')
            ->with(['jobLocation:id,state_id,city_name', 'jobLocation.state:id,state_name'])->get();
        $jobRows = $jobOptionsQuery->select('ats_job_basic_details.id', 'job_title')
            ->with(['companyDetail', 'workassistMapping:id,ats_job_id,external_job_id'])->get();
        $masterData = [
            'sources' => array_merge([['id' => 'all', 'name' => 'All Sources'], ['id' => 'ats', 'name' => 'ATS'], ['id' => 'workassist', 'name' => 'ATS Posted Workassist']], $isSuperAdmin ? [['id' => 'corphive', 'name' => 'CorpHive']] : []),
            'companies' => $options($companyRows->map(function ($job) {
                $company = $job->companyDetail?->company;
                return $company ? ['id' => (int) $company->id, 'name' => $company->company_name] : null;
            })),
            'locations' => $options($locationRows->flatMap(fn ($job) => $job->jobLocation)->map(function ($city) {
                return ['id' => (int) $city->id, 'name' => $city->state?->state_name
                    ? $city->city_name . '-' . $city->state->state_name : $city->city_name];
            })),
            'jobs' => $options($jobRows->map(function ($job) {
                return [
                    'id' => (int) $job->id,
                    'name' => $job->job_title,
                    'job_source' => $job->workassistMapping?->external_job_id ? 'ats_posted_workassist_job' : 'ats_jobs_only',
                    'company_id' => $job->companyDetail?->company_id,
                    'external_job_id' => $job->workassistMapping?->external_job_id,
                ];
            })),
        ];
        if ($isSuperAdmin) {
            $masterUsers = \App\Models\User::query()->whereIn('id', clone $organizationUsers)
                ->select('id', 'first_name', 'last_name', 'avatar')->with('departments:id,name')->get();
            $masterData['departments'] = $options($masterUsers->flatMap(fn ($u) => $u->departments)
                ->map(fn ($d) => ['id' => (int) $d->id, 'name' => $d->name]));
          $masterData['users'] = $options($masterUsers->filter(function ($u) use ($request) {
    return !$request->filled('department_id')
        || $u->departments->contains('id', (int) $request->department_id);
})->map(fn ($u) => [
    'id' => (int) $u->id,
    'name' => trim($u->first_name . ' ' . $u->last_name),
    'profile_image' => app(\App\Services\UserAvatarService::class)->cachedAvatarUrl($u),
]));
        }

        /*
        |--------------------------------------------------------------------------
        | Section 3 - Recruitment Pipeline
        |--------------------------------------------------------------------------
        */

        $pipelineCounts = (clone $applicationCountQuery)
            ->select('pipeline_id', 'pipeline_stage_id')
            ->selectRaw('COUNT(*) AS application_count')
            ->groupBy('pipeline_id', 'pipeline_stage_id')
            ->get();

        $pipelineIds = $pipelineCounts->pluck('pipeline_id')->filter()->unique();

        $assignedPipelineIds = $db::table('ats_job_pipeline_mappings')
            ->where('organization_id', $organizationId)
            ->where('status', 'active')
            ->whereIn('job_source', $atsJobSources)
            ->whereIn('job_id', clone $visibleJobIds)
            ->distinct()->pluck('pipeline_id');

        $pipelineIds = $pipelineIds->merge($assignedPipelineIds)->filter()->unique()->values();

        $pipelines = $db::table('ats_pipelines')
            ->where('organization_id', $organizationId)
            ->whereIn('id', $pipelineIds)
            ->select('id', 'name')->orderBy('id')->get();

        $stageRows = $db::table('ats_pipeline_stages')
            ->whereIn('pipeline_id', $pipelines->pluck('id'))
            ->select('id', 'pipeline_id', 'name', 'slug', 'sort_order', 'status')
            ->orderBy('sort_order')->orderBy('id')->get()->groupBy('pipeline_id');

        $countsByPipeline = $pipelineCounts->groupBy('pipeline_id');
        $representedApplications = 0;
        $pipelineData = [];

        foreach ($pipelines as $pipeline) {
            $counts = $countsByPipeline->get($pipeline->id, collect());
            $pipelineTotal = (int) $counts->sum('application_count');
            $stageCounts = $counts->keyBy('pipeline_stage_id');
            $stages = [];
            $representedStages = 0;

            foreach ($stageRows->get($pipeline->id, collect()) as $stage) {
                $count = (int) ($stageCounts->get($stage->id)->application_count ?? 0);
                if ($stage->status !== 'active' && $count === 0) {
                    continue;
                }
                $representedStages += $count;
                $stages[] = [
                    'id' => (int) $stage->id,
                    'name' => $stage->name,
                    'slug' => $stage->slug,
                    'sort_order' => (int) $stage->sort_order,
                    'status' => $stage->status,
                    'count' => $count,
                    'percentage' => $pipelineTotal > 0 ? round($count * 100 / $pipelineTotal, 2) : 0,
                ];
            }

            $representedApplications += $pipelineTotal;
            $pipelineData[] = [
                'pipeline_id' => (int) $pipeline->id,
                'pipeline_name' => $pipeline->name,
                'total_applications' => $pipelineTotal,
                'unassigned_stage_applications' => $pipelineTotal - $representedStages,
                'stages' => $stages,
            ];
        }

        $recruitmentPipeline = [
            'total_applications' => $totalApplications,
            'unassigned_pipeline_applications' => (int) $pipelineCounts->sum('application_count') - $representedApplications,
            'pipelines' => $pipelineData,
        ];

        /*
        |--------------------------------------------------------------------------
        | Section 4 - Applications Trend
        |--------------------------------------------------------------------------
        */
        $trendFrom = $fromDate ? $fromDate->copy() : $today->copy()->startOfMonth();
        $trendTo = $toDate ? $toDate->copy() : $today->copy()->endOfDay();

     $dailyCounts = function ($query, string $column) use ($trendFrom, $trendTo) {

    if ($column === 'interview_date') {
        $start = $trendFrom->toDateString();
        $end = $trendTo->copy()->addDay()->toDateString();
        $dateExpression = "DATE($column)";
    } else {
        $start = $trendFrom->copy()->startOfDay()->utc();
        $end = $trendTo->copy()->startOfDay()->addDay()->utc();
        $dateExpression = "DATE(DATE_ADD($column, INTERVAL 330 MINUTE))";
    }

    return $query
        ->where($column, '>=', $start)
        ->where($column, '<', $end)
        ->selectRaw("$dateExpression AS activity_date, COUNT(*) AS activity_count")
        ->groupByRaw($dateExpression)
        ->pluck('activity_count', 'activity_date');
};

        $dailyApplications = $dailyCounts(clone $applicationCountQuery, 'created_at');
        $dailyCandidates = $dailyCounts(clone $candidatesQuery, 'created_at');
        $dailyInterviews = $dailyCounts(
            AtsInterview::query()
                ->whereIn('created_by', clone $dashboardUsers)
                ->whereIn('job_source', $atsJobSources)
               ->whereIn('job_id', clone $activityJobIds),
            'interview_date'
        );
    $dailyCvSubmissions = $dailyCounts(
    AtsCandidateCvApproval::query()
        ->where('organization_id', $organizationId)
        ->whereIn('job_source', $atsJobSources)
        ->whereIn('requested_by', clone $dashboardUsers)
        ->whereIn('job_id', clone $activityJobIds),
    'requested_at'
);

        $trendTotals = [
            'applications' => 0,
            'candidates_added' => 0,
            'interviews' => 0,
            'cv_submissions' => 0,
        ];
        $trendDaily = [];
        for ($day = $trendFrom->copy()->startOfDay(); $day->lte($trendTo); $day->addDay()) {
            $date = $day->toDateString();
            $counts = [
                'applications' => (int) $dailyApplications->get($date, 0),
                'candidates_added' => (int) $dailyCandidates->get($date, 0),
                'interviews' => (int) $dailyInterviews->get($date, 0),
                'cv_submissions' => (int) $dailyCvSubmissions->get($date, 0),
            ];
            foreach ($counts as $key => $count) {
                $trendTotals[$key] += $count;
            }
            $trendDaily[] = array_merge(['date' => $date], $counts);
        }
        $applicationsTrend = [
            'from_date' => $trendFrom->toDateString(),
            'to_date' => $trendTo->toDateString(),
            'group_by' => 'day',
            'totals' => $trendTotals,
            'daily' => $trendDaily,
        ];

        $jobOverview = [
            'total_jobs' => $totalJobs,
            'active_jobs' => $activeJobs,
            'under_review_jobs' => (int) ($jobSummary->under_review_jobs ?? 0),
            'draft_jobs' => (int) ($jobSummary->draft_jobs ?? 0),
            'rejected_jobs' => (int) ($jobSummary->rejected_jobs ?? 0),
            'inactive_jobs' => (int) ($jobSummary->inactive_jobs ?? 0),
            'expired_jobs' => (int) ($jobSummary->expired_jobs ?? 0),
            'approved_jobs' => (int) ($jobSummary->approved_jobs ?? 0),
            'repost_jobs' => (int) ($jobSummary->repost_jobs ?? 0),
        ];
        $jobOverview['other_jobs'] = $totalJobs - array_sum(
            array_diff_key($jobOverview, ['total_jobs' => true])
        );

        // Section 6 - Today's Tasks (one row per task candidate).
        $taskStatuses = [
            'interested' => 'Interested', 'call_later' => 'Call Later',
            'not_interested' => 'Not Interested', 'scheduled' => 'Scheduled',
            'called' => 'Called', 'follow_up' => 'Follow Up',
        ];
      // START: DASHBOARD TASK DATE AND USER FILTER

$taskQuery = $db::table('ats_work_manage_task_candidates as c')
    ->join('ats_work_manage_tasks as t', 't.id', '=', 'c.work_manage_task_id')
    ->where('t.organization_id', $organizationId)
    ->whereIn('t.user_id', clone $dashboardUsers)
    ->whereIn('t.job_source', $atsJobSources)
    ->whereIn('t.job_id', clone $activityJobIds);

if ($fromDate || $toDate) {

    $applyDateFilter($taskQuery, 'c.created_at');

} else {

    $taskQuery
        ->where(
            'c.created_at',
            '>=',
            $today->copy()->startOfDay()->utc()
        )
        ->where(
            'c.created_at',
            '<',
            $today->copy()->startOfDay()->addDay()->utc()
        );
}

// END: DASHBOARD TASK DATE AND USER FILTER
        $taskCounts = (clone $taskQuery)->select('c.calling_status')
            ->selectRaw('COUNT(*) AS total')->groupBy('c.calling_status')
            ->pluck('total', 'calling_status');
        $taskTabs = ['all' => (int) $taskCounts->sum()];
        foreach ($taskStatuses as $key => $status) {
            $taskTabs[$key] = (int) $taskCounts->get($status, 0);
        }
        $taskTabs['other'] = $taskTabs['all'] - array_sum(array_diff_key($taskTabs, ['all' => true]));
        // START: DASHBOARD TASK CV APPROVAL COUNTS

$taskCvStatusQuery = (clone $taskQuery)
    ->select('c.id')
    ->selectSub(function ($query) {

        $query->from('ats_candidate_cv_approvals as ca')
            ->select('ca.status')
            ->whereColumn(
                'ca.organization_id',
                't.organization_id'
            )
            ->whereColumn('ca.job_id', 't.job_id')
            ->whereColumn('ca.job_source', 't.job_source')
            ->whereColumn(
                'ca.candidate_source',
                'c.candidate_source'
            )
            ->where(function ($candidateQuery) {

                $candidateQuery->where(function ($atsQuery) {

                    $atsQuery
                        ->where(
                            'c.candidate_source',
                            'ats_candidate'
                        )
                        ->whereColumn(
                            'ca.candidate_id',
                            'c.candidate_id'
                        );

                })->orWhere(function ($waQuery) {

                    $waQuery
                        ->where(
                            'c.candidate_source',
                            'workassist_candidate'
                        )
                        ->whereColumn(
                            'ca.external_candidate_id',
                            'c.external_candidate_id'
                        );
                });
            })
            ->orderByRaw(
                'CASE WHEN ca.id = c.cv_approval_id
                THEN 0 ELSE 1 END'
            )
            ->orderByDesc('ca.id')
            ->limit(1);

    }, 'cv_approval_status');

$taskCvCounts = $db::query()
    ->fromSub($taskCvStatusQuery, 'task_cv')
    ->selectRaw("
        COUNT(CASE
            WHEN cv_approval_status = 'Approved'
            THEN 1
        END) AS cv_approved,

        COUNT(CASE
            WHEN cv_approval_status = 'Rejected'
            THEN 1
        END) AS cv_rejected,

        COUNT(CASE
            WHEN cv_approval_status = 'Pending'
            THEN 1
        END) AS cv_pending,

        COUNT(CASE
            WHEN cv_approval_status IS NULL
            THEN 1
        END) AS cv_not_requested
    ")
    ->first();

$taskTabs['cv_approved'] =
    (int) ($taskCvCounts->cv_approved ?? 0);

$taskTabs['cv_rejected'] =
    (int) ($taskCvCounts->cv_rejected ?? 0);

$taskTabs['cv_pending'] =
    (int) ($taskCvCounts->cv_pending ?? 0);

$taskTabs['cv_not_requested'] =
    (int) ($taskCvCounts->cv_not_requested ?? 0);

// END: DASHBOARD TASK CV APPROVAL COUNTS
      // START: DASHBOARD TASK LISTING

$taskTab = ($request->input('task_status') ?? 'all');
$taskList = clone $taskQuery;

if (isset($taskStatuses[$taskTab])) {

    $taskList->where(
        'c.calling_status',
        $taskStatuses[$taskTab]
    );

} elseif ($taskTab === 'other') {

    $taskList->where(function ($query) use ($taskStatuses) {
        $query->whereNotIn(
            'c.calling_status',
            array_values($taskStatuses)
        )->orWhereNull('c.calling_status');
    });
}

$taskPage = $taskList->select(
    'c.id',
    'c.work_manage_task_id',
    'c.candidate_id',
    'c.external_candidate_id',
    'c.candidate_source',
    'c.calling_status',
    'c.reminder_at',
    'c.created_at',
    'c.cv_approval_id',
    't.job_id',
    't.job_source',
    't.external_job_id',
    't.user_id',
    't.task_date'
)
    ->orderByDesc('c.created_at')
    ->orderByDesc('c.id')
    ->paginate(10, ['*'], 'tasks_page');
    // START: DASHBOARD TASK CV APPROVAL STATUS

$taskCvApprovalStatuses = collect();

foreach ($taskPage->items() as $taskRow) {

    $candidateColumn =
        $taskRow->candidate_source === 'workassist_candidate'
            ? 'external_candidate_id'
            : 'candidate_id';

    $candidateId = $taskRow->{$candidateColumn};

    if (! $candidateId) {
        $taskCvApprovalStatuses->put($taskRow->id, null);
        continue;
    }

    $cvApprovalQuery = $db::table('ats_candidate_cv_approvals')
        ->where('organization_id', $organizationId)
        ->where('job_id', $taskRow->job_id)
        ->where('job_source', $taskRow->job_source)
        ->where('candidate_source', $taskRow->candidate_source)
        ->where($candidateColumn, $candidateId);

    $cvApprovalStatus = null;

    if ($taskRow->cv_approval_id) {

        $cvApprovalStatus = (clone $cvApprovalQuery)
            ->where('id', $taskRow->cv_approval_id)
            ->value('status');
    }

    if ($cvApprovalStatus === null) {

        $cvApprovalStatus = (clone $cvApprovalQuery)
            ->orderByDesc('id')
            ->value('status');
    }

    $taskCvApprovalStatuses->put(
        $taskRow->id,
        $cvApprovalStatus
    );
}

// END: DASHBOARD TASK CV APPROVAL STATUS

// END: DASHBOARD TASK LISTING

        // Section 7 - Upcoming Interviews (today and tomorrow, future start times).
        $tomorrow = $today->copy()->addDay()->toDateString();
        $upcomingQuery = AtsInterview::query()
            ->whereIn('created_by', clone $dashboardUsers)
            ->whereIn('job_source', $atsJobSources)
           ->whereIn('job_id', clone $activityJobIds)
            ->whereIn('status', ['scheduled', 'rescheduled'])
            ->whereBetween('interview_date', [$today->toDateString(), $tomorrow])
            ->where(function ($q) use ($today) {
                $q->where('interview_date', '>', $today->toDateString())
                    ->orWhere(function ($q) use ($today) {
                        $q->whereDate('interview_date', $today->toDateString())
                            ->whereTime('start_time', '>=', $today->format('H:i:s'));
                    });
            });
        if ($fromDate && $toDate) {
            $upcomingQuery->whereBetween('interview_date', [$fromDate->toDateString(), $toDate->toDateString()]);
        }
        $interviewCounts = (clone $upcomingQuery)->selectRaw('DATE(interview_date) AS day, COUNT(*) AS total')
            ->groupByRaw('DATE(interview_date)')->pluck('total', 'day');
        $interviewList = clone $upcomingQuery;
        $interviewTab = ($request->input('interview_day') ?? 'all');
        if ($interviewTab !== 'all') {
            $interviewList->whereDate('interview_date', $interviewTab === 'today' ? $today->toDateString() : $tomorrow);
        }
        $interviewPage = $interviewList->select('id', 'candidate_id', 'external_candidate_id', 'candidate_source',
            'job_id', 'external_job_id', 'job_source', 'pipeline_id', 'pipeline_stage_id',
            'candidate_pipeline_mapping_id', 'interview_title', 'interview_date', 'start_time', 'end_time',
            'interview_type', 'time_zone', 'status', 'created_by')
            ->with('pipelineStage:id,name')->orderBy('interview_date')->orderBy('start_time')->orderBy('id')
           ->paginate(10, ['*'], 'interviews_page');

        // Fetch details only for the two current pages, without per-row queries.
        $detailRows = collect($taskPage->items())->concat($interviewPage->items());
        $detailJobs = JobBasicDetail::query()->whereIn('id', $detailRows->pluck('job_id')->filter()->unique())
            ->select('id', 'job_title')->with(['companyDetail.company:id,company_name', 'jobLocation:id,state_id,city_name', 'jobLocation.state:id,state_name'])
            ->get()->keyBy('id');
        $localCandidates = Candidate::query()->where('organization_id', $organizationId)
            ->whereIn('id', $detailRows->where('candidate_source', 'ats_candidate')->pluck('candidate_id')->filter()->unique())
            ->get(['id', 'full_name'])->keyBy('id');
        $remoteIds = $detailRows->where('candidate_source', 'workassist_candidate')
            ->pluck('external_candidate_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $remoteNames = $this->getWorkassistCandidatesByIds($remoteIds);
        $details = function ($row) use ($detailJobs, $localCandidates, $remoteNames) {
            $job = $detailJobs->get($row->job_id);
            return [
                'candidate_id' => $row->candidate_id,
                'external_candidate_id' => $row->external_candidate_id,
                'candidate_source' => $row->candidate_source,
                'candidate_name' => $row->candidate_source === 'workassist_candidate'
                    ? ($remoteNames[(int) $row->external_candidate_id] ?? null)
                    : $localCandidates->get($row->candidate_id)?->full_name,
                'job_id' => (int) $row->job_id,
                'external_job_id' => $row->external_job_id,
                'job_source' => $row->job_source,
                'job_title' => $job?->job_title,
                'company_id' => $job?->companyDetail?->company_id,
                'company_name' => $job?->companyDetail?->company?->company_name,
                'job_location' => $job?->jobLocation?->map(fn ($city) => $city->city_name . ($city->state?->state_name ? '-' . $city->state->state_name : ''))->implode(', '),
            ];
        };
        $pagination = static fn ($page) => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'total' => $page->total(), 'last_page' => $page->lastPage(),
        ];
      $todayTasks = [
    'date' => $today->toDateString(),
    'counts' => $taskTabs,
    'selected_status' => $taskTab,

    'data' => collect($taskPage->items())
        ->map(fn ($row) => array_merge($details($row), [

            'id' => (int) $row->id,
            'task_id' => (int) $row->work_manage_task_id,
            'user_id' => (int) $row->user_id,
            'task_date' => $row->task_date,

            'date_time' => $row->created_at,
            'calling_status' => $row->calling_status,
            'reminder_at' => $row->reminder_at,
            'cv_approval_id' => $row->cv_approval_id,

            'cv_approval_status' =>
                $taskCvApprovalStatuses->get($row->id),

        ]))->values(),

    'pagination' => $pagination($taskPage),
];
        $upcomingInterviews = [
            'total_interviews' => (int) $interviewCounts->sum(),
            'today' => (int) $interviewCounts->get($today->toDateString(), 0),
            'tomorrow' => (int) $interviewCounts->get($tomorrow, 0),
            'selected_day' => $interviewTab,
            'data' => collect($interviewPage->items())->map(fn ($row) => array_merge($details($row), [
                'id' => (int) $row->id, 'created_by' => (int) $row->created_by,
                'candidate_pipeline_mapping_id' => $row->candidate_pipeline_mapping_id,
                'pipeline_id' => $row->pipeline_id, 'pipeline_stage_id' => $row->pipeline_stage_id,
                'round' => $row->pipelineStage?->name, 'interview_title' => $row->interview_title,
                'interview_date' => Carbon::parse($row->interview_date)->toDateString(),
                'start_time' => $row->start_time, 'end_time' => $row->end_time,
                'interview_type' => $row->interview_type, 'time_zone' => $row->time_zone, 'status' => $row->status,
            ]))->values(), 'pagination' => $pagination($interviewPage),
        ];

        // Section 8 - Assigned Jobs: same visibility and date scope as job summary.
        $assignedBase = clone $jobsQuery;
        $applyDateFilter($assignedBase, 'ats_job_basic_details.created_at');
        $assignedStatuses = ['active' => 26, 'under_review' => 25, 'expired' => 30];
       // START: ASSIGNED JOBS COUNTS

$assignedStatusCounts = (clone $assignedBase)
    ->select('status_id')
    ->selectRaw('COUNT(*) AS total')
    ->groupBy('status_id')
    ->pluck('total', 'status_id');

$assignedCounts = [
    'all' => (int) $assignedStatusCounts->sum(),
    'active' => (int) $assignedStatusCounts->get(26, 0),
    'under_review' => (int) $assignedStatusCounts->get(25, 0),
    'expired' => (int) $assignedStatusCounts->get(30, 0),
];

// END: ASSIGNED JOBS COUNTS
        $assignedTab = $request->input('assigned_jobs_status') ?? 'all';
        if (isset($assignedStatuses[$assignedTab])) {
            $assignedBase->where('status_id', $assignedStatuses[$assignedTab]);
        }
        $assignedPage = $assignedBase->select('id', 'recruiter_id', 'job_title', 'slug',
            'num_open_position', 'status_id', 'created_at', 'job_post_date')
            ->with(['companyDetail.company', 'workassistMapping:id,ats_job_id,external_job_id',
                'jobLocation:id,state_id,city_name', 'jobLocation.state:id,state_name'])
            ->orderByDesc('id')->paginate(10, ['*'], 'assigned_jobs_page');
        $pageJobIds = collect($assignedPage->items())->pluck('id');
        $jobStageCounts = (clone $applicationCountQuery)->whereIn('job_id', $pageJobIds)
            ->select('job_id', 'pipeline_id', 'pipeline_stage_id')->selectRaw('COUNT(*) AS total')
            ->groupBy('job_id', 'pipeline_id', 'pipeline_stage_id')->get()->groupBy('job_id');
        $assignedJobs = [
            'counts' => $assignedCounts, 'selected_status' => $assignedTab,
            'data' => collect($assignedPage->items())->map(function ($job) use ($jobStageCounts, $stageRows, $pipelines) {
                $counts = $jobStageCounts->get($job->id, collect());
                $company = $job->companyDetail?->company;
                return [
                    'id' => (int) $job->id, 'job_id' => (int) $job->id,
                    'job_title' => $job->job_title, 'slug' => $job->slug,
                    'recruiter_id' => (int) $job->recruiter_id,
                    'job_source' => $job->workassistMapping?->external_job_id ? 'ats_posted_workassist_job' : 'ats_jobs_only',
                    'external_job_id' => $job->workassistMapping?->external_job_id,
                    'company_id' => $job->companyDetail?->company_id,
                    'company_name' => $company?->company_name,
                    'company_logo' => $company?->company_logo,
                    'job_location' => $job->jobLocation->map(fn ($city) => $city->city_name . ($city->state?->state_name ? '-' . $city->state->state_name : ''))->implode(', '),
                    'open_positions' => $job->num_open_position === null ? null : (int) $job->num_open_position,
                    'applications_count' => (int) $counts->sum('total'),
                    'pipeline_progress' => $counts->map(function ($row) use ($stageRows, $pipelines) {
                        return ['pipeline_id' => $row->pipeline_id,
                            'pipeline_name' => $pipelines->firstWhere('id', $row->pipeline_id)?->name,
                            'pipeline_stage_id' => $row->pipeline_stage_id,
                            'stage_name' => $stageRows->get($row->pipeline_id, collect())->firstWhere('id', $row->pipeline_stage_id)?->name,
                            'count' => (int) $row->total];
                    })->values(),
                    'status_id' => (int) $job->status_id,
                    'status_name' => [24 => 'Draft', 25 => 'Under Review', 26 => 'Active', 28 => 'Rejected', 29 => 'Inactive', 30 => 'Expired', 31 => 'Approved', 32 => 'Repost'][$job->status_id] ?? null,
                    'job_post_date' => $job->job_post_date,
                ];
            })->values(), 'pagination' => $pagination($assignedPage),
        ];

        // Section 9 - Recruiter Performance: activity credited to its recorded actor.
       $recruiterPage = \App\Models\User::query()
    ->whereIn('id', clone $dashboardUsers)
    ->select('id', 'first_name', 'last_name', 'avatar')
    ->orderBy('first_name')
    ->orderBy('id')
    ->paginate(10, ['*'], 'recruiters_page');
        $recruiterIds = collect($recruiterPage->items())->pluck('id');
        $byActor = static function ($query, string $column) use ($recruiterIds) {
            return $query->whereIn($column, $recruiterIds)->select($column)
                ->selectRaw('COUNT(*) AS total')->groupBy($column)->pluck('total', $column);
        };
        $performanceJobs = clone $jobsQuery;
        $applyDateFilter($performanceJobs, 'ats_job_basic_details.created_at');
        $recruiterJobs = $byActor(clone $performanceJobs, 'recruiter_id');
        $recruiterActiveJobs = $byActor((clone $performanceJobs)->where('status_id', 26), 'recruiter_id');
        $recruiterCandidates = $byActor(clone $candidatesQuery, 'created_by');
        $recruiterApplications = $byActor(clone $applicationCountQuery, 'created_by');
        $performanceCv = AtsCandidateCvApproval::query()->where('organization_id', $organizationId)
            ->whereIn('job_source', $atsJobSources)->whereIn('job_id', clone $activityJobIds);
        $applyDateFilter($performanceCv, 'requested_at');
        $recruiterCvs = $byActor(clone $performanceCv, 'requested_by');
        $recruiterApprovedCvs = $byActor((clone $performanceCv)->where('status', 'Approved'), 'requested_by');
        $performanceInterviews = AtsInterview::query()->whereIn('job_source', $atsJobSources)
          ->whereIn('job_id', clone $activityJobIds);
        if ($fromDate && $toDate) {
            $performanceInterviews->whereBetween('interview_date', [$fromDate->toDateString(), $toDate->toDateString()]);
        }
        $recruiterInterviews = $byActor(clone $performanceInterviews, 'created_by');
        $recruiterCompletedInterviews = $byActor((clone $performanceInterviews)->where('status', 'completed'), 'created_by');
        $recruiterPerformance = [
            'data' => collect($recruiterPage->items())->map(fn ($recruiter) => [
                'user_id' => (int) $recruiter->id,
                'name' => trim($recruiter->first_name . ' ' . $recruiter->last_name),
                'profile_image' => app(\App\Services\UserAvatarService::class)->cachedAvatarUrl($recruiter),
                'total_jobs' => (int) $recruiterJobs->get($recruiter->id, 0),
                'active_jobs' => (int) $recruiterActiveJobs->get($recruiter->id, 0),
                'candidates_added' => (int) $recruiterCandidates->get($recruiter->id, 0),
                'applications' => (int) $recruiterApplications->get($recruiter->id, 0),
                'cv_submissions' => (int) $recruiterCvs->get($recruiter->id, 0),
                'approved_cvs' => (int) $recruiterApprovedCvs->get($recruiter->id, 0),
                'interviews' => (int) $recruiterInterviews->get($recruiter->id, 0),
                'completed_interviews' => (int) $recruiterCompletedInterviews->get($recruiter->id, 0),
            ])->values(), 'pagination' => $pagination($recruiterPage),
        ];

        // My Approval Requests: only requests belonging to the logged-in user.
        $ownJobRequests = (clone $jobsQuery)->where('recruiter_id', $user->id)
            ->whereIn('status_id', [25, 26, 28, 31]);
        $applyDateFilter($ownJobRequests, 'ats_job_basic_details.created_at');
        $ownCvRequests = AtsCandidateCvApproval::query()->where('organization_id', $organizationId)
            ->where('requested_by', $user->id)->whereIn('job_source', $atsJobSources)
            ->whereIn('job_id', clone $visibleJobIds);
        $applyDateFilter($ownCvRequests, 'requested_at');
        $jobRequests = $ownJobRequests->selectRaw("id, id AS job_id, 'job' AS type, job_title, NULL AS candidate_id, NULL AS external_candidate_id, NULL AS candidate_source, CASE WHEN status_id = 25 THEN 'Pending' WHEN status_id = 28 THEN 'Rejected' ELSE 'Approved' END AS status, created_at AS submitted_at")->toBase();
        $cvRequests = $ownCvRequests->selectRaw("id, job_id, 'cv' AS type, NULL AS job_title, candidate_id, external_candidate_id, candidate_source, status, requested_at AS submitted_at")->toBase();
        $approvalQuery = $db::query()->fromSub($jobRequests->unionAll($cvRequests), 'requests');
        $approvalPage = $approvalQuery->orderByDesc('submitted_at')->orderByDesc('id')->orderBy('type')
            ->paginate((int) ($request->input('approvals_per_page') ?? 10), ['*'], 'approvals_page');
        $approvalRows = collect($approvalPage->items());
        $approvalTitles = JobBasicDetail::query()->whereIn('id', $approvalRows->pluck('job_id')->unique())->pluck('job_title', 'id');
        $approvalNames = Candidate::query()->where('organization_id', $organizationId)
            ->whereIn('id', $approvalRows->where('candidate_source', 'ats_candidate')->pluck('candidate_id')->filter()->unique())->pluck('full_name', 'id');
        $approvalRemoteNames = $this->getWorkassistCandidatesByIds($approvalRows->where('candidate_source', 'workassist_candidate')->pluck('external_candidate_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all());
        $myApprovalRequests = ['data' => $approvalRows->map(function ($row) use ($approvalTitles, $approvalNames, $approvalRemoteNames) {
            return array_merge((array) $row, ['job_title' => $approvalTitles->get($row->job_id),
                'candidate_name' => $row->candidate_source === 'workassist_candidate' ? ($approvalRemoteNames[(int) $row->external_candidate_id] ?? null) : $approvalNames->get($row->candidate_id)]);
        })->values(), 'pagination' => $pagination($approvalPage)];

       // START: RECENT ACTIVITY QUERY

$auditCvIds = AtsCandidateCvApproval::query()
    ->where('organization_id', $organizationId)
    ->whereIn('job_source', $atsJobSources)
    ->whereIn('job_id', clone $activityJobIds)
    ->select('id');

$auditActors = $db::table('users')
    ->whereIn('id', clone $dashboardUsers)
    ->pluck('id')
    ->map(fn ($id) => (int) $id)
    ->all();

$auditActorSet = array_fill_keys($auditActors, true);

$activityLimit = 10;

$activityEvents = [];

$auditQuery = $db::table('ats_audit_logs')
    ->where('organization_id', $organizationId)
    ->where(function ($q) use ($activityJobIds, $auditCvIds) {
        $q->where(function ($j) use ($activityJobIds) {
            $j->whereIn('module', ['jobs', 'job_approvals'])
                ->whereIn('entity_type', ['job', 'job_approval'])
                ->whereIn('entity_id', clone $activityJobIds);
        })->orWhere(function ($c) use ($auditCvIds) {
            $c->where('module', 'cv_approvals')
                ->where('entity_type', 'cv_approval')
                ->whereIn('entity_id', clone $auditCvIds);
        });
    });

// END: RECENT ACTIVITY QUERY
        foreach ($auditQuery->select('id', 'module', 'entity_type', 'entity_id', 'activity_logs')->lazyById(100) as $audit) {
            foreach (json_decode($audit->activity_logs, true) ?: [] as $event) {
                if (!is_array($event) || !isset($auditActorSet[(int) ($event['ats_user_id'] ?? 0)]) || empty($event['datetime'])) { continue; }
                try { $eventDate = Carbon::parse($event['datetime'], 'UTC')
    ->setTimezone('Asia/Kolkata'); } catch (\Throwable $e) { continue; }
                if (($fromDate && $eventDate->lt($fromDate)) || ($toDate && $eventDate->gt($toDate))) { continue; }
                $activityEvents[] = ['event_id' => $event['event_id'] ?? null, 'module' => $audit->module,
                    'entity_type' => $audit->entity_type, 'entity_id' => (int) $audit->entity_id,
                    'action' => $event['action'] ?? null, 'user_id' => (int) $event['ats_user_id'],
                    'actor_name' => $event['actor_name'] ?? null, 'datetime' => $eventDate->toIso8601String(),
                    'date' => $eventDate->toDateString(), 'time' => $eventDate->format('H:i:s')];
            }
            usort($activityEvents, fn ($a, $b) => strcmp($b['datetime'], $a['datetime']));
            $activityEvents = array_slice($activityEvents, 0, $activityLimit);
        }
        $activityUsers = \App\Models\User::query()
    ->where('organization_id', $organizationId)
    ->whereIn(
        'id',
        collect($activityEvents)->pluck('user_id')->unique()->values()
    )
    ->select('id', 'first_name', 'last_name', 'avatar')
    ->get()
    ->keyBy('id');

$activityEvents = array_map(function ($event) use ($activityUsers) {
    $actor = $activityUsers->get($event['user_id']);

    $event['profile_image'] = $actor
        ? app(\App\Services\UserAvatarService::class)->cachedAvatarUrl($actor)
        : null;

    return $event;
}, $activityEvents);

$recentActivity = ['data' => $activityEvents, 'limit' => $activityLimit];

        // Monthly Progress: selected date range or current calendar month; no targets.
        $progressFrom = $fromDate ?? $today->copy()->startOfMonth();
        $progressTo = $toDate ?? $today->copy()->endOfMonth();
        $progressCv = AtsCandidateCvApproval::query()
    ->where('organization_id', $organizationId)
    ->whereIn('job_source', $atsJobSources)
    ->whereIn('job_id', clone $activityJobIds)
    ->whereIn('requested_by', clone $dashboardUsers)
    ->where(
        'requested_at',
        '>=',
        $progressFrom->copy()->startOfDay()->utc()
    )
    ->where(
        'requested_at',
        '<',
        $progressTo->copy()->startOfDay()->addDay()->utc()
    );
        $progressInterviews = AtsInterview::query()->whereIn('job_source', $atsJobSources)
            ->whereIn('job_id', clone $visibleJobIds)->whereIn('created_by', clone $dashboardUsers)
            ->whereBetween('interview_date', [$progressFrom->toDateString(), $progressTo->toDateString()])->whereNotIn('status', ['cancelled']);
        $joiningMappings = $db::table('ats_candidate_pipeline_mappings')
            ->whereIn('job_source', $atsJobSources)->whereIn('job_id', clone $visibleJobIds)->select('id');
        $joiningCount = $db::table('ats_offers')->whereIn('candidate_pipeline_mapping_id', $joiningMappings)
            ->whereIn('created_by', clone $dashboardUsers)->where('result', 'accepted')->whereNotIn('status', ['draft', 'cancelled', 'withdrawn'])
            ->whereBetween('employment_start_date', [$progressFrom->toDateString(), $progressTo->toDateString()])
            ->where('employment_start_date', '<=', $today->toDateString())->distinct()->count('candidate_pipeline_mapping_id');
        $monthlyProgress = ['from_date' => $progressFrom->toDateString(), 'to_date' => $progressTo->toDateString(),
            'cv_submissions' => (int) $progressCv->count(), 'interviews' => (int) $progressInterviews->count(),
            'joining' => (int) $joiningCount, 'joining_basis' => 'accepted_offer_start_date'];

        $corphive = null;
        if ($isSuperAdmin && in_array($source, ['all', 'corphive'], true)) {
            $corphive = ['available' => false, 'summary' => null, 'reason' => null];
            if ($request->anyFilled(['company_id', 'location_id', 'job_id', 'user_id', 'department_id', 'from_date', 'to_date'])) {
                $corphive['reason'] = 'Cross-source filters require verified CorpHive mappings.';
            } else {
                try {
                    $corphive['summary'] = \Illuminate\Support\Facades\Cache::remember(
                        'dashboard:corphive:summary:' . $organizationId . ':' . $user->id, 60,
                        function () use ($user) {
                            $r = Request::create('/', 'GET', ['page' => 1, 'per_page' => 1, 'job_source' => 'all']);
                            $r->setUserResolver(fn () => $user);
                            $jobs = app(\App\Http\Controllers\Api\Corphive\CorphiveJobIntegrationController::class)->index($r)->getData(true);
                            $apps = app(\App\Http\Controllers\Api\Corphive\CorphiveApplicationIntegrationController::class)->index($r)->getData(true);
                            if ((int) data_get($jobs, 'status') !== 200 || (int) data_get($apps, 'status') !== 200 || !is_array(data_get($jobs, 'data.summary')) || !is_array(data_get($apps, 'data.summary'))) {
                                throw new \RuntimeException('CorpHive summary unavailable.');
                            }
                            return ['jobs' => data_get($jobs, 'data.summary'), 'applications' => data_get($apps, 'data.summary')];
                        }
                    );
                    $corphive['available'] = true;
                } catch (\Throwable $e) {
                    $corphive['reason'] = 'CorpHive service unavailable.';
                    Log::warning('Dashboard CorpHive summary unavailable.', ['user_id' => $user->id]);
                }
            }
        }
        $summaryCards['review_queue'] = $reviewCounts;
        if ($corphive !== null) {
            $jobOverview['corphive'] = $corphive;
        }

        $response = [
            'is_super_admin' => $isSuperAdmin,
            'master_data' => $masterData,
            'summary_cards' => $summaryCards,
            'needs_attention' => $needsAttention,
            'recruitment_pipeline' => $recruitmentPipeline,
            'applications_trend' => $applicationsTrend,
            'job_overview' => $jobOverview,
            'today_tasks' => $todayTasks,
            'assigned_jobs' => $assignedJobs,
            'recruiter_performance' => $recruiterPerformance,
            'upcoming_interviews' => $upcomingInterviews,
            'my_approval_requests' => $myApprovalRequests,
            'recent_activity' => $recentActivity,
            'monthly_progress' => $monthlyProgress,
        ];

        return response()->json(
            data_res(
                200,
                'Dashboard data fetched successfully.',
                $response
            ),
            200
        );

    } catch (\Throwable $e) {

        Log::error('Dashboard overview error.', [
            'user_id' => $request->user()?->id,
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        return response()->json(
            data_res(
                500,
                'Unable to fetch dashboard data.',
                null
            ),
            500
        );
    }
}



}