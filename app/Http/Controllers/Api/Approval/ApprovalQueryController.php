<?php

namespace App\Http\Controllers\Api\Approval;

use App\Http\Controllers\Controller;
use App\Services\Approvals\ApprovalQueryService;
use App\Models\AtsCommon\AtsApprovalQuery;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ApprovalQueryController extends Controller
{
    public function __construct(private ApprovalQueryService $service) {}

    private function result($data, string $message = 'Success', int $status = 200)
    {
        return response()->json(data_res($status, $message, $data), $status);
    }

   private function invalid($validator, bool $showActualMessage = true)
{
    return response()->json(
        data_res(
            422,
            $showActualMessage
                ? $validator->errors()->first()
                : Config::get('api_messages.invalid'),
            $validator->errors()
        ),
        422
    );
}

    private function filterValidator(Request $request)
    {
        return Validator::make($request->all(), [
            'approval_type' => 'nullable|in:job,cv', 'approval_id' => 'nullable|integer|min:1',
            'job_id' => 'nullable|integer|min:1', 'status' => 'nullable|in:Open,In Progress,Closed',
            'search' => 'nullable|string|max:255', 'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1','company_id' => 'nullable|integer|min:1',
'location_id' => 'nullable|integer|min:1',
'location' => 'nullable|string|max:255',
        ]);
    }
    private function myQueryPerson($person): ?array
{
    if (! $person) {
        return null;
    }

    return [
        'id' => (int) $person->id,

        'name' => trim(
            ($person->first_name ?? '') . ' ' .
            ($person->last_name ?? '')
        ),

        'profile_image' => $person->avatar_url ?? null,
    ];
}
private function myQueryDate($date): ?array
{
    if (! $date) {
        return null;
    }

    $date = \Carbon\Carbon::parse($date, 'UTC')
        ->setTimezone('Asia/Kolkata');

    return [
        'date' => $date->format('d-m-Y'),
        'time' => $date->format('h:i A'),
    ];
}
private function myQueryLocationFilter(
    $query,
    string $location
): void {
    $location = trim($location);

    $parts = array_map(
        'trim',
        explode('-', $location, 2)
    );

    if (
        count($parts) === 2
        && $parts[0] !== ''
        && $parts[1] !== ''
    ) {
        $query->where(
            'city_name',
            'like',
            '%' . $parts[0] . '%'
        )->whereHas(
            'state',
            fn ($state) => $state->where(
                'state_name',
                'like',
                '%' . $parts[1] . '%'
            )
        );

        return;
    }

    $query->where(function ($q) use ($location) {
        $q->where(
            'city_name',
            'like',
            '%' . $location . '%'
        )->orWhereHas(
            'state',
            fn ($state) => $state->where(
                'state_name',
                'like',
                '%' . $location . '%'
            )
        );
    });
}
private function myQueryWorkassistCandidates(
    array $candidateIds
): \Illuminate\Support\Collection {
    $candidateIds = collect($candidateIds)
        ->filter()
        ->map(fn ($id) => (int) $id)
        ->unique()
        ->values();

    $candidates = collect();

    if ($candidateIds->isEmpty()) {
        return $candidates;
    }

    foreach ($candidateIds->chunk(100) as $chunk) {
        $response = Http::connectTimeout(5)
            ->timeout(20)
            ->withHeaders([
                'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
                'Accept' => 'application/json',
            ])
            ->post(
                rtrim(
                    (string) env('WORKASSIST_API_URL'),
                    '/'
                ) . '/api/v1/ats/job-seekers-details',
                [
                    'job_seeker_ids' => $chunk->values()->all(),
                ]
            );

        if (
            ! $response->successful()
            || (int) $response->json('status') !== 200
        ) {
            throw new \RuntimeException(
                'Unable to fetch Workassist candidate details.'
            );
        }

        $body = $response->json();

        $rows = data_get(
            $body,
            'data.job_seekers.data',
            data_get(
                $body,
                'data.job_seekers',
                data_get(
                    $body,
                    'data.data',
                    data_get($body, 'data', [])
                )
            )
        );

        if (! is_array($rows)) {
            throw new \RuntimeException(
                'Invalid Workassist candidate response.'
            );
        }

        foreach ($rows as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            $id = (int) (
                $candidate['id']
                ?? $candidate['job_seeker_id']
                ?? 0
            );

            if (
                $id > 0
                && $chunk->contains($id)
            ) {
                $candidates->put(
                    $id,
                    $candidate
                );
            }
        }
    }

    return $candidates;
}
// START: Approval Query Dependent Master Helpers

private function queryLocationIds(array $data): ?array
{
    if (! empty($data['location_id'])) {

        return [
            (int) $data['location_id'],
        ];
    }

    if (empty($data['location'])) {
        return null;
    }

    $locationQuery = \App\Models\Common\City::query();

    // Preserve existing location text search logic.

    $this->myQueryLocationFilter(
        $locationQuery,
        trim($data['location'])
    );

    return $locationQuery
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->all();
}


private function queryDependentMasters(
    $visibleQuery,
    array $data,
    ?array $locationIds
): array {

    /*
    |--------------------------------------------------------------------------
    | Jobs Having Visible Query Records
    |--------------------------------------------------------------------------
    */

    $eligibleJobs = \App\Models\Job\JobBasicDetail::query()
        ->whereIn(
            'id',
            (clone $visibleQuery)
                ->reorder()
                ->select('ats_approval_queries.job_id')
                ->whereNotNull('ats_approval_queries.job_id')
                ->distinct()
        )
        ->with([
            'companyDetail:id,job_basic_detail_id,company_id',
            'companyDetail.company:id,company_name',
            'jobLocation:id,state_id,city_name',
            'jobLocation.state:id,state_name',
        ])
        ->get([
            'id',
            'job_title',
        ]);

    /*
    |--------------------------------------------------------------------------
    | Company Master
    |--------------------------------------------------------------------------
    */

    $companies = $eligibleJobs
        ->map(function ($job) {

            $company = $job->companyDetail?->company;

            return [
                'id' => $company?->id,
                'name' => $company?->company_name,
            ];
        })
        ->filter(
            fn ($company) => ! empty($company['id'])
        )
        ->unique('id')
        ->sortBy(
            'name',
            SORT_NATURAL | SORT_FLAG_CASE
        )
        ->values();

    /*
    |--------------------------------------------------------------------------
    | Company-wise Eligible Jobs
    |--------------------------------------------------------------------------
    */

    $locationMasterJobs = $eligibleJobs;

    if (! empty($data['company_id'])) {

        $companyId = (int) $data['company_id'];

        $locationMasterJobs = $eligibleJobs
            ->filter(function ($job) use ($companyId) {

                return (int) data_get(
                    $job,
                    'companyDetail.company_id'
                ) === $companyId;
            })
            ->values();
    }

    /*
    |--------------------------------------------------------------------------
    | Location Master
    |--------------------------------------------------------------------------
    */

    $locations = $locationMasterJobs
        ->flatMap(fn ($job) => $job->jobLocation)
        ->filter(
            fn ($location) => ! empty($location->city_name)
        )
        ->map(function ($location) {

            $stateName = $location->state?->state_name;

            return [
                'id' => (int) $location->id,

                'name' => $stateName
                    ? $location->city_name . '-' . $stateName
                    : $location->city_name,
            ];
        })
        ->unique('id')
        ->sortBy(
            'name',
            SORT_NATURAL | SORT_FLAG_CASE
        )
        ->values();

    /*
    |--------------------------------------------------------------------------
    | Company And Location-wise Job Master
    |--------------------------------------------------------------------------
    */

    $jobTitleMasterJobs = $locationMasterJobs;

    if ($locationIds !== null) {

        $jobTitleMasterJobs = $locationMasterJobs
            ->filter(function ($job) use ($locationIds) {

                return $job->jobLocation->contains(
                    fn ($location) => in_array(
                        (int) $location->id,
                        $locationIds,
                        true
                    )
                );
            })
            ->values();
    }

    $jobs = $jobTitleMasterJobs
        ->map(fn ($job) => [
            'id' => (int) $job->id,
            'name' => $job->job_title,
        ])
        ->unique('id')
        ->sortBy(
            'name',
            SORT_NATURAL | SORT_FLAG_CASE
        )
        ->values();

    return [
        'companies' => $companies,
        'locations' => $locations,
        'jobs' => $jobs,
    ];
}


private function applyQueryJobFilters(
    $query,
    array $data,
    ?array $locationIds
): void {

    if (! empty($data['company_id'])) {

        $companyId = (int) $data['company_id'];

        $query->whereHas(
            'job.companyDetail',
            function ($company) use ($companyId) {

                $company->where(
                    'company_id',
                    $companyId
                );
            }
        );
    }

    if ($locationIds !== null) {

        $query->whereHas(
            'job.jobLocation',
            function ($location) use ($locationIds) {

                $location->whereKey($locationIds);
            }
        );
    }
}

// END: Approval Query Dependent Master Helpers

    private function filtered(Request $request, array $data)
    {
        $q = $this->service->scope($request->user());
        foreach (['approval_type','approval_id','job_id','status'] as $key) {
            if (isset($data[$key])) $q->where($key, $data[$key]);
        }
        if (!empty($data['search'])) {
            $search = '%'.$data['search'].'%';
            $q->where(fn ($q) => $q->where('subject','like',$search)->orWhere('query_number','like',$search));
        }
        // START: Company And Location Query Filters

$this->applyQueryJobFilters(
    $q,
    $data,
    $this->queryLocationIds($data)
);

// END: Company And Location Query Filters
        return $q;
    }

    public function index(Request $request)
    {
        $validator = $this->filterValidator($request);
        if ($validator->fails()) return $this->invalid($validator);
        $queries = $this->filtered($request, $validator->validated())->latest('id')->paginate((int) $request->input('per_page',10));
        $queries->through(fn ($query) => $this->service->withActionFlags($request->user(), $query));
        return $this->result($queries);
    }

    public function summary(Request $request)
    {
        $validator = $this->filterValidator($request);
        if ($validator->fails()) return $this->invalid($validator);
        $q = $this->filtered($request, $validator->validated());
        return $this->result(['total' => (clone $q)->count(), 'open' => (clone $q)->where('status','Open')->count(),
            'in_progress' => (clone $q)->where('status','In Progress')->count(), 'closed' => (clone $q)->where('status','Closed')->count()]);
    }

    public function statusMaster()
    {
        return $this->result(array_map(fn ($s) => ['id'=>$s,'name'=>$s,'short_code'=>strtolower(str_replace(' ','_',$s))], ['Open','In Progress','Closed']));
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'approval_type' => 'required|in:job,cv',
            

'job_id' => 'required|integer|min:1',

'candidate_id' => 'required_if:approval_type,cv|nullable|integer|min:1',

'candidate_source' => 'required_if:approval_type,cv|nullable|in:ats_candidate,workassist_candidate',
            'subject' => 'required|string|max:255',
            'note' => 'required|string|max:10000',
        ], [
            'approval_type.required' => 'Approval type is required.',
            'approval_type.in' => 'Approval type must be job or cv.',
            'subject.required' => 'Subject is required.',
            'note.required' => 'Note is required.',
        ]);
        if ($validator->fails()) return $this->invalid($validator, false);
       return $this->result($this->service->raise($request->user(), $validator->validated()), 'Query raised successfully.', 200);
    }
    public function myQueries(Request $request)
{
    $validator = Validator::make($request->all(), [
        'user_id' => 'nullable|integer|min:1',
        'approval_type' => 'nullable|in:job,cv,all',
        'status' => 'nullable|in:Open,In Progress,Closed,all',

        'search' => 'nullable|string|max:255',
        'job_id' => 'nullable|integer|min:1',
        'job_title' => 'nullable|string|max:255',
        'location' => 'nullable|string|max:255',
        'company_id' => 'nullable|integer|min:1',
'location_id' => 'nullable|integer|min:1',

        'candidate_id' => 'nullable|integer|min:1',
        'email' => 'nullable|string|max:255',
        'mobile_number' => 'nullable|string|max:30',

        'from_date' => 'nullable|date_format:Y-m-d',
        'to_date' => 'nullable|date_format:Y-m-d|after_or_equal:from_date',

        'sort_by' => 'nullable|in:new_to_old,old_to_new,a_to_z,z_to_a',
        'page' => 'nullable|integer|min:1',
        'per_page' => 'nullable|integer|min:1|max:100',
    ]);

    if ($validator->fails()) {
        return $this->invalid($validator);
    }

    $data = $validator->validated();

    $user = $request->user();

    $isSuperAdmin = $this->service->isAdmin($user);

  $selectedUserId = $isSuperAdmin
    ? (isset($data['user_id']) ? (int) $data['user_id'] : null)
    : (int) ($data['user_id'] ?? $user->id);

if (! $isSuperAdmin && $selectedUserId !== (int) $user->id) {
    return $this->result(
        null,
        'You are not authorized to view another user queries.',
        403
    );
}

$selectedUser = $selectedUserId !== null
    ? User::query()->findOrFail($selectedUserId)
    : null;

/*
|--------------------------------------------------------------------------
| Query Visibility
|--------------------------------------------------------------------------
*/

$query = $this->service->scope($user);

if ($selectedUserId !== null) {
    $query->where(function ($q) use ($selectedUserId) {
        $q->where('raised_by', $selectedUserId)
            ->orWhere('requested_by', $selectedUserId)
            ->orWhereJsonContains(
                'tagged_user_ids',
                $selectedUserId
            );
    });
}

    /*
    |--------------------------------------------------------------------------
    | Approval Type
    |--------------------------------------------------------------------------
    */

    if (
        ! empty($data['approval_type'])
        && $data['approval_type'] !== 'all'
    ) {
        $query->where(
            'approval_type',
            $data['approval_type']
        );
    }

  
    /*
    |--------------------------------------------------------------------------
    | Candidate ID
    |--------------------------------------------------------------------------
    */

    if (! empty($data['candidate_id'])) {
        $candidateId = (int) $data['candidate_id'];

        $query->where(function ($q) use ($candidateId) {
            $q->where('candidate_id', $candidateId)
                ->orWhere(
                    'external_candidate_id',
                    $candidateId
                );
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Date Filters
    |--------------------------------------------------------------------------
    */

if (! empty($data['from_date'])) {
    $fromDate = \Carbon\Carbon::parse(
        $data['from_date'],
        'Asia/Kolkata'
    )->startOfDay()->setTimezone('UTC');

    $query->where(
        'created_at',
        '>=',
        $fromDate->toDateTimeString()
    );
}

if (! empty($data['to_date'])) {
    $toDate = \Carbon\Carbon::parse(
        $data['to_date'],
        'Asia/Kolkata'
    )->startOfDay()->addDay()->setTimezone('UTC');

    $query->where(
        'created_at',
        '<',
        $toDate->toDateTimeString()
    );
}

    /*
    |--------------------------------------------------------------------------
    | Workassist Candidates For Search
    |--------------------------------------------------------------------------
    */

    $search = trim((string) ($data['search'] ?? ''));
    $email = trim((string) ($data['email'] ?? ''));
    $mobile = trim((string) ($data['mobile_number'] ?? ''));

    $remoteCandidates = collect();

    try {
        // START: Permission-wise Query Dependent Masters

$locationIds = $this->queryLocationIds($data);

// Existing user visibility, approval type,
// candidate ID and date filtered query.

$dependentMasterQuery = clone $query;

// Selected query status for master.
// Existing summary calculation is not modified.

if (
    ! empty($data['status'])
    && $data['status'] !== 'all'
) {
    $dependentMasterQuery->where(
        'status',
        $data['status']
    );
}

$queryMasters = $this->queryDependentMasters(
    $dependentMasterQuery,
    $data,
    $locationIds
);

// Apply company and location to actual query listing.

$this->applyQueryJobFilters(
    $query,
    $data,
    $locationIds
);

// Existing job ID filter.

if (! empty($data['job_id'])) {

    $jobId = (int) $data['job_id'];

    $query->where(function ($q) use ($jobId) {

        $q->where('job_id', $jobId)
            ->orWhere('external_job_id', $jobId);
    });
}

// Existing job title filter.

if (! empty($data['job_title'])) {

    $query->whereHas(
        'job',
        function ($q) use ($data) {

            $q->where(
                'job_title',
                'like',
                '%' . trim($data['job_title']) . '%'
            );
        }
    );
}

// END: Permission-wise Query Dependent Masters
        if (
            $search !== ''
            || $email !== ''
            || $mobile !== ''
        ) {
            $externalCandidateIds = (clone $query)
                ->where(
                    'candidate_source',
                    'workassist_candidate'
                )
                ->whereNotNull('external_candidate_id')
                ->distinct()
                ->pluck('external_candidate_id')
                ->all();

            $remoteCandidates =
                $this->myQueryWorkassistCandidates(
                    $externalCandidateIds
                );
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate Email And Mobile Filters
        |--------------------------------------------------------------------------
        */

        foreach ([
            'email' => $email,
            'mobile_number' => $mobile,
        ] as $field => $value) {

            if ($value === '') {
                continue;
            }

            $matchedExternalIds = $remoteCandidates
                ->filter(function ($candidate) use ($field, $value) {
                    return mb_stripos(
                        (string) data_get($candidate, $field, ''),
                        $value
                    ) !== false;
                })
                ->keys()
                ->all();

            $query->where(function ($q) use (
                $field,
                $value,
                $matchedExternalIds
            ) {
                $q->where(function ($ats) use ($field, $value) {
                    $ats->where(
                        'candidate_source',
                        'ats_candidate'
                    )->whereHas(
                        'candidate',
                        fn ($candidate) => $candidate->where(
                            $field,
                            'like',
                            '%' . $value . '%'
                        )
                    );
                })->orWhere(function ($wa) use ($matchedExternalIds) {
                    $wa->where(
                        'candidate_source',
                        'workassist_candidate'
                    )->whereIn(
                        'external_candidate_id',
                        $matchedExternalIds
                    );
                });
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Common Search
        |--------------------------------------------------------------------------
        */

        if ($search !== '') {
            $term = '%' . $search . '%';

            $matchedExternalIds = $remoteCandidates
                ->filter(function ($candidate) use ($search) {
                    $name = data_get($candidate, 'full_name')
                        ?: data_get($candidate, 'name')
                        ?: trim(implode(' ', array_filter([
                            data_get($candidate, 'first_name'),
                            data_get($candidate, 'middle_name'),
                            data_get($candidate, 'last_name'),
                        ])));

                    foreach ([
                        $name,
                        data_get($candidate, 'email'),
                        data_get($candidate, 'mobile_number'),
                    ] as $value) {
                        if (
                            mb_stripos(
                                (string) $value,
                                $search
                            ) !== false
                        ) {
                            return true;
                        }
                    }

                    return false;
                })
                ->keys()
                ->all();

            $query->where(function ($q) use (
                $search,
                $term,
                $matchedExternalIds
            ) {
               $q->where('query_number', 'like', $term)
    ->orWhere('subject', 'like', $term)
    ->orWhereHas(
        'job',
        fn ($job) => $job->where(
            'job_title',
            'like',
            $term
        )
    )
    ->orWhereHas(
        'job.companyDetail.company',
        fn ($company) => $company->where(
            'company_name',
            'like',
            $term
        )
    )
                    ->orWhereHas(
                        'job.jobLocation',
                        function ($location) use ($search) {
                            $this->myQueryLocationFilter(
                                $location,
                                $search
                            );
                        }
                    )
                    ->orWhere(function ($ats) use ($term) {
                        $ats->where(
                            'candidate_source',
                            'ats_candidate'
                        )->whereHas(
                            'candidate',
                            function ($candidate) use ($term) {
                                $candidate
                                    ->where('full_name', 'like', $term)
                                    ->orWhere('email', 'like', $term)
                                    ->orWhere('mobile_number', 'like', $term);
                            }
                        );
                    })
                    ->orWhere(function ($wa) use ($matchedExternalIds) {
                        $wa->where(
                            'candidate_source',
                            'workassist_candidate'
                        )->whereIn(
                            'external_candidate_id',
                            $matchedExternalIds
                        );
                    });

            if (ctype_digit($search)) {
    $id = (int) $search;

    $q->orWhere('id', $id)
        ->orWhere('job_id', $id)
        ->orWhere('external_job_id', $id)
        ->orWhere('candidate_id', $id)
        ->orWhere('external_candidate_id', $id)
        ->orWhereHas(
            'job.companyDetail.company',
            fn ($company) => $company->where(
                'id',
                $id
            )
        );
}
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Summary Before Status Filter
        |--------------------------------------------------------------------------
        */

        $summaryRows = (clone $query)
            ->selectRaw(
                'approval_type, status, COUNT(*) as total'
            )
            ->groupBy('approval_type', 'status')
            ->get();

        $openCount = (int) $summaryRows
            ->where('status', AtsApprovalQuery::STATUS_OPEN)
            ->sum('total');

        $inProgressCount = (int) $summaryRows
            ->where('status', AtsApprovalQuery::STATUS_IN_PROGRESS)
            ->sum('total');

        $closedCount = (int) $summaryRows
            ->where('status', AtsApprovalQuery::STATUS_CLOSED)
            ->sum('total');

        $summary = [
            'total_queries' => (int) $summaryRows->sum('total'),
            'open_queries' => $openCount,
            'in_progress_queries' => $inProgressCount,
            'closed_queries' => $closedCount,
            'active_queries' => $openCount + $inProgressCount,

            'job_queries' => (int) $summaryRows
                ->where('approval_type', 'job')
                ->sum('total'),

            'cv_queries' => (int) $summaryRows
                ->where('approval_type', 'cv')
                ->sum('total'),
        ];

        /*
        |--------------------------------------------------------------------------
        | Status Filter
        |--------------------------------------------------------------------------
        */

        if (
            ! empty($data['status'])
            && $data['status'] !== 'all'
        ) {
            $query->where('status', $data['status']);
        }

        /*
        |--------------------------------------------------------------------------
        | Sorting
        |--------------------------------------------------------------------------
        */

        switch ($data['sort_by'] ?? 'new_to_old') {
            case 'old_to_new':
                $query->orderBy('created_at', 'asc')
                    ->orderBy('id', 'asc');
                break;

            case 'a_to_z':
                $query->orderBy('subject', 'asc')
                    ->orderByDesc('id');
                break;

            case 'z_to_a':
                $query->orderBy('subject', 'desc')
                    ->orderByDesc('id');
                break;

            default:
                $query->orderByDesc('created_at')
                    ->orderByDesc('id');
                break;
        }

        /*
        |--------------------------------------------------------------------------
        | Database Pagination
        |--------------------------------------------------------------------------
        */

        $paginated = $query
            ->with([
                'job.companyDetail.company',
                'job.jobLocation.state',
                'candidate',
            ])
            ->paginate(
                (int) ($data['per_page'] ?? 10),
                ['*'],
                'page',
                (int) ($data['page'] ?? 1)
            )
            ->appends(
                collect($data)->except('page')->all()
            );

        $pageQueries = $paginated->getCollection();

        /*
        |--------------------------------------------------------------------------
        | Current Page Workassist Candidates
        |--------------------------------------------------------------------------
        */

        $pageExternalIds = $pageQueries
            ->where('candidate_source', 'workassist_candidate')
            ->pluck('external_candidate_id')
            ->filter()
            ->unique()
            ->diff($remoteCandidates->keys())
            ->values()
            ->all();

        if (! empty($pageExternalIds)) {
            $remoteCandidates = $remoteCandidates->replace(
                $this->myQueryWorkassistCandidates(
                    $pageExternalIds
                )
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Batch User Details
        |--------------------------------------------------------------------------
        */

        $personIds = $pageQueries
            ->flatMap(function ($item) {
                return array_merge([
                    $item->raised_by,
                    $item->requested_by,
                    $item->last_replied_by,
                    $item->closed_by,
                ], $item->tagged_user_ids ?? []);
            })
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $persons = User::query()
            ->whereIn('id', $personIds->all())
            ->get([
                'id',
                'first_name',
                'last_name',
                'avatar',
            ])
            ->keyBy('id');

        /*
        |--------------------------------------------------------------------------
        | Query Listing Response
        |--------------------------------------------------------------------------
        */

        $queries = $pageQueries->map(function ($item) use (
            $user,
            $persons,
            $remoteCandidates
        ) {
            $item = $this->service->withActionFlags(
                $user,
                $item
            );

            $job = $item->job;

            $locations = collect($job?->jobLocation ?? [])
                ->map(function ($location) {
                    return $location->state?->state_name
                        ? $location->city_name . '-' .
                            $location->state->state_name
                        : $location->city_name;
                })
                ->filter()
                ->unique()
                ->values();

            $candidateDetails = null;

            if ($item->approval_type === 'cv') {
                $candidate = $item->candidate_source === 'ats_candidate'
                    ? $item->candidate
                    : $remoteCandidates->get(
                        (int) $item->external_candidate_id
                    );

                $candidateName = data_get($candidate, 'full_name')
                    ?: data_get($candidate, 'name')
                    ?: trim(implode(' ', array_filter([
                        data_get($candidate, 'first_name'),
                        data_get($candidate, 'middle_name'),
                        data_get($candidate, 'last_name'),
                    ])));

                $candidateDetails = [
                    'id' => $item->candidate_source === 'ats_candidate'
                        ? $item->candidate_id
                        : $item->external_candidate_id,

                    'candidate_id' => $item->candidate_id,
                    'external_candidate_id' => $item->external_candidate_id,
                    'candidate_source' => $item->candidate_source,

                    'name' => $candidateName ?: null,
                    'email' => data_get($candidate, 'email'),
                    'mobile_number' => data_get($candidate, 'mobile_number'),
                    'profile_image' => data_get($candidate, 'profile_image'),
                ];
            }

            $taggedUsers = collect($item->tagged_user_ids ?? [])
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->map(
                    fn ($id) => $this->myQueryPerson(
                        $persons->get($id)
                    )
                )
                ->filter()
                ->values();

            return [
                'id' => (int) $item->id,
                'query_number' => $item->query_number,
                'approval_type' => $item->approval_type,
                'approval_id' => $item->approval_id,

                'job_details' => [
                    'job_id' => $item->job_id,
                    'external_job_id' => $item->external_job_id,
                    'job_source' => $item->job_source,
                    'job_title' => $job?->job_title,
                    'company_name' => $job?->companyDetail?->company?->company_name,
                    'location' => $locations->implode(', '),
                ],

                'candidate_details' => $candidateDetails,

                'subject' => $item->subject,
                'note' => $item->note,
                'status' => $item->status,

                'raised_by' => $this->myQueryPerson(
                    $persons->get($item->raised_by)
                ),

                'requested_by' => $this->myQueryPerson(
                    $persons->get($item->requested_by)
                ),

                'tagged_users' => $taggedUsers,

                'raised_at' => $this->myQueryDate(
                    $item->created_at
                ),

                'last_replied_by' => $this->myQueryPerson(
                    $persons->get($item->last_replied_by)
                ),

                'last_replied_at' => $this->myQueryDate(
                    $item->last_replied_at
                ),

                'closed_by' => $this->myQueryPerson(
                    $persons->get($item->closed_by)
                ),

                'closed_at' => $this->myQueryDate(
                    $item->closed_at
                ),

                'closing_note' => $item->closing_note,

                'is_active' => $item->isActive(),
                'can_reply' => (bool) $item->can_reply,
                'can_close' => (bool) $item->can_close,
            ];
        })->values();

        /*
        |--------------------------------------------------------------------------
        | Master Data
        |--------------------------------------------------------------------------
        */

       $masterData = [

    'companies' => $queryMasters['companies'],

    'locations' => $queryMasters['locations'],

    'jobs' => $queryMasters['jobs'],

    'approval_types' => [
                ['id' => 'all', 'name' => 'All Queries'],
                ['id' => 'job', 'name' => 'Job Query'],
                ['id' => 'cv', 'name' => 'CV Query'],
            ],

            'statuses' => [
                ['id' => 'Open', 'name' => 'Open', 'short_code' => 'open'],
                ['id' => 'In Progress', 'name' => 'In Progress', 'short_code' => 'in_progress'],
                ['id' => 'Closed', 'name' => 'Closed', 'short_code' => 'closed'],
            ],

            'sort_by' => [
                ['id' => 'new_to_old', 'name' => 'New to Old'],
                ['id' => 'old_to_new', 'name' => 'Old to New'],
                ['id' => 'a_to_z', 'name' => 'A to Z'],
                ['id' => 'z_to_a', 'name' => 'Z to A'],
            ],
        ];

        if ($isSuperAdmin) {
            $masterData['users'] = User::query()
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get([
                    'id',
                    'first_name',
                    'last_name',
                    'avatar',
                ])
                ->map(
                    fn ($person) => $this->myQueryPerson($person)
                )
                ->values();
        }

        /*
        |--------------------------------------------------------------------------
        | Final Response
        |--------------------------------------------------------------------------
        */

        return $this->result([
            'master_data' => $masterData,

            'selected_user' => $this->myQueryPerson(
                $selectedUser
            ),

            'summary' => $summary,

            'queries' => $queries,

            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'from' => $paginated->firstItem(),
                'to' => $paginated->lastItem(),

                'first_page_url' => $paginated->url(1),
                'last_page_url' => $paginated->url(
                    $paginated->lastPage()
                ),

                'next_page_url' => $paginated->nextPageUrl(),
                'prev_page_url' => $paginated->previousPageUrl(),

                'links' => $paginated->linkCollection()->values(),
            ],
        ], 'My queries fetched successfully.');

    } catch (\Throwable $e) {
        Log::error('My approval queries fetch error', [
            'user_id' => $user->id,
            'selected_user_id' => $selectedUserId,
            'error' => $e->getMessage(),
        ]);

        return $this->result(
            null,
            'Unable to fetch approval queries.',
            500
        );
    }
}

   public function show(Request $request, int $id)
{
    $user = $request->user();

    $query = $this->service
        ->scope($user)
        ->whereKey($id)
        ->firstOrFail();

    return $this->result(
        $this->service->queryDetails(
            $user,
            $query
        )
    );
}

    public function reply(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), ['message'=>'required|string|max:10000']);
        if ($validator->fails()) return $this->invalid($validator);
        $data = $validator->validated();
        return $this->result($this->service->withActionFlags($request->user(), $this->service->change($request->user(), $id, 'replied', $data['message'])), 'Reply added successfully.');
    }

    public function close(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), ['closing_note'=>'nullable|string|max:10000']);
        if ($validator->fails()) return $this->invalid($validator);
        $data = $validator->validated();
        return $this->result($this->service->withActionFlags($request->user(), $this->service->change($request->user(), $id, 'closed', $data['closing_note'] ?? null)), 'Query closed successfully.');
    }
}
