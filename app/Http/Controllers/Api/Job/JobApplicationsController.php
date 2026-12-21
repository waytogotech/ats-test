<?php

namespace App\Http\Controllers\Api\Job;

use App\Exports\WorkassistApplicationsExport;
use App\Http\Controllers\Controller;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\Job\JobBasicDetail;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\Pipeline\JobPipelineMapping;
use App\Models\Candidates\CandidatePipelineMapping;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Models\Job\AtsJobApplication;
use App\Models\Common\Status;
use App\Services\CandidateApplicationService;

class JobApplicationsController extends Controller
{



public function index(Request $request)
{
    try {
        $source = $request->input('job_source');
        if (! $request->filled('job_source')) {
            return response()->json([
    'status' => 422,
    'message' => 'Job source is missing.',
    'data' => null
], 422);
        }
        if ($source === 'workassist_job') {
            $needsWorkassistApi = true;
            $sources = ['workassist_job'];
        } elseif (in_array($source, ['ats_all', 'ats_jobs_only', 'ats_posted_workassist_job'], true)) {
            $needsWorkassistApi = false;
            $sources = $source === 'ats_all' ? ['ats_jobs_only', 'ats_posted_workassist_job'] : [$source];
            $filter = $request->input('job_source_filter');
            if ($filter !== null && $filter !== '' && ! in_array($filter, ['all', 'ats_all'], true)) {
                if (! in_array($filter, $sources, true)) {
                   return response()->json([
    'status' => 422,
    'message' => 'Invalid job source filter.',
    'data' => null
], 422);
                }
                $sources = [$filter];
            }
        } else {
          return response()->json([
    'status' => 422,
    'message' => 'Invalid job source.',
    'data' => null
], 422);
        }
        $includeAtsOnly = ! $needsWorkassistApi;
        $includeAtsCandidates = false;
        $candidateSource = $request->input('candidate_source');
        if ($candidateSource === 'candidates-all') {
            $request = clone $request;
            $request->merge(['candidate_source' => 'all']);
        }
     $user = $request->user();

$isSuperAdmin = (int) $user->id === 1
    || $user->hasRole('super-admin');

$visibleUserIds = $isSuperAdmin
    ? \App\Models\User::query()
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->toArray()
    : [(int) $user->id];

$recruiterMapping = $user
    ->workassistRecruiterMapping()
    ->first();

$workassistRecruiters = [];
$skipWorkassistApi = false;

if ($needsWorkassistApi) {

    $selectedAtsUserIds = [(int) $user->id];

    $canSelectRecruiter = $isSuperAdmin
        && (int) $user->organization_id === 1;

    if ($canSelectRecruiter) {

        $organizationUsers = \App\Models\User::query()
            ->where('organization_id', 1)
            ->orderBy('first_name')
            ->get([
                'id',
                'first_name',
                'last_name',
                'email',
                'mobile_number',
            ]);
            $selectedAtsUserIds = $organizationUsers
    ->pluck('id')
    ->map(fn ($id) => (int) $id)
    ->values()
    ->toArray();

        $workassistRecruiters = $organizationUsers
            ->map(fn ($recruiter) => [
                'id' => $recruiter->id,

                'name' => trim(
                    ($recruiter->first_name ?? '') . ' ' .
                    ($recruiter->last_name ?? '')
                ),

                'email' => $recruiter->email,
                'country_code' => null,
                'mobile_number' => $recruiter->mobile_number,
                'profile_image' => null,
                'company_name' => null,
                'company_logo' => null,
            ])
            ->values()
            ->toArray();

        if (
            $request->filled('recruiter_id')
            && $request->recruiter_id !== 'all'
        ) {

            $selectedId = $request->input('recruiter_id');

            if (
                ! is_scalar($selectedId)
                || ! ctype_digit((string) $selectedId)
                || ! $organizationUsers->contains(
                    'id',
                    (int) $selectedId
                )
            ) {
                return response()->json([
                    'status' => 422,
                    'message' => 'Invalid recruiter selection.',
                    'data' => null,
                ], 422);
            }

            $selectedAtsUserIds = [(int) $selectedId];
        }
    }

    $externalRecruiterIds = AtsUserRecruiterMapping::query()
    ->whereIn('ats_user_id', $selectedAtsUserIds)
        ->where('external_platform', 'workassist')
        ->where('is_active', true)
        ->pluck('external_recruiter_id')
        ->map(fn ($id) => (int) $id)
        ->filter(fn ($id) => $id > 0)
        ->unique()
        ->values()
        ->toArray();

    $skipWorkassistApi = empty($externalRecruiterIds)
        || (
            $request->filled('candidate_source')
            && ! in_array(
                $request->candidate_source,
                ['all', 'workassist_candidate'],
                true
            )
        );

    if (
        ! $skipWorkassistApi
        && (
            ! $recruiterMapping
            || ! $recruiterMapping->external_auth_key
        )
    ) {
        return response()->json([
            'status' => 404,
            'message' => 'Workassist auth key not found.',
            'data' => null,
        ], 404);
    }

} else {

    // Existing ATS logic unchanged.

    $externalRecruiterIds = AtsUserRecruiterMapping::whereIn(
        'ats_user_id',
        $visibleUserIds
    )
        ->where('external_platform', 'workassist')
        ->where('is_active', true)
        ->pluck('external_recruiter_id')
        ->filter()
        ->map(fn ($id) => (int) $id)
        ->unique()
        ->values()
        ->toArray();
}
     

        $externalJobIdsFilter = null;
        $excludeExternalJobIdsFilter = null;

        if ($request->job_source === 'ats_posted_workassist_job') {
            $externalJobIdsFilter = null;
        }

        if ($request->job_source === 'workassist_job') {
            $excludeExternalJobIdsFilter = $this->atsWorkassistJobMappingQuery()->where('sync_status', 'published')->whereNotNull('external_job_id')->pluck('external_job_id')->unique()->values()->all();
        }

        if ($request->job_source === 'ats_jobs_only') {
            $externalJobIdsFilter = [-1];
        }

       $payload = [

    'external_recruiter_ids' => $externalRecruiterIds,

    'is_ats_posted' => in_array(
        $source,
        ['ats_all', 'ats_posted_workassist_job'],
        true
    ) ? 1 : (
        in_array(
            $source,
            ['workassist_job', 'workassist_all'],
            true
        ) ? 0 : null
    ),

    'external_job_ids' => $externalJobIdsFilter,

    'exclude_external_job_ids' =>
        $excludeExternalJobIdsFilter,

    'search' => $request->search,

    'job_id' => $request->job_id,
    'job_title' => $request->job_title,

    'company_id' => $request->company_id,
    'company_name' => $request->company_name,

    'industry_id' => $request->industry_id,
    'industry' => $request->industry,
    'skill' => $request->skill,

    'candidate_id' => $request->candidate_id,
    'candidate_name' => $request->candidate_name,
    'email' => $request->email,

    'tab' => $request->tab,

    'status' => $request->filled('status')
        ? (string) $request->status
        : null,

    'location' => $request->filled('location')
        ? (string) $request->location
        : null,

    'sort_by' => $request->sort_by,

    'recruiter_id' => $needsWorkassistApi
        ? null
        : ($isSuperAdmin ? $request->recruiter_id : null),

    'from_date' => $request->from_date,
    'to_date' => $request->to_date,

    'candidate_source' => $request->candidate_source,

    'per_page' => $request->get('per_page', 10),
    'page' => $request->get('page', 1),
];

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT
        |--------------------------------------------------------------------------
        | Workassist API authentication uses logged-in ATS user's mapped
        | external_auth_key. Do not replace this with common ENV auth key.
        */
        if (! $needsWorkassistApi) {
            $responseData = [
                'status' => 200,
                'message' => 'Applications fetched successfully.',
                'data' => [
                    'applications' => [
                        'current_page' => max((int) $request->get('page', 1), 1),
                        'per_page' => max((int) $request->get('per_page', 10), 1),
                        'data' => [],
                        'from' => null,
                        'to' => null,
                        'total' => 0,
                    ],
                    'master_data' => [],
                ],
            ];
       } elseif ($skipWorkassistApi) {

    $page = max((int) $request->get('page', 1), 1);
    $perPage = max((int) $request->get('per_page', 10), 1);

    $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
        [],
        0,
        $perPage,
        $page,
        ['path' => $request->url()]
    );

    $responseData = [
        'status' => 200,
        'message' => 'Applications fetched successfully.',
        'data' => [

            'summary' => [
    'total_applications' => 0,
    'in_progress' => 0,
    'under_review' => 0,
    'interview' => 0,
    'offered' => 0,
    'rejected' => 0,

    'applied' => 0,
    'shortlisted' => 0,
    'offer_accepted' => 0,
    'hired' => 0,
    'on_hold' => 0,
    'withdrawn' => 0,
    'closed' => 0,
],
            'master_data' => [

                'sort_by' => [
                    ['id' => 'new_to_old', 'name' => 'New to Old'],
                    ['id' => 'old_to_new', 'name' => 'Old to New'],
                    ['id' => 'a_to_z', 'name' => 'A to Z'],
                    ['id' => 'z_to_a', 'name' => 'Z to A'],
                ],

                'tabs' => [],
                'statuses' => [],
                'jobs' => [],
                'recruiters' => $workassistRecruiters,
                'locations' => [],
            ],

            'applications' => $paginator->toArray(),
        ],
    ];

} else {
    $response = Http::withHeaders([
                'authkey' => $recruiterMapping->external_auth_key,
                'Accept' => 'application/json',
            ])->post(rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job-applications', $payload);
            // ])->post('https://web.workassist.in/api/v1/ats/job-applications', $payload);

            if (! $response->successful()) {
                return response()->json([
                    'status' => 500,
                    'message' => 'Unable to fetch applications from Workassist.',
                    'data' => [
                        'error' => $response->body(),
                    ],
                ], 500);
            }

            $responseData = $response->json();
        }

        $masterData = data_get($responseData, 'data.master_data', []);

        $masterData['job_source'] = $this->applicationJobSourceMaster($source);

        $masterData['candidate_source'] = [
            ['id' => 'all', 'name' => 'All Candidates'],
            ['id' => 'ats_candidate', 'name' => 'ATS Candidates'],
            ['id' => 'workassist_candidate', 'name' => 'Workassist Candidates'],
        ];

       $applications = data_get(
    $responseData,
    'data.applications.data',
    []
);

$mappedApplications = [];

if ($needsWorkassistApi) {

    $mappedApplications = collect($applications)
        ->map(function ($application) {

            $externalJobId =
                $this->getExternalJobIdFromApplication(
                    $application
                );

            // Existing candidate account status.
            $application['candidate_status'] =
                $application['status'] ?? null;

            // Actual Workassist job application status.
            $application['status'] =
                $application['stage'] ?? [
                    'id' => $application['application_status_id'] ?? null,
                    'name' => null,
                    'short_code' => null,
                ];

            // No ATS pipeline stage.
            $application['stage'] = [
                'id' => null,
                'name' => null,
                'short_code' => null,
            ];

            $application['candidate_source'] =
                'workassist_candidate';

            $application['job_source'] =
                'workassist_job';

            $application['workassist_job_id'] =
                $externalJobId;

            $application['ats_job_id'] = null;

            if (
                isset($application['candidate'])
                && is_array($application['candidate'])
            ) {
                $application['candidate']['candidate_source'] =
                    'workassist_candidate';
            }

            if (
                isset($application['job'])
                && is_array($application['job'])
            ) {
                $application['job']['id'] =
                    $externalJobId;

                $application['job']['ats_job_id'] = null;

                $application['job']['workassist_job_id'] =
                    $externalJobId;

                $application['job']['job_source'] =
                    'workassist_job';

                $application['job']['is_workassist_job'] =
                    true;

                $application['job']['is_ats_posted_job'] =
                    false;

                $application['job']['is_pipeline_aligned'] =
                    false;

                $application['job']['pipeline_details'] =
                    null;
            }

            unset(
                $application['location'],
                $application['is_pipeline_aligned'],
                $application['pipeline_details'],
                $application['is_workassist_job'],
                $application['is_ats_posted_job']
            );

            return $application;
        })
        ->values()
        ->toArray();
}
$atsOnlyApplications = [];
        if ($includeAtsOnly || $includeAtsCandidates) {

            /*
            |--------------------------------------------------------------------------
            | ATS ONLY APPLICATIONS
            |--------------------------------------------------------------------------
            | Filters are applied on complete DB query first.
            | Only requested page records are fetched afterwards.
            */
       $atsOnlyBaseQuery = $this->atsApplicationScope(
    $sources,
    $request,
    $visibleUserIds,
    $isSuperAdmin
)

    ->with([

    'candidate',

    'job:id,job_title,slug,recruiter_id',

    'job.companyDetail:id,job_basic_detail_id,company_id',

    'job.companyDetail.company:id,company_name',

    'job.jobLocation:id,state_id,city_name',

    'job.jobLocation.state:id,state_name',

    'pipeline:id,name,status',

    'pipelineStage:id,pipeline_id,name,slug,status',

    'applicationStatus:id,name,short_code',

    'cvApproval:id,status',

    'sourcedBy',
])

    /*
    |--------------------------------------------------------------------------
    | Job Filter
    |--------------------------------------------------------------------------
    */

  ->when(

    $request->filled('job_id') &&
    strtolower((string) $request->job_id) !== 'all',

    function ($q) use ($request) {

        $q->where(
            'job_id',
            $request->job_id
        );
    }
)

    /*
    |--------------------------------------------------------------------------
    | Application Date Filters
    |--------------------------------------------------------------------------
    */

    ->when(
        $request->filled('from_date'),
        function ($q) use ($request) {

            $q->whereDate(
                'applied_at',
                '>=',
                $request->from_date
            );
        }
    )

    ->when(
        $request->filled('to_date'),
        function ($q) use ($request) {

            $q->whereDate(
                'applied_at',
                '<=',
                $request->to_date
            );
        }
    )

    ->when(
        $request->filled('date'),
        function ($q) use ($request) {

            $q->whereDate(
                'applied_at',
                $request->date
            );
        }
    )

   /*
|--------------------------------------------------------------------------
| Company Filter
|--------------------------------------------------------------------------
*/

->when(

    $request->filled('company_id') &&
    strtolower(trim((string) $request->company_id)) !== 'all',

    function ($q) use ($request) {

        $q->whereHas(
            'job.companyDetail',

            function ($company) use ($request) {

                $company->where(
                    'company_id',
                    $request->company_id
                );
            }
        );
    }
)

/*
|--------------------------------------------------------------------------
| Location Filter
|--------------------------------------------------------------------------
*/

->when(

    $request->filled('location') &&
    strtolower(trim((string) $request->location)) !== 'all',

    function ($q) use ($request) {

        $location = trim(
            (string) $request->location
        );

        $q->whereHas(

            'job.jobLocation',

            function ($city) use ($location) {

                if (ctype_digit($location)) {

                    $city->where(
                        $city->getModel()->qualifyColumn('id'),
                        (int) $location
                    );

                } else {

                    $city->whereRaw(
                        'LOWER(TRIM(city_name)) = ?',
                        [mb_strtolower($location)]
                    );
                }
            }
        );
    }
);

/*
|--------------------------------------------------------------------------
| Application Status Filter
|--------------------------------------------------------------------------
*/

$status = trim(
    (string) $request->input('status', '')
);

if (
    $status !== '' &&
    strtolower($status) !== 'all'
) {

    if (ctype_digit($status)) {

        $atsOnlyBaseQuery->where(
            'application_status_id',
            (int) $status
        );

    } else {

        $atsOnlyBaseQuery->whereHas(
            'applicationStatus',
            function ($q) use ($status) {

                $q->where(function ($sub) use ($status) {

                    $sub->where(
                        'name',
                        $status
                    )->orWhere(
                        'short_code',
                        $status
                    );
                });
            }
        );
    }
}

/*
|--------------------------------------------------------------------------
| Application Tab Mapping
|--------------------------------------------------------------------------
*/

$tab = strtolower(
    trim((string) $request->input('tab', 'all'))
);

$tabStatusMap =
    CandidateApplicationService::TAB_STATUS_MAP;

/*
|--------------------------------------------------------------------------
| Sorting And Pagination
|--------------------------------------------------------------------------
*/

$page = max(
    (int) $request->get('page', 1),
    1
);

$perPage = max(
    (int) $request->get('per_page', 10),
    1
);

$direction = $request->sort_by === 'old_to_new'
    ? 'asc'
    : 'desc';

$atsOnlyBaseQuery
    ->orderBy('applied_at', $direction)
    ->orderBy('id', $direction);

/*
|--------------------------------------------------------------------------
| Search And Alphabetical Sorting
|--------------------------------------------------------------------------
|
| Workassist candidate details come from external API.
| Therefore search and alphabetical sorting must operate
| on all eligible matching records before pagination.
|
*/

$needsCollection =
    $request->filled('search') ||
    in_array(
        $request->sort_by,
        ['a_to_z', 'z_to_a'],
        true
    );

if ($needsCollection) {

    $allMappings = $atsOnlyBaseQuery->get();

} else {

    /*
    |--------------------------------------------------------------------------
    | Summary Counts Before Tab Filter
    |--------------------------------------------------------------------------
    */

   $summaryRows = (clone $atsOnlyBaseQuery)

    ->reorder()

    ->setEagerLoads([])

    ->select('application_status_id')

    ->selectRaw('COUNT(*) as aggregate')

    ->groupBy('application_status_id')

    ->get();

$summary = $this->buildAtsApplicationSummary(

    $summaryRows->map(fn ($row) => [

        'application_status_id' =>
            $row->application_status_id,

        'total' =>
            (int) $row->aggregate,
    ])
);

/*
|--------------------------------------------------------------------------
| Apply Selected Tab
|--------------------------------------------------------------------------
*/

$listQuery = clone $atsOnlyBaseQuery;

if ($tab !== '' && $tab !== 'all') {

    $listQuery->whereIn(

        'application_status_id',

        $tabStatusMap[$tab] ?? []
    );
}

    /*
    |--------------------------------------------------------------------------
    | Count Complete Filtered Dataset
    |--------------------------------------------------------------------------
    */

    $atsOnlyTotal = $listQuery->count();

    /*
    |--------------------------------------------------------------------------
    | Fetch Only Requested Page
    |--------------------------------------------------------------------------
    */

    $allMappings = $listQuery
        ->forPage($page, $perPage)
        ->get();
}
            $externalCandidates = collect();
            $externalIds = $allMappings->filter(fn ($m) => in_array($m->candidate_source, ['workassist_registered', 'workassist_candidate'], true))->pluck('external_candidate_id')->filter()->unique()->values();
            foreach ($externalIds->chunk(200) as $ids) {
                try {
                    $details = Http::timeout(20)->connectTimeout(8)->withHeaders([
                        'authkey' => env('WORKASSIST_ATS_AUTH_KEY'), 'Accept' => 'application/json',
                    ])->post(rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job-seekers-details', ['job_seeker_ids' => $ids->values()->all()]);
                    if ($details->successful()) {
                        $rows = $details->json('data') ?? [];
                        $rows = data_get($rows, 'job_seekers.data', data_get($rows, 'job_seekers', $rows));
                        $rows = data_get($rows, 'data', $rows);
                        foreach ($rows as $row) {
                            if (is_array($row) && ! empty($row['id'])) $externalCandidates->put((int) $row['id'], $row);
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('Application candidate details fetch failed: ' . $e->getMessage());
                }
            }
            $allApplications = $allMappings->map(function ($mapping) use ($externalCandidates) {
                $isExternal = in_array($mapping->candidate_source, ['workassist_registered', 'workassist_candidate'], true);
                $candidateSource = $isExternal ? 'workassist_candidate' : 'ats_candidate';
                $candidate = $isExternal ? (object) ($externalCandidates->get((int) $mapping->external_candidate_id) ?? []) : $mapping->candidate;
                $candidateId = $isExternal ? $mapping->external_candidate_id : $mapping->candidate_id;
                $job = $mapping->job;
                $pipeline = $mapping->pipeline;
                $pipelineStage = $mapping->pipelineStage;
                $candidateName = trim((string) ($candidate?->full_name ?? $candidate?->name ?? ''));
                if ($candidateName === '') {
                    $candidateName = trim(($candidate?->first_name ?? '') . ' ' . ($candidate?->middle_name ?? '') . ' ' . ($candidate?->last_name ?? ''));
                }
           $applicationStatus = $mapping->applicationStatus;
           $isUnderReview =
    (int) $mapping->application_status_id
        === CandidateApplicationService::UNDER_REVIEW;

$isRejected =
    (int) $mapping->application_status_id
        === CandidateApplicationService::REJECTED

    || strtolower(
        (string) $mapping->cvApproval?->status
    ) === 'rejected';

                $location = $job && $job->jobLocation
                    ? $job->jobLocation->map(function ($city) {
                        return $city->city_name . ($city->state?->state_name ? '-' . $city->state->state_name : '');
                    })->implode(', ')
                    : null;

              $creator = $mapping->sourcedBy;
              $externalJobId = $mapping->job_source === 'ats_posted_workassist_job'
    ? $mapping->external_job_id
    : null;

                $creatorName = $creator
                    ? trim(($creator->first_name ?? '') . ' ' . ($creator->last_name ?? ''))
                    : null;

                return [
                 'application_id' => $mapping->candidate_pipeline_mapping_id,
                 'job_application_id' => $mapping->id,

'_search_company_id' =>
    $job?->companyDetail?->company_id,

'_search_company_name' =>
    $job?->companyDetail?->company?->company_name,
                    'external_job_id' => $externalJobId,
                    'job_seeker_id' => $candidateId,
                    'candidate_source' => $candidateSource,

                    'candidate' => [
                        'id' => $candidateId,
                        'name' => $candidateName,
                        'email' => $candidate->email ?? null,
                        'country_code' => $candidate->mobile_country_code ?? ($candidate->country_code ?? null),
                        'mobile_number' => $candidate->mobile_number ?? null,
                        'full_mobile_number' => trim(
                            ($candidate->mobile_country_code ?? $candidate->country_code ?? '') .
                            ' ' .
                            ($candidate->mobile_number ?? '')
                        ),
                        'avatar' => $candidate->avatar_url ?? ($candidate->avatar ?? $candidate->profile_image ?? null),
                        'profile_image' => $candidate->avatar_url ?? ($candidate->avatar ?? $candidate->profile_image ?? null),
                        'candidate_source' => $candidateSource,
                    ],

                    'job' => [
                        'id' => $job->id ?? null,
                        'job_title' => $job->job_title ?? null,
                        'slug' => $job->slug ?? null,
                        'location' => $location,
                        'ats_job_id' => $job->id ?? null,
                        'workassist_job_id' => $externalJobId,
                        'job_source' => $mapping->job_source,
                        'is_workassist_job' => $mapping->job_source === 'workassist_job',
                        'is_ats_posted_job' => $mapping->job_source === 'ats_posted_workassist_job',
                        'is_ats_job_only' => $mapping->job_source === 'ats_jobs_only',
                        'is_pipeline_aligned' => $pipeline ? true : false,
                   'pipeline_details' => $pipeline ? [
    'mapping_id' => $mapping->candidate_pipeline_mapping_id,
    'pipeline_id' => $mapping->pipeline_id,
    'pipeline_name' => $pipeline->name,
    'pipeline_status' => $pipeline->status,
] : null,
                    ],

                    'stage' => [
                        'id' => $pipelineStage?->id,
                        'name' => $pipelineStage?->name ?? 'No Stage Found',
                        'short_code' => $pipelineStage?->slug ?? 'no_stage_found',
                    ],

                 'status' => [

    'id' => (int) $mapping->application_status_id,

    'name' => $isUnderReview

        ? 'Under Review'

        : (
            $isRejected
                ? 'Rejected'
                : 'Approved'
        ),

    'short_code' => $isUnderReview

        ? 'under-review'

        : (
            $isRejected
                ? 'rejected'
                : 'approved'
        ),
],

'application_status_id' =>
    $mapping->application_status_id,

'applied_on' =>
    optional($mapping->applied_at)->format('j M Y'),
                    'read_at_by_recruiter' => null,

                    'recruiter' => [
                        'id' => $creator?->id,
                        'name' => $creatorName,
                        'email' => $creator?->email,
                        'country_code' => null,
                        'mobile_number' => $creator?->mobile_number,
                        'profile_image' => $creator?->avatar_url,
                        'company_name' => null,
                        'company_logo' => null,
                    ],

                    'workassist_job_id' => $externalJobId,
                    'ats_job_id' => $mapping->job_id,
                    'job_source' => $mapping->job_source,
                ];
            })->values();
         if ($needsCollection) {

    /*
    |--------------------------------------------------------------------------
    | Search Complete Eligible Applications
    |--------------------------------------------------------------------------
    */

    $allApplications = $allApplications
        ->filter(function ($row) use ($request) {

            if ($request->filled('search')) {

                $haystack = implode(' ', [

    data_get($row, 'candidate.id'),

    data_get($row, 'candidate.name'),

    data_get($row, 'candidate.email'),

    data_get($row, 'candidate.mobile_number'),

    data_get($row, 'job.id'),

    data_get($row, 'job.job_title'),

    data_get($row, 'job.slug'),

    data_get($row, 'job.location'),

    data_get($row, 'workassist_job_id'),

    data_get($row, '_search_company_id'),

    data_get($row, '_search_company_name'),

]);

                if (
                    stripos(
                        $haystack,
                        $request->search
                    ) === false
                ) {
                    return false;
                }
            }

            return true;
        })
        ->values();

    /*
    |--------------------------------------------------------------------------
    | Summary Before Selected Tab
    |--------------------------------------------------------------------------
    */

   

    /*
    |--------------------------------------------------------------------------
    | Application Tab Filter
    |--------------------------------------------------------------------------
    */

   $summary = $this->buildAtsApplicationSummary(

    $allApplications->map(fn ($row) => [

        'application_status_id' =>
            data_get($row, 'application_status_id'),

        'total' => 1,
    ])
);

if ($tab !== '' && $tab !== 'all') {

    $statusIds = $tabStatusMap[$tab] ?? [];

    $allApplications = $allApplications

        ->filter(fn ($row) => in_array(

            (int) data_get(
                $row,
                'application_status_id'
            ),

            $statusIds,

            true
        ))

        ->values();
}

    /*
    |--------------------------------------------------------------------------
    | Existing Candidate Name Sorting
    |--------------------------------------------------------------------------
    */

    if (
        in_array(
            $request->sort_by,
            ['a_to_z', 'z_to_a'],
            true
        )
    ) {

        $allApplications = $allApplications
            ->sortBy(

                fn ($row) => strtolower(
                    (string) data_get(
                        $row,
                        'candidate.name'
                    )
                ),

                SORT_NATURAL,

                $request->sort_by === 'z_to_a'
            )
            ->values();
    }

    $atsOnlyTotal = $allApplications->count();

    /*
    |--------------------------------------------------------------------------
    | Pagination After Search And Filters
    |--------------------------------------------------------------------------
    */

    $atsOnlyApplications = $allApplications
        ->forPage($page, $perPage)
        ->values()
        ->all();

} else {

    /*
    |--------------------------------------------------------------------------
    | Already Paginated At Database Level
    |--------------------------------------------------------------------------
    */

    $atsOnlyApplications = $allApplications
        ->values()
        ->all();
}

data_set(
    $responseData,
    'data.summary',
    $summary
);
        }

        if (! $needsWorkassistApi) {
            $mappedApplications = $atsOnlyApplications;
        } elseif ($includeAtsOnly || $includeAtsCandidates) {
            $mappedApplications = collect($mappedApplications)->merge($atsOnlyApplications)->values()->toArray();
        }

        if ($request->filled('candidate_source') && $request->candidate_source !== 'all') {
            $mappedApplications = collect($mappedApplications)
                ->filter(function ($application) use ($request) {
                    return (
                        $application['candidate_source']
                        ?? data_get($application, 'candidate.candidate_source')
                    ) === $request->candidate_source;
                })
                ->values()
                ->toArray();
        }

       if (! $needsWorkassistApi) {

    $masterMappings = $this->atsApplicationScope(
        $sources,
        $request,
        $visibleUserIds,
        $isSuperAdmin
    )

    ->with([
        'job:id,job_title,slug,recruiter_id',

        'job.companyDetail:id,job_basic_detail_id,company_id',

        'job.companyDetail.company:id,company_name',

        'job.jobLocation:id,state_id,city_name',

        'job.jobLocation.state:id,state_name',

        'pipeline:id,name,status',
    ])

    ->select([
        'job_id',
        'pipeline_id',
    ])

    ->distinct()

    ->get();

    /*
    |--------------------------------------------------------------------------
    | Accessible Jobs
    |--------------------------------------------------------------------------
    */

    $jobs = $masterMappings
        ->pluck('job')
        ->filter()
        ->unique('id')
        ->values();

    /*
    |--------------------------------------------------------------------------
    | Unique Company Master
    |--------------------------------------------------------------------------
    */

    $companies = $jobs

        ->map(fn ($job) =>
            $job->companyDetail?->company
        )

        ->filter()

        ->unique('id')

        ->sortBy('company_name', SORT_NATURAL | SORT_FLAG_CASE)

        ->map(fn ($company) => [
            'id' => $company->id,
            'name' => $company->company_name,
        ])

        ->values()

        ->all();

    /*
    |--------------------------------------------------------------------------
    | Selected Company Jobs
    |--------------------------------------------------------------------------
    */

    $companyId = trim(
        (string) $request->input('company_id', '')
    );

    $hasCompany = $companyId !== ''
        && strtolower($companyId) !== 'all';

    $companyJobs = $hasCompany

        ? $jobs->filter(fn ($job) =>
            (string) $job->companyDetail?->company_id
                === $companyId
        )->values()

        : collect();

    /*
    |--------------------------------------------------------------------------
    | Unique Location Master - Selected Company
    |--------------------------------------------------------------------------
    */

    $locations = $companyJobs

        ->flatMap(fn ($job) =>
            $job->jobLocation ?? []
        )

        ->filter(fn ($city) =>
            trim((string) $city->city_name) !== ''
        )

        ->map(fn ($city) => [

            'id' => $city->city_name,

            'name' => $city->city_name .
                (
                    $city->state?->state_name
                        ? '-' . $city->state->state_name
                        : ''
                ),
        ])

        ->unique('id')

        ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)

        ->values()

        ->all();

    /*
    |--------------------------------------------------------------------------
    | Job Master - Selected Company And Location
    |--------------------------------------------------------------------------
    */

    $location = trim(
        (string) $request->input('location', '')
    );

    $hasLocation = $location !== ''
        && strtolower($location) !== 'all';

    $filteredJobs = $hasLocation

        ? $companyJobs->filter(
            function ($job) use ($location) {

                return collect($job->jobLocation)
                    ->contains(function ($city) use ($location) {

                        if (ctype_digit($location)) {

                            return (int) $city->id
                                === (int) $location;
                        }

                        return strcasecmp(
                            trim((string) $city->city_name),
                            $location
                        ) === 0;
                    });
            }
        )

        : collect();

    $jobMaster = $filteredJobs

        ->unique('id')

        ->sortBy('job_title', SORT_NATURAL | SORT_FLAG_CASE)

        ->map(fn ($job) => [
            'id' => $job->id,
            'name' => $job->job_title,
            'slug' => $job->slug,
        ])

        ->values()

        ->all();

    /*
    |--------------------------------------------------------------------------
    | Unique Pipeline Master
    |--------------------------------------------------------------------------
    */

    $pipelines = $masterMappings

        ->pluck('pipeline')

        ->filter()

        ->unique('id')

        ->sortBy('name')

        ->map(fn ($pipeline) => [
            'id' => $pipeline->id,
            'name' => $pipeline->name,
            'status' => $pipeline->status,
        ])

        ->values()

        ->all();

    /*
    |--------------------------------------------------------------------------
    | Recruiter Master - Only Super Admin
    |--------------------------------------------------------------------------
    */

    $owners = collect();

    if ($isSuperAdmin) {

        $owners = \App\Models\User::query()

            ->where(
                'organization_id',
                $request->user()->organization_id
            )

            ->orderBy('first_name')

            ->get([
                'id',
                'first_name',
                'last_name',
                'email',
                'mobile_number',
            ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Application Status Master
    |--------------------------------------------------------------------------
    */

    $applicationStatuses = Status::query()

        ->where(
            'type',
            'job_application_status'
        )

        ->whereIn('id', [

    CandidateApplicationService::UNDER_REVIEW,

    CandidateApplicationService::APPLIED,

    CandidateApplicationService::IN_PROGRESS,

    CandidateApplicationService::INTERVIEW,

    CandidateApplicationService::OFFERED,

    CandidateApplicationService::HIRED,

    CandidateApplicationService::REJECTED,
])

        ->get([
            'id',
            'name',
            'short_code',
        ])

        ->map(fn ($status) => [
            'id' => $status->id,
            'name' => $status->name,
            'short_code' => $status->short_code,
        ])

        ->values()

        ->toArray();

    /*
    |--------------------------------------------------------------------------
    | Show Only Tabs Having Applications
    |--------------------------------------------------------------------------
    */

    $summary = data_get(
        $responseData,
        'data.summary',
        []
    );

    $tabs = collect([

        [
            'id' => 'all',
            'name' => 'All',
        ],

        [
            'id' => 'in_progress',
            'name' => 'In Progress',
        ],

        [
            'id' => 'under_review',
            'name' => 'Under Review',
        ],

        [
            'id' => 'interview',
            'name' => 'Interview',
        ],

        [
            'id' => 'offered',
            'name' => 'Offered',
        ],

        [
            'id' => 'rejected',
            'name' => 'Rejected',
        ],

    ])

    ->filter(fn ($tab) =>

        $tab['id'] === 'all' ||

        (int) ($summary[$tab['id']] ?? 0) > 0
    )

    ->values()

    ->all();

    /*
    |--------------------------------------------------------------------------
    | Existing Master Response Structure
    |--------------------------------------------------------------------------
    */

    $masterData = array_merge($masterData, [

        'sort_by' => [
            ['id' => 'new_to_old', 'name' => 'New to Old'],
            ['id' => 'old_to_new', 'name' => 'Old to New'],
            ['id' => 'a_to_z', 'name' => 'A to Z'],
            ['id' => 'z_to_a', 'name' => 'Z to A'],
        ],

        'companies' => $companies,

        'jobs' => $jobMaster,

        'status' => $applicationStatuses,

        'statuses' => $applicationStatuses,

        'locations' => $locations,

        'pipelines' => $pipelines,

        'stages' => [],

        'tabs' => $tabs,

        'recruiters' => $isSuperAdmin

            ? $owners->map(fn ($r) => [

                'id' => $r->id,

                'name' => trim(
                    $r->first_name . ' ' . $r->last_name
                ),

                'email' => $r->email,

                'country_code' => null,

                'mobile_number' => $r->mobile_number,

                'profile_image' => null,

                'company_name' => null,

                'company_logo' => null,

            ])->values()->all()

            : [],
    ]);

} else {

    $masterData['recruiters'] = $workassistRecruiters;
}

        // Response-only cleanup for the Applications listing. Keep filter master data,
        // counts, pagination, identifiers, and every existing boolean flag intact.
        $mappedApplications = collect($mappedApplications)->map(function ($application) {
            $keep = [
                'id', 'application_id', 'external_application_id', 'job_application_id',
                'candidate_id', 'job_seeker_id', 'external_candidate_id',
                'candidate_source', 'job_source', 'external_job_id',
                'workassist_job_id', 'ats_job_id', 'job_id',
               'candidate', 'job', 'stage', 'status', 'candidate_status', 'recruiter',
                'application_status_id', 'applied_on', 'applied_at',
                'created_at', 'read_at_by_recruiter', 'source',
                'pipeline_id', 'pipeline_stage_id', 'candidate_pipeline_mapping_id',
            ];

            $trimNested = function (array $data, array $allowed) use (&$trimNested) {
                $result = array_intersect_key($data, array_flip($allowed));
                // Preserve all existing true/false flags, including nested flags.
                foreach ($data as $key => $value) {
                    if (is_bool($value)) {
                        $result[$key] = $value;
                    } elseif (is_array($value) && ! array_is_list($value)) {
                        $flags = $trimNested($value, []);
                        if ($flags !== []) {
                            if (! array_key_exists($key, $result)) {
                                $result[$key] = $flags;
                            } elseif (is_array($result[$key])) {
                                $result[$key] = array_replace_recursive($flags, $result[$key]);
                            }
                        }
                    }
                }
                return $result;
            };

            $result = $trimNested($application, $keep);
            $nestedFields = [
                'candidate' => [
                    'id', 'name', 'first_name', 'last_name', 'email',
                    'country_code', 'mobile_number', 'full_mobile_number',
                    'avatar', 'profile_image', 'candidate_source',
                ],
                'job' => [
                    'id', 'job_title', 'title', 'slug', 'location',
                    'ats_job_id', 'workassist_job_id', 'external_job_id',
                    'job_source', 'is_workassist_job', 'is_ats_posted_job',
                    'is_ats_job_only', 'is_pipeline_aligned', 'pipeline_details',
                ],
                'stage' => ['id', 'name', 'short_code'],
                'status' => ['id', 'name', 'short_code'],
                'candidate_status' => ['id', 'name', 'short_code'],
                'recruiter' => [
                    'id', 'name', 'email', 'country_code', 'mobile_number',
                    'profile_image', 'company_name', 'company_logo',
                ],
            ];
            foreach ($nestedFields as $key => $allowed) {
                if (isset($application[$key]) && is_array($application[$key])) {
                    $result[$key] = $trimNested($application[$key], $allowed);
                }
            }
            if (isset($application['job']['pipeline_details'])
                && is_array($application['job']['pipeline_details'])) {
                $result['job']['pipeline_details'] = $trimNested(
                    $application['job']['pipeline_details'],
                    ['mapping_id', 'pipeline_id', 'pipeline_name']
                );
            }
            return $result;
        })->values()->toArray();

        data_set($responseData, 'data.applications.data', $mappedApplications);
        data_set($responseData, 'data.master_data', $masterData);

        if (! $needsWorkassistApi) {
        data_set(
            $responseData,
            'data.applications.from',
            count($mappedApplications) > 0
                ? data_get($responseData, 'data.applications.from', 1)
                : null
        );

        data_set(
            $responseData,
            'data.applications.to',
            count($mappedApplications) > 0
                ? (
                    (int) data_get($responseData, 'data.applications.from', 1)
                    + count($mappedApplications)
                    - 1
                )
                : null
        );

        }

        data_set(
            $responseData,
            'data.applications.total',
            (! $needsWorkassistApi)
                ? $atsOnlyTotal
                : data_get($responseData, 'data.applications.total', count($mappedApplications))
        );

        if (! $needsWorkassistApi) {
            $page = max((int) $request->get('page', 1), 1);
            $perPage = max((int) $request->get('per_page', 10), 1);
            $paginator = new \Illuminate\Pagination\LengthAwarePaginator($mappedApplications, $atsOnlyTotal, $perPage, $page, ['path' => $request->url(), 'query' => $request->query()]);
            data_set($responseData, 'data.applications', $paginator->toArray());
            data_set($responseData, 'data.applications.current_page', $page);
            data_set($responseData, 'data.applications.per_page', $perPage);
            data_set($responseData, 'data.applications.last_page', max((int) ceil($atsOnlyTotal / $perPage), 1));
            data_set($responseData, 'data.applications.from', count($mappedApplications) ? (($page - 1) * $perPage + 1) : null);
            data_set($responseData, 'data.applications.to', count($mappedApplications) ? (($page - 1) * $perPage + count($mappedApplications)) : null);
        }

        data_forget($responseData, 'data.filters');

        return response()->json($responseData, 200);

    } catch (Exception $e) {
        Log::error('ATS applications fetch error: ' . $e->getMessage());

        return response()->json([
            'status' => 500,
            'message' => 'Something went wrong.',
            'data' => null,
        ], 500);
    }
}
private function atsApplicationScope(
    array $sources,
    Request $request,
    array $visibleUserIds,
    bool $isSuperAdmin
) {
    return AtsJobApplication::query()

        ->whereIn('job_source', $sources)

        ->where(function ($q) {

            $published = $this->atsWorkassistJobMappingQuery()
                ->where('sync_status', 'published')
                ->whereNotNull('external_job_id')
                ->whereNotNull('ats_job_id')
                ->select('ats_job_id');

            $q->where(fn ($sub) =>
                $sub->where('job_source', 'ats_jobs_only')
                    ->whereNotIn('job_id', clone $published)
            )->orWhere(fn ($sub) =>
                $sub->where('job_source', 'ats_posted_workassist_job')
                    ->whereIn('job_id', clone $published)
            );
        })

        ->whereHas('job')

      ->where(
    'organization_id',
    $request->user()->organization_id
)

->whereHas('cvApproval', function ($cv) use ($request) {

    $cv->where(
        'organization_id',
        $request->user()->organization_id
    )

    ->whereIn('status', [
    'Pending',
    'Approved',
    'Rejected',
]);
})

->when(
    ! $isSuperAdmin ||
    (
        $request->filled('recruiter_id') &&
        strtolower(trim((string) $request->recruiter_id)) !== 'all'
    ),

    function ($q) use (
        $request,
        $visibleUserIds,
        $isSuperAdmin
    ) {

        $selectedUserIds = $visibleUserIds;

        if ($isSuperAdmin) {

            $recruiterId = trim(
                (string) $request->recruiter_id
            );

            if (! ctype_digit($recruiterId)) {

                $q->whereRaw('1 = 0');

                return;
            }

            $selectedUserIds = \App\Models\User::query()

                ->where(
                    'organization_id',
                    $request->user()->organization_id
                )

                ->where('id', (int) $recruiterId)

                ->pluck('id')

                ->map(fn ($id) => (int) $id)

                ->toArray();
        }

        $q->where(function ($visible) use ($selectedUserIds) {

            // User ki khud ki jobs.
            $visible->whereHas(
                'job',
                function ($job) use ($selectedUserIds) {

                    $job->whereIn(
                        'recruiter_id',
                        $selectedUserIds
                    );
                }
            )

            // Dusre users ki jobs mein sourced CV.
            ->orWhereIn(
                'sourced_by',
                $selectedUserIds
            );
        });
    }
)

        ->where(function ($q) {

            $q->where(fn ($sub) =>
                $sub->whereIn('candidate_source', [
                    'ats_registered',
                    'ats_candidate',
                ])->whereNotNull('candidate_id')
            )

            ->orWhere(fn ($sub) =>
                $sub->whereIn('candidate_source', [
                    'workassist_registered',
                    'workassist_candidate',
                ])->whereNotNull('external_candidate_id')
            );
        })

        ->when(
            $request->candidate_source === 'ats_candidate',
            fn ($q) => $q->whereIn('candidate_source', [
                'ats_registered',
                'ats_candidate',
            ])
        )

        ->when(
            $request->candidate_source === 'workassist_candidate',
            fn ($q) => $q->whereIn('candidate_source', [
                'workassist_registered',
                'workassist_candidate',
            ])
        )

        ->when(
            $request->filled('job_search'),
            function ($q) use ($request) {

                $search = $request->job_search;

                $q->whereHas('job', function ($job) use ($search) {

                    $job->where(function ($sub) use ($search) {

                        $sub->where(
                            'job_title',
                            'like',
                            "%{$search}%"
                        )->orWhere(
                            'slug',
                            'like',
                            "%{$search}%"
                        );
                    });
                });
            }
        );
}
private function buildAtsApplicationSummary(
    iterable $rows
): array {

    $summary = [
        'in_progress' => 0,
        'under_review' => 0,
        'interview' => 0,
        'offered' => 0,
        'rejected' => 0,
        'total_applications' => 0,
    ];

    $tabStatusMap =
        CandidateApplicationService::TAB_STATUS_MAP;

    foreach ($rows as $row) {

        $statusId = (int) $row['application_status_id'];

        $total = (int) $row['total'];

        $summary['total_applications'] += $total;

        foreach ($tabStatusMap as $tab => $statusIds) {

            if (
                array_key_exists($tab, $summary) &&
                in_array($statusId, $statusIds, true)
            ) {
                $summary[$tab] += $total;
            }
        }
    }

    return $summary;
}

private function applicationJobSourceMaster(string $source): array
{
    if (in_array($source, ['workassist_all', 'workassist_job'], true)) {
        return [
            ['id' => 'workassist_job', 'name' => 'Workassist Jobs'],
        ];
    }

    return [
        ['id' => 'ats_all', 'name' => 'All Jobs'],
        ['id' => 'ats_posted_workassist_job', 'name' => 'ATS Posted Jobs'],
        ['id' => 'ats_jobs_only', 'name' => 'ATS Jobs Only'],
    ];
}

private function getSourceScopedAtsApplicationMasterData(array $visibleUserIds, Request $request): array
{
    $sources = match ($request->get('job_source', 'workassist_job')) {
        'workassist_all' => ['workassist_job'],
        'ats_all' => ['ats_posted_workassist_job', 'ats_jobs_only'],
        default => [$request->get('job_source', 'workassist_job')],
    };

    $mappings = CandidatePipelineMapping::with([
        'job:id,job_title,slug,recruiter_id',
        'job.jobLocation:id,state_id,city_name',
        'job.jobLocation.state:id,state_name',
        'pipeline:id,name,status',
        'pipelineStage:id,pipeline_id,name,slug,status',
        'creator:id,first_name,last_name,email,mobile_number',
    ])
        ->whereIn('job_source', $sources)
        ->whereNotNull('candidate_id')
        ->whereIn('candidate_source', ['ats_registered', 'ats_candidate'])
        ->where(function ($q) use ($visibleUserIds) {
            $q->whereIn('created_by', $visibleUserIds)
                ->orWhereHas('job', fn ($job) => $job->whereIn('recruiter_id', $visibleUserIds));
        })
        ->when($request->filled('pipeline_id'), fn ($q) => $q->where('pipeline_id', $request->pipeline_id))
        ->when($request->filled('job_search'), function ($q) use ($request) {
            $search = $request->job_search;
            $q->whereHas('job', fn ($job) => $job->where('job_title', 'like', "%{$search}%")
                ->orWhere('slug', 'like', "%{$search}%"));
        })
        ->get();

    $jobs = $mappings->pluck('job')->filter()->unique('id');
    $pipelines = $mappings->pluck('pipeline')->filter()->unique('id');
    $stages = $mappings->pluck('pipelineStage')->filter()->unique('id');
    $recruiters = $mappings->pluck('creator')->filter()->unique('id');

    return [
        'jobs' => $jobs->map(fn ($job) => ['id' => $job->id, 'name' => $job->job_title, 'slug' => $job->slug])->values()->toArray(),
        'locations' => $jobs->flatMap(fn ($job) => $job->jobLocation ?? [])
            ->filter()->map(fn ($city) => [
                'id' => $city->city_name,
                'name' => $city->city_name . ($city->state?->state_name ? '-' . $city->state->state_name : ''),
            ])->unique('id')->values()->toArray(),
        'pipelines' => $pipelines->map(fn ($pipeline) => [
            'id' => $pipeline->id, 'name' => $pipeline->name, 'status' => $pipeline->status,
        ])->values()->toArray(),
        'stages' => $stages->map(fn ($stage) => [
            'id' => $stage->id, 'name' => $stage->name, 'short_code' => $stage->slug,
        ])->values()->toArray(),
        'tabs' => collect([['id' => 'all', 'name' => 'All']])->merge($stages->map(fn ($stage) => [
            'id' => $stage->slug, 'name' => $stage->name,
        ]))->values()->toArray(),
        'recruiters' => $recruiters->map(fn ($recruiter) => [
            'id' => $recruiter->id,
            'name' => trim(($recruiter->first_name ?? '') . ' ' . ($recruiter->last_name ?? '')),
            'email' => $recruiter->email,
            'country_code' => null,
            'mobile_number' => $recruiter->mobile_number,
            'profile_image' => null,
            'company_name' => null,
            'company_logo' => null,
        ])->values()->toArray(),
    ];
}

private function atsWorkassistJobMappingQuery()
{
    return AtsJobMapping::query()
        ->whereIn(DB::raw('LOWER(TRIM(external_platform))'), [
            'workassist',
            'workasssit',
        ]);
}

private function getExternalJobIdFromApplication(array $application): ?int
{
    $externalJobId = $application['external_job_id']
        ?? $application['workassist_job_id']
        ?? data_get($application, 'job.workassist_job_id')
        ?? data_get($application, 'job.external_job_id')
        ?? data_get($application, 'job.id')
        ?? null;

    return $externalJobId ? (int) $externalJobId : null;
}

private function getAtsWorkassistMappingsByExternalJobId(array $externalJobIds)
{
    $externalJobIds = collect($externalJobIds)
        ->filter()
        ->map(fn ($id) => (int) $id)
        ->unique()
        ->values()
        ->toArray();

    if (empty($externalJobIds)) {
        return collect();
    }

    return $this->atsWorkassistJobMappingQuery()
        ->whereIn('external_job_id', $externalJobIds)
        ->where('sync_status', 'published')
        ->whereNotNull('external_job_id')
        ->get()
        ->keyBy(function ($mapping) {
            return (int) $mapping->external_job_id;
        });
}

private function getApplicationPipelineMappings($applications, $mappingsByExternalJobId)
{
    $jobKeys = collect($applications)
        ->map(function ($application) use ($mappingsByExternalJobId) {
            $externalJobId = $this->getExternalJobIdFromApplication($application);

            $mapping = $externalJobId
                ? ($mappingsByExternalJobId[(int) $externalJobId] ?? null)
                : null;

            $jobSource = $mapping ? 'ats_posted_workassist_job' : 'workassist_job';
            $jobId = $mapping ? (int) $mapping->ats_job_id : null;

            return [
                'job_source' => $jobSource,
                'job_id' => $jobId,
                'external_job_id' => $externalJobId,
            ];
        })
        ->filter(fn ($row) => ! empty($row['external_job_id']) || ! empty($row['job_id']))
        ->unique(function ($row) {
            return $this->makeApplicationPipelineKey(
                $row['job_source'],
                $row['job_id'],
                $row['external_job_id']
            );
        })
        ->values();

    if ($jobKeys->isEmpty()) {
        return collect();
    }

  return JobPipelineMapping::with([
    'pipeline:id,name,status',
])
        ->where('status', 'active')
        ->where(function ($q) use ($jobKeys) {
            foreach ($jobKeys as $jobKey) {
                if ($jobKey['job_source'] === 'workassist_job') {
                    $q->orWhere(function ($sub) use ($jobKey) {
                        $sub->where('job_source', 'workassist_job')
                            ->where('external_job_id', $jobKey['external_job_id']);
                    });
                } else {
                    $q->orWhere(function ($sub) use ($jobKey) {
                        $sub->where('job_source', 'ats_posted_workassist_job')
                            ->where('job_id', $jobKey['job_id']);
                    });
                }
            }
        })
        ->get()
        ->keyBy(function ($mapping) {
            return $this->makeApplicationPipelineKey(
                $mapping->job_source,
                $mapping->job_id,
                $mapping->external_job_id
            );
        });
}

private function getApplicationCandidatePipelineMappings(
    array $externalCandidateIds,
    array $externalJobIds,
    $mappingsByExternalJobId
) {
    $externalCandidateIds = collect($externalCandidateIds)
        ->filter()
        ->map(fn ($id) => (int) $id)
        ->unique()
        ->values()
        ->toArray();

    $externalJobIds = collect($externalJobIds)
        ->filter()
        ->map(fn ($id) => (int) $id)
        ->unique()
        ->values()
        ->toArray();

    if (empty($externalCandidateIds) || empty($externalJobIds)) {
        return collect();
    }

    $mappedAtsJobIds = collect($mappingsByExternalJobId)
        ->pluck('ats_job_id')
        ->filter()
        ->map(fn ($id) => (int) $id)
        ->unique()
        ->values()
        ->toArray();

  return CandidatePipelineMapping::with([
    'pipelineStage:id,pipeline_id,name,slug,status',
])
        ->where('candidate_source', 'workassist_registered')
        ->whereIn('external_candidate_id', $externalCandidateIds)
        ->where('status', 'active')
        ->where(function ($q) use ($externalJobIds, $mappedAtsJobIds) {
            $q->where(function ($sub) use ($externalJobIds) {
                $sub->where('job_source', 'workassist_job')
                    ->whereIn('external_job_id', $externalJobIds);
            });

            if (! empty($mappedAtsJobIds)) {
                $q->orWhere(function ($sub) use ($mappedAtsJobIds) {
                    $sub->where('job_source', 'ats_posted_workassist_job')
                        ->whereIn('job_id', $mappedAtsJobIds);
                });
            }
        })
        ->get()
        ->keyBy(function ($mapping) {
            return $this->makeApplicationCandidatePipelineKey(
                $mapping->external_candidate_id,
                $mapping->job_source,
                $mapping->job_id,
                $mapping->external_job_id
            );
        });
}

private function getAtsOnlyApplicationMasterData(array $visibleUserIds, Request $request): array
{
    /*
    |--------------------------------------------------------------------------
    | Master-data cache
    |--------------------------------------------------------------------------
    | Cache changes only when:
    | - visible users change
    | - job_search changes
    | - selected pipeline changes
    */
    $sortedVisibleUserIds = $visibleUserIds;
    sort($sortedVisibleUserIds);

    $cacheKey = 'ats_only_application_master_data:' . md5(json_encode([
        'visible_user_ids' => $sortedVisibleUserIds,
        'job_search' => trim((string) $request->get('job_search', '')),
        'pipeline_id' => $request->filled('pipeline_id')
            ? (int) $request->pipeline_id
            : null,
    ]));

    return Cache::remember(
        $cacheKey,
        now()->addHours(6),
        function () use ($visibleUserIds, $request) {
            $baseAtsOnlyMappingsQuery = CandidatePipelineMapping::query()
                ->where('job_source', 'ats_jobs_only')
                ->whereNotNull('job_id')
                ->whereHas('job', function ($q) use ($visibleUserIds) {
                    $q->whereIn('recruiter_id', $visibleUserIds);
                });

            $applicationJobIds = (clone $baseAtsOnlyMappingsQuery)
                ->pluck('job_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();

            $atsJobsQuery = JobBasicDetail::query()
                ->whereIn(
                    'id',
                    ! empty($applicationJobIds)
                        ? $applicationJobIds
                        : [-1]
                )
                ->whereIn('recruiter_id', $visibleUserIds);

            if ($request->filled('job_search')) {
                $jobSearch = $request->job_search;

                $atsJobsQuery->where(function ($q) use ($jobSearch) {
                    $q->where('job_title', 'like', "%{$jobSearch}%")
                        ->orWhere('slug', 'like', "%{$jobSearch}%");
                });
            }

            $atsJobs = $atsJobsQuery
                ->with(['jobLocation:id,state_id,city_name', 'jobLocation.state:id,state_name'])
                ->select(
                    'id',
                    'job_title',
                    'slug',
                    'recruiter_id'
                )
                ->orderByDesc('id')
                ->get();

            $jobIdsForMaster = $atsJobs
                ->pluck('id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();

            $pipelineMappings = CandidatePipelineMapping::with([
                'pipeline:id,name,description,is_default,status',
                'pipeline.stages:id,pipeline_id,name,slug,status',
            ])
                ->where('job_source', 'ats_jobs_only')
                ->whereIn(
                    'job_id',
                    ! empty($jobIdsForMaster)
                        ? $jobIdsForMaster
                        : [-1]
                )
                ->whereNotNull('pipeline_id')
                ->get();

            $pipelines = $pipelineMappings
                ->pluck('pipeline')
                ->filter()
                ->unique('id')
                ->map(function ($pipeline) {
                    return [
                        'id' => $pipeline->id,
                        'name' => $pipeline->name,
                        'status' => $pipeline->status,
                    ];
                })
                ->values()
                ->toArray();

            $selectedPipelineId = $request->filled('pipeline_id')
                ? (int) $request->pipeline_id
                : null;

            $selectedPipelineMappings = $selectedPipelineId
                ? $pipelineMappings->where(
                    'pipeline_id',
                    $selectedPipelineId
                )
                : collect();

            $stages = $selectedPipelineMappings
                ->flatMap(function ($mapping) {
                    return $mapping->pipeline?->stages ?? [];
                })
                ->filter()
                ->where('status', 'active')
                ->unique('id')
                ->map(function ($stage) {
                    return [
                        'id' => $stage->id,
                        'name' => $stage->name,
                        'short_code' => $stage->slug,
                    ];
                })
                ->values()
                ->toArray();

            $tabs = ! empty($stages)
                ? collect([
                    [
                        'id' => 'all',
                        'name' => 'All',
                    ],
                ])
                    ->merge(
                        collect($stages)->map(function ($stage) {
                            return [
                                'id' => $stage['short_code'],
                                'name' => $stage['name'],
                            ];
                        })
                    )
                    ->values()
                    ->toArray()
                : [
                    [
                        'id' => 'all',
                        'name' => 'All',
                    ],
                ];

            $locations = $atsJobs
                ->flatMap(function ($job) {
                    return $job->jobLocation ?? [];
                })
                ->filter()
                ->map(function ($city) {
                    return [
                        'id' => $city->city_name,
                        'name' => $city->city_name . ($city->state?->state_name ? '-' . $city->state->state_name : ''),
                    ];
                })
                ->filter(fn ($location) => ! empty($location['id']))
                ->unique('id')
                ->sortBy('id')
                ->values()
                ->toArray();

            $recruiters = CandidatePipelineMapping::with([
                'creator:id,first_name,last_name,email,mobile_number',
            ])
                ->where('job_source', 'ats_jobs_only')
                ->whereIn(
                    'job_id',
                    ! empty($jobIdsForMaster)
                        ? $jobIdsForMaster
                        : [-1]
                )
                ->whereNotNull('created_by')
                ->get()
                ->pluck('creator')
                ->filter()
                ->unique('id')
                ->map(function ($recruiter) {
                    $name = trim(
                        ($recruiter->first_name ?? '')
                        . ' '
                        . ($recruiter->last_name ?? '')
                    );

                    return [
                        'id' => $recruiter->id,
                        'name' => $name,
                        'email' => $recruiter->email,
                        'country_code' => null,
                        'mobile_number' => $recruiter->mobile_number,
                        'profile_image' => null,
                        'company_name' => null,
                        'company_logo' => null,
                    ];
                })
                ->values()
                ->toArray();

            return [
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

                'tabs' => $tabs,

                'stages' => $stages,

                'status' => [
                    [
                        'id' => 'active',
                        'name' => 'Active',
                        'short_code' => 'active',
                    ],
                    [
                        'id' => 'inactive',
                        'name' => 'Inactive',
                        'short_code' => 'inactive',
                    ],
                ],

                'jobs' => $atsJobs
                    ->map(function ($job) {
                        return [
                            'id' => $job->id,
                            'name' => $job->job_title,
                            'slug' => $job->slug,
                        ];
                    })
                    ->values()
                    ->toArray(),

                'recruiters' => $recruiters,

                'locations' => $locations,

                'pipelines' => $pipelines,

                'job_source' => [
                    [
                        'id' => 'all',
                        'name' => 'All Jobs',
                    ],
                    [
                        'id' => 'ats_jobs_only',
                        'name' => 'ATS Jobs Only',
                    ],
                    [
                        'id' => 'ats_posted_workassist_job',
                        'name' => 'ATS Posted Jobs',
                    ],
                    [
                        'id' => 'workassist_job',
                        'name' => 'Workassist Jobs',
                    ],
                ],

                'candidate_source' => [
                    [
                        'id' => 'all',
                        'name' => 'All Candidates',
                    ],
                    [
                        'id' => 'ats_candidate',
                        'name' => 'ATS Candidates',
                    ],
                    [
                        'id' => 'workassist_candidate',
                        'name' => 'Workassist Candidates',
                    ],
                ],
            ];
        }
    );
}

private function getAtsOnlyApplicationSummary(array $visibleUserIds, Request $request): array
{
    $query = CandidatePipelineMapping::with(['pipelineStage:id,pipeline_id,name,slug,status'])
        ->where('job_source', 'ats_jobs_only')
        ->whereNotNull('job_id')
        ->whereHas('job', function ($q) use ($visibleUserIds) {
            $q->whereIn('recruiter_id', $visibleUserIds);
        })
        ->when($request->filled('candidate_source') && $request->candidate_source !== 'all', function ($q) use ($request) {
            if ($request->candidate_source === 'workassist_candidate') {
                $q->whereRaw('1 = 0');
            }
        })
        ->when($request->filled('job_id'), function ($q) use ($request) {
            $q->where('job_id', $request->job_id);
        })
        ->when($request->filled('pipeline_id'), function ($q) use ($request) {
            $q->where('pipeline_id', $request->pipeline_id);
        })
        ->when($request->filled('stage_id'), function ($q) use ($request) {
            $q->whereHas('pipelineStage', function ($stageQuery) use ($request) {
                $stageQuery->where('id', $request->stage_id);
            });
        })
        ->when($request->filled('stage'), function ($q) use ($request) {
            $stage = $request->stage;

            $q->whereHas('pipelineStage', function ($stageQuery) use ($stage) {
                $stageQuery->where('name', 'like', "%{$stage}%")
                    ->orWhere('slug', 'like', "%{$stage}%");
            });
        })
        ->when($request->filled('status'), function ($q) use ($request) {
            $status = strtolower($request->status);

            $q->whereHas('candidate', function ($candidate) use ($status) {
                $candidate->whereRaw('LOWER(status) = ?', [$status])
                    ->orWhereRaw('LOWER(status) LIKE ?', ["%{$status}%"]);
            });
        })
        ->when($request->filled('location'), function ($q) use ($request) {
            $location = $request->location;

            $q->whereHas('job.jobLocation', function ($locationQuery) use ($location) {
                $locationQuery->where('city_name', 'like', "%{$location}%");
            });
        })
        ->when($request->filled('search'), function ($q) use ($request) {
            $search = $request->search;

            $q->where(function ($sub) use ($search) {
                $sub->whereHas('candidate', function ($candidate) use ($search) {
                    $candidate->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('mobile_number', 'like', "%{$search}%");
                })
                ->orWhereHas('job', function ($job) use ($search) {
                    $job->where('job_title', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%");
                });
            });
        });

    $mappings = $query->get();

    $summary = [
        'total_applications' => $mappings->count(),
        'in_progress' => 0,
        'under_review' => 0,
        'interview' => 0,
        'offered' => 0,
        'rejected' => 0,
    ];

    foreach ($mappings as $mapping) {
        $stageSlug = $mapping->pipelineStage?->slug;

        if (! $stageSlug) {
            continue;
        }

        if (! array_key_exists($stageSlug, $summary)) {
            $summary[$stageSlug] = 0;
        }

        $summary[$stageSlug]++;
    }

    return $summary;
}

private function makeApplicationPipelineKey($jobSource, $jobId = null, $externalJobId = null): string
{
    if ($jobSource === 'workassist_job') {
        return 'workassist_job:' . (int) $externalJobId;
    }

    return 'ats_posted_workassist_job:' . (int) $jobId;
}

private function makeApplicationCandidatePipelineKey($externalCandidateId, $jobSource, $jobId = null, $externalJobId = null): string
{
    return (int) $externalCandidateId . ':' . $this->makeApplicationPipelineKey(
        $jobSource,
        $jobId,
        $externalJobId
    );
}

    public function export(Request $request)
{
    try {
        $user = $request->user();

        $recruiterMapping = $user->workassistRecruiterMapping()->first();

        if (! $recruiterMapping || ! $recruiterMapping->external_auth_key) {
            return response()->json([
                'status' => 404,
                'message' => 'Workassist auth key not found.',
                'data' => null,
            ], 404);
        }

        $visibleUserIds = method_exists($user, 'visibleUserIds')
            ? $user->visibleUserIds()
            : [$user->id];

        $externalRecruiterIds = AtsUserRecruiterMapping::whereIn('ats_user_id', $visibleUserIds)
            ->where('external_platform', 'workassist')
            ->where('is_active', true)
            ->pluck('external_recruiter_id')
            ->filter()
            ->values()
            ->toArray();

        if (empty($externalRecruiterIds)) {
            return Excel::download(
                new WorkassistApplicationsExport([]),
                'applications.xlsx'
            );
        }

        $response = Http::withHeaders([
            'authkey' => $recruiterMapping->external_auth_key,
            'Accept' => 'application/json',
        ])->post(rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job-applications', [
        // ])->post('https://web.workassist.in/api/v1/ats/job-applications', [
            'external_recruiter_ids' => $externalRecruiterIds,
            'recruiter_id' => $request->recruiter_id,
            'search' => $request->search,
            'job_id' => $request->job_id,
            'stage' => $request->stage,
            'status' => $request->status,
            'location' => $request->location,
            'tab' => $request->tab,
            'per_page' => 10000,
            'page' => 1,
        ]);

        if (! $response->successful()) {
            return response()->json([
                'status' => 500,
                'message' => 'Unable to export applications from Workassist.',
                'data' => [
                    'error' => $response->body(),
                ],
            ], 500);
        }

        $applications = data_get($response->json(), 'data.applications.data', []);

        $externalJobIds = collect($applications)
            ->pluck('external_job_id')
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        $mappings = AtsJobMapping::whereIn('external_job_id', $externalJobIds)
            ->where('external_platform', 'workassist')
            ->where('sync_status', 'published')
            ->get()
            ->keyBy('external_job_id');

        $applications = collect($applications)->map(function ($application) use ($mappings) {
            $externalJobId = $application['external_job_id'] ?? null;
            $mapping = $externalJobId ? ($mappings[$externalJobId] ?? null) : null;

            $application['workassist_job_id'] = $externalJobId;
            $application['ats_job_id'] = $mapping ? $mapping->ats_job_id : null;
            $application['job_source'] = $mapping ? 'ats_posted_workassist_job' : 'workassist_job';
            $application['is_workassist_job'] = true;
            $application['is_ats_posted_job'] = $mapping ? true : false;

            if (isset($application['job'])) {
                $application['job']['id'] = $mapping ? $mapping->ats_job_id : $externalJobId;
                $application['job']['ats_job_id'] = $mapping ? $mapping->ats_job_id : null;
                $application['job']['workassist_job_id'] = $externalJobId;
                $application['job']['job_source'] = $mapping ? 'ats_posted_workassist_job' : 'workassist_job';
                $application['job']['is_workassist_job'] = true;
                $application['job']['is_ats_posted_job'] = $mapping ? true : false;
            }

            return $application;
        })->values()->toArray();

        return Excel::download(
            new WorkassistApplicationsExport($applications),
            'applications.xlsx'
        );

    } catch (Exception $e) {
        Log::error('ATS applications export error: ' . $e->getMessage());

        return response()->json([
            'status' => 500,
            'message' => 'Something went wrong.',
            'data' => null,
        ], 500);
    }
}


}