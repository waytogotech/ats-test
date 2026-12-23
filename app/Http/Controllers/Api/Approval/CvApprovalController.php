<?php

namespace App\Http\Controllers\Api\Approval;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Services\AtsNotificationService;
use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\Candidates\Candidate;
use App\Models\Job\JobBasicDetail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\Pipeline\JobPipelineMapping;
use App\Models\User;
use App\Services\Candidates\CandidateOwnershipService;
use App\Services\CandidateApplicationService;
use Carbon\Carbon;

class CvApprovalController extends Controller
{
    private function approvalCardPerson($person): ?array
    {
        if (! $person) {
            return null;
        }
        $name = trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? ''));
        $parts = preg_split('/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY);
        $initials = $parts ? strtoupper(mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '')) : null;
        return [
            'id' => $person->id,
            'name' => $name ?: null,
            'email' => $person->email ?? null,
            'designation' => method_exists($person, 'getRoleNames') ? $person->getRoleNames()->values()->all() : [],
            'profile_image' => $person->avatar_url ?? null,
            'initials' => $initials,
        ];
    }

   

 public function index(Request $request)
{
    try {
        $user = $request->user();
        $organizationId = $user->organization_id ?? 1;
        $isTracking =
    $request->attributes->get('internal_my_approval_tracking') === true;

        /*
        |--------------------------------------------------------------------------
        | Super Admin
        |--------------------------------------------------------------------------
        |
        | User ID 1 / super-admin:
        | Can see ALL CV approvals.
        |
        */

        $isSuperAdmin =
            (int) $user->id === 1
            ||
            (
                method_exists($user, 'hasRole')
                &&
                $user->hasRole('super-admin')
            );

        $validator = Validator::make($request->all(), [
            'search' => ['nullable', 'string', 'max:255'],
          'query_status' => [
    'nullable',
    'in:Open,In Progress,Closed'
],
            'job_search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:Pending,Approved,Rejected'],
            'requested_by' => ['nullable', 'integer'],
            'job_id' => ['nullable', 'integer'],
            'pipeline_id' => ['nullable', 'integer'],
            'internal_recruiter_id' => ['nullable', 'integer'],
            'candidate_source' => ['nullable', 'in:ats_candidate,workassist_candidate'],
            'job_source' => ['nullable', 'in:ats_jobs_only,ats_posted_workassist_job'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'sort_by' => ['nullable', 'in:new_to_old,old_to_new,a_to_z,z_to_a'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

       if ($validator->fails()) {
    return response()->json(
        data_res(
            422,
            // Config::get('api_messages.invalid'),
            $validator->errors()->first(),
            $validator->errors()
        ),
        422
    );
}

        $perPage = (int) $request->get(
            'per_page',
            10
        );

        /*
        |--------------------------------------------------------------------------
        | CV Approval Permission Jobs
        |--------------------------------------------------------------------------
        |
        | Normal User:
        |
        | First check which jobs have:
        |
        | user_id     = logged-in user
        | cv_approval = true
        |
        | Only CV approvals belonging to these jobs are visible.
        |
        | Super Admin:
        |
        | No job permission restriction.
        |
        */

        $allowedJobIds = [];

        if (! $isSuperAdmin) {
            $allowedJobIds =
                AtsJobInternalRecruiterResponsibility::query()
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->where(
                        'cv_approval',
                        true
                    )
                ->whereIn('job_basic_detail_id', JobBasicDetail::query()
                    ->where('recruiter_id', '!=', $user->id)
                    ->select('id'))
                    ->whereNotNull(
                        'job_basic_detail_id'
                    )
                    ->pluck(
                        'job_basic_detail_id'
                    )
                    ->filter()
                    ->map(
                        fn ($jobId) =>
                            (int) $jobId
                    )
                    ->unique()
                    ->values()
                    ->toArray();
// START: Own Job CV Approval Access

$ownJobIds = JobBasicDetail::query()
    ->where('recruiter_id', $user->id)
    ->pluck('id')
    ->map(fn ($jobId) => (int) $jobId)
    ->toArray();

$allowedJobIds = array_values(
    array_unique(
        array_merge($allowedJobIds, $ownJobIds)
    )
);

// END: Own Job CV Approval Access
                    
        }



        /*
        |--------------------------------------------------------------------------
        | Access Query
        |--------------------------------------------------------------------------
        |
        | Super Admin:
        | - No organization restriction
        | - No job permission restriction
        |
        | Normal User:
        | - Same organization
        | - Only CV approval permission jobs
        |
        */

        $accessQuery =
            AtsCandidateCvApproval::query()
                ->whereIn('job_source', ['ats_jobs_only', 'ats_posted_workassist_job']);

        // My Approval Status uses a server-side proxy solely for own-request tracking.
        if (! ($isSuperAdmin && $request->attributes->get('internal_my_approval_tracking') === true)) {
            $accessQuery->where('requested_by', '!=', $user->id);
        }

        if (! $isSuperAdmin) {
            $accessQuery
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->whereIn(
                    'job_id',
                    $allowedJobIds
                );
        }

        /*
        |--------------------------------------------------------------------------
        | Master Data Source
        |--------------------------------------------------------------------------
        */

        $masterApprovalQuery =
            clone $accessQuery;

        $masterJobIds =
            (clone $masterApprovalQuery)
                ->pluck('job_id')
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values();

       

        /*
        |--------------------------------------------------------------------------
        | Pipeline Master
        |--------------------------------------------------------------------------
        */

        $masterPipelineMappings =
            JobPipelineMapping::query()
                ->with(
                    'pipeline:id,name,status'
                )
                ->when(
                    ! $isSuperAdmin,
                    function ($query) use (
                        $organizationId
                    ) {
                        $query->where(
                            'organization_id',
                            $organizationId
                        );
                    }
                )
                ->whereIn(
                    'job_id',
                    $masterJobIds->all()
                )
                ->where(
                    'status',
                    'active'
                )
                ->get();

      
        /*
        |--------------------------------------------------------------------------
        | Job Search Master
        |--------------------------------------------------------------------------
        */

        $jobSearch =
            trim(
                (string)
                $request->get(
                    'job_search',
                    ''
                )
            );

        $masterJobs =
            JobBasicDetail::query()
                ->whereIn(
                    'id',
                    $masterJobIds->all()
                )
                ->when(
                    $jobSearch !== '',
                    function ($jobQuery) use (
                        $jobSearch
                    ) {
                        $jobQuery->where(
                            function ($q) use (
                                $jobSearch
                            ) {
                                $q->where(
                                    'job_title',
                                    'like',
                                    '%' .
                                    $jobSearch .
                                    '%'
                                );

                                if (
                                    is_numeric(
                                        $jobSearch
                                    )
                                ) {
                                    $q->orWhere(
                                        'id',
                                        (int)
                                        $jobSearch
                                    );
                                }
                            }
                        );
                    }
                )
                ->get([
                    'id',
                    'job_title',
                ])
                ->map(
                    function ($job) {
                        return [
                            'id' =>
                                $job->id,

                            'name' =>
                                $job->job_title,
                        ];
                    }
                )
                ->sortBy(
                    'name',
                    SORT_NATURAL |
                    SORT_FLAG_CASE
                )
                ->values();

        /*
        |--------------------------------------------------------------------------
        | CV Approval Status Master
        |--------------------------------------------------------------------------
        */

        $masterStatuses =
            collect([
                [
                    'id' =>
                        'Pending',

                    'name' =>
                        'Pending',

                    'short_code' =>
                        'pending',
                ],
                [
                    'id' =>
                        'Approved',

                    'name' =>
                        'Approved',

                    'short_code' =>
                        'approved',
                ],
                [
                    'id' =>
                        'Rejected',

                    'name' =>
                        'Rejected',

                    'short_code' =>
                        'rejected',
                ],
            ]);

        /*
        |--------------------------------------------------------------------------
        | Requested By Master
        |--------------------------------------------------------------------------
        */
$masterRequestedBy = collect();

if (! $isTracking) {
    $requestedByIds = (clone $masterApprovalQuery)
        ->pluck('requested_by')
        ->filter()
        ->unique()
        ->values();

    $masterRequestedBy = User::query()
        ->whereIn('id', $requestedByIds->all())
        ->get([
            'id',
            'first_name',
            'last_name',
            'email',
            'avatar',
        ])
        ->map(fn ($requestedUser) => [
            'id' => $requestedUser->id,

            'name' => trim(
                ($requestedUser->first_name ?? '') . ' ' .
                ($requestedUser->last_name ?? '')
            ),

            'email' => $requestedUser->email,

            'avatar' => $requestedUser->avatar,
        ])
        ->sortBy(
            'name',
            SORT_NATURAL | SORT_FLAG_CASE
        )
        ->values();
}
        /*
        |--------------------------------------------------------------------------
        | Internal Recruiters Master
        |--------------------------------------------------------------------------
        */
$masterInternalRecruiters = collect();

if (! $isTracking) {
    $masterInternalRecruiterIds =
        AtsJobInternalRecruiterResponsibility::query()
            ->whereIn(
                'job_basic_detail_id',
                $masterJobIds->all()
            )
            ->where('cv_approval', true)
            ->pluck('user_id')
            ->filter()
            ->unique()
            ->values();

    $masterInternalRecruiters = User::query()
        ->whereIn(
            'id',
            $masterInternalRecruiterIds->all()
        )
        ->get([
            'id',
            'first_name',
            'last_name',
            'email',
            'avatar',
            'status',
        ])
        ->map(fn ($internalUser) => [
            'id' => $internalUser->id,

            'name' => trim(
                ($internalUser->first_name ?? '') . ' ' .
                ($internalUser->last_name ?? '')
            ),

            'email' => $internalUser->email,

            'avatar' => $internalUser->avatar,

            'status' => $internalUser->status,
        ])
        ->sortBy(
            'name',
            SORT_NATURAL | SORT_FLAG_CASE
        )
        ->values();
}
        /*
        |--------------------------------------------------------------------------
        | Pipeline Master
        |--------------------------------------------------------------------------
        */

        $masterPipelines =
            $masterPipelineMappings
                ->filter(
                    fn ($mapping) =>
                        $mapping->pipeline
                )
                ->map(
                    fn ($mapping) => [
                        'id' =>
                            $mapping->pipeline_id,

                        'name' =>
                            $mapping
                                ->pipeline
                                ?->name,
                    ]
                )
                ->unique('id')
                ->sortBy(
                    'name',
                    SORT_NATURAL |
                    SORT_FLAG_CASE
                )
                ->values();

        /*
        |--------------------------------------------------------------------------
        | Candidate Sources Master
        |--------------------------------------------------------------------------
        */

        $masterCandidateSources =
            (clone $masterApprovalQuery)
                ->whereNotNull(
                    'candidate_source'
                )
                ->select(
                    'candidate_source'
                )
                ->distinct()
                ->pluck(
                    'candidate_source'
                )
                ->map(
                    fn ($source) => [
                        'id' =>
                            $source,

                        'name' =>
                            $source ===
                            'ats_candidate'
                                ? 'ATS Candidate'
                                : 'Workassist Candidate',
                    ]
                )
                ->values();

        /*
        |--------------------------------------------------------------------------
        | Job Sources Master
        |--------------------------------------------------------------------------
        */

        $masterJobSources =
            (clone $masterApprovalQuery)
                ->whereNotNull(
                    'job_source'
                )
                ->select(
                    'job_source'
                )
                ->distinct()
                ->pluck(
                    'job_source'
                )
                ->map(
                    fn ($source) => [
                        'id' =>
                            $source,

                        'name' =>
                            $source ===
                            'ats_jobs_only'
                                ? 'ATS Jobs Only'
                                : 'ATS Posted Workassist Job',
                    ]
                )
                ->values();

        /*
        |--------------------------------------------------------------------------
        | Master Data
        |--------------------------------------------------------------------------
        */

        $masterData = [
            'query_status' => [
    [
        'id' => 'Open',
        'name' => 'Open',
        'short_code' => 'open',
    ],
    [
        'id' => 'In Progress',
        'name' => 'In Progress',
        'short_code' => 'in_progress',
    ],
    [
        'id' => 'Closed',
        'name' => 'Closed',
        'short_code' => 'closed',
    ],
],
            'statuses' =>
                $masterStatuses,

            'job_search' =>
                $jobSearch,

            'jobs' =>
                $masterJobs,

            'pipelines' =>
                $masterPipelines,

            'requested_by' =>
                $masterRequestedBy,

            'internal_recruiters' =>
                $masterInternalRecruiters,

            'candidate_sources' =>
                $masterCandidateSources,

            'job_sources' =>
                $masterJobSources,

            'sort_by' => [
                [
                    'id' =>
                        'new_to_old',

                    'name' =>
                        'New to Old',
                ],
                [
                    'id' =>
                        'old_to_new',

                    'name' =>
                        'Old to New',
                ],
                [
                    'id' =>
                        'a_to_z',

                    'name' =>
                        'A to Z',
                ],
                [
                    'id' =>
                        'z_to_a',

                    'name' =>
                        'Z to A',
                ],
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | Listing Filters
        |--------------------------------------------------------------------------
        */

        $query =
            clone $accessQuery;
          // START: CV Approval Query Status Filter

$queryViewer = $request->attributes->get(
    'internal_approval_query_viewer',
    $user
);

$visibleApprovalQueries = app(
    \App\Services\Approvals\ApprovalQueryService::class
)->scope($queryViewer)
    ->where('approval_type', 'cv');

if ($request->filled('query_status')) {

    $queryStatus = $request->input('query_status');

    $query->whereHas(
        'approvalQueries',
        function ($approvalQuery) use (
            $visibleApprovalQueries,
            $queryStatus
        ) {
            $approvalQuery
                ->where(
                    'ats_approval_queries.status',
                    $queryStatus
                )
                ->whereIn(
                    'ats_approval_queries.id',
                    (clone $visibleApprovalQueries)
                        ->where(
                            'status',
                            $queryStatus
                        )
                        ->select('ats_approval_queries.id')
                );
        }
    );
}

// END: CV Approval Query Status Filter

        /*
        |--------------------------------------------------------------------------
        | Job
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled(
                'job_id'
            )
        ) {
            $query->where(
                'job_id',
                (int)
                $request->job_id
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Pipeline
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled(
                'pipeline_id'
            )
        ) {
            $pipelineJobIds =
                JobPipelineMapping::query()
                    ->when(
                        ! $isSuperAdmin,
                        function ($pipelineQuery) use (
                            $organizationId
                        ) {
                            $pipelineQuery
                                ->where(
                                    'organization_id',
                                    $organizationId
                                );
                        }
                    )
                    ->where(
                        'pipeline_id',
                        (int)
                        $request
                            ->pipeline_id
                    )
                    ->where(
                        'status',
                        'active'
                    )
                    ->whereNotNull(
                        'job_id'
                    )
                    ->pluck(
                        'job_id'
                    )
                    ->filter()
                    ->map(
                        fn ($id) =>
                            (int) $id
                    )
                    ->unique()
                    ->values()
                    ->toArray();

            $query->whereIn(
                'job_id',
                $pipelineJobIds
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Requested By
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled(
                'requested_by'
            )
        ) {
            $query->where(
                'requested_by',
                (int)
                $request->requested_by
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate Source
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled(
                'candidate_source'
            )
        ) {
            $query->where(
                'candidate_source',
                $request
                    ->candidate_source
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Job Source
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled(
                'job_source'
            )
        ) {
            $query->where(
                'job_source',
                $request
                    ->job_source
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Internal Recruiter
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled(
                'internal_recruiter_id'
            )
        ) {
            $internalRecruiterJobIds =
                AtsJobInternalRecruiterResponsibility::query()
                    ->where(
                        'user_id',
                        (int)
                        $request
                            ->internal_recruiter_id
                    )
                    ->where(
                        'cv_approval',
                        true
                    )
                    ->whereNotNull(
                        'job_basic_detail_id'
                    )
                    ->pluck(
                        'job_basic_detail_id'
                    )
                    ->filter()
                    ->map(
                        fn ($id) =>
                            (int) $id
                    )
                    ->unique()
                    ->values()
                    ->toArray();

            $query->whereIn(
                'job_id',
                $internalRecruiterJobIds
            );
        }

        /*
        |--------------------------------------------------------------------------
        | From Date
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled(
                'from_date'
            )
        ) {
            $query->whereDate(
                'requested_at',
                '>=',
                $request->from_date
            );
        }

        /*
        |--------------------------------------------------------------------------
        | To Date
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled(
                'to_date'
            )
        ) {
            $query->whereDate(
                'requested_at',
                '<=',
                $request->to_date
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */

      if ($request->filled('search')) {

    $search = trim(
        (string) $request->search
    );

    $query->where(
        function ($q) use (
            $search,
            $visibleApprovalQueries
        ) {

            if (is_numeric($search)) {

                $q->where(
                    'id',
                    (int) $search
                )
                ->orWhere(
                    'job_id',
                    (int) $search
                )
                ->orWhere(
                    'candidate_id',
                    (int) $search
                )
                ->orWhere(
                    'external_candidate_id',
                    (int) $search
                );
            }

            $q->orWhereHas(
                'candidate',
                function ($candidateQuery) use ($search) {

                    $candidateQuery
                        ->where(
                            'full_name',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'email',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'mobile_number',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'current_location',
                            'like',
                            '%' . $search . '%'
                        );
                }
            );

            $q->orWhereHas(
                'job',
                function ($jobQuery) use ($search) {

                    $jobQuery->where(
                        'job_title',
                        'like',
                        '%' . $search . '%'
                    );
                }
            );

            $q->orWhereHas(
                'job.companyDetail.company',
                function ($companyQuery) use ($search) {

                    $companyQuery
                        ->where(
                            'company_name',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'company_code',
                            'like',
                            '%' . $search . '%'
                        );

                    // Company ID Search
                    if (ctype_digit($search)) {

                        $companyQuery->orWhere(
                            'id',
                            (int) $search
                        );
                    }
                }
            );

            // Query ID Search
            if (ctype_digit($search)) {

                $q->orWhereHas(
                    'approvalQueries',
                    function ($approvalQuery) use (
                        $search,
                        $visibleApprovalQueries
                    ) {
                        $approvalQuery
                            ->where(
                                'ats_approval_queries.id',
                                (int) $search
                            )
                            ->whereIn(
                                'ats_approval_queries.id',
                                (clone $visibleApprovalQueries)
                                    ->select(
                                        'ats_approval_queries.id'
                                    )
                            );
                    }
                );
            }
        }
    );
}

        /*
        |--------------------------------------------------------------------------
        | Summary
        |--------------------------------------------------------------------------
        */

        $summaryQuery =
            clone $query;

        $summary = [
            'pending' =>
                (clone $summaryQuery)
                    ->where(
                        'status',
                        'Pending'
                    )
                    ->count(),

            'approved' =>
                (clone $summaryQuery)
                    ->where(
                        'status',
                        'Approved'
                    )
                    ->count(),

            'rejected' =>
                (clone $summaryQuery)
                    ->where(
                        'status',
                        'Rejected'
                    )
                    ->count(),

            'total' =>
                (clone $summaryQuery)
                    ->count(),
        ];

        /*
        |--------------------------------------------------------------------------
        | Status Filter
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled(
                'status'
            )
        ) {
            $query->where(
                'status',
                $request->status
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Sorting
        |--------------------------------------------------------------------------
        */

        $sortBy =
            $request->get(
                'sort_by',
                'new_to_old'
            );

        switch ($sortBy) {
            case 'old_to_new':
                $query->orderBy(
                    'requested_at',
                    'asc'
                );
                break;

            case 'a_to_z':
                $query->orderBy(
                    JobBasicDetail::query()
                        ->select(
                            'job_title'
                        )
                        ->whereColumn(
                            'ats_job_basic_details.id',
                            'ats_candidate_cv_approvals.job_id'
                        )
                        ->limit(1),
                    'asc'
                );
                break;

            case 'z_to_a':
                $query->orderBy(
                    JobBasicDetail::query()
                        ->select(
                            'job_title'
                        )
                        ->whereColumn(
                            'ats_job_basic_details.id',
                            'ats_candidate_cv_approvals.job_id'
                        )
                        ->limit(1),
                    'desc'
                );
                break;

            case 'new_to_old':
            default:
                $query->orderBy(
                    'requested_at',
                    'desc'
                );
                break;
        }

        /*
        |--------------------------------------------------------------------------
        | Relations
        |--------------------------------------------------------------------------
        */

        $query->with([
            'candidate',

            'job:id,recruiter_id,job_title,slug,status_id',

            'job.companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',

            'job.companyDetail.company:id,company_code,company_name,legal_name,industry,website,status',

            'job.companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',

            'job.companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',

            'requester:id,first_name,last_name,email,avatar',

            'reviewer:id,first_name,last_name,email,avatar',
        ]);

        /*
        |--------------------------------------------------------------------------
        | Pagination
        |--------------------------------------------------------------------------
        */

        $paginated =
            $query->paginate(
                $perPage
            );
            // Work Manage CV Approval Source - Current Page
$workManageApprovalIds = DB::table('ats_work_manage_task_candidates')
    ->whereIn(
        'cv_approval_id',
        collect($paginated->items())->pluck('id')->all()
    )
    ->whereNotNull('cv_approval_id')
    ->distinct()
    ->pluck('cv_approval_id')
    ->map(fn ($id) => (int) $id)
    ->all();

        /*
        |--------------------------------------------------------------------------
        | Workassist Candidate IDs - Current Page
        |--------------------------------------------------------------------------
        */

        $workassistCandidateIds =
            collect(
                $paginated->items()
            )
                ->filter(
                    fn ($approval) =>
                        $approval->candidate_source ===
                        'workassist_candidate'
                        &&
                        ! empty(
                            $approval->external_candidate_id
                        )
                )
                ->pluck(
                    'external_candidate_id'
                )
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values()
                ->toArray();

        /*
        |--------------------------------------------------------------------------
        | Workassist Candidate Details
        |--------------------------------------------------------------------------
        |
        | Same candidate-detail API used by candidate module.
        |
        */

        $workassistCandidatesById =
            collect();

        if (
            ! empty(
                $workassistCandidateIds
            )
        ) {
            try {
                $workassistCandidateResponse =
                    Http::timeout(20)
                        ->connectTimeout(8)
                        ->withHeaders([
                            'authkey' =>
                                env(
                                    'WORKASSIST_ATS_AUTH_KEY',
                                    'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                                ),

                            'Accept' =>
                                'application/json',
                        ])
                        ->post(
                            rtrim(
                                env(
                                    'WORKASSIST_API_URL'
                                ),
                                '/'
                            )
                            .
                            '/api/v1/ats/job-seekers-details',
                            [
                                'job_seeker_ids' =>
                                    $workassistCandidateIds,
                            ]
                        );

                if (
                    $workassistCandidateResponse
                        ->successful()
                    &&
                    (
                        $workassistCandidateResponse
                            ->json()['status']
                        ?? null
                    ) == 200
                ) {
                    $workassistCandidateData =
                        $workassistCandidateResponse
                            ->json()['data']
                        ?? [];

                    /*
                    |--------------------------------------------------------------------------
                    | Support Nested Response If API Returns It
                    |--------------------------------------------------------------------------
                    */

                    if (
                        isset(
                            $workassistCandidateData[
                                'job_seekers'
                            ]
                        )
                    ) {
                        $workassistCandidateData =
                            data_get(
                                $workassistCandidateData,
                                'job_seekers.data',
                                data_get(
                                    $workassistCandidateData,
                                    'job_seekers',
                                    []
                                )
                            );
                    }

                    if (
                        isset(
                            $workassistCandidateData[
                                'data'
                            ]
                        )
                        &&
                        is_array(
                            $workassistCandidateData[
                                'data'
                            ]
                        )
                    ) {
                        $workassistCandidateData =
                            $workassistCandidateData[
                                'data'
                            ];
                    }

                    $workassistCandidatesById =
                        collect(
                            $workassistCandidateData
                        )
                            ->filter(
                                fn ($candidate) =>
                                    is_array(
                                        $candidate
                                    )
                            )
                            ->keyBy(
                                fn ($candidate) =>
                                    (int)
                                    data_get(
                                        $candidate,
                                        'id'
                                    )
                            );
                }

            } catch (\Throwable $e) {
                Log::warning(
                    'CV approval Workassist candidate details fetch error: ' .
                    $e->getMessage(),
                    [
                        'external_candidate_ids' =>
                            $workassistCandidateIds,
                    ]
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Current Page Job IDs
        |--------------------------------------------------------------------------
        */

        $pageJobIds =
            collect(
                $paginated->items()
            )
                ->pluck(
                    'job_id'
                )
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values();

        /*
        |--------------------------------------------------------------------------
        | CV Approval Responsibility Rows
        |--------------------------------------------------------------------------
        */

       $responsibilityRows =
    AtsJobInternalRecruiterResponsibility::query()
        ->when(! $isTracking, function ($query) {
            $query->with([
                'user:id,first_name,last_name,email,avatar,status',
            ]);
        })
        ->whereIn(
            'job_basic_detail_id',
            $pageJobIds->all()
        )
        ->where('cv_approval', true)
        ->get()
        ->groupBy('job_basic_detail_id');

        /*
        |--------------------------------------------------------------------------
        | Pipeline Mapping
        |--------------------------------------------------------------------------
        */

        $pipelineMappings =
            JobPipelineMapping::query()
                ->with([
                    'pipeline:id,name,status',
                ])
                ->when(
                    ! $isSuperAdmin,
                    function ($pipelineQuery) use (
                        $organizationId
                    ) {
                        $pipelineQuery
                            ->where(
                                'organization_id',
                                $organizationId
                            );
                    }
                )
                ->whereIn(
                    'job_id',
                    $pageJobIds
                        ->all()
                )
                ->where(
                    'status',
                    'active'
                )
                ->get()
                ->groupBy(
                    fn ($mapping) =>
                        $mapping->job_id .
                        '|' .
                        $mapping->job_source
                );

        /*
        |--------------------------------------------------------------------------
        | Prepare Approval Listing
        |--------------------------------------------------------------------------
        */

        $approvals =
            collect(
                $paginated->items()
            )
                ->map(
                   function ($approval) use (
    $user,
    $isSuperAdmin,
    $organizationId,
    $responsibilityRows,
    $pipelineMappings,
    $workassistCandidatesById,
    $workManageApprovalIds,
    $isTracking
) {
                        $job =
                            $approval->job;

                        /*
                        |--------------------------------------------------------------------------
                        | Candidate
                        |--------------------------------------------------------------------------
                        */

                        $candidateData = [
                            'id' =>
                                $approval->candidate_source ===
                                'ats_candidate'
                                    ? $approval->candidate_id
                                    : $approval->external_candidate_id,

                            'candidate_id' =>
                                $approval->candidate_id,

                            'external_candidate_id' =>
                                $approval->external_candidate_id,

                            'candidate_source' =>
                                $approval->candidate_source,

                            'name' =>
                                null,

                            'email' =>
                                null,

                            'mobile_number' =>
                                null,

                            'location' =>
                                null,

                            'profile_image' =>
                                null,
                        ];

                        /*
                        |--------------------------------------------------------------------------
                        | ATS Candidate
                        |--------------------------------------------------------------------------
                        */

                        if (
                            $approval->candidate_source ===
                            'ats_candidate'
                            &&
                            $approval->candidate
                        ) {
                            $candidateData['name'] =
                                $approval
                                    ->candidate
                                    ->full_name;

                            $candidateData['email'] =
                                $approval
                                    ->candidate
                                    ->email;

                            $candidateData['mobile_number'] =
                                trim(
                                    (
                                        $approval
                                            ->candidate
                                            ->mobile_country_code
                                        ?? ''
                                    )
                                    .
                                    ' '
                                    .
                                    (
                                        $approval
                                            ->candidate
                                            ->mobile_number
                                        ?? ''
                                    )
                                );

                            $candidateData['location'] =
                                $approval
                                    ->candidate
                                    ->current_location;

                            $candidateData['profile_image'] =
                                $approval
                                    ->candidate
                                    ->profile_image
                                ?? null;
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | Workassist Candidate
                        |--------------------------------------------------------------------------
                        */

                        if (
                            $approval->candidate_source ===
                            'workassist_candidate'
                        ) {
                            $workassistCandidate =
                                $workassistCandidatesById
                                    ->get(
                                        (int)
                                        $approval
                                            ->external_candidate_id
                                    );

                            if (
                                $workassistCandidate
                            ) {
                                /*
                                |--------------------------------------------------------------------------
                                | Candidate Name
                                |--------------------------------------------------------------------------
                                */

                                $firstName =
                                    data_get(
                                        $workassistCandidate,
                                        'first_name'
                                    );

                                $middleName =
                                    data_get(
                                        $workassistCandidate,
                                        'middle_name'
                                    );

                                $lastName =
                                    data_get(
                                        $workassistCandidate,
                                        'last_name'
                                    );

                                $fullName =
                                    trim(
                                        ($firstName ?? '') .
                                        ' ' .
                                        ($middleName ?? '') .
                                        ' ' .
                                        ($lastName ?? '')
                                    );

                                if (
                                    $fullName === ''
                                ) {
                                    $fullName =
                                        data_get(
                                            $workassistCandidate,
                                            'full_name'
                                        )
                                        ??
                                        data_get(
                                            $workassistCandidate,
                                            'name'
                                        );
                                }

                                $candidateData[
                                    'name'
                                ] =
                                    $fullName;

                                /*
                                |--------------------------------------------------------------------------
                                | Email
                                |--------------------------------------------------------------------------
                                */

                                $candidateData[
                                    'email'
                                ] =
                                    data_get(
                                        $workassistCandidate,
                                        'email'
                                    );

                                /*
                                |--------------------------------------------------------------------------
                                | Mobile
                                |--------------------------------------------------------------------------
                                */

                                $countryCode =
                                    data_get(
                                        $workassistCandidate,
                                        'country_code'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'mobile_country_code'
                                    );

                                $mobileNumber =
                                    data_get(
                                        $workassistCandidate,
                                        'mobile_number'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'mobile'
                                    );

                                $candidateData[
                                    'mobile_number'
                                ] =
                                    trim(
                                        ($countryCode ?? '') .
                                        ' ' .
                                        ($mobileNumber ?? '')
                                    );

                                /*
                                |--------------------------------------------------------------------------
                                | Personal Details / Location
                                |--------------------------------------------------------------------------
                                */

                                $personalDetails =
                                    data_get(
                                        $workassistCandidate,
                                        'personal_details'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'personalDetails'
                                    )
                                    ??
                                    [];

                                $location =
                                    data_get(
                                        $personalDetails,
                                        'city.name'
                                    )
                                    ??
                                    data_get(
                                        $personalDetails,
                                        'city.city_name'
                                    )
                                    ??
                                    data_get(
                                        $personalDetails,
                                        'current_location.name'
                                    )
                                    ??
                                    data_get(
                                        $personalDetails,
                                        'current_location.city_name'
                                    )
                                    ??
                                    data_get(
                                        $personalDetails,
                                        'current_location'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'current_location.name'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'current_location.city_name'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'current_location'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'location.city_name'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'location.name'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'location'
                                    );

                                if (
                                    is_array(
                                        $location
                                    )
                                ) {
                                    $location =
                                        $location[
                                            'city_name'
                                        ]
                                        ??
                                        $location[
                                            'name'
                                        ]
                                        ??
                                        null;
                                }

                                $candidateData[
                                    'location'
                                ] =
                                    $location;

                                /*
                                |--------------------------------------------------------------------------
                                | Profile Image
                                |--------------------------------------------------------------------------
                                */

                                $profileImage =
                                    data_get(
                                        $workassistCandidate,
                                        'profile_image.profile_image'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'profileImage.profile_image'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'profile_image.file_path'
                                    )
                                    ??
                                    data_get(
                                        $workassistCandidate,
                                        'profile_image'
                                    );

                                if (
                                    is_array(
                                        $profileImage
                                    )
                                ) {
                                    $profileImage =
                                        data_get(
                                            $profileImage,
                                            'profile_image'
                                        )
                                        ??
                                        data_get(
                                            $profileImage,
                                            'file_path'
                                        );
                                }

                                $candidateData[
                                    'profile_image'
                                ] =
                                    $profileImage;
                            }
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | Company
                        |--------------------------------------------------------------------------
                        */

                        $companyDetail =
                            $job?->companyDetail;

                        $company =
                            $companyDetail
                                ?->company;

                        $primaryHr =
                            $companyDetail
                                ?->primaryHr;

                        $externalHr =
                            $companyDetail
                                ?->externalHr;

                        /*
                        |--------------------------------------------------------------------------
                        | Pipeline
                        |--------------------------------------------------------------------------
                        */

                        $pipelineKey =
                            $approval->job_id .
                            '|' .
                            $approval->job_source;

                        $pipelineMapping =
                            collect(
                                $pipelineMappings->get(
                                    $pipelineKey,
                                    collect([])
                                )
                            )
                                ->first();

                        $pipelineData = [
                            'mapping_id' =>
                                $pipelineMapping?->id,

                            'pipeline_id' =>
                                $pipelineMapping
                                    ?->pipeline_id,

                            'name' =>
                                $pipelineMapping
                                    ?->pipeline
                                    ?->name,

                            'status' =>
                                $pipelineMapping
                                    ?->status,
                        ];

                        /*
                        |--------------------------------------------------------------------------
                        | CV Approval Recruiters For THIS Job
                        |--------------------------------------------------------------------------
                        */

                        $jobResponsibilities =
                            collect(
                                $responsibilityRows->get(
                                    $approval->job_id,
                                    collect([])
                                )
                            );

                       $internalRecruiters = collect();

if (! $isTracking) {
    $internalRecruiters = $jobResponsibilities
        ->map(function ($responsibility) {
            $recruiter = $responsibility->user;

            if (! $recruiter) {
                return null;
            }

            return [
                'id' => $recruiter->id,

                'name' => trim(
                    ($recruiter->first_name ?? '') . ' ' .
                    ($recruiter->last_name ?? '')
                ),

                'email' => $recruiter->email,

                'avatar' => $recruiter->avatar,

                'status' => $recruiter->status,

                'cv_approval' => true,
            ];
        })
        ->filter()
        ->values();
}

                        /*
                        |--------------------------------------------------------------------------
                        | Login User CV Approval Permission For THIS Job
                        |--------------------------------------------------------------------------
                        */

                        $hasCvApprovalPermission =
                            $jobResponsibilities
                                ->contains(
                                    function (
                                        $responsibility
                                    ) use ($user) {
                                        return
                                            (int)
                                            $responsibility
                                                ->user_id ===
                                            (int)
                                            $user->id
                                            &&
                                            (bool)
                                            $responsibility
                                                ->cv_approval;
                                    }
                                );

                        /*
                        |--------------------------------------------------------------------------
                        | Can Review
                        |--------------------------------------------------------------------------
                        */

                        $isCompanyNullableJob =
                            ! $companyDetail
                            ||
                            empty(
                                $companyDetail->company_id
                            );

                        $isJobCreator =
                            $job
                            &&
                            (int) $job->recruiter_id ===
                            (int) $user->id;

                        $hasCvApprovalModulePermission =
                            $user->can(
                                'approvals.cv_approval'
                            );

                       $canReview = $job
    && ($isSuperAdmin || (
        (int) $approval->requested_by !== (int) $user->id
        && (
            $isJobCreator
            || $hasCvApprovalPermission
        )
    ))
    && ($approval->status === 'Pending' || (
        $approval->status === 'Rejected'
        && ($isSuperAdmin || (int) $approval->reviewed_by === (int) $user->id)
    ));

                        /*
                        |--------------------------------------------------------------------------
                        | Requested By
                        |--------------------------------------------------------------------------
                        */

                        $requestedBy =
                            $approval->requester
                                ? [
                                    'id' =>
                                        $approval
                                            ->requester
                                            ->id,

                                    'name' =>
                                        trim(
                                            ($approval->requester->first_name ?? '') .
                                            ' ' .
                                            ($approval->requester->last_name ?? '')
                                        ),

                                    'email' =>
                                        $approval
                                            ->requester
                                            ->email,

                                    'avatar' =>
                                        $approval
                                            ->requester
                                            ->avatar,
                                ]
                                : null;

                        /*
                        |--------------------------------------------------------------------------
                        | Reviewed By
                        |--------------------------------------------------------------------------
                        */

                        $reviewedBy =
                            $approval->reviewer
                                ? [
                                    'id' =>
                                        $approval
                                            ->reviewer
                                            ->id,

                                    'name' =>
                                        trim(
                                            ($approval->reviewer->first_name ?? '') .
                                            ' ' .
                                            ($approval->reviewer->last_name ?? '')
                                        ),

                                    'email' =>
                                        $approval
                                            ->reviewer
                                            ->email,

                                    'avatar' =>
                                        $approval
                                            ->reviewer
                                            ->avatar,
                                ]
                                : null;

                        /*
                        |--------------------------------------------------------------------------
                        | Requested On
                        |--------------------------------------------------------------------------
                        */

                        $requestedOn =
                            null;

                        if (
                            $approval
                                ->requested_at
                        ) {
                            $requestedAt =
                                Carbon::parse(
                                    $approval
                                        ->requested_at
                                );

                            $requestedOn = [
                                'date' =>
                                    $requestedAt
                                        ->format(
                                            'd M Y'
                                        ),

                                'time' =>
                                    $requestedAt
                                        ->format(
                                            'h:i A'
                                        ),

                                'datetime' =>
                                    $requestedAt
                                        ->format(
                                            'Y-m-d H:i:s'
                                        ),
                            ];
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | Reviewed On
                        |--------------------------------------------------------------------------
                        */

                        $reviewedOn =
                            null;

                        if (
                            $approval
                                ->reviewed_at
                        ) {
                            $reviewedAt =
                                Carbon::parse(
                                    $approval
                                        ->reviewed_at
                                );

                            $reviewedOn = [
                                'date' =>
                                    $reviewedAt
                                        ->format(
                                            'd M Y'
                                        ),

                                'time' =>
                                    $reviewedAt
                                        ->format(
                                            'h:i A'
                                        ),

                                'datetime' =>
                                    $reviewedAt
                                        ->format(
                                            'Y-m-d H:i:s'
                                        ),
                            ];
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | Existing Response
                        |--------------------------------------------------------------------------
                        */

                      return [
    'cv_approval_id' =>
        $approval->id,

    'approval_source' =>
        in_array((int) $approval->id, $workManageApprovalIds, true)
            ? 'Work Manage'
            : 'Candidate List',

    'candidate' =>
        $candidateData,

                            'job' => [
                                'job_id' =>
                                    $approval
                                        ->job_id,

                                'ats_job_id' =>
                                    $approval
                                        ->job_id,

                                'workassist_job_id' =>
                                    $approval
                                        ->external_job_id,

                                'job_source' =>
                                    $approval
                                        ->job_source,

                                'job_title' =>
                                    $job
                                        ?->job_title,

                                'slug' =>
                                    $job
                                        ?->slug,

                                'pipeline_id' =>
                                    $pipelineMapping
                                        ?->pipeline_id,
                            ],

                            'pipeline' =>
                                $pipelineData,

                            'company' => [
                                'id' =>
                                    $company
                                        ?->id,

                                'company_code' =>
                                    $company
                                        ?->company_code,

                                'name' =>
                                    $company
                                        ?->company_name,

                                'legal_name' =>
                                    $company
                                        ?->legal_name,

                                'industry' =>
                                    $company
                                        ?->industry,

                                'website' =>
                                    $company
                                        ?->website,

                                'status' =>
                                    $company
                                        ?->status,
                            ],

                            'primary_hr' =>
                                $primaryHr
                                    ? [
                                        'id' =>
                                            $primaryHr
                                                ->id,

                                        'name' =>
                                            $primaryHr
                                                ->full_name,

                                        'email' =>
                                            $primaryHr
                                                ->work_email,

                                        'designation' =>
                                            $primaryHr
                                                ->designation,

                                        'is_primary' =>
                                            (bool)
                                            $primaryHr
                                                ->is_primary,

                                        'status' =>
                                            $primaryHr
                                                ->status,
                                    ]
                                    : null,

                            'external_hr' =>
                                $externalHr
                                    ? [
                                        'id' =>
                                            $externalHr
                                                ->id,

                                        'name' =>
                                            $externalHr
                                                ->full_name,

                                        'email' =>
                                            $externalHr
                                                ->work_email,

                                        'designation' =>
                                            $externalHr
                                                ->designation,

                                        'is_primary' =>
                                            (bool)
                                            $externalHr
                                                ->is_primary,

                                        'status' =>
                                            $externalHr
                                                ->status,
                                    ]
                                    : null,

                            'approval_card' => [
                                'requested_by' => $this->approvalCardPerson($approval->requester),
                                'requested_at' => $approval->requested_at,
                                'approved_by' => $this->approvalCardPerson($approval->reviewer),
                                'reviewed_at' => $approval->reviewed_at,
                                'status' => $approval->status,
                            ],
                            'requested_by' =>
                                $requestedBy,

                            'requested_on' =>
                                $requestedOn,

                            'internal_recruiters' =>
                                $internalRecruiters,

                            'status' => [
                                'name' =>
                                    $approval
                                        ->status,

                                'short_code' =>
                                    strtolower(
                                        str_replace(
                                            ' ',
                                            '_',
                                            $approval
                                                ->status
                                        )
                                    ),
                            ],

                            'reviewed_by' =>
                                $reviewedBy,

                            'reviewed_on' =>
                                $reviewedOn,

                            'remarks' =>
                                $approval
                                    ->remarks,

                            'rejection_reason' =>
                                $approval
                                    ->rejection_reason,

                            'can_review' =>
                                $canReview,

                            'can_view_cv' =>
                                true,

                            'can_assign_to_pipeline' =>
                                $approval
                                    ->status ===
                                'Approved',

                            'audit_log' =>
    ($isSuperAdmin && ! $isTracking)
        ? AuditLogService::getEntityLog(
            organizationId: $organizationId,
            module: 'cv_approvals',
            entityType: 'cv_approval',
            entityId: $approval->id
        )
        : null,
                        ];
                    }
                )
                ->values();
                // START: APPROVAL QUERY SECTION

$queryService = app(
    \App\Services\Approvals\ApprovalQueryService::class
);

$queryViewer = $request->attributes->get(
    'internal_approval_query_viewer',
    $user
);

$approvalIds = $approvals
    ->pluck('cv_approval_id')
    ->all();

$queryFlagsById = $queryService->listQueryFlags(
    $queryViewer,
    'cv',
    $approvalIds
);

$queryDetailsById = $queryService->listQueryDetails(
    $queryViewer,
    'cv',
    $approvalIds
);

$approvals = $approvals->map(
    function ($item) use (
        $queryFlagsById,
        $queryDetailsById,
        $queryService
    ) {

        $approvalId = (int) (
            $item['cv_approval_id'] ?? 0
        );

        $item['query'] =
            $queryFlagsById[$approvalId] ?? null;

        $item['query_details'] =
            $queryDetailsById[$approvalId]
            ?? $queryService->emptyListQueryDetails();

        return $item;
    }
);

// END: APPROVAL QUERY SECTION

        /*
        |--------------------------------------------------------------------------
        | Existing Response
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'CV approvals fetched successfully.',
                [
                    'summary' =>
                        $summary,

                    'master_data' =>
                        $masterData,

                    'approvals' =>
                        $approvals,

                    'pagination' => [
                        'current_page' =>
                            $paginated
                                ->currentPage(),

                        'per_page' =>
                            $paginated
                                ->perPage(),

                        'total' =>
                            $paginated
                                ->total(),

                        'last_page' =>
                            $paginated
                                ->lastPage(),

                        'from' =>
                            $paginated
                                ->firstItem(),

                        'to' =>
                            $paginated
                                ->lastItem(),

                        'has_more_pages' =>
                            $paginated
                                ->hasMorePages(),
                    ],
                ]
            ),
            200
        );

    } catch (\Throwable $e) {
        Log::error(
            'CV approval listing error: ' .
            $e->getMessage(),
            [
                'line' =>
                    $e->getLine(),

                'file' =>
                    $e->getFile(),
            ]
        );

        return response()->json(
            data_res(
                500,
                Config::get(
                    'api_messages.went_wrong'
                ),
                [
                    'error' =>
                        $e->getMessage(),
                ]
            ),
            500
        );
    }
}



public function master(Request $request)
{
    try {
        $user = $request->user();
        $organizationId = $user->organization_id ?? 1;

        $isSuperAdmin =
            (int) $user->id === 1
            || $user->hasRole('super-admin');

        $allowedJobIds = [];

        if (! $isSuperAdmin) {
            $allowedJobIds = AtsJobInternalRecruiterResponsibility::query()
                ->where('user_id', $user->id)
                ->where('cv_approval', true)
                ->whereIn('job_basic_detail_id', JobBasicDetail::query()
                    ->where('recruiter_id', '!=', $user->id)
                    ->select('id'))
                ->pluck('job_basic_detail_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();
                // START: Own Job CV Approval Master Access

$ownJobIds = JobBasicDetail::query()
    ->where('recruiter_id', $user->id)
    ->pluck('id')
    ->map(fn ($jobId) => (int) $jobId)
    ->toArray();

$allowedJobIds = array_values(
    array_unique(
        array_merge($allowedJobIds, $ownJobIds)
    )
);

// END: Own Job CV Approval Master Access
        }



        $approvalQuery = AtsCandidateCvApproval::query()
            ->where('organization_id', $organizationId)
            ->whereIn('job_source', ['ats_jobs_only', 'ats_posted_workassist_job'])
            ->where('requested_by', '!=', $user->id);

        if (! $isSuperAdmin) {
            $approvalQuery->whereIn('job_id', $allowedJobIds);
        }

        $approvalJobIds = (clone $approvalQuery)
            ->pluck('job_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $jobCounts = (clone $approvalQuery)
            ->selectRaw('job_id, COUNT(*) as total_count')
            ->groupBy('job_id')
            ->pluck('total_count', 'job_id');

        $pendingCounts = (clone $approvalQuery)
            ->where('status', 'Pending')
            ->selectRaw('job_id, COUNT(*) as total_count')
            ->groupBy('job_id')
            ->pluck('total_count', 'job_id');

        $approvedCounts = (clone $approvalQuery)
            ->where('status', 'Approved')
            ->selectRaw('job_id, COUNT(*) as total_count')
            ->groupBy('job_id')
            ->pluck('total_count', 'job_id');

        $rejectedCounts = (clone $approvalQuery)
            ->where('status', 'Rejected')
            ->selectRaw('job_id, COUNT(*) as total_count')
            ->groupBy('job_id')
            ->pluck('total_count', 'job_id');

        $pipelineMappings = JobPipelineMapping::query()
            ->with('pipeline:id,name,status')
            ->where('organization_id', $organizationId)
            ->whereIn('job_id', $approvalJobIds->all())
            ->where('status', 'active')
            ->get();

        $jobs = JobBasicDetail::query()
            ->with([
                'companyDetail:id,job_basic_detail_id,company_id',
                'companyDetail.company:id,company_code,company_name',
            ])
            ->whereIn('id', $approvalJobIds->all())
            ->get(['id', 'job_title', 'slug'])
            ->map(function ($job) use (
                $approvalQuery,
                $pipelineMappings,
                $jobCounts,
                $pendingCounts,
                $approvedCounts,
                $rejectedCounts
            ) {
                $company = $job->companyDetail?->company;
                $sample = (clone $approvalQuery)
                    ->where('job_id', $job->id)
                    ->first(['job_source']);

                $pipelineMapping = $pipelineMappings
                    ->first(function ($mapping) use ($job, $sample) {
                        return
                            (int) $mapping->job_id === (int) $job->id
                            && $mapping->job_source === ($sample?->job_source ?? null);
                    });

                return [
                    'id' => $job->id,
                    'name' => $job->job_title,
                    'slug' => $job->slug,
                    'pipeline_id' => $pipelineMapping?->pipeline_id,
                    'pipeline_name' => $pipelineMapping?->pipeline?->name,
                    'company' => [
                        'id' => $company?->id,
                        'name' => $company?->company_name,
                        'company_code' => $company?->company_code,
                    ],
                    'cv_approval_count' => (int) ($jobCounts[$job->id] ?? 0),
                    'pending_count' => (int) ($pendingCounts[$job->id] ?? 0),
                    'approved_count' => (int) ($approvedCounts[$job->id] ?? 0),
                    'rejected_count' => (int) ($rejectedCounts[$job->id] ?? 0),
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $statuses = (clone $approvalQuery)
            ->whereNotNull('status')
            ->select('status')
            ->distinct()
            ->orderBy('status')
            ->pluck('status')
            ->map(fn ($status) => [
                'id' => $status,
                'name' => $status,
                'short_code' => strtolower(str_replace(' ', '_', $status)),
            ])
            ->values();

        $requestedByIds = (clone $approvalQuery)
            ->pluck('requested_by')
            ->filter()
            ->unique()
            ->values();

        $requestedBy = User::query()
            ->whereIn('id', $requestedByIds->all())
            ->get(['id', 'first_name', 'last_name', 'email', 'avatar'])
            ->map(fn ($requestedUser) => [
                'id' => $requestedUser->id,
                'name' => trim(($requestedUser->first_name ?? '') . ' ' . ($requestedUser->last_name ?? '')),
                'email' => $requestedUser->email,
                'avatar' => $requestedUser->avatar,
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $internalRecruiterIds = AtsJobInternalRecruiterResponsibility::query()
            ->whereIn('job_basic_detail_id', $approvalJobIds->all())
            ->where('cv_approval', true)
            ->pluck('user_id')
            ->filter()
            ->unique()
            ->values();

        $internalRecruiters = User::query()
            ->whereIn('id', $internalRecruiterIds->all())
            ->get(['id', 'first_name', 'last_name', 'email', 'avatar', 'status'])
            ->map(fn ($internalUser) => [
                'id' => $internalUser->id,
                'name' => trim(($internalUser->first_name ?? '') . ' ' . ($internalUser->last_name ?? '')),
                'email' => $internalUser->email,
                'avatar' => $internalUser->avatar,
                'status' => $internalUser->status,
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $pipelines = $pipelineMappings
            ->filter(fn ($mapping) => $mapping->pipeline)
            ->map(fn ($mapping) => [
                'id' => $mapping->pipeline_id,
                'name' => $mapping->pipeline?->name,
            ])
            ->unique('id')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $candidateSources = (clone $approvalQuery)
            ->whereNotNull('candidate_source')
            ->select('candidate_source')
            ->distinct()
            ->pluck('candidate_source')
            ->map(fn ($source) => [
                'id' => $source,
                'name' => $source === 'ats_candidate' ? 'ATS Candidate' : 'Workassist Candidate',
            ])
            ->values();

        $jobSources = (clone $approvalQuery)
            ->whereNotNull('job_source')
            ->select('job_source')
            ->distinct()
            ->pluck('job_source')
            ->map(fn ($source) => [
                'id' => $source,
                'name' => $source === 'ats_jobs_only'
                    ? 'ATS Jobs Only'
                    : 'ATS Posted Workassist Job',
            ])
            ->values();

        return response()->json(
            data_res(
                200,
                'CV approval master data fetched successfully.',
                [
                    'statuses' => $statuses,
                    'query_raised' => [
    [
        'id' => true,
        'name' => 'Query Raised',
    ],
    [
        'id' => false,
        'name' => 'Query Not Raised',
    ],
],
                    'requested_by' => $requestedBy,
                    'jobs' => $jobs,
                    'pipelines' => $pipelines,
                    'internal_recruiters' => $internalRecruiters,
                    'candidate_sources' => $candidateSources,
                    'job_sources' => $jobSources,
                    'sort_by' => [
                        ['id' => 'new_to_old', 'name' => 'New to Old'],
                        ['id' => 'old_to_new', 'name' => 'Old to New'],
                        ['id' => 'a_to_z', 'name' => 'A to Z'],
                        ['id' => 'z_to_a', 'name' => 'Z to A'],
                    ],
                ]
            ),
            200
        );

    } catch (\Throwable $e) {
        Log::error(
            'CV approval master data error: ' . $e->getMessage(),
            [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]
        );

        return response()->json(
            data_res(
                500,
                Config::get('api_messages.went_wrong'),
                ['error' => $e->getMessage()]
            ),
            500
        );
    }
}
 public function review(Request $request, $approvalId)
{
    DB::beginTransaction();

    try {
        $user = $request->user();
        $organizationId = $user->organization_id ?? 1;

        $isSuperAdmin =
            (int) $user->id === 1
            || $user->hasRole('super-admin');

        $validator = Validator::make($request->all(), [
            'action' => ['required', 'in:Approved,Rejected'],
            'remarks' => ['nullable', 'string'],
            'rejection_reason' => [
                'nullable',
                'string',
                'required_if:action,Rejected',
            ],
        ]);

       if ($validator->fails()) {
    DB::rollBack();

    return response()->json(
        data_res(
            422,
            // Config::get('api_messages.invalid'),
            $validator->errors()->first(),
            $validator->errors()
        ),
        422
    );
}

        /*
        |--------------------------------------------------------------------------
        | CV Approval
        |--------------------------------------------------------------------------
        */

        $cvApproval =
            AtsCandidateCvApproval::query()
                ->where(
                    'id',
                    $approvalId
                )
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->lockForUpdate()
                ->first();

        if (! $cvApproval) {
            DB::rollBack();

            return response()->json(
                data_res(
                    404,
                    'CV approval request not found.',
                    [
                        'cv_approval_id' =>
                            $approvalId,
                    ]
                ),
                404
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Job
        |--------------------------------------------------------------------------
        */

        $job =
            JobBasicDetail::query()
                ->where(
                    'id',
                    $cvApproval->job_id
                )
                ->first();

        if (! $job) {
            DB::rollBack();

            return response()->json(
                data_res(
                    404,
                    'Job associated with this CV approval request was not found.',
                    [
                        'cv_approval_id' =>
                            $cvApproval->id,

                        'job_id' =>
                            $cvApproval->job_id,
                    ]
                ),
                404
            );
        }

        /*
        |--------------------------------------------------------------------------
        | CV Review Permission
        |--------------------------------------------------------------------------
        |
        | Allowed only when:
        |
        | 1. Super Admin
        | OR
        | 2. Login user has cv_approval = true for THIS job.
        |
        | Job creator does NOT get review permission automatically.
        |--------------------------------------------------------------------------
        */

        $hasCvApprovalPermission = AtsJobInternalRecruiterResponsibility::query()
            ->where('job_basic_detail_id', $job->id)
            ->where('user_id', $user->id)
            ->where('cv_approval', true)
            ->exists();
            $isJobCreator =
    (int) $job->recruiter_id === (int) $user->id;

           if (
    ! $isSuperAdmin
    &&
    (
        (int) $cvApproval->requested_by === (int) $user->id
        ||
        (
            ! $isJobCreator
            && ! $hasCvApprovalPermission
        )
    )
) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        403,
                        'You are not authorized to review this CV. Only Super Admin or an internal recruiter with CV approval permission for this job can approve or reject it.',
                        [
                            'cv_approval_id' =>
                                $cvApproval->id,

                            'job_id' =>
                                $job->id,

                            'job_title' =>
                                $job->job_title,

                            'is_super_admin' =>
                                false,

                            'has_cv_approval_permission' =>
                                false,
                        ]
                    ),
                    403
                );
            }
        /*
        |--------------------------------------------------------------------------
        | Already Reviewed
        |--------------------------------------------------------------------------
        */

        if (
             $cvApproval->status !== 'Pending'
            && ! ($cvApproval->status === 'Rejected'
                && $request->action === 'Approved'
                && ($isSuperAdmin || (int) $cvApproval->reviewed_by === (int) $user->id))
        ) {
            DB::rollBack();

            return response()->json(
                data_res(
                    422,
                    'This CV approval request has already been reviewed and cannot be reviewed again.',
                    [
                        'cv_approval_id' =>
                            $cvApproval->id,

                        'current_status' =>
                            $cvApproval->status,

                        'reviewed_by' =>
                            $cvApproval->reviewed_by,

                        'reviewed_at' =>
                            $cvApproval->reviewed_at,
                    ]
                ),
                422
            );
        }

        $auditOldState = [
            'status' =>
                $cvApproval->status,

            'reviewed_by' =>
                $cvApproval->reviewed_by,

            'reviewed_at' =>
                $cvApproval->reviewed_at
                    ? Carbon::parse($cvApproval->reviewed_at)
                        ->format('Y-m-d H:i:s')
                    : null,

            'remarks' =>
                $cvApproval->remarks,

            'rejection_reason' =>
                $cvApproval->rejection_reason,
        ];

        /*
        |--------------------------------------------------------------------------
        | Update CV Approval
        |--------------------------------------------------------------------------
        */

        $cvApproval->status =
            $request->action;

        $cvApproval->reviewed_by =
            $user->id;

        $cvApproval->reviewed_at =
            now();

        $cvApproval->remarks =
            $request->remarks;

        $cvApproval->rejection_reason =
            $request->action === 'Rejected'
                ? $request->rejection_reason
                : null;

        $cvApproval->save();

        /*
        |--------------------------------------------------------------------------
        | Auto Assign Approved Candidate To Job Pipeline
        |--------------------------------------------------------------------------
        |
        | ONLY Approved CV:
        |
        | Job
        |   ↓
        | JobPipelineMapping
        |   ↓
        | Assigned Pipeline
        |   ↓
        | First ACTIVE + REQUIRED stage
        |   ↓
        | CandidatePipelineMapping
        |
        | Rejected CV:
        | No pipeline mapping will be created.
        |--------------------------------------------------------------------------
        */

        if (
            $request->action ===
            'Approved'
        ) {

            /*
            |--------------------------------------------------------------------------
            | Get Pipeline Assigned To Exact Job
            |--------------------------------------------------------------------------
            |
            | Pipeline does NOT come from ats_job_basic_details.
            | It comes from ats_job_pipeline_mappings.
            |--------------------------------------------------------------------------
            */

            $jobPipelineMapping =
                JobPipelineMapping::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'job_id',
                        $job->id
                    )
                    ->where(
                        'job_source',
                        $cvApproval->job_source
                    )
                    ->where(
                        'status',
                        'active'
                    )
                    ->lockForUpdate()
                    ->first();

            if (! $jobPipelineMapping) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'No active pipeline is aligned with this job. Please align a pipeline before approving the candidate CV.',
                        [
                            'cv_approval_id' =>
                                $cvApproval->id,

                            'job_id' =>
                                $job->id,

                            'job_source' =>
                                $cvApproval->job_source,
                        ]
                    ),
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Validate Assigned Pipeline
            |--------------------------------------------------------------------------
            */

            $pipeline =
                \App\Models\Pipeline\Pipeline::query()
                    ->where(
                        'id',
                        $jobPipelineMapping
                            ->pipeline_id
                    )
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'status',
                        'active'
                    )
                    ->first();

            if (! $pipeline) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'The pipeline aligned with this job is inactive or not available.',
                        [
                            'job_id' =>
                                $job->id,

                            'pipeline_id' =>
                                $jobPipelineMapping
                                    ->pipeline_id,
                        ]
                    ),
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | First Active Required Stage
            |--------------------------------------------------------------------------
            |
            | Requirement:
            |
            | Candidate must automatically enter the FIRST stage
            | where:
            |
            | status      = active
            | is_required = true
            |
            | sorted by sort_order ASC.
            |--------------------------------------------------------------------------
            */

            $firstRequiredStage =
                \App\Models\Pipeline\PipelineStage::query()
                    ->where(
                        'pipeline_id',
                        $pipeline->id
                    )
                    ->where(
                        'status',
                        'active'
                    )
                    ->where(
                        'is_required',
                        true
                    )
                    ->orderBy(
                        'sort_order',
                        'asc'
                    )
                    ->first();

            if (! $firstRequiredStage) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'No active required stage found in the pipeline aligned with this job.',
                        [
                            'job_id' =>
                                $job->id,

                            'pipeline_id' =>
                                $pipeline->id,
                        ]
                    ),
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Existing Candidate Pipeline Mapping Check
            |--------------------------------------------------------------------------
            |
            | Same candidate + same job should never create duplicate mapping.
            |--------------------------------------------------------------------------
            */

            $candidateMappingQuery =
                \App\Models\Candidates\CandidatePipelineMapping::query()
                    ->where(
                        'candidate_source',
                        $cvApproval
                            ->candidate_source
                    )
                    ->where(
                        'job_source',
                        $cvApproval
                            ->job_source
                    )
                    ->where(
                        'job_id',
                        $job->id
                    )
                    ->whereNull(
                        'external_job_id'
                    );

            /*
            |--------------------------------------------------------------------------
            | ATS Candidate
            |--------------------------------------------------------------------------
            */

            if (
                $cvApproval->candidate_source ===
                'ats_candidate'
            ) {
                $candidateMappingQuery
                    ->where(
                        'candidate_id',
                        $cvApproval
                            ->candidate_id
                    )
                    ->whereNull(
                        'external_candidate_id'
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Workassist Candidate
            |--------------------------------------------------------------------------
            */

            if (
                $cvApproval->candidate_source ===
                'workassist_candidate'
            ) {
                $candidateMappingQuery
                    ->whereNull(
                        'candidate_id'
                    )
                    ->where(
                        'external_candidate_id',
                        $cvApproval
                            ->external_candidate_id
                    );
            }

            $candidatePipelineMapping =
                $candidateMappingQuery
                    ->lockForUpdate()
                    ->first();

            /*
            |--------------------------------------------------------------------------
            | Create Candidate Pipeline Mapping
            |--------------------------------------------------------------------------
            |
            | Existing mapping:
            | Do NOT create duplicate.
            | Do NOT reset/move existing candidate.
            |
            | New mapping:
            | Automatically add to first required stage.
            |--------------------------------------------------------------------------
            */

            if (! $candidatePipelineMapping) {

                $candidatePipelineMapping =
                    \App\Models\Candidates\CandidatePipelineMapping::create([
                        /*
                        |--------------------------------------------------------------------------
                        | Candidate
                        |--------------------------------------------------------------------------
                        */

                        'candidate_source' =>
                            $cvApproval
                                ->candidate_source,

                        'candidate_id' =>
                            $cvApproval
                                ->candidate_source ===
                                'ats_candidate'
                                    ? $cvApproval
                                        ->candidate_id
                                    : null,

                        'external_candidate_id' =>
                            $cvApproval
                                ->candidate_source ===
                                'workassist_candidate'
                                    ? $cvApproval
                                        ->external_candidate_id
                                    : null,

                        /*
                        |--------------------------------------------------------------------------
                        | Job
                        |--------------------------------------------------------------------------
                        */

                        'job_source' =>
                            $cvApproval
                                ->job_source,

                        'job_id' =>
                            $job->id,

                        /*
                        |--------------------------------------------------------------------------
                        | ATS-created jobs use local job_id.
                        |
                        | Same structure as manual pipeline assignment.
                        |--------------------------------------------------------------------------
                        */

                        'external_job_id' =>
                            null,

                        /*
                        |--------------------------------------------------------------------------
                        | Pipeline
                        |--------------------------------------------------------------------------
                        */

                        'pipeline_id' =>
                            $pipeline->id,

                        'pipeline_stage_id' =>
                            $firstRequiredStage
                                ->id,

                        'stage' =>
                            $firstRequiredStage
                                ->slug,

                        'status' =>
                            'active',

                        'created_by' =>
                            $user->id,
                    ]);

                /*
                |--------------------------------------------------------------------------
                | Candidate Activity
                |--------------------------------------------------------------------------
                |
                | Same activity as manual candidate pipeline assignment.
                |--------------------------------------------------------------------------
                */

                \App\Services\CandidateActivityLogger::log(
                    $candidatePipelineMapping,
                    'candidate_mapped',
                    'Candidate added to pipeline',
                    'Candidate was mapped to the job pipeline.',
                    [
                        'pipeline_stage_id' =>
                            $firstRequiredStage
                                ->id,

                        'to_stage_id' =>
                            $firstRequiredStage
                                ->id,

                        'actor_id' =>
                            $user->id,

                        'metadata' => [
                            'stage_name' =>
                                $firstRequiredStage
                                    ->name,

                            'stage_slug' =>
                                $firstRequiredStage
                                    ->slug,

                            'job_source' =>
                                $candidatePipelineMapping
                                    ->job_source,
                        ],
                    ]
                               );
            }

   // Create or synchronize approved ATS application.
app(CandidateApplicationService::class)->sync(
    $candidatePipelineMapping,
    $cvApproval
);

} elseif (
    $request->action === 'Rejected'
) {

    // Rejected CV application without pipeline assignment.
    app(CandidateApplicationService::class)->syncRejectedCv(
        $cvApproval
    );
}

$auditNewState = [
            'status' =>
                $cvApproval->status,

            'reviewed_by' =>
                $cvApproval->reviewed_by,

            'reviewed_at' =>
                $cvApproval->reviewed_at
                    ? Carbon::parse($cvApproval->reviewed_at)
                        ->format('Y-m-d H:i:s')
                    : null,

            'remarks' =>
                $cvApproval->remarks,

            'rejection_reason' =>
                $cvApproval->rejection_reason,
        ];

        $auditChangedFields = [];

        foreach ($auditNewState as $field => $newValue) {
            $oldValue = $auditOldState[$field] ?? null;

            if ($oldValue !== $newValue) {
                $auditChangedFields[$field] = [
                    'old' => $oldValue,
                    'new' => $newValue,
                ];
            }
        }

        if (! empty($auditChangedFields)) {
            AuditLogService::log(
                module: 'cv_approvals',
                entityType: 'cv_approval',
                entityId: $cvApproval->id,
                action: 'updated',
                actor: $user,
                data: [
                    'cv_approval' => [
                        'id' => $cvApproval->id,
                        'job_id' => $cvApproval->job_id,
                        'job_source' => $cvApproval->job_source,
                        'external_job_id' => $cvApproval->external_job_id,
                        'candidate_source' => $cvApproval->candidate_source,
                        'candidate_id' => $cvApproval->candidate_id,
                        'external_candidate_id' => $cvApproval->external_candidate_id,
                    ],
                    'changed_fields' => $auditChangedFields,
                ],
                organizationId: $organizationId
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Commit
        |--------------------------------------------------------------------------
        */

        DB::commit();

        /*
        |--------------------------------------------------------------------------
        | CV Approval Review Notification
        |--------------------------------------------------------------------------
        */

        if (
            $cvApproval->requested_by
            &&
            (int) $cvApproval->requested_by !==
            (int) $user->id
        ) {
            $isCvApproved =
                $request->action ===
                'Approved';

            AtsNotificationService::send(
                userId:
                    (int) $cvApproval->requested_by,

                module:
                    'approvals',

                process:
                    'candidate_cv_approval',

                type:
                    $isCvApproved
                        ? 'candidate_cv_approved'
                        : 'candidate_cv_rejected',

                title:
                    $isCvApproved
                        ? 'Candidate CV Approved'
                        : 'Candidate CV Rejected',

                message:
                    $isCvApproved
                        ? 'Candidate CV has been approved and added to the job pipeline.'
                        : 'Candidate CV has been rejected.',

                entityType:
                    'cv_approval',

                entityId:
                    (int) $cvApproval->id,

                data: [
                    'cv_approval_id' =>
                        (int) $cvApproval->id,

                    'candidate_source' =>
                        $cvApproval->candidate_source,

                    'candidate_id' =>
                        $cvApproval->candidate_id
                            ? (int) $cvApproval->candidate_id
                            : null,

                    'external_candidate_id' =>
                        $cvApproval->external_candidate_id
                            ? (int) $cvApproval->external_candidate_id
                            : null,

                    'job_id' =>
                        (int) $cvApproval->job_id,

                    'external_job_id' =>
                        $cvApproval->external_job_id
                            ? (int) $cvApproval->external_job_id
                            : null,

                    'job_source' =>
                        $cvApproval->job_source,

                    'status' =>
                        $cvApproval->status,

                    'reviewed_by' =>
                        (int) $user->id,

                    'remarks' =>
                        $cvApproval->remarks,

                    'rejection_reason' =>
                        $cvApproval->rejection_reason,
                ],

                redirectData:
                    $isCvApproved
                        ? [
                            'module' =>
                                'pipeline',

                            'screen' =>
                                'pipeline_board',

                            'cv_approval_id' =>
                                (int) $cvApproval->id,

                            'candidate_source' =>
                                $cvApproval->candidate_source,

                            'candidate_id' =>
                                $cvApproval->candidate_id
                                    ? (int) $cvApproval->candidate_id
                                    : null,

                            'external_candidate_id' =>
                                $cvApproval->external_candidate_id
                                    ? (int) $cvApproval->external_candidate_id
                                    : null,

                            'job_id' =>
                                (int) $cvApproval->job_id,

                            'external_job_id' =>
                                $cvApproval->external_job_id
                                    ? (int) $cvApproval->external_job_id
                                    : null,

                            'job_source' =>
                                $cvApproval->job_source,

                            'pipeline_id' =>
                                isset($candidatePipelineMapping)
                                    && $candidatePipelineMapping
                                    ? (int) $candidatePipelineMapping->pipeline_id
                                    : null,

                            'pipeline_stage_id' =>
                                isset($candidatePipelineMapping)
                                    && $candidatePipelineMapping
                                    ? (int) $candidatePipelineMapping->pipeline_stage_id
                                    : null,
                        ]
                        : [
                            'module' =>
                                'approvals',

                            'screen' =>
                                'candidate_cv_approval',

                            'cv_approval_id' =>
                                (int) $cvApproval->id,

                            'candidate_source' =>
                                $cvApproval->candidate_source,

                            'candidate_id' =>
                                $cvApproval->candidate_id
                                    ? (int) $cvApproval->candidate_id
                                    : null,

                            'external_candidate_id' =>
                                $cvApproval->external_candidate_id
                                    ? (int) $cvApproval->external_candidate_id
                                    : null,

                            'job_id' =>
                                (int) $cvApproval->job_id,

                            'external_job_id' =>
                                $cvApproval->external_job_id
                                    ? (int) $cvApproval->external_job_id
                                    : null,

                            'job_source' =>
                                $cvApproval->job_source,

                            'tab' =>
                                'cv_approval',
                        ],

                organizationId:
                    $organizationId,

                createdBy:
                    (int) $user->id
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Response
        |--------------------------------------------------------------------------
        */

        $cvApproval =
            $cvApproval
                ->fresh()
                ->load([
                    'candidate',
                    'job',
                    'requester:id,first_name,last_name,email',
                    'reviewer:id,first_name,last_name,email',
                ]);

        return response()->json(
            data_res(
                200,
                $request->action === 'Approved'
                    ? 'Candidate CV approved successfully.'
                    : 'Candidate CV rejected successfully.',
                [
                    'cv_approval_id' =>
                        $cvApproval->id,

                    'status' =>
                        $cvApproval->status,

                    'can_assign_to_pipeline' =>
                        $cvApproval->status ===
                        'Approved',

                    'candidate' => [
                        'candidate_source' =>
                            $cvApproval
                                ->candidate_source,

                        'candidate_id' =>
                            $cvApproval
                                ->candidate_id,

                        'external_candidate_id' =>
                            $cvApproval
                                ->external_candidate_id,

                        'name' =>
                            $cvApproval
                                ->candidate
                                ?->full_name,
                    ],

                    'job' => [
                        'job_id' =>
                            $cvApproval
                                ->job_id,

                        'external_job_id' =>
                            $cvApproval
                                ->external_job_id,

                        'job_source' =>
                            $cvApproval
                                ->job_source,

                        'job_title' =>
                            $cvApproval
                                ->job
                                ?->job_title,
                    ],

                    'reviewed_by' =>
                        $cvApproval->reviewer
                            ? [
                                'id' =>
                                    $cvApproval
                                        ->reviewer
                                        ->id,

                                'name' =>
                                    trim(
                                        ($cvApproval
                                            ->reviewer
                                            ->first_name ?? '')
                                        .
                                        ' '
                                        .
                                        ($cvApproval
                                            ->reviewer
                                            ->last_name ?? '')
                                    ),

                                'email' =>
                                    $cvApproval
                                        ->reviewer
                                        ->email,
                            ]
                            : null,

                    'reviewed_at' =>
                        $cvApproval
                            ->reviewed_at,

                    'remarks' =>
                        $cvApproval
                            ->remarks,

                    'rejection_reason' =>
                        $cvApproval
                            ->rejection_reason,
                ]
            ),
            200
        );

    } catch (\Throwable $e) {
        DB::rollBack();

        Log::error(
            'Candidate CV review error: ' .
            $e->getMessage(),
            [
                'cv_approval_id' =>
                    $approvalId,

                'action' =>
                    $request->action
                    ?? null,

                'line' =>
                    $e->getLine(),

                'file' =>
                    $e->getFile(),
            ]
        );

        return response()->json(
            data_res(
                500,
                Config::get(
                    'api_messages.went_wrong'
                ),
                [
                    'error' =>
                        $e->getMessage(),
                ]
            ),
            500
        );
    }
}

public function requestApproval(Request $request)
{
    DB::beginTransaction();

    try {
        $user = $request->user();

        $organizationId =
            $user->organization_id
            ?? 1;

        /*
        |--------------------------------------------------------------------------
        | Super Admin
        |--------------------------------------------------------------------------
        */

        $isSuperAdmin =
            (int) $user->id === 1
            ||
            $user->hasRole('super-admin');

        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        |
        | CV Approval belongs only to ATS-created jobs:
        |
        | ats_jobs_only
        | ats_posted_workassist_job
        |
        |--------------------------------------------------------------------------
        */

        $validator =
            Validator::make(
                $request->all(),
                [
                    'job_source' => [
                        'required',
                        'in:ats_jobs_only,ats_posted_workassist_job',
                    ],

                    'job_id' => [
                        'required',
                        'integer',
                        'exists:ats_job_basic_details,id',
                    ],

                    'candidate_source' => [
                        'required',
                        'in:ats_candidate,workassist_candidate',
                    ],

                    'candidate_id' => [
                        'nullable',
                        'integer',
                    ],

                    'external_candidate_id' => [
                        'nullable',
                        'integer',
                    ],
                ]
            );

        /*
        |--------------------------------------------------------------------------
        | Candidate Source Validation
        |--------------------------------------------------------------------------
        */

        $validator->after(
            function ($validator) use ($request) {

                /*
                |--------------------------------------------------------------------------
                | ATS Candidate
                |--------------------------------------------------------------------------
                */

                if (
                    $request->candidate_source ===
                    'ats_candidate'
                    &&
                    ! $request->filled(
                        'candidate_id'
                    )
                ) {
                    $validator
                        ->errors()
                        ->add(
                            'candidate_id',
                            'Candidate ID is required for ATS candidate.'
                        );
                }

                /*
                |--------------------------------------------------------------------------
                | Workassist Candidate
                |--------------------------------------------------------------------------
                */

                if (
                    $request->candidate_source ===
                    'workassist_candidate'
                    &&
                    ! $request->filled(
                        'external_candidate_id'
                    )
                ) {
                    $validator
                        ->errors()
                        ->add(
                            'external_candidate_id',
                            'External candidate ID is required for Workassist candidate.'
                        );
                }
            }
        );

        // if ($validator->fails()) {
        //     DB::rollBack();

        //     return response()->json(
        //         data_res(
        //             201,
        //             Config::get(
        //                 'api_messages.invalid'
        //             ),
        //             $validator->errors()
        //         ),
        //         201
        //     );
        // }
       if ($validator->fails()) {
    DB::rollBack();

    return response()->json(
        data_res(
            422,
            $validator->errors()->first(),
            $validator->errors()
        ),
        422
    );
}

        /*
        |--------------------------------------------------------------------------
        | Get ATS Job
        |--------------------------------------------------------------------------
        */

        $job =
            JobBasicDetail::query()
                ->where(
                    'id',
                    $request->job_id
                )
                ->first();

        if (! $job) {
            DB::rollBack();

            return response()->json(
                data_res(
                    404,
                    'ATS job not found.',
                    [
                        'job_id' =>
                            $request->job_id,
                    ]
                ),
                404
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Request Permission
        |--------------------------------------------------------------------------
        |
        | Candidate CV can be sent for approval by:
        |
        | 1. Super Admin
        | 2. Job Creator
        | 3. Logged-in user having sourcing = true for THIS job
        |
        | First take login user ID and match it with the exact job responsibility.
        |
        |--------------------------------------------------------------------------
        */

        $loginUserId =
            (int) $user->id;

        /*
        |--------------------------------------------------------------------------
        | Job Creator Check
        |--------------------------------------------------------------------------
        */

        $isJobCreator =
            (int) $job->recruiter_id ===
            $loginUserId;

        /*
        |--------------------------------------------------------------------------
        | Sourcing Permission Check
        |--------------------------------------------------------------------------
        |
        | Permission is checked from job responsibility only:
        |
        | job_basic_detail_id = current job
        | user_id             = login user
        | sourcing            = true
        |
        | Company internal owner mapping is NOT involved here.
        |
        |--------------------------------------------------------------------------
        */

        $hasSourcingPermission =
            AtsJobInternalRecruiterResponsibility::query()
                ->where(
                    'job_basic_detail_id',
                    $job->id
                )
                ->where(
                    'user_id',
                    $loginUserId
                )
                ->where(
                    'sourcing',
                    true
                )
                ->exists();

        /*
        |--------------------------------------------------------------------------
        | Final Permission
        |--------------------------------------------------------------------------
        */

        if (
            ! $isSuperAdmin
            &&
            ! $isJobCreator
            &&
            ! $hasSourcingPermission
        ) {
            DB::rollBack();

            return response()->json(
                data_res(
                    403,
                    'You are not authorized to send a candidate for CV approval for this job. Only Super Admin, the job creator, or an internal recruiter with sourcing permission for this job can perform this action.',
                    [
                        'job_id' =>
                            $job->id,

                        'job_title' =>
                            $job->job_title,

                        'user_id' =>
                            $loginUserId,

                        'is_job_creator' =>
                            $isJobCreator,

                        'is_super_admin' =>
                            $isSuperAdmin,

                        'has_sourcing_permission' =>
                            $hasSourcingPermission,
                    ]
                ),
                403
            );
        }
        // CV approval requests are allowed only for active jobs.
if ((int) $job->status_id !== 26) {

    DB::rollBack();

    return response()->json(
        data_res(
            422,
            'CV approval can only be requested for an active job.',
            [
                'job_id' => $job->id,
                'job_title' => $job->job_title,
                'status_id' => $job->status_id,
            ]
        ),
        422
    );
}

        /*
        |--------------------------------------------------------------------------
        | Validate Job Source
        |--------------------------------------------------------------------------
        */

        $jobMapping =
            AtsJobMapping::query()
                ->where(
                    'ats_job_id',
                    $job->id
                )
                ->where(
                    'external_platform',
                    'workassist'
                )
                ->where(
                    'sync_status',
                    'published'
                )
                ->whereNotNull(
                    'external_job_id'
                )
                ->first();

        /*
        |--------------------------------------------------------------------------
        | ATS Posted Workassist Job
        |--------------------------------------------------------------------------
        */

        if (
            $request->job_source ===
            'ats_posted_workassist_job'
            &&
            ! $jobMapping
        ) {
            DB::rollBack();

            return response()->json(
                data_res(
                    422,
                    'The selected job is not an ATS posted Workassist job.',
                    [
                        'job_id' =>
                            $job->id,

                        'job_source' =>
                            $request->job_source,
                    ]
                ),
                422
            );
        }

        /*
        |--------------------------------------------------------------------------
        | ATS Only Job
        |--------------------------------------------------------------------------
        */

        if (
            $request->job_source ===
            'ats_jobs_only'
            &&
            $jobMapping
        ) {
            DB::rollBack();

            return response()->json(
                data_res(
                    422,
                    'The selected job is posted on Workassist. Please use ats_posted_workassist_job as job source.',
                    [
                        'job_id' =>
                            $job->id,

                        'workassist_job_id' =>
                            $jobMapping
                                ->external_job_id,
                    ]
                ),
                422
            );
        }

        /*
        |--------------------------------------------------------------------------
        | External Job ID
        |--------------------------------------------------------------------------
        */

        $externalJobId =
            $jobMapping
                ? $jobMapping
                    ->external_job_id
                : null;

   /*
|--------------------------------------------------------------------------
| ATS Candidate Validation
|--------------------------------------------------------------------------
*/

$candidate = null;

if (
    $request->candidate_source ===
    'ats_candidate'
) {
    $candidate =
        Candidate::query()
            ->where(
                'id',
                $request->candidate_id
            )
            ->where(
                'organization_id',
                $organizationId
            )
            ->first();

    if (! $candidate) {
        DB::rollBack();

        return response()->json(
            data_res(
                404,
                'ATS candidate not found.',
                [
                    'candidate_id' =>
                        $request->candidate_id,
                ]
            ),
            404
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Candidate DOB Validation
    |--------------------------------------------------------------------------
    */

  if (blank($candidate->date_of_birth)) {
    DB::rollBack();

    return response()->json(
        data_res(
            422,
            'DOB is required before sending approval.',
            [
                'date_of_birth' => [
                    'DOB is required before sending approval.'
                ]
            ]
        ),
        422
    );
}
}

/*
|--------------------------------------------------------------------------
| Workassist Candidate Validation
|--------------------------------------------------------------------------
*/

        if (
            $request->candidate_source ===
            'workassist_candidate'
        ) {
            $visibleUserIds =
                method_exists(
                    $user,
                    'visibleUserIds'
                )
                    ? $user->visibleUserIds()
                    : [$user->id];

            /*
            |--------------------------------------------------------------------------
            | Workassist Recruiter Mapping
            |--------------------------------------------------------------------------
            */

            $externalRecruiterIds =
                AtsUserRecruiterMapping::query()
                    ->whereIn(
                        'ats_user_id',
                        $visibleUserIds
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
                    ->toArray();

            if (
                empty(
                    $externalRecruiterIds
                )
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        403,
                        'Workassist recruiter mapping not found for this ATS user.',
                        null
                    ),
                    403
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Verify Workassist Candidate
            |--------------------------------------------------------------------------
            */

            $candidateCheckResponse =
                Http::withHeaders([
                    'authkey' =>
                        env(
                            'WORKASSIST_ATS_AUTH_KEY',
                            'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                        ),

                    'Accept' =>
                        'application/json',
                ])
                    ->post(
                        rtrim(
                            env(
                                'WORKASSIST_API_URL'
                            ),
                            '/'
                        )
                        .
                        '/api/v1/ats/check-job-candidate-access',
                        [
                            'external_candidate_id' =>
                                $request
                                    ->external_candidate_id,

                            'external_recruiter_ids' =>
                                $externalRecruiterIds,

                            'check_job' =>
                                false,

                            'check_candidate' =>
                                true,
                        ]
                    );

            if (
                ! $candidateCheckResponse
                    ->successful()
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        500,
                        'Unable to verify Workassist candidate access.',
                        [
                            'workassist_response' =>
                                $candidateCheckResponse
                                    ->json(),
                        ]
                    ),
                    500
                );
            }

            $candidateCheckData =
                $candidateCheckResponse
                    ->json();

            if (
                (
                    $candidateCheckData[
                        'status'
                    ]
                    ?? null
                ) != 200
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        $candidateCheckData[
                            'status'
                        ]
                        ?? 403,

                        $candidateCheckData[
                            'message'
                        ]
                        ?? 'You are not authorized to manage this Workassist candidate.',

                        $candidateCheckData[
                            'data'
                        ]
                        ?? null
                    ),
                    $candidateCheckData[
                        'status'
                    ]
                    ?? 403
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Existing CV Approval Check
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | Same Candidate + Same Job
        | can have ONLY ONE CV approval request.
        |
        | Existing status can be:
        |
        | Pending
        | Approved
        | Rejected
        |
        | In ALL cases another request for same candidate + same job
        | is NOT allowed.
        |
        | Same candidate + DIFFERENT job is allowed.
        |
        |--------------------------------------------------------------------------
        */
/*
|--------------------------------------------------------------------------
| Candidate Ownership Validation
|--------------------------------------------------------------------------
*/

try {
    $ownership = app(CandidateOwnershipService::class)->resolve(
        (int) $organizationId,
        (int) $job->id,
        (string) $request->candidate_source,
        (int) (
            $request->candidate_source === 'ats_candidate'
                ? $request->candidate_id
                : $request->external_candidate_id
        ),
        (int) $user->id
    );

} catch (\Illuminate\Validation\ValidationException $e) {

    DB::rollBack();

    return response()->json(
        data_res(
            422,
            collect($e->errors())->flatten()->first(),
            $e->errors()
        ),
        422
    );
}
        $existingQuery =
            AtsCandidateCvApproval::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'job_id',
                    $job->id
                )
                ->where(
                    'candidate_source',
                    $request->candidate_source
                );

        /*
        |--------------------------------------------------------------------------
        | ATS Candidate Existing Check
        |--------------------------------------------------------------------------
        */

        if (
            $request->candidate_source ===
            'ats_candidate'
        ) {
            $existingQuery
                ->where(
                    'candidate_id',
                    $request->candidate_id
                );
        }

        /*
        |--------------------------------------------------------------------------
        | Workassist Candidate Existing Check
        |--------------------------------------------------------------------------
        */

        if (
            $request->candidate_source ===
            'workassist_candidate'
        ) {
            $existingQuery
                ->where(
                    'external_candidate_id',
                    $request
                        ->external_candidate_id
                );
        }

       $existingApproval =
    $existingQuery
        ->where('status', '!=', 'Rejected')
        ->orderByDesc('id')
        ->lockForUpdate()
        ->first();

        /*
        |--------------------------------------------------------------------------
        | Duplicate Request Block
        |--------------------------------------------------------------------------
        |
        | Pending  -> cannot request again
| Approved -> cannot request again
| Rejected -> can request again
        |
        |--------------------------------------------------------------------------
        */

        if ($existingApproval) {
            DB::rollBack();

            $existingStatus =
                $existingApproval->status;

            if (
                $existingStatus ===
                'Pending'
            ) {
                $duplicateMessage =
                    'This candidate CV is already pending for approval for this job.';
            } elseif (
                $existingStatus ===
                'Approved'
            ) {
                $duplicateMessage =
                    'This candidate CV is already approved for this job and cannot be sent for approval again.';
            } elseif (
                $existingStatus ===
                'Rejected'
            ) {
                $duplicateMessage =
                    'This candidate CV has already been rejected for this job and cannot be sent for approval again.';
            } else {
                $duplicateMessage =
                    'This candidate has already been sent for CV approval for this job.';
            }

            return response()->json(
                data_res(
                    422,
                    $duplicateMessage,
                    [
                        'cv_approval_id' =>
                            $existingApproval
                                ->id,

                        'status' =>
                            $existingApproval
                                ->status,

                        'job_id' =>
                            $existingApproval
                                ->job_id,

                        'external_job_id' =>
                            $existingApproval
                                ->external_job_id,

                        'job_source' =>
                            $existingApproval
                                ->job_source,

                        'candidate_source' =>
                            $existingApproval
                                ->candidate_source,

                        'candidate_id' =>
                            $existingApproval
                                ->candidate_id,

                        'external_candidate_id' =>
                            $existingApproval
                                ->external_candidate_id,

                        'can_request_again_for_same_job' =>
                            false,

                        'can_request_for_other_job' =>
                            true,

                        'can_assign_to_pipeline' =>
                            $existingApproval
                                ->status ===
                            'Approved',
                    ]
                ),
                422
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Current India Time
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | Do not use plain now() here.
        |
        | Example:
        | Actual request = 11:52 AM
        | DB requested_at = 2026-08-29 11:52:xx
        |--------------------------------------------------------------------------
        */

        $requestedAt =
            Carbon::now(
                'Asia/Kolkata'
            )->format(
                'Y-m-d H:i:s'
            );

        /*
        |--------------------------------------------------------------------------
        | Create CV Approval Request
        |--------------------------------------------------------------------------
        */

        $cvApproval =
            AtsCandidateCvApproval::create([
                'organization_id' =>
                    $organizationId,

                /*
                |--------------------------------------------------------------------------
                | Candidate
                |--------------------------------------------------------------------------
                */

                'candidate_source' =>
                    $request
                        ->candidate_source,

                'candidate_id' =>
                    $request
                        ->candidate_source ===
                        'ats_candidate'
                            ? $request
                                ->candidate_id
                            : null,

                'external_candidate_id' =>
                    $request
                        ->candidate_source ===
                        'workassist_candidate'
                            ? $request
                                ->external_candidate_id
                            : null,

                /*
                |--------------------------------------------------------------------------
                | Job
                |--------------------------------------------------------------------------
                */

                'job_source' =>
                    $request
                        ->job_source,

                'job_id' =>
                    $job->id,

                'external_job_id' =>
                    $externalJobId,

                /*
                |--------------------------------------------------------------------------
                | Status
                |--------------------------------------------------------------------------
                */

                'status' =>
                    'Pending',

                /*
                |--------------------------------------------------------------------------
                | Requested By
                |--------------------------------------------------------------------------
                */

                'requested_by' =>
                    $user->id,

                /*
                |--------------------------------------------------------------------------
                | Exact India Request Time
                |--------------------------------------------------------------------------
                */

                'requested_at' =>
                    $requestedAt,
                    'candidate_ownership_days' =>
    $ownership['candidate_ownership_days'],

'ownership_expires_at' =>
    $ownership['ownership_expires_at']
        ->format('Y-m-d H:i:s'),

                /*
                |--------------------------------------------------------------------------
                | Review
                |--------------------------------------------------------------------------
                */

                'reviewed_by' =>
                    null,

                'reviewed_at' =>
                    null,

                'remarks' =>
                    null,

                'rejection_reason' =>
                    null,
            ]);
            // Create or update ATS application with Under Review status.

app(CandidateApplicationService::class)
    ->syncPendingCv($cvApproval);

        AuditLogService::log(
            module: 'cv_approvals',
            entityType: 'cv_approval',
            entityId: $cvApproval->id,
            action: 'created',
            actor: $user,
            data: [
                'cv_approval' => [
                    'id' => $cvApproval->id,
                    'status' => $cvApproval->status,
                    'candidate_source' => $cvApproval->candidate_source,
                    'candidate_id' => $cvApproval->candidate_id,
                    'external_candidate_id' => $cvApproval->external_candidate_id,
                    'job_source' => $cvApproval->job_source,
                    'job_id' => $cvApproval->job_id,
                    'external_job_id' => $cvApproval->external_job_id,
                    'requested_by' => $cvApproval->requested_by,
                    'requested_at' => $cvApproval->requested_at
                        ? Carbon::parse($cvApproval->requested_at)
                            ->format('Y-m-d H:i:s')
                        : null,
                ],
            ],
            organizationId: $organizationId
        );

        /*
        |--------------------------------------------------------------------------
        | Commit
        |--------------------------------------------------------------------------
        */

        DB::commit();

        /*
        |--------------------------------------------------------------------------
        | CV Approval Request Notification
        |--------------------------------------------------------------------------
        */

        $cvApprovalNotificationUserIds =
            AtsJobInternalRecruiterResponsibility::query()
                ->where(
                    'job_basic_detail_id',
                    $job->id
                )
                ->where(
                    'cv_approval',
                    true
                )
                ->pluck(
                    'user_id'
                )
                ->filter()
                ->map(
                    fn ($userId) =>
                        (int) $userId
                );

        $cvApprovalSuperAdminUserIds =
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
                ->filter()
                ->map(
                    fn ($userId) =>
                        (int) $userId
                );

        $cvApprovalNotificationUserIds =
            $cvApprovalNotificationUserIds
                ->merge(
                    $cvApprovalSuperAdminUserIds
                )
                ->filter(
                    fn ($userId) =>
                        (int) $userId
                        !==
                        (int) $user->id
                )
                ->unique()
                ->values()
                ->all();

        if (
            ! empty(
                $cvApprovalNotificationUserIds
            )
        ) {
            AtsNotificationService::sendToUsers(
                userIds:
                    $cvApprovalNotificationUserIds,

                module:
                    'approvals',

                process:
                    'candidate_cv_approval',

                type:
                    'candidate_cv_approval_requested',

                title:
                    'Candidate CV Approval Requested',

                message:
                    'Candidate CV approval has been requested for job "' .
                    $job->job_title .
                    '".',

                entityType:
                    'cv_approval',

                entityId:
                    (int) $cvApproval->id,

                data: [
                    'cv_approval_id' =>
                        (int) $cvApproval->id,

                    'candidate_source' =>
                        $cvApproval->candidate_source,

                    'candidate_id' =>
                        $cvApproval->candidate_id
                            ? (int) $cvApproval->candidate_id
                            : null,

                    'external_candidate_id' =>
                        $cvApproval->external_candidate_id
                            ? (int) $cvApproval->external_candidate_id
                            : null,

                    'job_id' =>
                        (int) $cvApproval->job_id,

                    'external_job_id' =>
                        $cvApproval->external_job_id
                            ? (int) $cvApproval->external_job_id
                            : null,

                    'job_source' =>
                        $cvApproval->job_source,

                    'job_title' =>
                        $job->job_title,

                    'requested_by' =>
                        (int) $user->id,
                ],

                redirectData: [
                    'module' =>
                        'approvals',

                    'screen' =>
                        'candidate_cv_approval',

                    'cv_approval_id' =>
                        (int) $cvApproval->id,

                    'candidate_source' =>
                        $cvApproval->candidate_source,

                    'candidate_id' =>
                        $cvApproval->candidate_id
                            ? (int) $cvApproval->candidate_id
                            : null,

                    'external_candidate_id' =>
                        $cvApproval->external_candidate_id
                            ? (int) $cvApproval->external_candidate_id
                            : null,

                    'job_id' =>
                        (int) $cvApproval->job_id,

                    'external_job_id' =>
                        $cvApproval->external_job_id
                            ? (int) $cvApproval->external_job_id
                            : null,

                    'job_source' =>
                        $cvApproval->job_source,

                    'tab' =>
                        'cv_approval',
                ],

                organizationId:
                    $organizationId,

                createdBy:
                    (int) $user->id
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Fresh Data
        |--------------------------------------------------------------------------
        */

        $cvApproval =
            $cvApproval
                ->fresh()
                ->load([
                    'candidate',

                    'job',

                    'requester:id,first_name,last_name,email',
                ]);

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'Candidate CV sent for approval successfully.',
                [
                    'cv_approval_id' =>
                        $cvApproval->id,

                    'status' =>
                        $cvApproval->status,

                    /*
                    |--------------------------------------------------------------------------
                    | Candidate cannot be assigned until Approved
                    |--------------------------------------------------------------------------
                    */

                    'can_assign_to_pipeline' =>
                        false,

                    /*
                    |--------------------------------------------------------------------------
                    | Candidate
                    |--------------------------------------------------------------------------
                    */

                    'candidate' => [
                        'candidate_source' =>
                            $cvApproval
                                ->candidate_source,

                        'candidate_id' =>
                            $cvApproval
                                ->candidate_id,

                        'external_candidate_id' =>
                            $cvApproval
                                ->external_candidate_id,

                        'name' =>
                            $cvApproval
                                ->candidate
                                ?->full_name,
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Job
                    |--------------------------------------------------------------------------
                    */

                    'job' => [
                        'job_id' =>
                            $cvApproval
                                ->job_id,

                        'external_job_id' =>
                            $cvApproval
                                ->external_job_id,

                        'job_source' =>
                            $cvApproval
                                ->job_source,

                        'job_title' =>
                            $cvApproval
                                ->job
                                ?->job_title,
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Requested By
                    |--------------------------------------------------------------------------
                    */

                    'requested_by' =>
                        $cvApproval->requester
                            ? [
                                'id' =>
                                    $cvApproval
                                        ->requester
                                        ->id,

                                'name' =>
                                    trim(
                                        ($cvApproval
                                            ->requester
                                            ->first_name ?? '')
                                        .
                                        ' '
                                        .
                                        ($cvApproval
                                            ->requester
                                            ->last_name ?? '')
                                    ),

                                'email' =>
                                    $cvApproval
                                        ->requester
                                        ->email,
                            ]
                            : null,

                    /*
                    |--------------------------------------------------------------------------
                    | Requested At
                    |--------------------------------------------------------------------------
                    |
                    | Do NOT return Carbon directly because Laravel JSON
                    | serialization may convert it to UTC.
                    |
                    |--------------------------------------------------------------------------
                    */

                    'requested_at' =>
                        $cvApproval->requested_at
                            ? $cvApproval
                                ->requested_at
                                ->format(
                                    'Y-m-d H:i:s'
                                )
                            : null,
                ]
            ),
            200
        );

    } catch (\Throwable $e) {
        DB::rollBack();

        Log::error(
            'Candidate CV approval request error: ' .
            $e->getMessage(),
            [
                'job_id' =>
                    $request->job_id
                    ?? null,

                'candidate_source' =>
                    $request->candidate_source
                    ?? null,

                'candidate_id' =>
                    $request->candidate_id
                    ?? null,

                'external_candidate_id' =>
                    $request
                        ->external_candidate_id
                    ?? null,

                'line' =>
                    $e->getLine(),

                'file' =>
                    $e->getFile(),
            ]
        );

        return response()->json(
            data_res(
                500,
                Config::get(
                    'api_messages.went_wrong'
                ),
                [
                    'error' =>
                        $e->getMessage(),
                ]
            ),
            500
        );
    }
}
public function destroy(
    Request $request,
    $approvalId
) {
    // Public CV approval DELETE API keeps its existing job creator / Super Admin rules.
    return $this->destroyPendingCvApproval($request, $approvalId);
}

/**
 * Internal Work Manage cancellation only. Do not register a route for this method.
 */
public function destroyFromWorkManage(
    Request $request,
    $approvalId,
    int $workManageEntryId
) {
    return $this->destroyPendingCvApproval($request, $approvalId, $workManageEntryId);
}

private function destroyPendingCvApproval(
    Request $request,
    $approvalId,
    ?int $workManageEntryId = null
) {
    DB::beginTransaction();

    try {
        $user =
            $request->user();

        $organizationId =
            $user->organization_id
            ?? 1;

        /*
        |--------------------------------------------------------------------------
        | Super Admin
        |--------------------------------------------------------------------------
        */

        $isSuperAdmin =
            (int) $user->id === 1
            ||
            $user->hasRole(
                'super-admin'
            );

        /*
        |--------------------------------------------------------------------------
        | CV Approval
        |--------------------------------------------------------------------------
        */

        $cvApproval =
            AtsCandidateCvApproval::query()
                ->where(
                    'id',
                    $approvalId
                )
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->lockForUpdate()
                ->first();

        if (! $cvApproval) {
            DB::rollBack();

            return response()->json(
                data_res(
                    404,
                    'CV approval request not found.',
                    [
                        'cv_approval_id' =>
                            $approvalId,
                    ]
                ),
                404
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Job
        |--------------------------------------------------------------------------
        */

        $job =
            JobBasicDetail::query()
                ->where(
                    'id',
                    $cvApproval->job_id
                )
                ->first();

        if (! $job) {
            DB::rollBack();

            return response()->json(
                data_res(
                    404,
                    'Job associated with this CV approval request was not found.',
                    [
                        'cv_approval_id' =>
                            $cvApproval->id,

                        'job_id' =>
                            $cvApproval->job_id,
                    ]
                ),
                404
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Permission
        |--------------------------------------------------------------------------
        |
        | CV approval request can be removed only by:
        |
        | 1. Super Admin
        | 2. Job Creator
        |--------------------------------------------------------------------------
        */

        $isJobCreator =
            (int) $job->recruiter_id ===
            (int) $user->id;

        // Work Manage can cancel only the exact Pending approval created
        // by its own task candidate. This internal context is never read from request input.
        $workManageEntry = null;
        $isWorkManageRequester = false;

        if ($workManageEntryId !== null) {
            $workManageEntry = \App\Models\WorkManage\WorkManageTaskCandidate::query()
                ->whereKey($workManageEntryId)
                ->where('organization_id', $organizationId)
                ->where('cv_approval_id', $cvApproval->id)
                ->lockForUpdate()
                ->first();

            $workManageTask = $workManageEntry
                ? \App\Models\WorkManage\WorkManageTask::query()
                    ->whereKey($workManageEntry->work_manage_task_id)
                    ->where('organization_id', $organizationId)
                    ->lockForUpdate()
                    ->first()
                : null;

            $sameCandidate = $workManageEntry
                && in_array($workManageEntry->candidate_source, ['ats_candidate', 'workassist_candidate'], true)
                && $workManageEntry->candidate_source === $cvApproval->candidate_source
                && (
                    $workManageEntry->candidate_source === 'workassist_candidate'
                        ? (int) $workManageEntry->external_candidate_id > 0
                            && (int) $workManageEntry->external_candidate_id === (int) $cvApproval->external_candidate_id
                        : (int) $workManageEntry->candidate_id > 0
                            && (int) $workManageEntry->candidate_id === (int) $cvApproval->candidate_id
                );

            $sameTask = $workManageTask
                && (int) $workManageTask->job_id === (int) $cvApproval->job_id
                && $workManageTask->job_source === $cvApproval->job_source
                && $sameCandidate;

            $isWorkManageRequester = $sameTask
                && (int) $workManageTask->user_id === (int) $user->id
                && (int) $workManageEntry->created_by === (int) $user->id
                && (int) $cvApproval->requested_by === (int) $user->id;

            if (
                ! $sameTask
                || (! $isSuperAdmin && ! $isWorkManageRequester)
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(403, 'You cannot remove this task candidate CV approval.', [
                        'cv_approval_id' => $cvApproval->id,
                    ]),
                    403
                );
            }

            if (\App\Models\WorkManage\WorkManageTaskCandidate::query()
                ->where('cv_approval_id', $cvApproval->id)
                ->where('id', '!=', $workManageEntry->id)
                ->lockForUpdate()
                ->first()
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(403, 'CV approval is linked to another task candidate.', [
                        'cv_approval_id' => $cvApproval->id,
                    ]),
                    403
                );
            }
        }

        if (
            ! $isSuperAdmin
            &&
            ! $isJobCreator
            &&
            ! $isWorkManageRequester
        ) {
            DB::rollBack();

            return response()->json(
                data_res(
                    403,
                    'You are not authorized to remove this CV approval request. Only the job creator or Super Admin can perform this action.',
                    [
                        'cv_approval_id' =>
                            $cvApproval->id,

                        'job_id' =>
                            $job->id,

                        'job_title' =>
                            $job->job_title,

                        'is_job_creator' =>
                            false,

                        'is_super_admin' =>
                            false,
                    ]
                ),
                403
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Only Pending Request Can Be Removed
        |--------------------------------------------------------------------------
        |
        | Approved / Rejected rows are approval history.
        |--------------------------------------------------------------------------
        */

        if (
            $cvApproval->status !==
            'Pending'
        ) {
            DB::rollBack();

            return response()->json(
                data_res(
                    422,
                    'Only pending CV approval requests can be removed.',
                    [
                        'cv_approval_id' =>
                            $cvApproval->id,

                        'current_status' =>
                            $cvApproval->status,

                        'job_id' =>
                            $cvApproval->job_id,

                        'candidate_source' =>
                            $cvApproval->candidate_source,

                        'candidate_id' =>
                            $cvApproval->candidate_id,

                        'external_candidate_id' =>
                            $cvApproval->external_candidate_id,
                    ]
                ),
                422
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Keep Response Data Before Delete
        |--------------------------------------------------------------------------
        */

        $deletedData = [
            'cv_approval_id' =>
                $cvApproval->id,

            'status' =>
                $cvApproval->status,

            'job' => [
                'job_id' =>
                    $job->id,

                'job_title' =>
                    $job->job_title,

                'job_source' =>
                    $cvApproval->job_source,

                'external_job_id' =>
                    $cvApproval->external_job_id,
            ],

            'candidate' => [
                'candidate_source' =>
                    $cvApproval->candidate_source,

                'candidate_id' =>
                    $cvApproval->candidate_id,

                'external_candidate_id' =>
                    $cvApproval->external_candidate_id,
            ],

            'removed_by' => [
                'id' =>
                    $user->id,

                'name' =>
                    trim(
                        ($user->first_name ?? '') .
                        ' ' .
                        ($user->last_name ?? '')
                    ),

                'email' =>
                    $user->email,

                'is_super_admin' =>
                    $isSuperAdmin,

                'is_job_creator' =>
                    $isJobCreator,
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | Delete Pending CV Approval Request
        |--------------------------------------------------------------------------
        */

        if ($workManageEntry) {
            // Check that any linked application belongs to this exact request
            // and has not entered a pipeline. Never remove a progressed application.
            $applications = \App\Models\Job\AtsJobApplication::query()
                ->where('cv_approval_id', $cvApproval->id)
                ->lockForUpdate()
                ->get();

            $referenceId = $cvApproval->candidate_source === 'workassist_candidate'
                ? (int) $cvApproval->external_candidate_id
                : (int) $cvApproval->candidate_id;

            if ($applications->count() > 1) {
                throw new \RuntimeException('Multiple applications are linked to this CV approval.');
            }

            foreach ($applications as $application) {
                if (
                    (int) $application->organization_id !== (int) $cvApproval->organization_id
                    || (int) $application->job_id !== (int) $cvApproval->job_id
                    || $application->job_source !== $cvApproval->job_source
                    || $application->candidate_source !== $cvApproval->candidate_source
                    || (int) $application->candidate_reference_id !== $referenceId
                    || (int) $application->application_status_id !== CandidateApplicationService::UNDER_REVIEW
                    || $application->candidate_pipeline_mapping_id !== null
                ) {
                    throw new \RuntimeException('Linked application is not eligible for pending CV removal.');
                }
            }

            // Detach only after ownership, approval and application checks.
            $workManageEntry->cv_approval_id = null;

            if (! $workManageEntry->save()) {
                throw new \RuntimeException('Unable to detach pending CV approval.');
            }
        }

        // Existing application sync: delete the first pending application, or
        // restore the previous Rejected application on cancellation of a resend.
        app(CandidateApplicationService::class)->removePendingCv($cvApproval);

        if ($workManageEntry && \App\Models\Job\AtsJobApplication::query()
            ->where('cv_approval_id', $cvApproval->id)
            ->exists()
        ) {
            throw new \RuntimeException('Pending CV application was not removed or restored.');
        }

        if ($workManageEntry) {
            if (! $cvApproval->delete()) {
                throw new \RuntimeException('Unable to remove pending CV approval.');
            }
        } else {
            // Preserve existing direct CV approval deletion.
            $cvApproval->delete();
        }

        AuditLogService::log(
            module: 'cv_approvals',
            entityType: 'cv_approval',
            entityId: $deletedData['cv_approval_id'],
            action: 'deleted',
            actor: $user,
            data: [
                'cv_approval' => $deletedData,
            ],
            organizationId: $organizationId
        );

        DB::commit();

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'CV approval request removed successfully.',
                $deletedData
            ),
            200
        );

    } catch (\Throwable $e) {
        DB::rollBack();

        Log::error(
            'CV approval request remove error: ' .
            $e->getMessage(),
            [
                'cv_approval_id' =>
                    $approvalId,

                'line' =>
                    $e->getLine(),

                'file' =>
                    $e->getFile(),
            ]
        );

        return response()->json(
            data_res(
                500,
                Config::get(
                    'api_messages.went_wrong'
                ),
                [
                    'error' =>
                        $e->getMessage(),
                ]
            ),
            500
        );
    }
}
}