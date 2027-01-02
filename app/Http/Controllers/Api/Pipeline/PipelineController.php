<?php

namespace App\Http\Controllers\Api\Pipeline;

use App\Http\Controllers\Controller;
use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\Approval\AtsEmailApproval;
use App\Models\Approval\AtsEmailApprovalBatchItem;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\Candidates\AtsCandidateActivity;
use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Company\AtsCompany;
use App\Models\Interview\AtsInterview;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\Job\AtsJobVisibilityUser;
use App\Models\Job\JobBasicDetail;
use App\Models\Pipeline\JobPipelineMapping;
use App\Models\Pipeline\Pipeline;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use App\Services\AtsNotificationService;
use App\Services\AuditLogService;
use App\Services\CandidateActivityLogger;
use App\Services\Pipeline\CandidateRecruitmentStatusService;
use App\Services\UserAvatarService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PipelineController extends Controller
{
    public function index(Request $request)
    {
        try {
            $user = $request->user();
            $organizationId = $user->organization_id ?? 1;

            $this->normalizePipelineCompanyId($request);

            $query = Pipeline::with([
                'stages',
                'company:id,company_name',
                'company:id,company_name',
                'creator:id,first_name,last_name,email,mobile_number,status,avatar',
            ])
                ->withCount([
                    'jobPipelineMappings as jobs_count' => function ($q) {
                        $q->where('status', 'active');
                    },
                    'candidateMappings as candidates_count' => function ($q) {
                        $q->where('status', 'active');
                    },
                ])
                ->where('organization_id', $organizationId);

            if ($request->filled('search')) {
                $query->where('name', 'like', "%{$request->search}%");
            }

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }
            if ($request->filled('company_id')) {
                $query->where('company_id', $request->company_id);
            }

            if ($request->filled('sort_by')) {
                match ($request->sort_by) {
                    'old_to_new' => $query->oldest(),
                    'a_to_z' => $query->orderBy('name', 'asc'),
                    'z_to_a' => $query->orderBy('name', 'desc'),
                    default => $query->latest(),
                };
            } else {
                $query->latest();
            }
            /** @var LengthAwarePaginator $pipelines */
            $pipelines = $query->paginate($request->get('per_page', 10));

            $pipelines->through(function ($pipeline) {
                return $this->formatPipeline($pipeline);
            });

            return response()->json(data_res(200, 'Pipelines fetched successfully.', [

                'master_data' => [
                    'sort_by' => [
                        ['id' => 'new_to_old', 'name' => 'New to Old'],
                        ['id' => 'old_to_new', 'name' => 'Old to New'],
                        ['id' => 'a_to_z', 'name' => 'A to Z'],
                        ['id' => 'z_to_a', 'name' => 'Z to A'],
                    ],
                    'status' => [
                        ['id' => 'active', 'name' => 'Active'],
                        ['id' => 'inactive', 'name' => 'Inactive'],
                    ],
                ],
                'pipelines' => $pipelines,
            ]), 200);

        } catch (Exception $e) {
            Log::error('Pipeline list error: '.$e->getMessage());

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

    public function pipelineUsageDetails(
        Request $request,
        $id
    ) {
        try {
            $user = $request->user();

            $organizationId =
                $user->organization_id ?? 1;

            /*
            |--------------------------------------------------------------------------
            | Search + Job + Pagination Validation
            |--------------------------------------------------------------------------
            */

            $validator = Validator::make(
                $request->all(),
                [
                    'search' => 'nullable|string|max:255',

                    'job_id' => 'nullable|integer|min:1',

                    'page' => 'nullable|integer|min:1',

                    'per_page' => 'nullable|integer|min:1|max:100',
                ]
            );

            if ($validator->fails()) {
                return response()->json(
                    data_res(
                        201,
                        Config::get(
                            'api_messages.invalid'
                        ),
                        $validator->errors()
                    ),
                    201
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Search
            |--------------------------------------------------------------------------
            */

            $search =
                trim(
                    (string)
                    $request->input(
                        'search',
                        ''
                    )
                );

            /*
            |--------------------------------------------------------------------------
            | Job ID
            |--------------------------------------------------------------------------
            */

            $jobId =
                $request->filled('job_id')
                    ? (int) $request->input('job_id')
                    : null;

            /*
            |--------------------------------------------------------------------------
            | Pagination
            |--------------------------------------------------------------------------
            */

            $page =
                max(
                    (int)
                    $request->get(
                        'page',
                        1
                    ),
                    1
                );

            $perPage =
                max(
                    (int)
                    $request->get(
                        'per_page',
                        10
                    ),
                    1
                );

            /*
            |--------------------------------------------------------------------------
            | Pipeline
            |--------------------------------------------------------------------------
            */

            $pipeline =
                Pipeline::query()
                    ->where(
                        'id',
                        $id
                    )
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->first();

            if (! $pipeline) {
                return response()->json(
                    data_res(
                        404,
                        'Pipeline not found.',
                        null
                    ),
                    404
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Job Pipeline Mappings
            |--------------------------------------------------------------------------
            */

            $jobMappingsQuery =
                JobPipelineMapping::query()
                    ->where(
                        'pipeline_id',
                        $pipeline->id
                    )
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'status',
                        'active'
                    );

            /*
            |--------------------------------------------------------------------------
            | Optional Job Filter
            |--------------------------------------------------------------------------
            |
            | ATS Job:
            |     job_id
            |
            | Workassist Job:
            |     external_job_id
            |
            |--------------------------------------------------------------------------
            */

            if ($jobId !== null) {
                $jobMappingsQuery
                    ->where(
                        function ($query) use ($jobId) {
                            $query
                                ->where(
                                    'job_id',
                                    $jobId
                                )
                                ->orWhere(
                                    'external_job_id',
                                    $jobId
                                );
                        }
                    );
            }

            $jobMappings =
                $jobMappingsQuery->get();

            /*
            |--------------------------------------------------------------------------
            | ATS Job IDs
            |--------------------------------------------------------------------------
            */

            $atsJobIds =
                $jobMappings
                    ->whereIn(
                        'job_source',
                        [
                            'ats_jobs_only',
                            'ats_posted_workassist_job',
                        ]
                    )
                    ->pluck(
                        'job_id'
                    )
                    ->filter()
                    ->map(
                        fn ($jobId) => (int) $jobId
                    )
                    ->unique()
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | ATS Jobs
            |--------------------------------------------------------------------------
            */

            $atsJobs = JobBasicDetail::query()
                ->with([
                    'companyDetail.company',
                ])
                ->whereIn('id', $atsJobIds)
                ->get()
                ->keyBy('id');

            /*
            |--------------------------------------------------------------------------
            | Workassist Job IDs
            |--------------------------------------------------------------------------
            */

            $externalJobIds =
                $jobMappings
                    ->where(
                        'job_source',
                        'workassist_job'
                    )
                    ->pluck(
                        'external_job_id'
                    )
                    ->filter()
                    ->map(
                        fn ($jobId) => (int) $jobId
                    )
                    ->unique()
                    ->values()
                    ->toArray();

            /*
            |--------------------------------------------------------------------------
            | Workassist Jobs
            |--------------------------------------------------------------------------
            */

            $workassistJobsById =
                collect();

            if (! empty($externalJobIds)) {
                try {
                    $jobResponse =
                        Http::withHeaders([
                            'authkey' => env(
                                'WORKASSIST_ATS_AUTH_KEY',
                                'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                            ),

                            'Accept' => 'application/json',
                        ])
                            ->timeout(15)
                            ->post(
                                'https://dev-api.workassist.tech/api/v1/ats/job-status-details',
                                [
                                    'external_job_ids' => $externalJobIds,
                                ]
                            );

                    if (
                        $jobResponse->successful()
                        &&
                        (
                            $jobResponse
                                ->json()['status']
                            ?? null
                        ) == 200
                    ) {
                        $workassistJobsById =
                            collect(
                                data_get(
                                    $jobResponse->json(),
                                    'data.jobs',
                                    []
                                )
                            )
                                ->keyBy(
                                    'external_job_id'
                                );
                    }

                } catch (Exception $e) {
                    Log::warning(
                        'Pipeline usage Workassist job fetch failed: '.
                        $e->getMessage(),
                        [
                            'pipeline_id' => $pipeline->id,
                        ]
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Candidate Pipeline Mappings
            |--------------------------------------------------------------------------
            */

            $candidateMappingsQuery =
                CandidatePipelineMapping::with([
                    'candidate',
                    'pipelineStage',
                ])
                    ->where(
                        'pipeline_id',
                        $pipeline->id
                    )
                    ->where(
                        'status',
                        'active'
                    );

            /*
            |--------------------------------------------------------------------------
            | Optional Job Filter For Candidates
            |--------------------------------------------------------------------------
            |
            | Important:
            | If job_id is supplied, candidate mappings are also restricted here.
            | This avoids loading candidates from other jobs of same pipeline.
            |--------------------------------------------------------------------------
            */

            if ($jobId !== null) {
                $candidateMappingsQuery
                    ->where(
                        function ($query) use ($jobId) {
                            $query
                                ->where(
                                    'job_id',
                                    $jobId
                                )
                                ->orWhere(
                                    'external_job_id',
                                    $jobId
                                );
                        }
                    );
            }

            $candidateMappings =
                $candidateMappingsQuery
                    ->orderByDesc('id')
                    ->get();

            /*
            |--------------------------------------------------------------------------
            | Workassist Candidate IDs
            |--------------------------------------------------------------------------
            */

            $externalCandidateIds =
                $candidateMappings
                    ->where(
                        'candidate_source',
                        'workassist_candidate'
                    )
                    ->pluck(
                        'external_candidate_id'
                    )
                    ->filter()
                    ->map(
                        fn ($candidateId) => (int) $candidateId
                    )
                    ->unique()
                    ->values()
                    ->toArray();

            /*
            |--------------------------------------------------------------------------
            | Workassist Candidate Details
            |--------------------------------------------------------------------------
            */

            $workassistCandidatesById =
                collect();

            if (! empty($externalCandidateIds)) {
                try {
                    $candidateResponse =
                        Http::withHeaders([
                            'authkey' => env(
                                'WORKASSIST_ATS_AUTH_KEY',
                                'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                            ),

                            'Accept' => 'application/json',
                        ])
                            ->timeout(15)
                            ->post(
                                'https://dev-api.workassist.tech/api/v1/ats/job-seekers-details',
                                [
                                    'job_seeker_ids' => $externalCandidateIds,
                                ]
                            );

                    if (
                        $candidateResponse->successful()
                        &&
                        (
                            $candidateResponse
                                ->json()['status']
                            ?? null
                        ) == 200
                    ) {
                        $workassistCandidatesById =
                            collect(
                                $candidateResponse
                                    ->json()['data']
                                ?? []
                            )
                                ->keyBy('id');
                    }

                } catch (Exception $e) {
                    Log::warning(
                        'Pipeline usage Workassist candidate fetch failed: '.
                        $e->getMessage(),
                        [
                            'pipeline_id' => $pipeline->id,
                        ]
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Build Complete Candidate List
            |--------------------------------------------------------------------------
            */

            $candidates =
                $candidateMappings
                    ->map(
                        function (
                            $mapping
                        ) use (
                            $workassistCandidatesById
                        ) {
                            /*
                            |--------------------------------------------------------------------------
                            | Workassist Candidate
                            |--------------------------------------------------------------------------
                            */

                            if (
                                $mapping->candidate_source ===
                                'workassist_candidate'
                            ) {
                                $candidate =
                                    $workassistCandidatesById
                                        ->get(
                                            (int)
                                            $mapping
                                                ->external_candidate_id
                                        );

                                return [
                                    'mapping_id' => $mapping->id,

                                    'candidate_id' => null,

                                    'external_candidate_id' => $mapping
                                        ->external_candidate_id,

                                    'candidate_source' => $mapping
                                        ->candidate_source,

                                    'name' => data_get(
                                        $candidate,
                                        'full_name'
                                    )
                                        ?? data_get(
                                            $candidate,
                                            'name'
                                        )
                                        ?? 'Not Updated',

                                    'email' => data_get(
                                        $candidate,
                                        'email'
                                    )
                                        ?? 'Not Updated',

                                    'mobile_number' => data_get(
                                        $candidate,
                                        'mobile_number'
                                    )
                                        ?? data_get(
                                            $candidate,
                                            'mobile'
                                        )
                                        ?? 'Not Updated',

                                    'pipeline_stage_id' => $mapping
                                        ->pipeline_stage_id,

                                    'stage' => $mapping->pipelineStage
                                            ? [
                                                'id' => $mapping
                                                    ->pipelineStage
                                                    ->id,

                                                'name' => $mapping
                                                    ->pipelineStage
                                                    ->name,

                                                'slug' => $mapping
                                                    ->pipelineStage
                                                    ->slug,
                                            ]
                                            : null,

                                    'job_id' => $mapping->job_id,

                                    'external_job_id' => $mapping
                                        ->external_job_id,

                                    'job_source' => $mapping
                                        ->job_source,
                                ];
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | ATS Candidate
                            |--------------------------------------------------------------------------
                            */

                            return [
                                'mapping_id' => $mapping->id,

                                'candidate_id' => $mapping
                                    ->candidate_id,

                                'external_candidate_id' => null,

                                'candidate_source' => $mapping
                                    ->candidate_source,

                                'name' => $mapping
                                    ->candidate
                                    ?->full_name
                                    ?? 'Not Updated',

                                'email' => $mapping
                                    ->candidate
                                    ?->email
                                    ?? 'Not Updated',

                                'mobile_number' => $mapping
                                    ->candidate
                                    ?->mobile_number
                                    ?? 'Not Updated',

                                'pipeline_stage_id' => $mapping
                                    ->pipeline_stage_id,

                                'stage' => $mapping->pipelineStage
                                        ? [
                                            'id' => $mapping
                                                ->pipelineStage
                                                ->id,

                                            'name' => $mapping
                                                ->pipelineStage
                                                ->name,

                                            'slug' => $mapping
                                                ->pipelineStage
                                                ->slug,
                                        ]
                                        : null,

                                'job_id' => $mapping
                                    ->job_id,

                                'external_job_id' => $mapping
                                    ->external_job_id,

                                'job_source' => $mapping
                                    ->job_source,
                            ];
                        }
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Candidate Search Helper
            |--------------------------------------------------------------------------
            */

            $candidateMatchesSearch = function (
                array $candidate
            ) use ($search): bool {

                if ($search === '') {
                    return true;
                }

                $searchValue = mb_strtolower($search);

                $candidateName = mb_strtolower(
                    (string) ($candidate['name'] ?? '')
                );

                $candidateEmail = mb_strtolower(
                    (string) ($candidate['email'] ?? '')
                );

                $candidateMobile = trim(
                    (string) ($candidate['mobile_number'] ?? '')
                );

                $candidateIds = [
                    $candidate['candidate_id'] ?? null,
                    $candidate['external_candidate_id'] ?? null,
                ];

                $candidateIdMatches = false;

                if (ctype_digit($search)) {
                    foreach ($candidateIds as $candidateId) {
                        if (
                            $candidateId !== null
                            && (int) $candidateId === (int) $search
                        ) {
                            $candidateIdMatches = true;
                            break;
                        }
                    }
                }

                $mobileMatches =
                    preg_match('/^[0-9]{10}$/D', $search) === 1
                    && $candidateMobile === $search;

                return
                    str_contains($candidateName, $searchValue)
                    || str_contains($candidateEmail, $searchValue)
                    || $mobileMatches
                    || $candidateIdMatches;
            };

            /*
            |--------------------------------------------------------------------------
            | Build Jobs With Their Candidates
            |--------------------------------------------------------------------------
            */

            $jobs =
                $jobMappings
                    ->map(
                        function (
                            $mapping
                        ) use (
                            $atsJobs,
                            $workassistJobsById,
                            $candidates,
                            $search,
                            $candidateMatchesSearch
                        ) {
                            /*
                            |--------------------------------------------------------------------------
                            | Candidates For This Job
                            |--------------------------------------------------------------------------
                            */

                            $jobCandidates =
                                $candidates
                                    ->filter(
                                        function (
                                            $candidate
                                        ) use (
                                            $mapping
                                        ) {
                                            if (
                                                $mapping
                                                    ->job_source ===
                                                'workassist_job'
                                            ) {
                                                return
                                                    (
                                                        $candidate[
                                                            'job_source'
                                                        ]
                                                        ?? null
                                                    ) ===
                                                    'workassist_job'
                                                    &&
                                                    (int)
                                                    (
                                                        $candidate[
                                                            'external_job_id'
                                                        ]
                                                        ?? 0
                                                    )
                                                    ===
                                                    (int)
                                                    (
                                                        $mapping
                                                            ->external_job_id
                                                        ?? 0
                                                    );
                                            }

                                            return
                                                in_array(
                                                    (
                                                        $candidate[
                                                            'job_source'
                                                        ]
                                                        ?? null
                                                    ),
                                                    [
                                                        'ats_jobs_only',
                                                        'ats_posted_workassist_job',
                                                    ],
                                                    true
                                                )
                                                &&
                                                (int)
                                                (
                                                    $candidate[
                                                        'job_id'
                                                    ]
                                                    ?? 0
                                                )
                                                ===
                                                (int)
                                                (
                                                    $mapping
                                                        ->job_id
                                                    ?? 0
                                                );
                                        }
                                    )
                                    ->values();

                            /*
                            |--------------------------------------------------------------------------
                            | Resolve Job Details
                            |--------------------------------------------------------------------------
                            */

                            if (
                                $mapping->job_source ===
                                'workassist_job'
                            ) {
                                $job =
                                    $workassistJobsById
                                        ->get(
                                            (int)
                                            $mapping
                                                ->external_job_id
                                        );

                                $jobTitle =
                                    data_get(
                                        $job,
                                        'job_title'
                                    )
                                    ?? data_get(
                                        $job,
                                        'title'
                                    )
                                    ?? 'Not Updated';

                                $jobStatus =
                                    data_get(
                                        $job,
                                        'status'
                                    )
                                    ?? $mapping->status;

                            } else {
                                $job =
                                    $atsJobs
                                        ->get(
                                            (int)
                                            $mapping->job_id
                                        );

                                $jobTitle =
                                    $job?->job_title
                                    ?? 'Not Updated';

                                $jobStatus =
                                    $job?->status
                                    ?? $mapping->status;
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Job Search
                            |--------------------------------------------------------------------------
                            */

                            if ($search === '') {

                                $jobMatchesSearch = true;

                            } else {

                                $searchValue = mb_strtolower($search);

                                $jobTitleValue = mb_strtolower(
                                    (string) $jobTitle
                                );

                                if ($mapping->job_source === 'workassist_job') {

                                    $companyId = data_get($job, 'company_id')
                                        ?? data_get($job, 'company_details.id');

                                    $companyName = data_get($job, 'company_name')
                                        ?? data_get($job, 'company_details.name')
                                        ?? '';

                                } else {

                                    $companyId = $job?->companyDetail?->company_id ?? 0;

                                    $companyName = (int) $companyId === 0
                                        ? 'Way to go'
                                        : ($job?->companyDetail?->company?->company_name ?? '');
                                }

                                $searchableIds = [
                                    $mapping->job_id,
                                    $mapping->external_job_id,
                                    $companyId,
                                ];

                                $idMatches = false;

                                if (ctype_digit($search)) {

                                    foreach ($searchableIds as $id) {

                                        if (
                                            $id !== null
                                            && (int) $id === (int) $search
                                        ) {
                                            $idMatches = true;
                                            break;
                                        }
                                    }
                                }

                                $jobMatchesSearch =
                                    $idMatches
                                    || str_contains($jobTitleValue, $searchValue)
                                    || str_contains(
                                        mb_strtolower((string) $companyName),
                                        $searchValue
                                    );
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Candidate Search
                            |--------------------------------------------------------------------------
                            */

                            $matchingCandidates =
                                $jobCandidates
                                    ->filter(
                                        function (
                                            $candidate
                                        ) use (
                                            $candidateMatchesSearch
                                        ) {
                                            return
                                                $candidateMatchesSearch(
                                                    $candidate
                                                );
                                        }
                                    )
                                    ->values();

                            /*
                            |--------------------------------------------------------------------------
                            | Should Job Appear
                            |--------------------------------------------------------------------------
                            */

                            $includeJob =
                                $search === ''
                                ||
                                $jobMatchesSearch
                                ||
                                $matchingCandidates
                                    ->isNotEmpty();

                            if (! $includeJob) {
                                return null;
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Candidate List For Job
                            |--------------------------------------------------------------------------
                            */

                            $displayCandidates =
                                (
                                    $search === ''
                                    ||
                                    $jobMatchesSearch
                                )
                                    ? $jobCandidates
                                    : $matchingCandidates;

                            $displayCandidates =
                                $displayCandidates
                                    ->map(
                                        function (
                                            $candidate
                                        ) {
                                            return [
                                                'mapping_id' => $candidate[
                                                        'mapping_id'
                                                    ],

                                                'candidate_id' => $candidate[
                                                        'candidate_id'
                                                    ],

                                                'external_candidate_id' => $candidate[
                                                        'external_candidate_id'
                                                    ],

                                                'candidate_source' => $candidate[
                                                        'candidate_source'
                                                    ],

                                                'name' => $candidate[
                                                        'name'
                                                    ],

                                                'email' => $candidate[
                                                        'email'
                                                    ],

                                                'mobile_number' => $candidate[
                                                        'mobile_number'
                                                    ],

                                                'pipeline_stage_id' => $candidate[
                                                        'pipeline_stage_id'
                                                    ],

                                                'stage' => $candidate[
                                                        'stage'
                                                    ],
                                            ];
                                        }
                                    )
                                    ->values();

                            /*
                            |--------------------------------------------------------------------------
                            | Job Response
                            |--------------------------------------------------------------------------
                            */

                            return [
                                'mapping_id' => $mapping->id,

                                'job_id' => $mapping->job_source ===
                                    'workassist_job'
                                        ? null
                                        : $mapping->job_id,

                                'external_job_id' => $mapping
                                    ->external_job_id,

                                'job_source' => $mapping
                                    ->job_source,

                                'job_title' => $jobTitle,

                                'status' => $jobStatus,

                                'candidates_count' => $jobCandidates
                                    ->count(),

                                'matched_candidates_count' => $search === ''
                                        ? $jobCandidates
                                            ->count()
                                        : (
                                            $jobMatchesSearch
                                                ? $jobCandidates
                                                    ->count()
                                                : $matchingCandidates
                                                    ->count()
                                        ),

                                /*
                            |--------------------------------------------------------------------------
                            | Candidates Only Inside Job
                            |--------------------------------------------------------------------------
                            */

                                'candidates' => $displayCandidates,
                            ];
                        }
                    )
                    ->filter()
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Total Jobs
            |--------------------------------------------------------------------------
            */

            $totalJobsCount =
                $jobMappings
                    ->count();

            /*
            |--------------------------------------------------------------------------
            | Total Candidates From Currently Tagged Jobs Only
            |--------------------------------------------------------------------------
            */

            $allTaggedJobCandidateMappingIds =
                $jobMappings
                    ->flatMap(
                        function (
                            $jobMapping
                        ) use (
                            $candidates
                        ) {
                            return
                                $candidates
                                    ->filter(
                                        function (
                                            $candidate
                                        ) use (
                                            $jobMapping
                                        ) {
                                            if (
                                                $jobMapping
                                                    ->job_source ===
                                                'workassist_job'
                                            ) {
                                                return
                                                    (
                                                        $candidate[
                                                            'job_source'
                                                        ]
                                                        ?? null
                                                    ) ===
                                                    'workassist_job'
                                                    &&
                                                    (int)
                                                    (
                                                        $candidate[
                                                            'external_job_id'
                                                        ]
                                                        ?? 0
                                                    )
                                                    ===
                                                    (int)
                                                    (
                                                        $jobMapping
                                                            ->external_job_id
                                                        ?? 0
                                                    );
                                            }

                                            return
                                                (
                                                    $candidate[
                                                        'job_source'
                                                    ]
                                                    ?? null
                                                ) ===
                                                $jobMapping
                                                    ->job_source
                                                &&
                                                (int)
                                                (
                                                    $candidate[
                                                        'job_id'
                                                    ]
                                                    ?? 0
                                                )
                                                ===
                                                (int)
                                                (
                                                    $jobMapping
                                                        ->job_id
                                                    ?? 0
                                                );
                                        }
                                    )
                                    ->pluck(
                                        'mapping_id'
                                    );
                        }
                    )
                    ->unique()
                    ->values();

            $totalCandidatesCount =
                $allTaggedJobCandidateMappingIds
                    ->count();

            /*
            |--------------------------------------------------------------------------
            | Filtered Counts
            |--------------------------------------------------------------------------
            */

            $filteredJobsCount =
                $jobs->count();

            $filteredCandidates =
                $jobs
                    ->flatMap(
                        function ($job) {
                            return
                                $job[
                                    'candidates'
                                ]
                                ?? [];
                        }
                    )
                    ->unique(
                        'mapping_id'
                    )
                    ->values();

            $filteredCandidatesCount =
                $filteredCandidates
                    ->count();

            /*
            |--------------------------------------------------------------------------
            | Job List Style Pagination
            |--------------------------------------------------------------------------
            */

            $paginatedJobs =
                $jobs
                    ->forPage(
                        $page,
                        $perPage
                    )
                    ->values();

            $finalTotal =
                $filteredJobsCount;

            $lastPage =
                max(
                    (int)
                    ceil(
                        $finalTotal
                        / $perPage
                    ),
                    1
                );

            $from =
                $finalTotal > 0
                    ? (
                        (($page - 1)
                        * $perPage)
                        + 1
                    )
                    : null;

            $to =
                $finalTotal > 0
                    ? min(
                        $page
                        * $perPage,
                        $finalTotal
                    )
                    : null;

            /*
            |--------------------------------------------------------------------------
            | Response
            |--------------------------------------------------------------------------
            */

            return response()->json(
                data_res(
                    200,
                    'Pipeline usage details fetched successfully.',
                    [
                        'pipeline' => [
                            'id' => $pipeline->id,

                            'name' => $pipeline->name,

                            'description' => $pipeline
                                ->description,

                            'is_default' => (bool)
                                $pipeline
                                    ->is_default,

                            'status' => $pipeline->status,
                        ],

                        'jobs_count' => $totalJobsCount,

                        'candidates_count' => $totalCandidatesCount,

                        'filtered_jobs_count' => $filteredJobsCount,

                        'filtered_candidates_count' => $filteredCandidatesCount,

                        /*
                        |--------------------------------------------------------------------------
                        | Paginated Jobs
                        |--------------------------------------------------------------------------
                        */

                        'jobs' => [
                            'current_page' => $page,

                            'data' => $paginatedJobs,

                            'from' => $from,

                            'last_page' => $lastPage,

                            'per_page' => $perPage,

                            'to' => $to,

                            'total' => $finalTotal,
                        ],
                    ]
                ),
                200
            );

        } catch (Exception $e) {
            Log::error(
                'Pipeline usage details error: '.
                $e->getMessage(),
                [
                    'pipeline_id' => $id,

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
                    [
                        'error' => $e->getMessage(),

                        'line' => $e->getLine(),
                    ]
                ),
                500
            );
        }
    }

    private function validateRecruitmentPipelineStages(
        $validator,
        Request $request,
        bool $isUpdate = false
    ): void {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $stages = collect($request->input('stages', []))
            ->values()
            ->map(function ($stage, $index) use ($isUpdate) {
                $stage['_position'] = $isUpdate
                    ? (int) ($stage['sort_order'] ?? ($index + 1))
                    : ($index + 1);

                return $stage;
            })
            ->filter(function ($stage) {
                return ($stage['status'] ?? 'active') === 'active';
            })
            ->values();

        // Mandatory fixed pipeline stages.
        $mandatoryStages = [
            1 => 'Sourcing',
            2 => 'Internal Approval',
            3 => 'Email Approval',
        ];

        foreach ($mandatoryStages as $position => $name) {
            $matchingStages = $stages->filter(function ($stage) use ($name) {
                return strtolower(trim($stage['name'] ?? ''))
                    === strtolower($name);
            });

            $positionStages = $stages->where('_position', $position);

            if (
                $matchingStages->count() !== 1
                || $positionStages->count() !== 1
                || (int) $matchingStages->first()['_position'] !== $position
            ) {
                $validator->errors()->add(
                    'stages',
                    $name.' is mandatory and must be active at position '.$position.'.'
                );
            }
        }

        $interviewStages = $stages->filter(function ($stage) {
            return
                (bool) ($stage['requires_interview_schedule'] ?? false)
                ||
                (bool) ($stage['requires_interview_completion'] ?? false);
        });

        $offerStages = $stages->filter(function ($stage) {
            return
                (bool) ($stage['is_offer_stage'] ?? false)
                ||
                (bool) ($stage['requires_offer_completion'] ?? false);
        });
        // Email approval stages
        $emailApprovalStages = $stages->filter(function ($stage) {

            $stageName = strtolower(trim($stage['name'] ?? ''));

            return (bool) ($stage['is_email_approval_stage'] ?? $stage['requires_email_approval'] ?? false) || Str::slug($stageName, '_') === 'email_approval';
        });

        if ($interviewStages->isEmpty()) {
            $validator->errors()->add(
                'stages',
                'At least one active interview-enabled stage is required.'
            );
        }
        if (
            $interviewStages->isNotEmpty()
            && $interviewStages->min('_position') <= 3
        ) {
            $validator->errors()->add(
                'stages',
                'Interview stages must be placed after Sourcing, Internal Approval and Email Approval.'
            );
        }

        if ($offerStages->isEmpty()) {
            $validator->errors()->add(
                'stages',
                'At least one active offer-enabled stage is required.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Email approval must be before all interview stages
        |--------------------------------------------------------------------------
        */

        if (
            $emailApprovalStages->isNotEmpty()
            && $interviewStages->isNotEmpty()
        ) {
            $lastEmailApprovalPosition =
                $emailApprovalStages->max('_position');

            $firstInterviewPosition =
                $interviewStages->min('_position');

            if ($lastEmailApprovalPosition >= $firstInterviewPosition) {
                $validator->errors()->add(
                    'stages',
                    'Email approval stages must be placed before all interview stages.'
                );
            }
        }

        if (
            $interviewStages->isNotEmpty()
            && $offerStages->isNotEmpty()
        ) {
            $lastInterviewPosition =
                $interviewStages->max('_position');

            $firstOfferPosition =
                $offerStages->min('_position');

            if ($firstOfferPosition <= $lastInterviewPosition) {
                $validator->errors()->add(
                    'stages',
                    'Offer stages must be placed after all interview stages.'
                );
            }
        }
        // Hired and rejection stages must be active and follow all offer stages.

        $hiredStages = $stages->filter(
            fn ($stage) => (bool) ($stage['is_hired_stage'] ?? false)
        );

        $rejectionStages = $stages->filter(
            fn ($stage) => (bool) ($stage['is_rejection_stage'] ?? false)
        );

        if ($hiredStages->isEmpty()) {
            $validator->errors()->add(
                'stages',
                'At least one active hired stage is required.'
            );
        }

        if ($rejectionStages->isEmpty()) {
            $validator->errors()->add(
                'stages',
                'At least one active rejection stage is required.'
            );
        }

        if ($offerStages->isNotEmpty()) {

            $lastOfferPosition = $offerStages->max('_position');

            if (
                $hiredStages->isNotEmpty()
                && $hiredStages->min('_position') <= $lastOfferPosition
            ) {
                $validator->errors()->add(
                    'stages',
                    'Hired stage must be placed after all offer stages.'
                );
            }

            if (
                $rejectionStages->isNotEmpty()
                && $rejectionStages->min('_position') <= $lastOfferPosition
            ) {
                $validator->errors()->add(
                    'stages',
                    'Rejection stage must be placed after all offer stages.'
                );
            }
        }

        foreach ($stages as $stage) {
            $isInterview =
                (bool) ($stage['requires_interview_schedule'] ?? false)
                ||
                (bool) ($stage['requires_interview_completion'] ?? false);

            $isOffer =
    (bool) ($stage['is_offer_stage'] ?? false)
    ||
    (bool) ($stage['requires_offer_completion'] ?? false);

            $isHired =
                (bool) ($stage['is_hired_stage'] ?? false);

            $isRejected =
                (bool) ($stage['is_rejection_stage'] ?? false);

            $stageSlug = Str::slug(
                $stage['name'] ?? '',
                '_'
            );

            $isEmailApproval =
                (bool) ($stage['requires_email_approval'] ?? false)
                || (bool) ($stage['is_email_approval_stage'] ?? false)
                || $stageSlug === 'email_approval';

            if (
                in_array($stageSlug, [
                    'sourcing',
                    'internal_approval',
                ], true)
                && (
                    $isInterview
                    || $isOffer
                    || $isHired
                    || $isRejected
                    || $isEmailApproval
                )
            ) {
                $validator->errors()->add(
                    'stages',
                    $stage['name'].' cannot have another recruitment process type.'
                );
            }

            $processCount =
                (int) $isInterview
                + (int) $isOffer
                + (int) $isHired
                + (int) $isRejected
                + (int) $isEmailApproval;

            if ($processCount > 1) {
                $validator->errors()->add(
                    'stages',
                    'Stage "'.$stage['name'].
                    '" cannot have multiple recruitment process types.'
                );
            }
        }
    }

    /**
     * Get all locked stages for a pipeline.
     *
     * A stage is locked when a candidate exists in that stage
     * or any subsequent stage, across all jobs of this pipeline.
     */
    private function getPipelineStageLocks(int $pipelineId): array
    {
        /*
        |--------------------------------------------------------------------------
        | All candidate mappings across all jobs of this pipeline
        |--------------------------------------------------------------------------
        */

        $mappings = CandidatePipelineMapping::query()
            ->where('pipeline_id', $pipelineId)
            ->get([
                'id',
                'pipeline_stage_id',
            ]);

        if ($mappings->isEmpty()) {
            return [
                'max_locked_sort_order' => 0,
                'locked_stage_ids' => [],
            ];
        }

        $mappingIds = $mappings->pluck('id')->all();

        /*
        |--------------------------------------------------------------------------
        | Current stages of candidates
        |--------------------------------------------------------------------------
        */

        $visitedStageIds = $mappings
            ->pluck('pipeline_stage_id')
            ->filter()
            ->map(fn ($id) => (int) $id);

        /*
        |--------------------------------------------------------------------------
        | Previously visited stages from candidate activity history
        |--------------------------------------------------------------------------
        */

        $activityStageIds = AtsCandidateActivity::query()
            ->whereIn('candidate_pipeline_mapping_id', $mappingIds)
            ->whereNotNull('to_stage_id')
            ->pluck('to_stage_id')
            ->map(fn ($id) => (int) $id);

        $visitedStageIds = $visitedStageIds->merge($activityStageIds);

        /*
        |--------------------------------------------------------------------------
        | Completed interview stages
        |--------------------------------------------------------------------------
        */

        $completedInterviewStageIds = AtsInterview::query()
            ->whereIn('candidate_pipeline_mapping_id', $mappingIds)
            ->where('status', 'completed')
            ->whereNotNull('pipeline_stage_id')
            ->pluck('pipeline_stage_id')
            ->map(fn ($id) => (int) $id);

        $visitedStageIds = $visitedStageIds
            ->merge($completedInterviewStageIds)
            ->unique()
            ->values();

        if ($visitedStageIds->isEmpty()) {
            return [
                'max_locked_sort_order' => 0,
                'locked_stage_ids' => [],
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Highest stage ever visited by any candidate
        |--------------------------------------------------------------------------
        */

        $maxLockedOrder = PipelineStage::query()
            ->where('pipeline_id', $pipelineId)
            ->whereIn('id', $visitedStageIds->all())
            ->max('sort_order');

        if ($maxLockedOrder === null) {
            return [
                'max_locked_sort_order' => 0,
                'locked_stage_ids' => [],
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Lock all stages up to the highest visited stage
        |--------------------------------------------------------------------------
        */

        $lockedStageIds = PipelineStage::query()
            ->where('pipeline_id', $pipelineId)
            ->where('sort_order', '<=', $maxLockedOrder)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return [
            'max_locked_sort_order' => (int) $maxLockedOrder,
            'locked_stage_ids' => $lockedStageIds,
        ];
    }

    /**
     * Match submitted stages to existing stages without requiring stage IDs.
     * Exact ID/slug matches are reserved first. Unmatched stages may match by
     * original position only when that existing stage's slug is not submitted
     * elsewhere. This keeps create/update payloads identical and avoids treating
     * shifted existing stages as newly-created stages.
     */
    private function matchExistingPipelineStages(
        Pipeline $pipeline,
        array $stages
    ): array {
        $existingStages = PipelineStage::query()
            ->where('pipeline_id', $pipeline->id)
            ->get();

        $existingById = $existingStages->keyBy('id');
        $existingBySlug = $existingStages->keyBy('slug');
        $existingByOrder = $existingStages->keyBy('sort_order');

        $submittedSlugs = collect($stages)
            ->map(fn ($stage) => Str::slug(trim((string) ($stage['name'] ?? '')), '_'))
            ->filter()
            ->all();

        $matched = [];
        $usedExistingIds = [];

        // First pass: match all known stages by ID or slug.
        foreach ($stages as $index => $stageData) {
            $stageId = ! empty($stageData['id'])
                ? (int) $stageData['id']
                : 0;

            $slug = Str::slug(trim((string) ($stageData['name'] ?? '')), '_');

            $existing = $stageId > 0
                ? $existingById->get($stageId)
                : null;

            if ($existing && (int) $existing->pipeline_id !== (int) $pipeline->id) {
                $existing = null;
            }

            if (! $existing && $slug !== '') {
                $existing = $existingBySlug->get($slug);
            }

            if ($existing && ! in_array((int) $existing->id, $usedExistingIds, true)) {
                $matched[$index] = $existing;
                $usedExistingIds[] = (int) $existing->id;
            }
        }

        // Second pass: positional fallback for renamed stages only.
        foreach ($stages as $index => $stageData) {
            if (isset($matched[$index])) {
                continue;
            }

            $submittedOrder = (int) ($stageData['sort_order'] ?? ($index + 1));
            $existing = $existingByOrder->get($submittedOrder);

            if (! $existing || in_array((int) $existing->id, $usedExistingIds, true)) {
                continue;
            }

            // If its original slug exists elsewhere in the payload, this is a moved stage, not a rename.
            if (in_array((string) $existing->slug, $submittedSlugs, true)) {
                continue;
            }

            $matched[$index] = $existing;
            $usedExistingIds[] = (int) $existing->id;
        }

        return $matched;
    }

    /**
     * Prevent modification/removal of stages already reached by candidates.
     */
    private function validateLockedPipelineStages(
        Pipeline $pipeline,
        array $stages
    ): array {
        $locks = $this->getPipelineStageLocks((int) $pipeline->id);
        $lockedIds = $locks['locked_stage_ids'];
        $maxLockedOrder = $locks['max_locked_sort_order'];

        if (empty($lockedIds)) {
            return [];
        }

        $existingStages = PipelineStage::query()
            ->where('pipeline_id', $pipeline->id)
            ->get()
            ->keyBy('id');

        $matchedStages = $this->matchExistingPipelineStages($pipeline, $stages);
        $errors = [];
        $matchedLockedIds = [];

        $maxReachedStage = PipelineStage::query()
            ->where('pipeline_id', $pipeline->id)
            ->where('sort_order', $maxLockedOrder)
            ->value('name');

        $protectedFields = [
            'name', 'sort_order', 'is_required', 'requires_email_approval',
            'requires_interview_schedule', 'requires_interview_completion',
            'is_rejection_stage', 'is_hired_stage', 'is_offer_stage',
            'requires_offer_completion', 'status',
        ];

        foreach ($stages as $index => $stageData) {
            $submittedName = trim((string) ($stageData['name'] ?? ''));
            $submittedOrder = (int) ($stageData['sort_order'] ?? ($index + 1));
            $existing = $matchedStages[$index] ?? null;

            if (! $existing) {
                if ($submittedOrder <= $maxLockedOrder) {
                    $errors["stages.{$index}"][] =
                        'Cannot add a new stage at position '.$submittedOrder.
                        ' because candidates have reached "'.($maxReachedStage ?: 'a later stage').'". Stages up to this position are locked.';
                }

                continue;
            }

            if (! in_array((int) $existing->id, $lockedIds, true)) {
                continue;
            }

            $matchedLockedIds[] = (int) $existing->id;

            foreach ($protectedFields as $field) {
                $submittedValue = match ($field) {
                    'sort_order' => $submittedOrder,
                    'name' => $submittedName,
                    'is_required', 'requires_email_approval',
                    'requires_interview_schedule', 'requires_interview_completion',
                    'is_rejection_stage', 'is_hired_stage', 'is_offer_stage',
                    'requires_offer_completion' => (bool) ($stageData[$field] ?? false),
                    default => $stageData[$field] ?? 'active',
                };

                $existingValue = match ($field) {
                    'sort_order' => (int) $existing->sort_order,
                    'name' => trim((string) $existing->name),
                    'is_required', 'requires_email_approval',
                    'requires_interview_schedule', 'requires_interview_completion',
                    'is_rejection_stage', 'is_hired_stage', 'is_offer_stage',
                    'requires_offer_completion' => (bool) $existing->{$field},
                    default => $existing->{$field},
                };

                if ($submittedValue !== $existingValue) {
                    $errors["stages.{$index}.{$field}"][] =
                        'Stage "'.$existing->name.'" cannot be changed because candidates have reached "'.($maxReachedStage ?: $existing->name).'" in this pipeline. Locked stages cannot be renamed, reordered, removed or have their process flags changed.';
                }
            }
        }

        $removedLockedIds = array_diff($lockedIds, array_unique($matchedLockedIds));

        foreach ($removedLockedIds as $lockedId) {
            $lockedStage = $existingStages->get($lockedId);
            $errors['stages'][] =
                'Stage "'.($lockedStage?->name ?? $lockedId).
                '" cannot be removed because candidates have reached this stage or a subsequent stage in this pipeline.';
        }

        return $errors;
    }

    private function checkDuplicateStages(array $stages)
    {
        $slugs = [];

        foreach ($stages as $stage) {

            $slug = Str::slug($stage['name'], '_');

            if (in_array($slug, $slugs)) {

                return response()->json(
                    data_res(
                        422,
                        Config::get('api_messages.invalid'),
                        [
                            'stages' => [
                                'Duplicate stage name found: '.$stage['name'],
                            ],
                        ]
                    ),
                    422
                );
            }

            $slugs[] = $slug;
        }

        return null;
    }

    private function hasUnchangedPipelineStages(Pipeline $pipeline, $submittedStages): bool
    {
        if (! is_array($submittedStages) || empty($submittedStages)) {
            return false;
        }

        $existingStages = PipelineStage::query()
            ->where('pipeline_id', $pipeline->id)
            ->where('status', 'active')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->values();

        $submittedStages = array_values($submittedStages);

        if (count($submittedStages) !== $existingStages->count()) {
            return false;
        }

        $booleanFields = [
            'is_required',
            'requires_email_approval',
            'is_email_approval_stage',
            'requires_email_approval_completion',
            'requires_interview_schedule',
            'requires_interview_completion',
            'is_rejection_stage',
            'is_hired_stage',
            'is_offer_stage',
            'requires_offer_completion',
        ];

        foreach ($submittedStages as $index => $stageData) {
            $existingStage = $existingStages->get($index);

            if (
                ! is_array($stageData)
                || ! $existingStage
                || ($stageData['name'] ?? null) !== $existingStage->name
                || ($stageData['status'] ?? 'active') !== $existingStage->status
                || (
                    isset($stageData['id'])
                    && (
                        ! is_scalar($stageData['id'])
                        || (string) $stageData['id'] !== (string) $existingStage->id
                    )
                )
                || (
                    isset($stageData['sort_order'])
                    && (
                        ! is_numeric($stageData['sort_order'])
                        || (float) $stageData['sort_order'] !== (float) $existingStage->sort_order
                    )
                )
            ) {
                return false;
            }

            foreach ($booleanFields as $field) {
                // An omitted optional flag is not a request to change a locked stage
                // when the user is only selecting a default pipeline.
                if (
                    array_key_exists($field, $stageData)
                    && (bool) $stageData[$field] !== (bool) $existingStage->{$field}
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    private function normalizePipelineCompanyId(Request $request): void
    {
        if (! in_array(
            $request->input('company_id'),
            [0, '0'],
            true
        )) {
            return;
        }

        $defaultCompanyId = AtsCompany::query()
            ->where('company_code', 'WTG-DEFAULT')
            ->value('id');

        if ($defaultCompanyId !== null) {
            $request->merge([
                'company_id' => (int) $defaultCompanyId,
            ]);
        }
    }

    private function companyPipelineQuery($organizationId, $companyId)
    {
        return Pipeline::query()
            ->where('organization_id', $organizationId)
            ->where('company_id', (int) $companyId);
    }

    private function companyDefaultFlagQuery($organizationId, $companyId)
    {
        return DB::table('ats_pipelines')
            ->where('organization_id', $organizationId)
            ->where('company_id', (int) $companyId);
    }

    private function resetCompanyDefaultPipelines($organizationId, $companyId, $exceptPipelineId = null): void
    {
        $query = $this->companyDefaultFlagQuery($organizationId, $companyId)
            ->where('is_default', 1);

        if ($exceptPipelineId !== null) {
            $query->where('id', '!=', $exceptPipelineId);
        }

        $query->update([
            'is_default' => 0,
            'updated_at' => now(),
        ]);
    }

    private function ensureCompanyDefaultPipeline($organizationId, $companyId, $preferredPipelineId = null): ?Pipeline
    {
        $pipelines = $this->companyPipelineQuery($organizationId, $companyId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $activePipelines = $pipelines->where('status', 'active');
        $defaultPipeline = $preferredPipelineId !== null
            ? $activePipelines->firstWhere('id', $preferredPipelineId)
            : null;

        if ($preferredPipelineId !== null && ! $defaultPipeline) {
            throw new \RuntimeException('Selected default pipeline must be active and belong to the selected company.');
        }

        $defaultPipeline = $defaultPipeline
            ?? $activePipelines->first(fn ($pipeline) => (bool) $pipeline->is_default)
            ?? $activePipelines->first();

        // Reset only the previous defaults of this organization and company.
        $this->resetCompanyDefaultPipelines(
            $organizationId,
            $companyId,
            $defaultPipeline?->id
        );

        if ($defaultPipeline) {
            // Persist the selected default directly, independent of model mass assignment.
            $this->companyDefaultFlagQuery($organizationId, $companyId)
                ->where('id', $defaultPipeline->id)
                ->where('status', 'active')
                ->where(function ($query) {
                    $query->where('is_default', '!=', 1)
                        ->orWhereNull('is_default');
                })
                ->update([
                    'is_default' => 1,
                    'updated_at' => now(),
                ]);

            $defaultPipeline->refresh();
        }

        $persistedDefaultIds = $this->companyDefaultFlagQuery($organizationId, $companyId)
            ->where('is_default', 1)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        if (
            ($defaultPipeline && (
                $persistedDefaultIds->count() !== 1
                || (int) $persistedDefaultIds->first() !== (int) $defaultPipeline->id
            ))
            || (! $defaultPipeline && $persistedDefaultIds->isNotEmpty())
        ) {
            throw new \RuntimeException('Company default pipeline could not be verified after saving.');
        }

        return $defaultPipeline;
    }

    public function store(Request $request)
    {
        DB::beginTransaction();

        try {
            $user = $request->user();
            $organizationId = $user->organization_id ?? 1;
            $this->normalizePipelineCompanyId($request);
            // Manage pipeline stage flags from backend.
            $stages = $request->input('stages');

            if (is_array($stages)) {
                foreach ($stages as $index => $stage) {
                    if (
                        ! is_array($stage)
                        || ! is_string($stage['name'] ?? null)
                    ) {
                        continue;
                    }

                    $stageName = strtolower(trim($stage['name']));

                    $isHired = $stageName === 'hired';
                    $isRejected = $stageName === 'rejected';

                    $isInterview = ! $isHired
                        && ! $isRejected
                        && preg_match('/\binterview\b/i', $stageName) === 1;

                    $isOffer = ! $isHired
                        && ! $isRejected
                        && preg_match('/\boffer\b/i', $stageName) === 1;

                    $stages[$index]['is_hired_stage'] = $isHired;
                    $stages[$index]['is_rejection_stage'] = $isRejected;

                    $stages[$index]['requires_email_approval'] =
                        (bool) ($stage['requires_email_approval'] ?? false);

                    $stages[$index]['requires_interview_schedule'] = $isInterview;
                    $stages[$index]['requires_interview_completion'] = false;

                    $stages[$index]['is_offer_stage'] = $isOffer;
                    $stages[$index]['requires_offer_completion'] = false;

                    if ($isHired || $isRejected) {
                        $stages[$index]['is_required'] = false;
                        $stages[$index]['status'] = 'active';
                    }
                }

                $request->merge([
                    'stages' => $stages,
                ]);
            }
            $validator = Validator::make($request->all(), [
                'name' => 'required|string|max:50|unique:ats_pipelines,name,NULL,id,organization_id,'.$organizationId,
                'company_id' => [
                    'required',
                    'integer',
                    'min:1',
                    function ($attribute, $value, $fail) {
                        if (! AtsCompany::where('id', $value)->exists()) {
                            $fail('Selected company is invalid.');
                        }
                    },
                ],
                'description' => 'nullable|string|max:150',
                'is_default' => 'nullable|boolean',
                'status' => 'nullable|in:active,inactive',

                'stages' => 'required|array|min:1',
                'stages.*.name' => 'required|string|max:100',
                'stages.*.is_required' => 'nullable|boolean',
                'stages.*.requires_email_approval' => 'nullable|boolean',
                'stages.*.requires_interview_schedule' => 'nullable|boolean',
                'stages.*.requires_interview_completion' => 'nullable|boolean',
                'stages.*.is_rejection_stage' => 'nullable|boolean',
                'stages.*.is_hired_stage' => 'nullable|boolean',
                'stages.*.is_offer_stage' => 'nullable|boolean',
                'stages.*.requires_offer_completion' => 'nullable|boolean',
                'stages.*.status' => 'nullable|in:active,inactive',
            ]);

            $validator->after(function ($validator) use ($request) {
                $rejectionCount = collect($request->input('stages', []))
                    ->filter(fn ($stage) => (bool) ($stage['is_rejection_stage'] ?? false))
                    ->count();

                $hiredCount = collect($request->input('stages', []))
                    ->filter(fn ($stage) => (bool) ($stage['is_hired_stage'] ?? false))
                    ->count();

                /*
                |--------------------------------------------------------------------------
                | Multiple Offer Stages Allowed
                |--------------------------------------------------------------------------
                |
                | No offerCount validation here.
                | Multiple stages can have is_offer_stage = true.
                |
                */

                if ($rejectionCount > 1) {
                    $validator->errors()->add(
                        'stages',
                        'Only one rejection stage is allowed in a pipeline.'
                    );
                }

                if ($hiredCount > 1) {
                    $validator->errors()->add(
                        'stages',
                        'Only one hired stage is allowed in a pipeline.'
                    );
                }
            });
            // Recruitment pipeline validation
            $validator->after(function ($validator) use ($request) {
                $this->validateRecruitmentPipelineStages(
                    $validator,
                    $request,
                    false
                );
            });
            if ($validator->fails()) {

                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        $validator->errors()->first()
                            ?: Config::get('api_messages.invalid'),
                        $validator->errors()
                    ),
                    422
                );
            }

            $duplicateCheck = $this->checkDuplicateStages($request->stages);

            if ($duplicateCheck) {
                DB::rollBack();

                return $duplicateCheck;
            }

            $companyId = (int) $request->company_id;
            $pipelineStatus = $request->status ?? 'active';

            $companyPipelines = $this->companyPipelineQuery($organizationId, $companyId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $activeCompanyPipelines = $companyPipelines->where('status', 'active');
            $existingDefaultPipeline = $activeCompanyPipelines
                ->first(fn ($pipeline) => (bool) $pipeline->is_default);

            if (
                $pipelineStatus === 'inactive'
                && ($request->boolean('is_default') || $activeCompanyPipelines->isEmpty())
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(201, 'The company must have an active default pipeline. An inactive pipeline cannot be the default.', null),
                    201
                );
            }

            $isDefault = $pipelineStatus === 'active'
                && ($request->boolean('is_default') || ! $existingDefaultPipeline);

            $message = 'Pipeline created successfully.';

            if ($isDefault) {
                $this->resetCompanyDefaultPipelines(
                    $organizationId,
                    $companyId
                );

                if ($existingDefaultPipeline) {
                    $message =
                        'Pipeline created successfully and marked as default. Previous default pipeline "'.
                        $existingDefaultPipeline->name.
                        '" has been marked as undefault.';
                } elseif (! $request->boolean('is_default')) {
                    $message = 'Pipeline created successfully and automatically marked as the company default pipeline.';
                }
            }

            $pipeline = Pipeline::create([
                'organization_id' => $organizationId,
                'company_id' => $companyId,
                'created_by' => $user->id,
                'name' => $request->name,
                'description' => $request->description,
                'is_default' => $isDefault,
                'status' => $pipelineStatus,
            ]);

            foreach (
                $request->stages as $index => $stageData
            ) {
                $stageStatus =
                    $stageData['status'] ?? 'active';

                $stageSlug = Str::slug(
                    $stageData['name'],
                    '_'
                );

                $isRequired =
                    (bool) ($stageData['is_required'] ?? false)
                    || in_array($stageSlug, [
                        'sourcing',
                        'internal_approval',
                        'email_approval',
                    ], true);

                $requiresEmailApproval =
                    (bool) ($stageData['requires_email_approval'] ?? false)
                    || (bool) ($stageData['is_email_approval_stage'] ?? false)
                    || $stageSlug === 'email_approval';

                $requiresSchedule =
                    (bool) (
                        $stageData['requires_interview_schedule']
                        ?? false
                    );

                $requiresCompletion =
                    (bool) (
                        $stageData['requires_interview_completion']
                        ?? false
                    );

                $isRejection =
                    (bool) (
                        $stageData['is_rejection_stage']
                        ?? false
                    );

                $isHired =
                    (bool) (
                        $stageData['is_hired_stage']
                        ?? false
                    );

                $isOffer =
                    (bool) (
                        $stageData['is_offer_stage']
                        ?? false
                    );
                $requiresOfferCompletion =
    (bool) ($stageData['requires_offer_completion'] ?? false);

                if ($requiresOfferCompletion) {
                    $isOffer = true;
                }

                /*
                |--------------------------------------------------------------------------
                | Completion requires scheduling
                |--------------------------------------------------------------------------
                */

                if ($requiresCompletion) {
                    $requiresSchedule = true;
                }

                /*
                |--------------------------------------------------------------------------
                | Inactive stage flags reset
                |--------------------------------------------------------------------------
                */

                if ($stageStatus === 'inactive') {
                    $isRequired = false;
                    $requiresEmailApproval = false;

                    $requiresSchedule = false;

                    $requiresCompletion = false;

                    $isRejection = false;

                    $isHired = false;

                    $isOffer = false;
                    $requiresOfferCompletion = false;
                }

                PipelineStage::create([
                    'pipeline_id' => $pipeline->id,

                    'name' => $stageData['name'],

                    'slug' => Str::slug(
                        $stageData['name'],
                        '_'
                    ),

                    'sort_order' => $index + 1,

                    'is_required' => $isRequired,
                    'requires_email_approval' => $requiresEmailApproval,
                    'is_email_approval_stage' => $requiresEmailApproval,
                    'requires_email_approval_completion' => $requiresEmailApproval,

                    'requires_interview_schedule' => $requiresSchedule,

                    'requires_interview_completion' => $requiresCompletion,

                    'is_rejection_stage' => $isRejection,

                    'is_hired_stage' => $isHired,

                    'is_offer_stage' => $isOffer,
                    'requires_offer_completion' => $requiresOfferCompletion,

                    'status' => $stageStatus,
                ]);
            }

            $this->ensureCompanyDefaultPipeline(
                $organizationId,
                $companyId,
                $isDefault ? $pipeline->id : null
            );

            $auditPipeline =
                $pipeline
                    ->fresh()
                    ->load('stages');

            AuditLogService::log(
                module: 'pipelines',
                entityType: 'pipeline',
                entityId: $auditPipeline->id,
                action: 'created',
                actor: $user,
                data: [
                    'pipeline' => $this->pipelineAuditSnapshot($auditPipeline),
                ],
                organizationId: $organizationId
            );

            DB::commit();
            Log::info('Pipeline create verification', [

                'pipeline_id' => $pipeline->id,

                'pipeline_name' => $pipeline->name,

                'organization_id' => $organizationId,

                'company_id' => $companyId,

                'database' => $pipeline->getConnection()->getDatabaseName(),

                'transaction_database' => DB::connection()->getDatabaseName(),

                'transaction_level' => DB::transactionLevel(),

                'record_exists' => $pipeline->getConnection()
                    ->table('ats_pipelines')
                    ->useWritePdo()
                    ->where('id', $pipeline->id)
                    ->exists(),

            ]);

            return response()->json(
                data_res(
                    200,
                    $message,
                    $this->formatPipeline(
                        $pipeline
                            ->fresh()
                            ->load(
                                'stages',
                                'creator'
                            )
                    )
                ),
                200
            );

        } catch (Exception $e) {
            DB::rollBack();

            Log::error(
                'Pipeline create error: '.
                $e->getMessage()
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
        }
    }

    public function update(Request $request, $id)
    {
        DB::beginTransaction();

        try {
            $user = $request->user();

            $organizationId =
                $user->organization_id ?? 1;

            $isSuperAdmin =
                (int) $user->id === 1
                ||
                (
                    method_exists($user, 'hasRole')
                    &&
                    $user->hasRole('super-admin')
                );

            $pipelineQuery = Pipeline::where(
                'organization_id',
                $organizationId
            )
                ->where(
                    'id',
                    $id
                );

            if (! $isSuperAdmin) {
                $pipelineQuery->where(
                    'created_by',
                    $user->id
                );
            }

            $pipeline = $pipelineQuery->lockForUpdate()->first();

            if (! $pipeline) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        404,
                        'Pipeline not found.',
                        null
                    ),
                    404
                );
            }

            $pipelineOwnerUserId = (int) $pipeline->created_by;

            $auditOldPipeline = $this->pipelineAuditSnapshot(
                $pipeline->fresh()->load('stages')
            );
            // Manage pipeline stage flags from backend.
            $stages = $request->input('stages');

            $unchangedStagesOnDefaultUpdate = $request->boolean('is_default')
                && $this->hasUnchangedPipelineStages($pipeline, $stages);

            if (
                ! $unchangedStagesOnDefaultUpdate
                && is_array($stages)
                && collect($stages)->every(
                    fn ($stage) => is_array($stage)
                        && is_string($stage['name'] ?? null)
                )
            ) {
                $existingStages = $this->matchExistingPipelineStages(
                    $pipeline,
                    $stages
                );

                foreach ($stages as $index => $stage) {

                    $existingStage = $existingStages[$index] ?? null;

                    $stageName = strtolower(trim($stage['name']));

                    $isHired = $stageName === 'hired';

                    $isRejected = $stageName === 'rejected';

                    $isInterview = ! $isHired
                        && ! $isRejected
                        && preg_match('/\binterview\b/i', $stageName) === 1;

                    $isOffer = ! $isHired
                        && ! $isRejected
                        && preg_match('/\boffer\b/i', $stageName) === 1;

                    $stages[$index]['is_hired_stage'] = $isHired;

                    $stages[$index]['is_rejection_stage'] = $isRejected;

                    $stages[$index]['requires_email_approval'] =
                        (bool) ($stage['is_email_approval_stage'] ?? $stage['requires_email_approval'] ?? $existingStage?->requires_email_approval ?? false) || Str::slug($stageName, '_') === 'email_approval';

                    $stages[$index]['requires_interview_schedule'] =
                        $isInterview;

                    $stages[$index]['requires_interview_completion'] =
                        $isInterview
                        && (bool) ($existingStage?->requires_interview_completion ?? false);

                    $stages[$index]['is_offer_stage'] = $isOffer;

                    $stages[$index]['requires_offer_completion'] =
                        $isOffer
                        && (bool) ($existingStage?->requires_offer_completion ?? false);

                    if ($isHired || $isRejected) {
                        $stages[$index]['is_required'] = false;
                        $stages[$index]['status'] = 'active';
                    }
                }

                $request->merge([
                    'stages' => $stages,
                ]);
            }
            $this->normalizePipelineCompanyId($request);
            $validator = Validator::make(
                $request->all(),
                [
                    'name' => 'required|string|max:50|unique:ats_pipelines,name,'.
                        $pipeline->id.
                        ',id,organization_id,'.
                        $organizationId,
                    'company_id' => [
                        'required',
                        'integer',
                        'min:1',
                        function ($attribute, $value, $fail) {
                            if (! AtsCompany::where('id', $value)->exists()) {
                                $fail('Selected company is invalid.');
                            }
                        },
                    ],

                    'description' => 'nullable|string|max:150',

                    'status' => 'nullable|in:active,inactive',

                    'is_default' => 'nullable|boolean',

                    'stages' => 'required|array|min:1',

                    'stages.*.id' => 'nullable|exists:ats_pipeline_stages,id',

                    'stages.*.name' => 'required|string|max:100',

                    'stages.*.is_required' => 'nullable|boolean',
                    'stages.*.requires_email_approval' => 'nullable|boolean',

                    'stages.*.requires_interview_schedule' => 'nullable|boolean',

                    'stages.*.requires_interview_completion' => 'nullable|boolean',

                    'stages.*.is_rejection_stage' => 'nullable|boolean',

                    'stages.*.is_hired_stage' => 'nullable|boolean',

                    'stages.*.is_offer_stage' => 'nullable|boolean',
                    'stages.*.requires_offer_completion' => 'nullable|boolean',

                    'stages.*.status' => 'nullable|in:active,inactive',

                    'stages.*.sort_order' => 'nullable|numeric',
                ]
            );

            $validator->after(
                function ($validator) use ($request, $unchangedStagesOnDefaultUpdate) {
                    if ($unchangedStagesOnDefaultUpdate) {
                        return;
                    }

                    $stages = collect(
                        $request->input(
                            'stages',
                            []
                        )
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Only one rejection stage
                    |--------------------------------------------------------------------------
                    */

                    if (
                        $stages
                            ->filter(
                                fn ($stage) => (bool) (
                                    $stage['is_rejection_stage']
                                    ?? false
                                )
                            )
                            ->count() > 1
                    ) {
                        $validator
                            ->errors()
                            ->add(
                                'stages',
                                'Only one rejection stage is allowed in a pipeline.'
                            );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Only one hired stage
                    |--------------------------------------------------------------------------
                    */

                    if (
                        $stages
                            ->filter(
                                fn ($stage) => (bool) (
                                    $stage['is_hired_stage']
                                    ?? false
                                )
                            )
                            ->count() > 1
                    ) {
                        $validator
                            ->errors()
                            ->add(
                                'stages',
                                'Only one hired stage is allowed in a pipeline.'
                            );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Multiple Offer Stages Allowed
                    |--------------------------------------------------------------------------
                    |
                    | No is_offer_stage count validation.
                    |
                    */
                }
            );
            // Recruitment pipeline validation
            $validator->after(function ($validator) use ($request, $unchangedStagesOnDefaultUpdate) {
                if ($unchangedStagesOnDefaultUpdate) {
                    return;
                }

                $this->validateRecruitmentPipelineStages(
                    $validator,
                    $request,
                    true
                );
            });

            if ($validator->fails()) {
                DB::rollBack();

                if ($request->boolean('is_default')) {
                    Log::warning('Pipeline default update blocked by validation.', [
                        'pipeline_id' => $id,
                        'company_id' => $request->input('company_id'),
                        'errors' => $validator->errors()->toArray(),
                    ]);
                }

                return response()->json(
                    data_res(
                        201,
                        Config::get(
                            'api_messages.invalid'
                        ),
                        $validator->errors()
                    ),
                    201
                );
            }

            $duplicateCheck = $unchangedStagesOnDefaultUpdate
                ? null
                : $this->checkDuplicateStages(
                    $request->stages
                );

            if ($duplicateCheck) {
                DB::rollBack();

                return $duplicateCheck;
            }

            /*
            |--------------------------------------------------------------------------
            | Pipeline Stage Locking Validation
            |--------------------------------------------------------------------------
            */

            $stageLockErrors = $unchangedStagesOnDefaultUpdate
                ? []
                : $this->validateLockedPipelineStages(
                    $pipeline,
                    $request->input('stages', [])
                );

            if (! empty($stageLockErrors)) {

                DB::rollBack();

                $lockMessage = collect($stageLockErrors)
                    ->flatten()
                    ->first();

                if ($request->boolean('is_default')) {
                    Log::warning('Pipeline default update blocked by stage locking.', [
                        'pipeline_id' => $id,
                        'company_id' => $request->input('company_id'),
                        'errors' => $stageLockErrors,
                    ]);
                }

                return response()->json(
                    data_res(
                        201,
                        $lockMessage ?? 'Pipeline update is restricted.',
                        $stageLockErrors
                    ),
                    201
                );
            }

            $message =
                'Pipeline updated successfully.';

            /*
            |--------------------------------------------------------------------------
            | Default pipeline handling
            |--------------------------------------------------------------------------
            */

            $oldCompanyId = (int) $pipeline->company_id;
            $companyId = (int) $request->company_id;
            $companyChanged = $oldCompanyId !== $companyId;
            $pipelineStatus = $request->status ?? $pipeline->status;
            $requestedDefault = $request->boolean('is_default');

            $companyPipelines = $this->companyPipelineQuery($organizationId, $companyId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $otherActivePipelines = $companyPipelines
                ->reject(fn ($item) => (int) $item->id === (int) $pipeline->id)
                ->where('status', 'active');

            $oldDefaultPipeline = $otherActivePipelines
                ->first(fn ($item) => (bool) $item->is_default);

            if (
                ! $companyChanged
                && $pipeline->is_default
                && (
                    $pipelineStatus === 'inactive'
                    || ($request->filled('is_default') && ! $requestedDefault)
                )
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(201, 'Default pipeline cannot be made non-default or inactive. Please make another pipeline of the same company default first.', null),
                    201
                );
            }

            if (
                $pipelineStatus === 'inactive'
                && ($requestedDefault || $otherActivePipelines->isEmpty())
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(201, 'The company must have an active default pipeline. An inactive pipeline cannot be the default.', null),
                    201
                );
            }

            if ($companyChanged) {
                $remainingSourcePipelines = $this->companyPipelineQuery($organizationId, $oldCompanyId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->reject(fn ($item) => (int) $item->id === (int) $pipeline->id);

                if (
                    $remainingSourcePipelines->isNotEmpty()
                    && $remainingSourcePipelines->where('status', 'active')->isEmpty()
                ) {
                    DB::rollBack();

                    return response()->json(
                        data_res(201, 'The previous company must have at least one active pipeline before moving this pipeline.', null),
                        201
                    );
                }
            }

            $isDefault = $pipelineStatus === 'active'
                && (
                    $requestedDefault
                    || (! $companyChanged && $pipeline->is_default)
                    || ! $oldDefaultPipeline
                );

            if ($isDefault) {
                $this->resetCompanyDefaultPipelines(
                    $organizationId,
                    $companyId,
                    $pipeline->id
                );

                if ($oldDefaultPipeline) {
                    $message =
                        'Pipeline updated successfully. "'.
                        $pipeline->name.
                        '" has been marked as default. Previous default pipeline "'.
                        $oldDefaultPipeline->name.
                        '" has been marked as undefault.';
                } elseif ($requestedDefault || ! $pipeline->is_default || $companyChanged) {
                    $message = 'Pipeline updated successfully and marked as default.';
                }
            }

            $pipeline->is_default = $isDefault;
            $pipeline->company_id = $companyId;
            $pipeline->name =
                $request->name;

            $pipeline->description =
                $request->description;

            $pipeline->status = $pipelineStatus;

            $pipeline->save();

            if (! $unchangedStagesOnDefaultUpdate) {
                $stageIds = [];
                $matchedPipelineStages = $this->matchExistingPipelineStages(
                    $pipeline,
                    $request->input('stages', [])
                );

                foreach (
                    $request->stages as $index => $stageData
                ) {
                    $slug =
                        Str::slug(
                            $stageData['name'],
                            '_'
                        );

                    $stageStatus =
                        $stageData['status']
                        ?? 'active';

                    $isRequired =
                        (bool) ($stageData['is_required'] ?? false)
                        || in_array($slug, [
                            'sourcing',
                            'internal_approval',
                            'email_approval',
                        ], true);

                    $requiresEmailApproval =
                        (bool) ($stageData['requires_email_approval'] ?? false)
                        || (bool) ($stageData['is_email_approval_stage'] ?? false)
                        || $slug === 'email_approval';

                    $requiresSchedule =
                        (bool) (
                            $stageData[
                                'requires_interview_schedule'
                            ]
                            ?? false
                        );

                    $requiresCompletion =
                        (bool) (
                            $stageData[
                                'requires_interview_completion'
                            ]
                            ?? false
                        );

                    $isRejection =
                        (bool) (
                            $stageData[
                                'is_rejection_stage'
                            ]
                            ?? false
                        );

                    $isHired =
                        (bool) (
                            $stageData[
                                'is_hired_stage'
                            ]
                            ?? false
                        );

                    $isOffer =
                        (bool) (
                            $stageData[
                                'is_offer_stage'
                            ]
                            ?? false
                        );
                    $requiresOfferCompletion =
        (bool) ($stageData['requires_offer_completion'] ?? false);

                    if ($requiresOfferCompletion) {
                        $isOffer = true;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Completion requires scheduling
                    |--------------------------------------------------------------------------
                    */

                    if ($requiresCompletion) {
                        $requiresSchedule = true;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Reset flags for inactive stages
                    |--------------------------------------------------------------------------
                    */

                    if ($stageStatus === 'inactive') {
                        $isRequired = false;
                        $requiresEmailApproval = false;

                        $requiresSchedule = false;

                        $requiresCompletion = false;

                        $isRejection = false;

                        $isHired = false;

                        $isOffer = false;
                        $requiresOfferCompletion = false;
                    }

                    $stagePayload = [
                        'name' => $stageData['name'],

                        'slug' => $slug,

                        'sort_order' => $stageData[
                                'sort_order'
                            ]
                            ?? ($index + 1),

                        'is_required' => $isRequired,
                        'requires_email_approval' => $requiresEmailApproval,
                        'is_email_approval_stage' => $requiresEmailApproval,
                        'requires_email_approval_completion' => $requiresEmailApproval,

                        'requires_interview_schedule' => $requiresSchedule,

                        'requires_interview_completion' => $requiresCompletion,

                        'is_rejection_stage' => $isRejection,

                        'is_hired_stage' => $isHired,

                        'is_offer_stage' => $isOffer,
                        'requires_offer_completion' => $requiresOfferCompletion,
                        'status' => $stageStatus,
                    ];
                    // Use the same backend matching result as the locking validator.
                    // Stage IDs are optional; the frontend can send the same payload as store().
                    $stage = $matchedPipelineStages[$index] ?? null;

                    if ($stage) {
                        $stage->update(
                            $stagePayload
                        );
                    } else {
                        $stage =
                            PipelineStage::create(
                                array_merge(
                                    $stagePayload,
                                    [
                                        'pipeline_id' => $pipeline->id,
                                    ]
                                )
                            );
                    }

                    $stageIds[] =
                        $stage->id;
                }

                /*
                |--------------------------------------------------------------------------
                | Inactivate stages removed from payload
                |--------------------------------------------------------------------------
                */

                PipelineStage::where(
                    'pipeline_id',
                    $pipeline->id
                )
                    ->whereNotIn(
                        'id',
                        $stageIds
                    )
                    ->update([
                        'status' => 'inactive',

                        'is_required' => false,
                        'requires_email_approval' => false,
                        'is_email_approval_stage' => false,
                        'requires_email_approval_completion' => false,

                        'requires_interview_schedule' => false,

                        'requires_interview_completion' => false,

                        'is_rejection_stage' => false,

                        'is_hired_stage' => false,

                        'is_offer_stage' => false,
                        'requires_offer_completion' => false,
                    ]);
            }

            if ($companyChanged) {
                $this->ensureCompanyDefaultPipeline($organizationId, $oldCompanyId);
            }

            $this->ensureCompanyDefaultPipeline(
                $organizationId,
                $companyId,
                $isDefault ? $pipeline->id : null
            );

            $auditFreshPipeline = $pipeline->fresh()->load('stages');
            $auditNewPipeline = $this->pipelineAuditSnapshot($auditFreshPipeline);
            $auditChangedFields = $this->auditChangedFields(
                $auditOldPipeline,
                $auditNewPipeline
            );

            if (! empty($auditChangedFields)) {
                AuditLogService::log(
                    module: 'pipelines',
                    entityType: 'pipeline',
                    entityId: $pipeline->id,
                    action: 'updated',
                    actor: $user,
                    data: [
                        'pipeline' => $auditNewPipeline,
                        'changed_fields' => $auditChangedFields,
                        'owner_user_id' => $pipelineOwnerUserId,
                        'edited_on_behalf_of' => $isSuperAdmin
                            &&
                            (int) $pipelineOwnerUserId !== (int) $user->id,
                    ],
                    organizationId: $organizationId
                );
            }

            DB::commit();

            return response()->json(
                data_res(
                    200,
                    $message,
                    $this->formatPipeline(
                        $pipeline
                            ->fresh()
                            ->load(
                                'stages',
                                'creator'
                            )
                    )
                ),
                200
            );

        } catch (Exception $e) {
            DB::rollBack();

            Log::error(
                'Pipeline update error: '.
                $e->getMessage(),
                [
                    'pipeline_id' => $id,
                    'company_id' => $request->input('company_id'),
                    'requested_default' => $request->boolean('is_default'),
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
        }
    }

    public function makeDefault(Request $request)
    {
        DB::beginTransaction();

        try {
            $user = $request->user();
            $organizationId = $user->organization_id ?? 1;

            $validator = Validator::make($request->all(), [
                'pipeline_id' => 'required|exists:ats_pipelines,id',
            ]);

            if ($validator->fails()) {
                DB::rollBack();

                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $isSuperAdmin =
                (int) $user->id === 1
                ||
                (
                    method_exists($user, 'hasRole')
                    &&
                    $user->hasRole('super-admin')
                );

            $pipelineQuery = Pipeline::where('organization_id', $organizationId)
                ->where('id', $request->pipeline_id);

            if (! $isSuperAdmin) {
                $pipelineQuery->where('created_by', $user->id);
            }

            $pipeline = $pipelineQuery->lockForUpdate()->first();

            if (! $pipeline) {
                DB::rollBack();

                return response()->json(data_res(404, 'Pipeline not found.', null), 404);
            }

            $pipelineOwnerUserId = (int) $pipeline->created_by;

            $auditOldPipeline = $this->pipelineAuditSnapshot(
                $pipeline->fresh()->load('stages')
            );

            if ($pipeline->status !== 'active') {
                DB::rollBack();

                return response()->json(
                    data_res(201, 'An inactive pipeline cannot be marked as default.', null),
                    201
                );
            }

            $companyId = (int) $pipeline->company_id;

            $companyPipelines = $this->companyPipelineQuery($organizationId, $companyId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $oldDefaultPipeline = $companyPipelines
                ->first(fn ($item) => (int) $item->id !== (int) $pipeline->id && (bool) $item->is_default);

            if ($pipeline->is_default && ! $oldDefaultPipeline) {
                DB::rollBack();

                return response()->json(data_res(
                    200,
                    'This pipeline is already the default pipeline.',
                    $this->formatPipeline($pipeline->load('stages', 'creator'))
                ), 200);
            }

            $this->ensureCompanyDefaultPipeline($organizationId, $companyId, $pipeline->id);

            $auditFreshPipeline = $pipeline->fresh()->load('stages');
            $auditNewPipeline = $this->pipelineAuditSnapshot($auditFreshPipeline);
            $auditChangedFields = $this->auditChangedFields(
                $auditOldPipeline,
                $auditNewPipeline
            );

            if (! empty($auditChangedFields)) {
                AuditLogService::log(
                    module: 'pipelines',
                    entityType: 'pipeline',
                    entityId: $pipeline->id,
                    action: 'default_updated',
                    actor: $user,
                    data: [
                        'pipeline' => $auditNewPipeline,
                        'changed_fields' => $auditChangedFields,
                        'owner_user_id' => $pipelineOwnerUserId,
                        'edited_on_behalf_of' => $isSuperAdmin
                            &&
                            (int) $pipelineOwnerUserId !== (int) $user->id,
                    ],
                    organizationId: $organizationId
                );
            }

            DB::commit();

            $message = 'Default pipeline updated successfully.';

            if ($oldDefaultPipeline) {
                $message = 'Pipeline "'.$pipeline->name.'" has been marked as default. Previous default pipeline "'.$oldDefaultPipeline->name.'" has been marked as undefault.';
            }

            return response()->json(data_res(
                200,
                $message,
                $this->formatPipeline($pipeline->fresh()->load('stages', 'creator'))
            ), 200);

        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Pipeline make default error: '.$e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }

    public function show($id)
    {
        try {
            $user = request()->user();
            $organizationId = $user->organization_id ?? 1;

            $pipeline = Pipeline::with([
                'stages',
                'company:id,company_name',
                'creator:id,first_name,last_name,email,mobile_number,status',
            ])
                ->withCount([
                    'jobPipelineMappings as jobs_count' => function ($q) {
                        $q->where('status', 'active');
                    },
                    'candidateMappings as candidates_count' => function ($q) {
                        $q->where('status', 'active');
                    },
                    'stages as stages_count' => function ($q) {
                        $q->where('status', 'active');
                    },
                ])
                ->where('organization_id', $organizationId)
                ->where('id', $id)
                ->first();

            if (! $pipeline) {
                return response()->json(
                    data_res(404, 'Pipeline not found.', null),
                    404
                );
            }

            $pipelineData = $this->formatPipeline($pipeline);
            $pipelineData['audit_log'] = null;

            if (
                method_exists($user, 'hasRole')
                &&
                $user->hasRole('super-admin')
            ) {
                $pipelineData['audit_log'] = AuditLogService::getEntityLog(
                    organizationId: $organizationId,
                    module: 'pipelines',
                    entityType: 'pipeline',
                    entityId: $pipeline->id
                );
            }

            return response()->json(
                data_res(
                    200,
                    'Pipeline details fetched successfully.',
                    $pipelineData
                ),
                200
            );

        } catch (Exception $e) {
            Log::error('Pipeline show error: '.$e->getMessage());

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

    public function changeStatus(Request $request, $id)
    {
        DB::beginTransaction();

        try {

            $validator = Validator::make($request->all(), [
                'status' => 'required|in:active,inactive',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    data_res(
                        201,
                        Config::get('api_messages.invalid'),
                        $validator->errors()
                    ),
                    201
                );
            }

            $user = $request->user();
            $organizationId = $user->organization_id ?? 1;

            $isSuperAdmin =
                (int) $user->id === 1
                ||
                (
                    method_exists($user, 'hasRole')
                    &&
                    $user->hasRole('super-admin')
                );

            $pipelineQuery = Pipeline::where('id', $id)
                ->where('organization_id', $organizationId);

            if (! $isSuperAdmin) {
                $pipelineQuery->where('created_by', $user->id);
            }

            $pipeline = $pipelineQuery->lockForUpdate()->first();

            if (! $pipeline) {
                DB::rollBack();

                return response()->json(
                    data_res(404, 'Pipeline not found.', null),
                    404
                );
            }

            $pipelineOwnerUserId = (int) $pipeline->created_by;
            $auditOldPipeline = $this->pipelineAuditSnapshot(
                $pipeline->fresh()->load('stages')
            );

            if ($request->status == 'inactive' && $pipeline->is_default) {

                DB::rollBack();

                return response()->json(
                    data_res(
                        201,
                        'Default pipeline cannot be marked inactive. Please make another pipeline default first.',
                        null
                    ),
                    201
                );
            }

            if ($request->status == 'inactive') {

                $activePipelineCount = $this->companyPipelineQuery($organizationId, $pipeline->company_id)
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->get(['id'])
                    ->count();

                if ($activePipelineCount <= 1) {

                    DB::rollBack();

                    return response()->json(
                        data_res(
                            201,
                            'At least one active pipeline is required for this company.',
                            null
                        ),
                        201
                    );
                }
            }

            $pipeline->update([
                'status' => $request->status,
            ]);

            $this->ensureCompanyDefaultPipeline($organizationId, $pipeline->company_id);

            if ($request->status == 'inactive') {

                PipelineStage::where('pipeline_id', $pipeline->id)
                    ->update([
                        'status' => 'inactive',
                        'is_required' => false,
                    ]);
            }

            $auditFreshPipeline = $pipeline->fresh()->load('stages');
            $auditNewPipeline = $this->pipelineAuditSnapshot($auditFreshPipeline);
            $auditChangedFields = $this->auditChangedFields(
                $auditOldPipeline,
                $auditNewPipeline
            );

            if (! empty($auditChangedFields)) {
                AuditLogService::log(
                    module: 'pipelines',
                    entityType: 'pipeline',
                    entityId: $pipeline->id,
                    action: 'status_updated',
                    actor: $user,
                    data: [
                        'pipeline' => $auditNewPipeline,
                        'changed_fields' => $auditChangedFields,
                        'owner_user_id' => $pipelineOwnerUserId,
                        'edited_on_behalf_of' => $isSuperAdmin
                            &&
                            (int) $pipelineOwnerUserId !== (int) $user->id,
                    ],
                    organizationId: $organizationId
                );
            }

            DB::commit();

            return response()->json(
                data_res(
                    200,
                    'Pipeline status updated successfully.',
                    $this->formatPipeline(
                        $pipeline->fresh()->load('stages', 'creator')
                    )
                ),
                200
            );

        } catch (Exception $e) {

            DB::rollBack();

            Log::error('Pipeline status update error: '.$e->getMessage());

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

    public function board(Request $request)
    {
        try {
            $boardStartTime = microtime(true);
            $boardLastTime = $boardStartTime;
            $boardTimings = [];

            $markBoardTime = function ($section) use (
                &$boardLastTime,
                &$boardTimings
            ) {
                $currentTime = microtime(true);

                $boardTimings[$section] = round(
                    ($currentTime - $boardLastTime) * 1000,
                    2
                );

                $boardLastTime = $currentTime;
            };
            $user = $request->user();
            $organizationId = $user->organization_id ?? 1;

            $visibleUserIds = method_exists($user, 'visibleUserIds')
                ? $user->visibleUserIds()
                : [$user->id];

            $isSuperAdmin =
                (int) $user->id === 1
                ||
                (
                    method_exists($user, 'hasRole')
                    &&
                    $user->hasRole('super-admin')
                );

            $request->merge([
                'pipeline_stage_id' => $request->pipeline_stage_id ?? $request->stage_id,
            ]);

            $validator = Validator::make($request->all(), [
                'pipeline_id' => [
                    'nullable',
                    'integer',
                    'min:0',
                    function ($attribute, $value, $fail) {
                        if (
                            (int) $value !== 0
                            && ! Pipeline::whereKey($value)->exists()
                        ) {
                            $fail('Selected pipeline is invalid.');
                        }
                    },
                ],

                'user_id' => 'nullable|integer|min:1|exists:users,id',
                'company_id' => 'nullable|integer|min:0',
                'location' => 'nullable|string|max:255',
                'worked_job_id' => 'nullable|integer|min:1',
                'worked_location' => 'nullable|string|max:255',
                'pipeline_stage_id' => 'nullable|exists:ats_pipeline_stages,id',
                'stage_id' => 'nullable|exists:ats_pipeline_stages,id',

                'job_source' => 'nullable|in:all,workassist_job,ats_posted_workassist_job,ats_jobs_only',
                'job_id' => 'nullable|numeric',

                'candidate_source' => 'nullable|in:all,ats_candidate,workassist_candidate',
                'search' => 'nullable|string|max:255',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date|after_or_equal:from_date',
                'status' => 'nullable|in:active,inactive,draft',
                'pipeline_status' => 'nullable|in:all,active,inactive',
                'group_by' => 'nullable|in:job,pipeline,stage',
                'view' => 'nullable|in:pipeline,list',
                'sort_by' => 'nullable|in:new_to_old,old_to_new,a_to_z,z_to_a',
                'page' => 'nullable|integer|min:1|max:2147483647',
                'per_page' => 'nullable|integer|min:1|max:100',
                'stage_key' => 'nullable|string|max:255',
                'masters_only' => 'nullable|boolean',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                    201
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Pipeline Selection
            |--------------------------------------------------------------------------
            | If pipeline_id is passed, show only that pipeline. Active and inactive
            | pipelines are both allowed so old/inactive pipeline boards can also be
            | viewed.
            |
            | If pipeline_id is not passed, existing behaviour is kept: default active
            | pipeline is selected first and the board combines active pipelines.
            */
            $boardPage = (int) ($request->input('page') ?? 1);
            $boardPerPage = (int) ($request->input('per_page') ?? 10);
            $requestedStageKey = $request->filled('stage_key')
                ? (string) $request->input('stage_key')
                : null;
            $mastersOnly = $request->boolean('masters_only');

            $selectedPipelineId = $request->pipeline_id;
            // START: DEFAULT WAY TO GO PIPELINE

            $wayToGoPipelineId = (int) Pipeline::query()
                ->where('organization_id', $organizationId)
                ->whereIn(
                    'company_id',
                    AtsCompany::query()
                        ->select('id')
                        ->where('company_code', 'WTG-DEFAULT')
                )
                ->where('status', 'active')
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->value('id');

            if (
                $request->filled('pipeline_id')
                && (int) $request->pipeline_id === 0
            ) {
                if (! $wayToGoPipelineId) {
                    return response()->json(
                        data_res(404, 'Way to go pipeline not found.', null),
                        404
                    );
                }

                $selectedPipelineId = $wayToGoPipelineId;
            }

            // END: DEFAULT WAY TO GO PIPELINE

            if (! $selectedPipelineId && $request->filled('company_id')) {
                $selectedPipelineId = $this->companyPipelineQuery($organizationId, $request->company_id)
                    ->where('is_default', true)
                    ->where('status', 'active')
                    ->orderBy('id')
                    ->value('id');
            }

            if (! $selectedPipelineId && $wayToGoPipelineId) {
                $selectedPipelineId = $wayToGoPipelineId;
            }

            if (! $selectedPipelineId) {
                $selectedPipelineId = Pipeline::where('organization_id', $organizationId)
                    ->where('is_default', true)
                    ->where('status', 'active')
                    ->orderBy('id')
                    ->value('id');
            }

            if (! $selectedPipelineId) {
                $selectedPipelineId = Pipeline::where('organization_id', $organizationId)
                    ->where('status', 'active')
                    ->latest()
                    ->value('id');
            }

            if (! $selectedPipelineId) {
                $selectedPipelineId = Pipeline::where('organization_id', $organizationId)
                    ->latest()
                    ->value('id');
            }

            /*
            |--------------------------------------------------------------------------
            | Pipeline Master Records
            |--------------------------------------------------------------------------
            | Master data must contain both active and inactive pipelines. Stages are
            | loaded without status filtering because an inactive pipeline normally has
            | inactive stages and those stages still need to be visible when that
            | pipeline is selected.
            */
            $pipelineRecords = Pipeline::with([
                'company:id,company_name',
                'stages' => function ($q) {
                    $q->orderBy('sort_order');
                },
            ])
                ->where('organization_id', $organizationId)
                ->get();

            if ($pipelineRecords->isEmpty()) {
                return response()->json(data_res(404, 'Pipeline not found.', null), 404);
            }

            $selectedPipeline = $pipelineRecords->firstWhere('id', (int) $selectedPipelineId);

            if (! $selectedPipeline) {
                return response()->json(data_res(404, 'Pipeline not found.', null), 404);
            }

            /*
            |--------------------------------------------------------------------------
            | Pipelines Used For Board Data
            |--------------------------------------------------------------------------
            | Explicit pipeline selection always returns only that pipeline regardless
            | of active/inactive status. Without pipeline_id, preserve the existing
            | combined-active-pipelines behaviour.
            */
            $pipelinesForBoard = $request->filled('pipeline_id')
                ? collect([$selectedPipeline])
                : $pipelineRecords
                    ->where('status', 'active')
                    ->values();

            if ($pipelinesForBoard->isEmpty()) {
                $pipelinesForBoard = collect([$selectedPipeline]);
            }

            $pipelineIdsForBoard = $pipelinesForBoard
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->toArray();
            // START: PIPELINE DEPENDENT MASTERS

            $selectedUserId = $isSuperAdmin && $request->filled('user_id')
                ? (int) $request->user_id
                : (int) $user->id;

            $hasSelectedUser = ! $isSuperAdmin
                || $request->filled('user_id');

            /*
            |--------------------------------------------------------------------------
            | Pipeline Job Mappings
            |--------------------------------------------------------------------------
            */

            $pipelineMappings = JobPipelineMapping::query()
                ->where('organization_id', $organizationId)
                ->where('status', 'active')
                ->whereIn('job_source', [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ])
                ->whereNotNull('job_id')
                ->orderBy('id')
                ->get()
                ->keyBy('job_id');

            $pipelineRecordsById = $pipelineRecords->keyBy('id');

            /*
            |--------------------------------------------------------------------------
            | Pipeline Mapped Jobs
            |--------------------------------------------------------------------------
            */

            $allPipelineJobs = JobBasicDetail::query()
                ->select([
                    'id',
                    'recruiter_id',
                    'job_title',
                    'num_open_position',
                ])
                ->with([
                    'companyDetail.company',
                    'jobLocation',
                ])
                ->whereIn('id', $pipelineMappings->keys()->all())
                ->whereIn(
                    'recruiter_id',
                    User::query()
                        ->where('organization_id', $organizationId)
                        ->select('id')
                )
                ->get()
                ->filter(function ($job) use (
                    $pipelineMappings,
                    $pipelineRecordsById,
                    $wayToGoPipelineId
                ) {
                    $mapping = $pipelineMappings->get($job->id);

                    if (! $mapping) {
                        return false;
                    }

                    $pipelineId = (int) $mapping->pipeline_id;

                    $effectivePipelineId = $pipelineId === 0
                        ? $wayToGoPipelineId
                        : $pipelineId;

                    return $effectivePipelineId > 0
                        && $pipelineRecordsById->has($effectivePipelineId);
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Users Master - Super Admin Only
            |--------------------------------------------------------------------------
            */

            $masterUsers = collect();

            if ($isSuperAdmin) {

                $masterUsers = User::query()
                    ->where('organization_id', $organizationId)
                    ->where('status', 'active')
                    ->get(['id', 'first_name', 'last_name'])
                    ->map(fn ($item) => [
                        'id' => (int) $item->id,
                        'name' => trim(
                            ($item->first_name ?? '').' '.
                            ($item->last_name ?? '')
                        ),
                    ])
                    ->sort(fn ($a, $b) => strnatcasecmp($a['name'], $b['name'])
                    )
                    ->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Candidate Mapped Jobs And Approved Sourcing Jobs
            |--------------------------------------------------------------------------
            */

            $allPipelineJobIds = $allPipelineJobs
                ->pluck('id')
                ->unique()
                ->values()
                ->all();

            $activeBoardMappings = CandidatePipelineMapping::query()
                ->where('status', 'active')
                ->whereIn('job_id', $allPipelineJobIds)
                ->whereIn('pipeline_id', $pipelineRecords->pluck('id')->all())
                ->whereIn('job_source', [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ])
                ->get([
                    'id',
                    'job_id',
                    'external_job_id',
                    'job_source',
                    'candidate_id',
                    'external_candidate_id',
                    'candidate_source',
                    'created_by',
                    'pipeline_id',
                ])
                ->filter(function ($mapping) use ($pipelineMappings) {

                    $jobMapping = $pipelineMappings->get(
                        $mapping->job_id
                    );

                    return $jobMapping
                        && $jobMapping->job_source === $mapping->job_source;
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Login / Selected User Sourcing Permissions
            |--------------------------------------------------------------------------
            */

            $sourcingJobIds = AtsJobInternalRecruiterResponsibility::query()
                ->where('user_id', $selectedUserId)
                ->where('sourcing', true)
                ->whereIn('job_basic_detail_id', $allPipelineJobIds)
                ->pluck('job_basic_detail_id')
                ->unique()
                ->values()
                ->all();

            /*
            |--------------------------------------------------------------------------
            | Approved CVs Requested By Effective User
            |--------------------------------------------------------------------------
            */

            $approvedUserCvs = AtsCandidateCvApproval::query()
                ->where('organization_id', $organizationId)
                ->where('requested_by', $selectedUserId)
                ->where('status', 'Approved')
                ->whereIn('job_id', $allPipelineJobIds)
                ->whereIn('job_source', [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ])
                ->get([
                    'id',
                    'job_id',
                    'external_job_id',
                    'job_source',
                    'candidate_id',
                    'external_candidate_id',
                    'candidate_source',
                ]);

            /*
            |--------------------------------------------------------------------------
            | Exact Candidate And Job Approval Key
            |--------------------------------------------------------------------------
            */

            $makeBoardApprovalKey = static function ($item) {

                $candidateId = $item->candidate_source === 'ats_candidate'
                    ? (int) $item->candidate_id
                    : (int) $item->external_candidate_id;

                return implode('|', [
                    $item->job_source,
                    (int) $item->job_id,
                    $item->candidate_source,
                    $candidateId,
                ]);
            };

            $approvedUserCvKeys = $approvedUserCvs
                ->map($makeBoardApprovalKey)
                ->flip();

            /*
            |--------------------------------------------------------------------------
            | Approved Candidates Actually Added To Pipeline
            |--------------------------------------------------------------------------
            */

            $approvedUserMappings = $activeBoardMappings
                ->filter(function ($mapping) use (
                    $approvedUserCvKeys,
                    $makeBoardApprovalKey
                ) {

                    return $approvedUserCvKeys->has(
                        $makeBoardApprovalKey($mapping)
                    );
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Own Jobs Having Pipeline Candidates
            |--------------------------------------------------------------------------
            */

            $candidateMappedJobIds = $activeBoardMappings
                ->pluck('job_id')
                ->unique()
                ->values()
                ->all();

            $selectedUserOwnJobIds = $allPipelineJobs
                ->where('recruiter_id', $selectedUserId)
                ->whereIn('id', $candidateMappedJobIds)
                ->pluck('id')
                ->values()
                ->all();

            /*
            |--------------------------------------------------------------------------
            | Other User Eligible Sourcing Jobs
            |--------------------------------------------------------------------------
            */

            $approvedSourcingMappings = $approvedUserMappings
                ->whereIn('job_id', $sourcingJobIds)
                ->whereNotIn('job_id', $selectedUserOwnJobIds)
                ->values();

            $approvedSourcingJobIds = $approvedSourcingMappings
                ->pluck('job_id')
                ->unique()
                ->values()
                ->all();

            /*
            |--------------------------------------------------------------------------
            | Final Eligible Jobs
            |--------------------------------------------------------------------------
            */

            $eligibleUserJobIds = collect($selectedUserOwnJobIds)
                ->merge($approvedSourcingJobIds)
                ->unique()
                ->values()
                ->all();

            $ownPipelineJobs = $allPipelineJobs
                ->whereIn(
                    'id',
                    $hasSelectedUser
                        ? $eligibleUserJobIds
                        : $candidateMappedJobIds
                )
                ->values();

            $localJobsById = $ownPipelineJobs->keyBy('id');
            /*
            |--------------------------------------------------------------------------
            | Job Options
            |--------------------------------------------------------------------------
            */

            $jobOptionsAll = $ownPipelineJobs
                ->map(function ($job) use (
                    $pipelineMappings,
                    $wayToGoPipelineId
                ) {

                    $mapping = $pipelineMappings->get($job->id);

                    $mappedPipelineId = (int) $mapping->pipeline_id;

                    $effectivePipelineId = $mappedPipelineId === 0
                        ? $wayToGoPipelineId
                        : $mappedPipelineId;

                    $companyId = (int) (
                        $job->companyDetail?->company_id ?? 0
                    );

                    $companyName = $companyId === 0
                        ? 'Way to go'
                        : $job->companyDetail?->company?->company_name;

                    $locations = $job->jobLocation
                        ->pluck('city_name')
                        ->map(fn ($name) => trim((string) $name))
                        ->filter()
                        ->unique(fn ($name) => mb_strtolower($name))
                        ->values()
                        ->all();

                    return [
                        'id' => (int) $job->id,
                        'job_id' => (int) $job->id,
                        'job_title' => $job->job_title,

                        'job_source' => $mapping->job_source,
                        'external_job_id' => $mapping->external_job_id,

                        'pipeline_id' => $mappedPipelineId,
                        'effective_pipeline_id' => $effectivePipelineId,

                        'company_id' => $companyId,
                        'company_name' => $companyName,

                        'locations' => $locations,
                    ];
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Pipeline And Job Source Scope
            |--------------------------------------------------------------------------
            */

            $scopedJobOptions = $jobOptionsAll
                ->whereIn('effective_pipeline_id', $pipelineIdsForBoard)
                ->when(
                    $request->filled('job_source')
                    && $request->job_source !== 'all',
                    fn ($jobs) => $jobs->where(
                        'job_source',
                        $request->job_source
                    )
                )
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Eligible Jobs For Masters
            |--------------------------------------------------------------------------
            */

            // START: Permission-wise Eligible Board Master Jobs

            $masterVisibleMappings = $activeBoardMappings
                ->whereIn('pipeline_id', $pipelineIdsForBoard)
                ->values();

            if ($hasSelectedUser) {

                $approvedSourcingMappingIdsForMaster =
                    $approvedSourcingMappings
                        ->pluck('id')
                        ->all();

                $masterVisibleMappings = $masterVisibleMappings
                    ->filter(function ($mapping) use (
                        $selectedUserOwnJobIds,
                        $approvedSourcingMappingIdsForMaster
                    ) {

                        return in_array(
                            (int) $mapping->job_id,
                            $selectedUserOwnJobIds
                        )
                        || in_array(
                            (int) $mapping->id,
                            $approvedSourcingMappingIdsForMaster
                        );
                    })
                    ->values();
            }

            $masterMappingQuery = CandidatePipelineMapping::query()
                ->whereIn(
                    'id',
                    $masterVisibleMappings->pluck('id')->all()
                )
                ->where('status', 'active');

            if ($request->filled('pipeline_stage_id')) {

                $masterMappingQuery->where(
                    'pipeline_stage_id',
                    $request->pipeline_stage_id
                );
            }

            if (
                $request->filled('candidate_source')
                && $request->candidate_source !== 'all'
            ) {

                $masterMappingQuery->where(
                    'candidate_source',
                    $request->candidate_source
                );
            }

            $masterMappingQuery->where(function ($query) use (
                $organizationId,
                $request
            ) {

                $query->where(function ($ats) use (
                    $organizationId,
                    $request
                ) {

                    $ats->where(
                        'candidate_source',
                        'ats_candidate'
                    )->whereHas(
                        'candidate',
                        function ($candidate) use (
                            $organizationId,
                            $request
                        ) {

                            $candidate->where(
                                'organization_id',
                                $organizationId
                            );

                            if ($request->filled('status')) {

                                $candidate->where(
                                    'status',
                                    $request->status
                                );
                            }
                        }
                    );

                })->orWhere(
                    'candidate_source',
                    'workassist_candidate'
                );
            });

            if ($request->filled('from_date')) {

                $masterMappingQuery->whereDate(
                    'created_at',
                    '>=',
                    $request->from_date
                );
            }

            if ($request->filled('to_date')) {

                $masterMappingQuery->whereDate(
                    'created_at',
                    '<=',
                    $request->to_date
                );
            }

            $masterEligibleJobIds = $masterMappingQuery
                ->distinct()
                ->pluck('job_id')
                ->all();

            $eligibleJobOptions = $scopedJobOptions
                ->whereIn('id', $masterEligibleJobIds)
                ->filter(fn ($job) => ! empty($job['locations'])
                    && trim((string) $job['job_title']) !== ''
                )
                ->values();

            // END: Permission-wise Eligible Board Master Jobs
            /*
            |--------------------------------------------------------------------------
            | Company Master
            |--------------------------------------------------------------------------
            */

            $masterCompanies = $eligibleJobOptions
                ->map(fn ($job) => [
                    'id' => (int) $job['company_id'],
                    'name' => $job['company_name'],
                ])
                ->whereNotIn(
                    'id',
                    DB::table('ats_companies')
                        ->where('company_code', 'WTG-DEFAULT')
                        ->pluck('id')
                        ->all()
                )
                ->unique('id')
                ->sort(fn ($a, $b) => strnatcasecmp(
                    (string) $a['name'],
                    (string) $b['name']
                )
                )
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Company Wise Jobs
            |--------------------------------------------------------------------------
            */

            $companyJobs = $request->filled('company_id')
                ? $eligibleJobOptions
                    ->where('company_id', (int) $request->company_id)
                    ->values()
                : ($mastersOnly ? collect() : $eligibleJobOptions->values());

            /*
            |--------------------------------------------------------------------------
            | Location Master
            |--------------------------------------------------------------------------
            */

            $masterLocations = $companyJobs
                ->flatMap(fn ($job) => $job['locations'])
                ->unique(fn ($name) => mb_strtolower($name))
                ->sort(fn ($a, $b) => strnatcasecmp($a, $b))
                ->values()
                ->map(fn ($name) => [
                    'name' => $name,
                    'value' => $name,
                ]);

            /*
            |--------------------------------------------------------------------------
            | Location Wise Job Master
            |--------------------------------------------------------------------------
            */

            $locationJobs = $companyJobs
                ->when(
                    $request->filled('location'),
                    function ($jobs) use ($request) {

                        return $jobs->filter(
                            function ($job) use ($request) {

                                return collect($job['locations'])->contains(
                                    fn ($name) => mb_strtolower(trim($name))
                                        === mb_strtolower(
                                            trim($request->location)
                                        )
                                );
                            }
                        );
                    }
                )
                ->values();

            $masterJobs = ($mastersOnly && ! $request->filled('location')
                ? collect()
                : $locationJobs)
                ->map(fn ($job) => [
                    'id' => (int) $job['id'],
                    'job_title' => $job['job_title'],
                    'job_source' => $job['job_source'],
                    'external_job_id' => $job['external_job_id'],
                    'pipeline_id' => $job['pipeline_id'],
                ])
                ->sort(fn ($a, $b) => strnatcasecmp(
                    (string) $a['job_title'],
                    (string) $b['job_title']
                )
                )
                ->values();

            // END: PIPELINE DEPENDENT MASTERS

            // START: WORKED JOB MASTERS
            // START: WORKED JOB MASTERS

            $workedOwnMappings = $activeBoardMappings
                ->whereIn('job_id', $selectedUserOwnJobIds)
                ->filter(function ($mapping) use (
                    $selectedUserId,
                    $approvedUserCvKeys,
                    $makeBoardApprovalKey
                ) {

                    return (int) $mapping->created_by === $selectedUserId
                        || $approvedUserCvKeys->has(
                            $makeBoardApprovalKey($mapping)
                        );
                })
                ->values();

            $workedMappings = $workedOwnMappings
                ->merge($approvedSourcingMappings)
                ->unique('id')
                ->values();

            $workedJobIds = $workedMappings
                ->pluck('job_id')
                ->unique()
                ->values()
                ->all();

            $workedJobOptions = $scopedJobOptions
                ->whereIn('id', $workedJobIds)
                ->values();

            $masterWorkedJobs = $workedJobOptions
                ->when(
                    $request->filled('worked_location'),
                    function ($jobs) use ($request) {

                        return $jobs->filter(function ($job) use ($request) {

                            return collect($job['locations'])->contains(
                                fn ($name) => mb_strtolower(trim($name))
                                    === mb_strtolower(
                                        trim($request->worked_location)
                                    )
                            );
                        });
                    }
                )->map(fn ($job) => [
                    'id' => (int) $job['id'],
                    'job_title' => $job['job_title'],
                    'job_source' => $job['job_source'],
                    'external_job_id' => $job['external_job_id'],
                ])
                ->unique('id')
                ->sort(fn ($a, $b) => strnatcasecmp(
                    (string) $a['job_title'],
                    (string) $b['job_title']
                )
                )
                ->values();

            $masterWorkedLocations = $workedJobOptions
                ->flatMap(fn ($job) => $job['locations'])
                ->unique(fn ($name) => mb_strtolower($name))
                ->sort(fn ($a, $b) => strnatcasecmp($a, $b))
                ->values()
                ->map(fn ($name) => [
                    'name' => $name,
                    'value' => $name,
                ]);

            // END: WORKED JOB MASTERS
            // START: BOARD JOB FILTERS

            $boardJobOptions = $scopedJobOptions;

            if ($request->filled('company_id')) {
                $boardJobOptions = $boardJobOptions->where(
                    'company_id',
                    (int) $request->company_id
                );
            }

            if ($request->filled('location')) {
                $boardJobOptions = $boardJobOptions->filter(
                    fn ($job) => collect($job['locations'])->contains(
                        fn ($name) => mb_strtolower(trim($name))
                            === mb_strtolower(trim($request->location))
                    )
                );
            }

            if ($request->filled('job_id')) {
                $boardJobOptions = $boardJobOptions->filter(
                    fn ($job) => (int) $job['id'] === (int) $request->job_id
                        ||
                        (
                            ! empty($job['external_job_id'])
                            && (int) $job['external_job_id']
                                === (int) $request->job_id
                        )
                );
            }

            if ($request->filled('worked_job_id')) {
                $boardJobOptions = $boardJobOptions
                    ->whereIn('id', $workedJobIds)
                    ->where('id', (int) $request->worked_job_id);
            }

            if ($request->filled('worked_location')) {
                $boardJobOptions = $boardJobOptions
                    ->whereIn('id', $workedJobIds)
                    ->filter(
                        fn ($job) => collect($job['locations'])->contains(
                            fn ($name) => mb_strtolower(trim($name))
                                === mb_strtolower(trim($request->worked_location))
                        )
                    );
            }

            $boardJobOptions = $boardJobOptions->values();

            if ($request->filled('company_id')) {

                $companyId = (int) $request->company_id;

                $companyMappedPipelineIds = $scopedJobOptions
                    ->where('company_id', $companyId)
                    ->pluck('effective_pipeline_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

                $companyPipelines = $pipelinesForBoard
                    ->filter(function ($pipeline) use (
                        $companyId,
                        $companyMappedPipelineIds
                    ) {

                        return (int) $pipeline->company_id === $companyId

                            || in_array(
                                (int) $pipeline->id,
                                $companyMappedPipelineIds,
                                true
                            );
                    })
                    ->values();

                if ($companyPipelines->isNotEmpty()) {

                    $pipelinesForBoard = $companyPipelines;

                    $pipelineIdsForBoard = $pipelinesForBoard
                        ->pluck('id')
                        ->map(fn ($id) => (int) $id)
                        ->values()
                        ->all();

                    $selectedPipeline = $pipelinesForBoard->firstWhere('id', (int) $selectedPipelineId)
                        ?? $pipelinesForBoard->first(fn ($pipeline) => $pipeline->status === 'active' && (bool) $pipeline->is_default)
                        ?? $pipelinesForBoard->first();

                    $selectedPipelineId = $selectedPipeline->id;
                }
            }

            // END: BOARD JOB FILTERS

            // START: SELECTED JOB DETAILS

            $selectedJob = null;

            $selectedJobId = $request->filled('job_id')
                ? (int) $request->job_id
                : (int) $request->input('worked_job_id', 0);

            if ($selectedJobId > 0) {

                $match = $boardJobOptions->firstWhere(
                    'id',
                    $selectedJobId
                );

                if (! $match) {
                    $match = $boardJobOptions->firstWhere(
                        'external_job_id',
                        $selectedJobId
                    );
                }

                if ($match) {

                    $local = $localJobsById->get((int) $match['id']);

                    if ($local) {

                        $local->loadMissing([
                            'companyDetail.company',
                            'companyDetail.primaryHr.mobiles',
                            'companyDetail.primaryHr.locations',
                            'jobLocation',
                        ]);

                        $company = $local->companyDetail?->company;

                        $hr = $local->companyDetail?->primaryHr;

                        $recruiter = User::query()
                            ->find((int) $local->recruiter_id);

                        $selectedJob = [

                            'id' => (int) $local->id,

                            'job_id' => (int) $local->id,

                            'external_job_id' => $match['external_job_id'],

                            'job_source' => $match['job_source'],

                            'job_title' => $local->job_title,

                            'pipeline_id' => $match['pipeline_id'],

                            'effective_pipeline_id' => $match['effective_pipeline_id'],

                            'company_details' => [

                                'id' => (int) ($company?->id ?? 0),

                                'name' => $company?->company_name
                                    ?: 'Way to go',

                                'industry' => $company?->industry,

                                'website' => $company?->website,

                                'address' => $company?->address,

                                'logo' => $company?->company_logo_path
                                    ? asset(
                                        'storage/'.
                                        ltrim(
                                            $company->company_logo_path,
                                            '/'
                                        )
                                    )
                                    : null,
                            ],

                            'hr_details' => [

                                'name' => $hr?->full_name,

                                'designation' => $hr?->designation,

                                'email' => $hr?->work_email,

                                'mobile_number' => $hr?->mobiles
                                    ?->firstWhere('is_primary', true)
                                    ?->mobile_number
                                    ?? $hr?->mobiles
                                        ?->first()
                                        ?->mobile_number,

                                'location' => (
                                    $hr?->locations?->map(function ($location) {

                                        return collect([
                                            $location->area,
                                            $location->city,
                                            $location->state,
                                        ])
                                            ->filter(fn ($part) => filled($part))
                                            ->implode(', ');

                                    })
                                        ->filter()
                                        ->unique()
                                        ->implode('; ')
                                ) ?: $company?->address,
                            ],

                            'selected_job_details' => [

                                'role' => $local->job_title,

                                'location' => $local->jobLocation
                                    ->pluck('city_name')
                                    ->filter()
                                    ->implode(', '),

                                'positions' => $local->num_open_position,

                                'work_mode' => null,

                                'department' => null,
                            ],

                            'recruiter' => $recruiter ? [

                                'id' => (int) $recruiter->id,

                                'name' => trim(
                                    ($recruiter->first_name ?? '').' '.
                                    ($recruiter->last_name ?? '')
                                ),

                                'email' => $recruiter->email,

                                'country_code' => $recruiter->mobile_country_code,

                                'mobile_number' => $recruiter->mobile_number,

                                'profile_image' => app(UserAvatarService::class)
                                    ->cachedAvatarUrl($recruiter),

                                'company_name' => null,

                            ] : null,
                        ];
                    }
                }
            }

            // END: SELECTED JOB DETAILS

            $stagePool = collect();

            foreach ($pipelinesForBoard as $pipe) {
                foreach ($pipe->stages as $stage) {
                    /*
                    |------------------------------------------------------------------
                    | Stage visibility
                    |------------------------------------------------------------------
                    | Active pipeline: preserve existing behaviour and show active stages.
                    | Inactive pipeline: show its inactive stages as well, otherwise an
                    | inactive pipeline board would appear empty.
                    */
                    if ($pipe->status === 'active' && $stage->status !== 'active') {
                        continue;
                    }

                    if ($request->filled('pipeline_stage_id') && (int) $stage->id !== (int) $request->pipeline_stage_id) {
                        continue;
                    }
                    $stagePool->push([
                        'stage_key' => $stage->slug,
                        'stage_id' => $stage->id,
                        'stage_name' => $stage->name,
                        'stage_slug' => $stage->slug,
                        'sort_order' => $stage->sort_order,
                        'is_required' => $stage->is_required,
                        'status' => $stage->status,
                        'pipeline_id' => $pipe->id,
                        'pipeline_name' => $pipe->name,
                    ]);
                }
            }

            $uniqueStages = $stagePool
                ->groupBy('stage_key')
                ->map(function ($items, $stageKey) {
                    $first = $items->sortBy('sort_order')->first();

                    return [
                        'stage_key' => $stageKey,
                        'stage_name' => $first['stage_name'],
                        'stage_slug' => $first['stage_slug'],
                        'sort_order' => $first['sort_order'],
                        'is_required' => (bool) $items->contains('is_required', true),
                        'status' => 'active',
                        'pipeline_stages' => $items->map(function ($item) {
                            return [
                                'pipeline_id' => $item['pipeline_id'],
                                'pipeline_name' => $item['pipeline_name'],
                                'stage_id' => $item['stage_id'],
                                'stage_name' => $item['stage_name'],
                                'stage_slug' => $item['stage_slug'],
                                'sort_order' => $item['sort_order'],
                                'is_required' => $item['is_required'],
                                'status' => $item['status'],
                            ];
                        })->values(),
                    ];
                })
                ->sortBy('sort_order')
                ->values();
            // The default board pages each displayed (combined) stage independently.
            $boardCandidateRelations = [
                'candidate:id,organization_id,created_by,full_name,email,mobile_country_code,mobile_number,current_location,status,created_at',
                'candidate.professionalDetail:candidate_id,current_job_title,current_company,total_experience',
                'job:id,job_title,slug,recruiter_id',
            ];
            $mappingQuery = CandidatePipelineMapping::query()
                ->whereIn('pipeline_id', $pipelineIdsForBoard)
                ->where('status', 'active');
            // START: CANDIDATE BOARD JOB SCOPE

            $mappingQuery->where(function ($query) use ($boardJobOptions) {

                $query->where(function ($atsQuery) use ($boardJobOptions) {

                    $atsQuery
                        ->where('job_source', 'ats_jobs_only')
                        ->whereIn(
                            'job_id',
                            $boardJobOptions
                                ->where('job_source', 'ats_jobs_only')
                                ->pluck('id')
                                ->all()
                        );

                })->orWhere(function ($waQuery) use ($boardJobOptions) {

                    $waQuery
                        ->where('job_source', 'ats_posted_workassist_job')
                        ->whereIn(
                            'job_id',
                            $boardJobOptions
                                ->where('job_source', 'ats_posted_workassist_job')
                                ->pluck('id')
                                ->all()
                        );
                });
            });

            // END: CANDIDATE BOARD JOB SCOPE
            // START: OWN AND APPROVED SOURCING CANDIDATE SCOPE

            if ($hasSelectedUser) {

                $approvedSourcingMappingIds = $approvedSourcingMappings
                    ->pluck('id')
                    ->unique()
                    ->values()
                    ->all();

                $mappingQuery->where(function ($query) use (
                    $selectedUserOwnJobIds,
                    $approvedSourcingMappingIds
                ) {

                    $query->whereIn(
                        'job_id',
                        $selectedUserOwnJobIds
                    )->orWhereIn(
                        'id',
                        $approvedSourcingMappingIds
                    );
                });
            }

            // END: OWN AND APPROVED SOURCING CANDIDATE SCOPE

            if ($request->filled('pipeline_stage_id')) {
                $mappingQuery->where('pipeline_stage_id', $request->pipeline_stage_id);
            }

            if ($request->filled('candidate_source') && $request->candidate_source !== 'all') {
                $mappingQuery->where('candidate_source', $request->candidate_source);
            }

            if ($request->filled('job_source') && $request->job_source !== 'all') {
                $mappingQuery->where('job_source', $request->job_source);
            }

            if ($request->filled('job_id')) {
                $mappingQuery->where(function ($q) use ($request) {
                    $q->where('job_id', $request->job_id)
                        ->orWhere('external_job_id', $request->job_id);
                });
            }

            $mappingQuery->where(function ($q) use (
                $organizationId,
                $request
            ) {

                $q->where(function ($ats) use (
                    $organizationId,
                    $request
                ) {

                    $ats->where('candidate_source', 'ats_candidate')
                        ->whereHas('candidate', function ($candidateQ) use (
                            $organizationId,
                            $request
                        ) {

                            $candidateQ->where(
                                'organization_id',
                                $organizationId
                            );

                            if ($request->filled('status')) {

                                $candidateQ->where(
                                    'status',
                                    $request->status
                                );
                            }
                        });

                })->orWhere(function ($wa) {

                    $wa->where(
                        'candidate_source',
                        'workassist_candidate'
                    );
                });
            });

            match ($request->sort_by ?? 'new_to_old') {
                'old_to_new' => $mappingQuery->oldest(),
                'a_to_z' => $mappingQuery->orderByRaw('COALESCE(candidate_id, external_candidate_id) ASC'),
                'z_to_a' => $mappingQuery->orderByRaw('COALESCE(candidate_id, external_candidate_id) DESC'),
                default => $mappingQuery->latest(),
            };
            $mappingQuery->orderByDesc('id');
            /*
|--------------------------------------------------------------------------
| Candidate Pipeline Date Filters
|--------------------------------------------------------------------------
*/

            if ($request->filled('from_date')) {
                $mappingQuery->whereDate(
                    'ats_candidate_pipeline_mappings.created_at',
                    '>=',
                    $request->from_date
                );
            }

            if ($request->filled('to_date')) {
                $mappingQuery->whereDate(
                    'ats_candidate_pipeline_mappings.created_at',
                    '<=',
                    $request->to_date
                );
            }

            $markBoardTime('masters_and_mapping_query');

            $fetchBoardExternalData = function ($mappings) {
                $externalJobIds = $mappings
                    ->where('job_source', 'workassist_job')
                    ->pluck('external_job_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray();

                $workassistJobsById = collect();

                if (! empty($externalJobIds)) {
                    $jobResponse = Http::withHeaders([
                        'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
                        'Accept' => 'application/json',
                    ])->post('https://dev-api.workassist.tech/api/v1/ats/job-status-details', [
                        'external_job_ids' => $externalJobIds,
                    ]);

                    if ($jobResponse->successful() && (($jobResponse->json()['status'] ?? null) == 200)) {
                        $workassistJobsById = collect(data_get($jobResponse->json(), 'data.jobs', []))
                            ->keyBy('external_job_id');
                    }
                }

                $externalCandidateIds = $mappings
                    ->where('candidate_source', 'workassist_candidate')
                    ->pluck('external_candidate_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray();

                $workassistCandidatesById = collect();

                if (! empty($externalCandidateIds)) {
                    $waResponse = Http::withHeaders([
                        'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
                        'Accept' => 'application/json',
                    ])->post('https://dev-api.workassist.tech/api/v1/ats/job-seekers-details', [
                        'job_seeker_ids' => $externalCandidateIds,
                    ]);

                    if ($waResponse->successful() && (($waResponse->json()['status'] ?? null) == 200)) {
                        $workassistCandidatesById = collect($waResponse->json()['data'] ?? [])
                            ->keyBy('id');
                    }
                }

                return [$workassistJobsById, $workassistCandidatesById];
            };

            $hasBoardSearch = $request->filled('search')
                && trim((string) $request->search) !== '';

            $mappings = (new CandidatePipelineMapping)->newCollection();
            $workassistJobsById = collect();
            $workassistCandidatesById = collect();

            // External candidate fields must still be searchable across ALL eligible rows.
            // For normal requests we never hydrate all candidate records.
            if ($hasBoardSearch) {
                $mappings = (clone $mappingQuery)->with($boardCandidateRelations)->get();
                [$workassistJobsById, $workassistCandidatesById] = $fetchBoardExternalData($mappings);
            }

            $markBoardTime('workassist_external_apis');

            // START: PIPELINE BOARD COMMON SEARCH

            if ($request->filled('search')) {

                $search = trim((string) $request->search);

                if ($search !== '') {

                    $isNumericSearch = ctype_digit($search);

                    $searchJobOptionsById = $boardJobOptions
                        ->keyBy('id');

                    $mappings = $mappings->filter(function ($mapping) use (
                        $search,
                        $isNumericSearch,
                        $searchJobOptionsById,
                        $workassistCandidatesById,
                        $workassistJobsById,
                        $localJobsById
                    ) {

                        $jobOption = $searchJobOptionsById->get(
                            (int) $mapping->job_id
                        );

                        $localJob = $localJobsById->get(
                            (int) $mapping->job_id
                        );

                        $actualCompany = $localJob?->companyDetail?->company;

                        /*
                        |--------------------------------------------------------------------------
                        | Exact ID Search
                        |--------------------------------------------------------------------------
                        */

                        if ($isNumericSearch) {

                            $searchId = (int) $search;

                            $candidateId =
                                $mapping->candidate_source === 'ats_candidate'
                                    ? $mapping->candidate_id
                                    : $mapping->external_candidate_id;

                            $searchableIds = [
                                $candidateId,
                                $mapping->job_id,
                                $mapping->external_job_id,
                                data_get($jobOption, 'company_id'),
                                $actualCompany?->id,
                            ];

                            foreach ($searchableIds as $id) {

                                if (
                                    $id !== null
                                    && (int) $id === $searchId
                                ) {
                                    return true;
                                }
                            }
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | Candidate Details
                        |--------------------------------------------------------------------------
                        */

                        $candidate = $mapping->candidate;

                        $waCandidate =
                            $mapping->candidate_source === 'workassist_candidate'
                                ? $workassistCandidatesById->get(
                                    $mapping->external_candidate_id
                                )
                                : null;

                        $waJob = $mapping->external_job_id
                            ? $workassistJobsById->get(
                                $mapping->external_job_id
                            )
                            : null;

                        /*
                        |--------------------------------------------------------------------------
                        | Common Searchable Fields
                        |--------------------------------------------------------------------------
                        */
                        // Exact 10-digit candidate mobile search
                        if (preg_match('/^[0-9]{10}$/D', $search) === 1) {

                            $candidateMobile = $mapping->candidate_source === 'ats_candidate'
                                ? $candidate?->mobile_number
                                : data_get($waCandidate, 'mobile_number');

                            if (trim((string) $candidateMobile) === $search) {
                                return true;
                            }
                        }
                        $searchableFields = [

                            // ATS candidate
                            $candidate?->full_name,
                            $candidate?->email,

                            // ATS candidate professional details
                            $candidate?->professionalDetail?->current_job_title,
                            $candidate?->professionalDetail?->current_company,

                            // Workassist candidate
                            data_get($waCandidate, 'name'),
                            data_get($waCandidate, 'full_name'),
                            data_get($waCandidate, 'email'),
                            data_get($waCandidate, 'current_job_title'),
                            data_get($waCandidate, 'current_company'),

                            // Tagged job title
                            $mapping->job?->job_title,
                            data_get($jobOption, 'job_title'),
                            data_get($waJob, 'job_title'),

                            // Company name
                            data_get($jobOption, 'company_name'),
                            $actualCompany?->company_name,
                            data_get($waJob, 'company_name'),
                            // Job location
                            data_get($jobOption, 'job_location'),
                            data_get($jobOption, 'location'),
                            data_get($waJob, 'job_location'),
                            data_get($waJob, 'location'),

                            ...collect($localJob?->jobLocation ?? [])
                                ->pluck('city_name')
                                ->filter()
                                ->values()
                                ->all(),
                        ];

                        foreach ($searchableFields as $value) {

                            if (
                                is_scalar($value)
                                && mb_stripos(
                                    (string) $value,
                                    $search
                                ) !== false
                            ) {
                                return true;
                            }
                        }

                        return false;

                    })->values();
                }
            }

            // END: PIPELINE BOARD COMMON SEARCH
            $markBoardTime('candidate_search');

            // Keep totals independent from the loaded page. With no search, aggregate
            // the original permission-filtered query in SQL, rather than loading CVs.
            $weekStart = now()->startOfWeek();
            if ($hasBoardSearch) {
                $boardTotalRows = $mappings->map(fn ($mapping) => (object) [
                    'pipeline_stage_id' => $mapping->pipeline_stage_id,
                    'job_source' => $mapping->job_source,
                    'job_id' => $mapping->job_id,
                    'external_job_id' => $mapping->external_job_id,
                    'candidate_source' => $mapping->candidate_source,
                    'mapping_count' => 1,
                    'week_count' => $mapping->created_at
                        && Carbon::parse($mapping->created_at)->gte($weekStart) ? 1 : 0,
                ]);
            } else {
                $boardTotalRows = (clone $mappingQuery)
                    ->reorder()
                    ->toBase()
                    ->select([
                        'pipeline_stage_id',
                        'job_source',
                        'job_id',
                        'external_job_id',
                        'candidate_source',
                    ])
                    ->selectRaw('COUNT(*) AS mapping_count')
                    ->selectRaw(
                        'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS week_count',
                        [$weekStart->toDateTimeString()]
                    )
                    ->groupBy(
                        'pipeline_stage_id',
                        'job_source',
                        'job_id',
                        'external_job_id',
                        'candidate_source'
                    )
                    ->get();
            }

            // Preserve the previous grouping rule: stage ID first, stage slug fallback.
            $stageKeysById = [];
            foreach ($uniqueStages as $stageData) {
                foreach ($stageData['pipeline_stages'] as $stageItem) {
                    $stageKeysById[(int) $stageItem['stage_id']] = $stageData['stage_key'];
                }
            }

            $unresolvedStageIds = $boardTotalRows->pluck('pipeline_stage_id')
                ->filter()
                ->unique()
                ->reject(fn ($id) => array_key_exists((int) $id, $stageKeysById))
                ->values();

            if ($unresolvedStageIds->isNotEmpty()) {
                foreach (PipelineStage::query()
                    ->whereIn('id', $unresolvedStageIds)
                    ->pluck('slug', 'id') as $stageId => $slug) {
                    $stageKeysById[(int) $stageId] = $slug ?? '';
                }
            }

            $resolveBoardStageKey = static fn ($mapping) => $stageKeysById[(int) $mapping->pipeline_stage_id] ?? '';

            $boardSummary = [
                'total_candidates' => (int) $boardTotalRows->sum('mapping_count'),
                'ats_candidates' => (int) $boardTotalRows->where('candidate_source', 'ats_candidate')->sum('mapping_count'),
                'workassist_candidates' => (int) $boardTotalRows->where('candidate_source', 'workassist_candidate')->sum('mapping_count'),
                'ats_jobs_only' => $boardTotalRows->where('job_source', 'ats_jobs_only')->pluck('job_id')->filter()->unique()->count(),
                'ats_posted_workassist_jobs' => $boardTotalRows->where('job_source', 'ats_posted_workassist_job')->pluck('job_id')->filter()->unique()->count(),
                'workassist_jobs' => $boardTotalRows->where('job_source', 'workassist_job')->pluck('external_job_id')->filter()->unique()->count(),
                'active_jobs' => $boardTotalRows->map(function ($mapping) {
                    return $mapping->job_source.'-'.($mapping->job_id ?? $mapping->external_job_id);
                })->unique()->count(),
            ];

            $totalsByStage = $boardTotalRows->groupBy($resolveBoardStageKey);
            $searchMappingsByStage = $hasBoardSearch
                ? $mappings->unique('id')->groupBy($resolveBoardStageKey)
                : collect();

            $boardStagePages = [];
            $boardPageMappingIds = [];

            foreach ($uniqueStages as $stageData) {
                $stageKey = $stageData['stage_key'];
                $stageTotalRows = $totalsByStage->get($stageKey, collect());
                $total = (int) $stageTotalRows->sum('mapping_count');
                $thisWeek = (int) $stageTotalRows->sum('week_count');

                $requested = ! $mastersOnly
                    && ($requestedStageKey === null || $requestedStageKey === (string) $stageKey);
                $lastPage = max(1, (int) ceil($total / $boardPerPage));

                $pageIds = [];
                if ($requested && $total > 0 && $boardPage <= $lastPage) {
                    if ($hasBoardSearch) {
                        $pageIds = $searchMappingsByStage->get($stageKey, collect())
                            ->forPage($boardPage, $boardPerPage)
                            ->pluck('id')->values()->all();
                    } else {
                        $stageIds = $stageTotalRows->pluck('pipeline_stage_id')
                            ->unique()->values();
                        $nonNullStageIds = $stageIds->filter(fn ($id) => $id !== null)->all();

                        $pageIds = (clone $mappingQuery)
                            ->where(function ($stageQuery) use ($stageIds, $nonNullStageIds) {
                                $stageQuery->whereIn('pipeline_stage_id', $nonNullStageIds);

                                if ($stageIds->containsStrict(null)) {
                                    $stageQuery->orWhereNull('pipeline_stage_id');
                                }
                            })
                            ->forPage($boardPage, $boardPerPage)
                            ->pluck('id')->all();
                    }
                }

                $boardPageMappingIds = array_merge($boardPageMappingIds, $pageIds);

                $boardStagePages[$stageKey] = [
                    'total' => $total,
                    'this_week_count' => $thisWeek,
                    'mapping_ids' => $pageIds,
                    'pagination' => [
                        'current_page' => $requested ? $boardPage : null,
                        'per_page' => $boardPerPage,
                        'total' => $total,
                        'last_page' => $lastPage,
                        'loaded_count' => count($pageIds),
                        'has_more' => $requested ? $boardPage < $lastPage : $total > 0,
                        'next_page' => $requested
                            ? ($boardPage < $lastPage ? $boardPage + 1 : null)
                            : ($total > 0 ? 1 : null),
                        'prev_page' => $requested && $boardPage > 1 ? $boardPage - 1 : null,
                        'loaded' => $requested,
                    ],
                ];
            }

            $boardPageMappingIds = array_values(array_unique($boardPageMappingIds));

            if ($hasBoardSearch) {
                $mappings = $mappings->whereIn('id', $boardPageMappingIds)->values();
            } else {
                $mappings = empty($boardPageMappingIds)
                    ? (new CandidatePipelineMapping)->newCollection()
                    : (clone $mappingQuery)
                        ->whereIn('id', $boardPageMappingIds)
                        ->with($boardCandidateRelations)
                        ->get();
            }

            $markBoardTime('stage_candidate_pagination');

            if (! $hasBoardSearch) {
                [$workassistJobsById, $workassistCandidatesById] = $fetchBoardExternalData($mappings);
                $markBoardTime('page_workassist_external_apis');
            }

            $mappings->loadMissing([
                'candidate.resumes:id,candidate_id,file_name,file_path',
                'pipeline:id,organization_id,name,description,is_default,status',
                'pipelineStage:id,pipeline_id,name,slug,sort_order,is_required,is_email_approval_stage,requires_email_approval,requires_email_approval_completion,requires_interview_schedule,requires_interview_completion,is_rejection_stage,is_hired_stage,is_offer_stage,requires_offer_completion,status',
                'creator:id,first_name,last_name,email,mobile_number',
                'interviews:id,candidate_pipeline_mapping_id,pipeline_stage_id,status,result',
                'offers:id,candidate_pipeline_mapping_id,pipeline_stage_id,status,result',
                'recruitmentStatusUpdatedBy:id,first_name,last_name',
                'latestActivity.actor:id,first_name,last_name,email',
                'latestActivity.fromStage:id,name,slug',
                'latestActivity.toStage:id,name,slug',
                'activities.actor:id,first_name,last_name,email',
                'activities.fromStage:id,name,slug',
                'activities.toStage:id,name,slug',
            ]);
            $markBoardTime('candidate_relations');
            /*
                       |--------------------------------------------------------------------------
                       | Candidate CV Approvals For Board Candidates
                       |--------------------------------------------------------------------------
                       */

            $atsCandidateIdsForCvApproval = $mappings
                ->where('candidate_source', 'ats_candidate')
                ->pluck('candidate_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();

            $workassistCandidateIdsForCvApproval = $mappings
                ->where('candidate_source', 'workassist_candidate')
                ->pluck('external_candidate_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();

            $cvApprovalsByKey = collect();

            if (
                ! empty($atsCandidateIdsForCvApproval)
                ||
                ! empty($workassistCandidateIdsForCvApproval)
            ) {
                $cvApprovalsByKey = AtsCandidateCvApproval::query()
                    ->with([
                        'requester:id,first_name,last_name,email',
                        'reviewer:id,first_name,last_name,email',
                    ])
                    ->where('organization_id', $organizationId)
                    ->whereIn('job_source', [
                        'ats_jobs_only',
                        'ats_posted_workassist_job',
                    ])
                    ->whereIn(
                        'job_id',
                        $mappings->pluck('job_id')
                            ->filter()
                            ->unique()
                            ->values()
                            ->all()
                    )
                    ->where(function ($q) use (
                        $atsCandidateIdsForCvApproval,
                        $workassistCandidateIdsForCvApproval
                    ) {
                        if (! empty($atsCandidateIdsForCvApproval)) {
                            $q->where(function ($atsQ) use ($atsCandidateIdsForCvApproval) {
                                $atsQ->where('candidate_source', 'ats_candidate')
                                    ->whereIn('candidate_id', $atsCandidateIdsForCvApproval);
                            });
                        }

                        if (! empty($workassistCandidateIdsForCvApproval)) {
                            $method = ! empty($atsCandidateIdsForCvApproval)
                                ? 'orWhere'
                                : 'where';

                            $q->{$method}(function ($waQ) use ($workassistCandidateIdsForCvApproval) {
                                $waQ->where('candidate_source', 'workassist_candidate')
                                    ->whereIn('external_candidate_id', $workassistCandidateIdsForCvApproval);
                            });
                        }
                    })
                    ->orderBy('id')
                    ->get()
                    ->keyBy(function ($approval) {
                        $candidateKey = $approval->candidate_source === 'ats_candidate'
                            ? (int) $approval->candidate_id
                            : (int) $approval->external_candidate_id;

                        $jobKey = $approval->job_source === 'workassist_job'
                            ? (int) $approval->external_job_id
                            : (int) $approval->job_id;

                        return $approval->candidate_source
                            .'|'
                            .$candidateKey
                            .'|'
                            .$approval->job_source
                            .'|'
                            .$jobKey;
                    });
            }
            $pipelineCandidatesCount = CandidatePipelineMapping::select(
                'pipeline_id',
                DB::raw('COUNT(*) as total_candidates')
            )
                ->where('status', 'active')
                ->whereIn('pipeline_id', $pipelineRecords->pluck('id'))
                ->groupBy('pipeline_id')
                ->pluck('total_candidates', 'pipeline_id');

            /*
            |--------------------------------------------------------------------------
            | Pipeline Master Data
            |--------------------------------------------------------------------------
            | Both active and inactive pipelines are returned. Existing fields are kept
            | and status is added so frontend can show/filter them correctly.
            */
            $allPipelines = $pipelineRecords
                ->when(
                    $request->filled('pipeline_status') && $request->pipeline_status !== 'all',
                    function ($collection) use ($request) {
                        return $collection->where('status', $request->pipeline_status);
                    }
                )
                ->sortBy('name')
                ->values()
                ->map(function ($p) use ($pipelineCandidatesCount) {
                    return [
                        'id' => $p->id,
                        'name' => $p->name,
                        'is_default' => $p->is_default,
                        'status' => $p->status,
                        'candidates_count' => (int) ($pipelineCandidatesCount[$p->id] ?? 0),
                    ];
                });

            // START: EMAIL APPROVAL BOARD DATA
            $emailApprovalsByMapping = AtsEmailApproval::with('recipients')
                ->where('organization_id', $organizationId)
                ->whereIn(
                    'candidate_pipeline_mapping_id',
                    $mappings->pluck('id')->unique()->values()
                )
                ->orderByDesc('id')
                ->get()
                ->groupBy('candidate_pipeline_mapping_id');
            // Bulk records are loaded once for the board, not once per card.
            $bulkEmailApprovalsByMapping = AtsEmailApprovalBatchItem::query()
                ->whereIn('candidate_pipeline_mapping_id', $mappings->pluck('id')->unique()->values())
                ->whereHas('batch', function ($query) use ($organizationId) {
                    $query->where('organization_id', $organizationId);
                })
                ->with(['batch' => function ($query) {
                    $query->withCount('recipients');
                }])
                ->orderByDesc('id')
                ->get()
                ->groupBy('candidate_pipeline_mapping_id');

            $findBoardBulkApproval = function ($mapping, $stage) use ($bulkEmailApprovalsByMapping) {
                return $bulkEmailApprovalsByMapping->get($mapping->id, collect())->first(
                    fn ($item) => $item->batch
                        && (int) $item->batch->pipeline_id === (int) $mapping->pipeline_id
                        && (int) $item->batch->pipeline_stage_id === (int) $stage->id
                );
            };
            $markBoardTime('approvals_and_pipeline_master');

            $boardEmailFlags = function ($mapping, $stage) use (
                $emailApprovalsByMapping,
                $findBoardBulkApproval,
                $user,
                $isSuperAdmin
            ) {

                $canManageEmailApproval =
                    $isSuperAdmin
                    || (
                        $mapping->job !== null
                        && (int) $mapping->job->recruiter_id
                            === (int) $user->id
                    );
                $isEmailApprovalStage =
                    $this->isEmailApprovalStage($stage)
                    && in_array(
                        $mapping->job_source,
                        ['ats_jobs_only', 'ats_posted_workassist_job'],
                        true
                    );

                if (! $isEmailApprovalStage) {
                    return [
                        'is_email_approval_stage' => false,
                        'requires_email_approval' => false,
                        'requires_email_approval_completion' => false,
                        'email_approval_status' => null,
                        'is_email_approval_completed' => false,
                        'is_email_approval_rejected' => false,
                        'is_email_approval_skipped' => false,
                        'is_approval_condition_met' => false,
                    ];
                }

                $approval = null;
                $isFinalized = false;

                if ($isEmailApprovalStage) {
                    $approval = $emailApprovalsByMapping->get($mapping->id, collect())->first(
                        fn ($item) => (int) $item->pipeline_stage_id === (int) $stage->id
                            && (int) $item->pipeline_id === (int) $mapping->pipeline_id
                    );

                    if (! $approval && ($bulkApproval = $findBoardBulkApproval($mapping, $stage))) {
                        return $this->bulkEmailApprovalFlags($bulkApproval, $canManageEmailApproval);
                    }

                    $isFinalized = $approval && in_array(
                        $approval->status,
                        ['completed', 'skipped', 'rejected'],
                        true
                    );
                }

                $status = $approval?->status ?? ($isEmailApprovalStage ? 'not_started' : null);
                $recipients = $approval?->recipients ?? collect();
                $mandatoryRecipients = $recipients->where('mandatory_approval', 1);
                $mandatoryCount = $mandatoryRecipients->count();
                $allEmailsSent = $recipients->isNotEmpty()
                    && $recipients->every(fn ($recipient) => (int) $recipient->send_count > 0);

                $conditionMet = $approval !== null && ! in_array($status, ['skipped', 'rejected'], true)
                    && $recipients->isNotEmpty()
                    && ($mandatoryCount > 0
                        ? $mandatoryRecipients->where('status', 'approved')->count() === $mandatoryCount
                        : $allEmailsSent);

                return [
                    'is_email_approval_stage' => $isEmailApprovalStage,

                    'requires_email_approval' => $isEmailApprovalStage
    && ! $isFinalized
    && $canManageEmailApproval,

                    'requires_email_approval_completion' => $isEmailApprovalStage && ! $isFinalized,

                    'email_approval_status' => $status,
                    'is_email_approval_completed' => $status === 'completed',
                    'is_email_approval_rejected' => $status === 'rejected'
                        || (! $isFinalized && $mandatoryRecipients->where('status', 'rejected')->isNotEmpty()),
                    'is_email_approval_skipped' => $status === 'skipped',
                    'is_approval_condition_met' => $conditionMet,
                ];
            };

            $emailDetailsCache = [];
            $formatEmailApproval = function ($mapping, $stage) use (
                $emailApprovalsByMapping,
                $findBoardBulkApproval,
                $pipelineRecordsById,
                &$emailDetailsCache,
                $user,
                $isSuperAdmin
            ) {

                $canManageEmailApproval =
                    $isSuperAdmin
                    || (
                        $mapping->job !== null
                        && (int) $mapping->job->recruiter_id
                            === (int) $user->id
                    );

                if (
                    ! $stage ||
                    ! in_array(
                        $mapping->job_source,
                        ['ats_jobs_only', 'ats_posted_workassist_job'],
                        true
                    )
                ) {
                    return null;
                }

                $cacheKey = $mapping->id.'|'.$stage->id;
                if (array_key_exists($cacheKey, $emailDetailsCache)) {
                    return $emailDetailsCache[$cacheKey];
                }

                $approval = $emailApprovalsByMapping
                    ->get($mapping->id, collect())
                    ->first(
                        fn ($item) => (int) $item->pipeline_stage_id === (int) $stage->id
                            && (int) $item->pipeline_id === (int) $mapping->pipeline_id
                    );

                if (! $approval && $this->isEmailApprovalStage($stage)
                    && ($bulkApproval = $findBoardBulkApproval($mapping, $stage))) {
                    return $emailDetailsCache[$cacheKey] = $this->formatBulkBoardEmailApproval(
                        $mapping,
                        $stage,
                        $bulkApproval,
                        $canManageEmailApproval,
                        $pipelineRecordsById
                    );
                }

                if (! $this->isEmailApprovalStage($stage) && ! $approval) {
                    return null;
                }

                $status = $approval?->status ?? 'not_started';

                $started = $approval !== null;
                $completed = $status === 'completed';
                $skipped = $status === 'skipped';
                $isRejected = $status === 'rejected';
                $finalized = $completed || $skipped || $isRejected;

                $current = (int) $mapping->pipeline_stage_id === (int) $stage->id;

                $editable = $canManageEmailApproval
    && $current
                      && ! $mapping->is_process_completed
                      && ! $finalized
                      && $mapping->status === 'active'
                      && $stage->status === 'active';

                $recipients = $approval?->recipients ?? collect();

                $mandatoryRecipients = $recipients->where('mandatory_approval', 1);
                $required = $mandatoryRecipients->count();
                $mandatoryApproved = $mandatoryRecipients->where('status', 'approved')->count();
                $approved = $recipients->where('status', 'approved')->count();
                $allEmailsSent = $recipients->isNotEmpty()
                    && $recipients->every(fn ($recipient) => (int) $recipient->send_count > 0);

                $conditionMet = $started && ! $skipped && ! $isRejected && $recipients->isNotEmpty()
                    && ($required > 0 ? $mandatoryApproved === $required : $allEmailsSent);

                $nextStage = null;

                if (
                    ($completed || $skipped)
                    && $current
                    && $mapping->status === 'active'
                    && ! $mapping->is_process_completed
                ) {
                    $nextStage = $pipelineRecordsById
                        ->get((int) $mapping->pipeline_id)
                        ?->stages->where('status', 'active')
                        ->filter(
                            fn ($item) => $item->sort_order > $stage->sort_order
                        )
                        ->sortBy([
                            ['sort_order', 'asc'],
                            ['id', 'asc'],
                        ])
                        ->first();
                }
                // Match the same current/next stage requirements used by automatic movement.
                $canMoveNext = ($completed || $skipped)
                    && $current
                    && $mapping->status === 'active'
                    && ! $mapping->is_process_completed
                    && $nextStage
                    && ! $nextStage->is_hired_stage
                    && ! $nextStage->is_rejection_stage
                    && CandidateRecruitmentStatusService::getStageRequirements($mapping, $stage)['is_allowed']
                    && CandidateRecruitmentStatusService::getStageRequirements($mapping, $nextStage, false)['is_allowed'];

                return $emailDetailsCache[$cacheKey] = [
                    'email_approval_id' => $approval?->id,
                    'pipeline_stage_id' => $stage->id,
                    'status' => $status,

                    'is_required' => (bool) $stage->is_required,
                    'is_current_stage' => $current,
                    'is_email_approval_stage' => true,

                    'requires_email_approval' => ! $finalized
    && $canManageEmailApproval,

                    'requires_email_approval_completion' => ! $finalized,

                    'is_email_approval_started' => $started && ! $skipped,

                    'is_email_approval_completed' => $completed,
                    'is_email_approval_rejected' => $isRejected
                        || (! $finalized && $mandatoryRecipients->where('status', 'rejected')->isNotEmpty()),
                    'is_email_approval_skipped' => $skipped,

                    'show_popup' => $editable && ! $started,
                    'show_manage_popup' => $editable && $started,

                    'can_skip' => $editable && ! $started,

                    'can_continue' => $editable,

                    'can_mark_completed' => false,

                    'can_move_to_next_stage' => $canMoveNext,

                    'total_recipients' => $recipients->count(),
                    'required_approval_count' => $required,
                    'mandatory_approval_count' => $required,
                    'mandatory_approved_count' => $mandatoryApproved,
                    'mandatory_pending_count' => $mandatoryRecipients->where('status', 'pending')->count(),
                    'mandatory_rejected_count' => $mandatoryRecipients->where('status', 'rejected')->count(),
                    'approved_count' => $approved,

                    'rejected_count' => $recipients
                        ->where('status', 'rejected')
                        ->count(),

                    'pending_count' => $recipients
                        ->where('status', 'pending')
                        ->count(),

                    'validity_days' => (int) ($approval?->validity_days ?? 7),

                    'is_approval_condition_met' => $conditionMet,
                ];
            };
            // END: EMAIL APPROVAL BOARD DATA
            $boardProcessFlags = function ($mapping, $stage): array {
                $interview = $mapping->interviews
                    ->where('pipeline_stage_id', $stage->id)->sortByDesc('id')->first();
                $offer = $mapping->offers
                    ->where('pipeline_stage_id', $stage->id)->sortByDesc('id')->first();

                $isInterviewStage = (bool) ($stage->requires_interview_schedule
                    || $stage->requires_interview_completion || $interview);
                $isOfferStage = (bool) ($stage->is_offer_stage
                    || $stage->requires_offer_completion || $offer);
                $requiresSchedule = $isInterviewStage && (! $interview
                    || in_array($interview->status, ['cancelled', 'no_show'], true));
                $requiresInterviewCompletion = $isInterviewStage && $interview
                    && ! $requiresSchedule && $interview->status !== 'completed';
                $requiresOfferCreation = $isOfferStage && ! $offer;
                $requiresOfferCompletion = $isOfferStage && $offer
                    && $offer->status !== 'completed';

                return [
                    'is_interview_stage' => $isInterviewStage,
                    'requires_interview_schedule' => $requiresSchedule,
                    'requires_interview_completion' => (bool) $requiresInterviewCompletion,
                    'interview_status' => $interview?->status,
                    'interview_result' => $interview?->result,
                    'is_offer_stage' => $isOfferStage,
                    'requires_offer_creation' => $requiresOfferCreation,
                    'requires_offer_completion' => (bool) $requiresOfferCompletion,
                    'offer_status' => $offer?->status,
                    'offer_result' => $offer?->result,
                ];
            };

            $boardStagesByPipelineId = $pipelineRecords->mapWithKeys(
                function ($pipeline) {
                    return [
                        (int) $pipeline->id => $pipeline->stages
                            ->filter(function ($stage) use ($pipeline) {
                                return $pipeline->status === 'inactive'
                                    || $stage->status === 'active';
                            })
                            ->sortBy('sort_order')
                            ->values(),
                    ];
                }
            );
            $formatCandidate = function ($mapping) use (
                $workassistCandidatesById,
                $workassistJobsById,
                $pipelineRecordsById,
                $boardStagesByPipelineId,
                $cvApprovalsByKey,
                $formatEmailApproval,
                $boardEmailFlags,
                $boardProcessFlags,
                $user,
                $isSuperAdmin
            ) {
                $resume = $mapping->candidate?->resumes?->first();

                $waCandidate = $mapping->external_candidate_id
                    ? $workassistCandidatesById->get($mapping->external_candidate_id)
                    : null;

                $waJob = $mapping->external_job_id
                    ? $workassistJobsById->get($mapping->external_job_id)
                    : null;
                $candidatePipeline = $pipelineRecordsById->get(
                    (int) $mapping->pipeline_id
                );

                $cvApprovalCandidateKey = $mapping->candidate_source === 'ats_candidate'
                    ? (int) $mapping->candidate_id
                    : (int) $mapping->external_candidate_id;

                $cvApprovalJobKey = $mapping->job_source === 'workassist_job'
                    ? (int) $mapping->external_job_id
                    : (int) $mapping->job_id;

                $cvApprovalKey = $mapping->candidate_source
                    .'|'
                    .$cvApprovalCandidateKey
                    .'|'
                    .$mapping->job_source
                    .'|'
                    .$cvApprovalJobKey;

                $cvApproval = $cvApprovalsByKey->get($cvApprovalKey);

                $canMoveToEmailApproval =
    $isSuperAdmin
    || (
        $mapping->job !== null
        && (int) $mapping->job->recruiter_id
            === (int) $user->id
    );
                $pipelineStages = collect();

                if ($candidatePipeline) {
                    $pipelineStages = $boardStagesByPipelineId
                        ->get((int) $mapping->pipeline_id, collect())
                        ->map(function ($stage) use (
                            $mapping,
                            $formatEmailApproval,
                            $boardEmailFlags,
                            $boardProcessFlags,
                            $canMoveToEmailApproval
                        ) {
                            $emailApprovalDetails = $formatEmailApproval($mapping, $stage);

                            return [
                                'id' => $stage->id,
                                'pipeline_id' => $stage->pipeline_id,
                                'name' => $stage->name,
                                'slug' => $stage->slug,
                                'sort_order' => $stage->sort_order,
                                'is_required' => $stage->is_required,
                                ...$boardProcessFlags($mapping, $stage),
                                'is_rejection_stage' => $stage->is_rejection_stage,
                                'is_hired_stage' => $stage->is_hired_stage,
                                'status' => $stage->status,
                                'mapping_id' => $mapping->id,
                                ...$boardEmailFlags($mapping, $stage),
                                'is_email_approval_completed' => (bool) ($emailApprovalDetails['is_email_approval_completed'] ?? false),
                                'is_email_approval_rejected' => (bool) ($emailApprovalDetails['is_email_approval_rejected'] ?? false),
                                'is_email_approval_skipped' => (bool) ($emailApprovalDetails['is_email_approval_skipped'] ?? false),
                                'is_approval_condition_met' => (bool) ($emailApprovalDetails['is_approval_condition_met'] ?? false),
                                ...((int) $stage->id !== (int) $mapping->pipeline_stage_id ? ['email_approval_details' => $emailApprovalDetails] : []),
                                'is_current_stage' => (int) $stage->id === (int) $mapping->pipeline_stage_id,
                                'can_move' => $mapping->recruitment_status !== 'rejected'
    && (int) $stage->id !== (int) $mapping->pipeline_stage_id
    && (
        ! $this->isEmailApprovalStage($stage)

        || ! in_array(
            $mapping->job_source,
            ['ats_jobs_only', 'ats_posted_workassist_job'],
            true
        )

        || $canMoveToEmailApproval
    ),
                            ];
                        });
                }

                $creator = $mapping->creator ? [
                    'source' => 'ats',
                    'id' => $mapping->creator->id,
                    'name' => trim(($mapping->creator->first_name ?? '').' '.($mapping->creator->last_name ?? '')),
                    'full_name' => trim(($mapping->creator->first_name ?? '').' '.($mapping->creator->last_name ?? '')),
                    'email' => $mapping->creator->email,
                    'mobile_number' => $mapping->creator->mobile_number,
                ] : null;

                /*
                |--------------------------------------------------------------------------
                | Activity Time Parser
                |--------------------------------------------------------------------------
                | Activity timestamps are stored as India local database time. Read the raw
                | database value and interpret it directly as Asia/Kolkata. This prevents
                | the same +05:30 offset from being applied a second time while displaying.
                */
                $parseIndiaActivityTime = function ($activity, string $column = 'occurred_at') {
                    $rawValue = $activity->getRawOriginal($column);

                    if (! $rawValue) {
                        return null;
                    }

                    try {
                        return Carbon::createFromFormat(
                            'Y-m-d H:i:s',
                            $rawValue,
                            'Asia/Kolkata'
                        );
                    } catch (\Throwable $e) {
                        return Carbon::parse(
                            $rawValue,
                            'Asia/Kolkata'
                        );
                    }
                };

                $activityHistory = collect($mapping->activities ?? [])
                    ->sortBy(function ($activity) {
                        return $activity->getRawOriginal('occurred_at')
                            ?? $activity->getRawOriginal('created_at');
                    })
                    ->values()
                    ->map(function ($activity) use ($parseIndiaActivityTime) {
                        $metadata = $activity->metadata;

                        if (is_string($metadata)) {
                            $decodedMetadata = json_decode($metadata, true);
                            $metadata = json_last_error() === JSON_ERROR_NONE
                                ? $decodedMetadata
                                : null;
                        }

                        $occurredAtIndia = $parseIndiaActivityTime(
                            $activity,
                            'occurred_at'
                        );

                        return [
                            'id' => $activity->id,
                            'activity_type' => $activity->activity_type,
                            'title' => $activity->title,
                            'description' => $activity->description,
                            'pipeline_stage_id' => $activity->pipeline_stage_id,
                            'from_stage' => $activity->fromStage ? [
                                'id' => $activity->fromStage->id,
                                'name' => $activity->fromStage->name,
                                'slug' => $activity->fromStage->slug,
                            ] : null,
                            'to_stage' => $activity->toStage ? [
                                'id' => $activity->toStage->id,
                                'name' => $activity->toStage->name,
                                'slug' => $activity->toStage->slug,
                            ] : null,
                            'actor' => $activity->actor ? [
                                'id' => $activity->actor->id,
                                'name' => trim(($activity->actor->first_name ?? '').' '.($activity->actor->last_name ?? '')),
                                'email' => $activity->actor->email,
                            ] : null,
                            'metadata' => $metadata,
                            'occurred_at' => $occurredAtIndia
                                ? $occurredAtIndia->format('Y-m-d H:i:s')
                                : null,
                            'occurred_at_display' => $occurredAtIndia
                                ? $occurredAtIndia->format('M d, Y h:i A')
                                : null,
                            'occurred_at_ago' => $occurredAtIndia
                                ? $occurredAtIndia->diffForHumans(
                                    Carbon::now('Asia/Kolkata')
                                )
                                : null,
                        ];
                    });

                $notes = $activityHistory
                    ->where('activity_type', 'note_added')
                    ->values()
                    ->map(function ($activity) {
                        return [
                            'id' => $activity['id'],
                            'note' => $activity['description'],
                            'pipeline_stage_id' => $activity['pipeline_stage_id'],
                            'created_by' => $activity['actor'],
                            'created_at' => $activity['occurred_at'],
                            'created_at_display' => $activity['occurred_at_display'],
                            'created_at_ago' => $activity['occurred_at_ago'],
                        ];
                    });

                $latestActivityOccurredAt = $mapping->latestActivity
                    ? $parseIndiaActivityTime(
                        $mapping->latestActivity,
                        'occurred_at'
                    )
                    : null;

                return [
                    'mapping' => [
                        'id' => $mapping->id,
                        'status' => $mapping->status,
                        'stage' => $mapping->stage,
                        'created_at' => $mapping->created_at,
                        'updated_at' => $mapping->updated_at,

                        ...CandidateRecruitmentStatusService::format($mapping),
                    ],
                    'mapping_id' => $mapping->id,
                    'is_rejected' => $mapping->recruitment_status === 'rejected',

                    'candidate_source' => $mapping->candidate_source,
                    'candidate_source_name' => $mapping->candidate_source === 'ats_candidate'
                        ? 'ATS Candidate'
                        : 'Workassist Candidate',

                    'candidate_id' => $mapping->candidate_id,
                    'external_candidate_id' => $mapping->external_candidate_id,

                    'candidate_name' => $mapping->candidate_source === 'ats_candidate'
                        ? $mapping->candidate?->full_name
                        : ($waCandidate['full_name'] ?? null),

                    'email' => $mapping->candidate_source === 'ats_candidate'
                        ? $mapping->candidate?->email
                        : ($waCandidate['email'] ?? null),

                    'mobile_country_code' => $mapping->candidate_source === 'ats_candidate'
                        ? $mapping->candidate?->mobile_country_code
                        : ($waCandidate['country_code'] ?? null),

                    'mobile_number' => $mapping->candidate_source === 'ats_candidate'
                        ? $mapping->candidate?->mobile_number
                        : ($waCandidate['mobile_number'] ?? null),

                    'current_location' => $mapping->candidate_source === 'ats_candidate'
                        ? $mapping->candidate?->current_location
                        : ($waCandidate['current_location'] ?? null),

                    'candidate_status' => $mapping->candidate_source === 'ats_candidate'
                        ? $mapping->candidate?->status
                        : ($waCandidate['status_name'] ?? null),

                    'current_job_title' => $mapping->candidate_source === 'ats_candidate'
                        ? $mapping->candidate?->professionalDetail?->current_job_title
                        : ($waCandidate['current_job_title'] ?? null),

                    'current_company' => $mapping->candidate_source === 'ats_candidate'
                        ? $mapping->candidate?->professionalDetail?->current_company
                        : ($waCandidate['current_company'] ?? null),

                    'total_experience' => $mapping->candidate_source === 'ats_candidate'
                        ? $mapping->candidate?->professionalDetail?->total_experience
                        : ($waCandidate['total_experience'] ?? null),

                    'requested_by' => $cvApproval?->requester ? [
                        'id' => $cvApproval->requester->id,
                        'name' => trim(($cvApproval->requester->first_name ?? '').' '.($cvApproval->requester->last_name ?? '')),
                        'email' => $cvApproval->requester->email,
                    ] : null,
                    'requested_at' => $cvApproval?->requested_at
                        ? $cvApproval->requested_at->format('Y-m-d H:i:s')
                        : null,
                    'reviewed_by' => $cvApproval?->reviewer ? [
                        'id' => $cvApproval->reviewer->id,
                        'name' => trim(($cvApproval->reviewer->first_name ?? '').' '.($cvApproval->reviewer->last_name ?? '')),
                        'email' => $cvApproval->reviewer->email,
                    ] : null,
                    'reviewed_at' => $cvApproval?->reviewed_at
                        ? $cvApproval->reviewed_at->format('Y-m-d H:i:s')
                        : null,
                    'remarks' => $cvApproval?->remarks,
                    'rejection_reason' => $cvApproval?->rejection_reason,
                    'created_at' => $cvApproval?->created_at
                        ? $cvApproval->created_at->format('Y-m-d H:i:s')
                        : null,

                    'created_by_user' => $creator,

                    'job_source' => $mapping->job_source,
                    'job_source_name' => match ($mapping->job_source) {
                        'ats_jobs_only' => 'ATS Jobs Only',
                        'ats_posted_workassist_job' => 'ATS Posted Workassist Job',
                        'workassist_job' => 'Workassist Job',
                        default => $mapping->job_source,
                    },

                    'job_id' => $mapping->job_id,
                    'external_job_id' => $mapping->external_job_id,

                    'job_title' => $mapping->job_source === 'workassist_job'
                        ? ($waJob['job_title'] ?? ('Workassist Job #'.$mapping->external_job_id))
                        : $mapping->job?->job_title,

                    'job_slug' => $mapping->job_source === 'workassist_job'
                        ? ($waJob['slug'] ?? null)
                        : $mapping->job?->slug,

                    'pipeline_id' => $mapping->pipeline_id,
                    'pipeline_stage_id' => $mapping->pipeline_stage_id,

                    'pipeline' => $mapping->pipeline ? [
                        'id' => $mapping->pipeline->id,
                        'name' => $mapping->pipeline->name,
                        'description' => $mapping->pipeline->description,
                        'is_default' => $mapping->pipeline->is_default,
                        'status' => $mapping->pipeline->status,
                    ] : null,

                    'pipeline_stage' => $mapping->pipelineStage ? [
                        ...$boardEmailFlags($mapping, $mapping->pipelineStage),
                        'id' => $mapping->pipelineStage->id,
                        'pipeline_id' => $mapping->pipelineStage->pipeline_id,
                        'name' => $mapping->pipelineStage->name,
                        'slug' => $mapping->pipelineStage->slug,
                        'sort_order' => $mapping->pipelineStage->sort_order,
                        'is_required' => $mapping->pipelineStage->is_required,
                        ...$boardProcessFlags($mapping, $mapping->pipelineStage),
                        'is_rejection_stage' => $mapping->pipelineStage->is_rejection_stage,
                        'is_hired_stage' => $mapping->pipelineStage->is_hired_stage,
                        'status' => $mapping->pipelineStage->status,
                    ] : null,
                    'email_approval_details' => $formatEmailApproval(
                        $mapping,
                        $candidatePipeline?->stages->firstWhere(
                            'id',
                            (int) $mapping->pipeline_stage_id
                        )
                    ),

                    'stage_action' => CandidateRecruitmentStatusService::getStageAction(
                        $mapping,
                        null,
                        [
                            'action_required' => 'check_move_candidate',
                            'message' => 'Select a target stage and call Move Candidate to validate movement.',
                        ]
                    ),

                    'pipeline_stages' => $pipelineStages,

                    'stage_name' => $mapping->pipelineStage?->name,

                    'activity_history_count' => $activityHistory->count(),
                    'activity_history' => $activityHistory,
                    'notes_count' => $notes->count(),
                    'notes' => $notes,
                    'latest_activity' => $mapping->latestActivity ? [
                        'id' => $mapping->latestActivity->id,
                        'activity_type' => $mapping->latestActivity->activity_type,
                        'title' => $mapping->latestActivity->title,
                        'description' => $mapping->latestActivity->description,
                        'from_stage' => $mapping->latestActivity->fromStage ? [
                            'id' => $mapping->latestActivity->fromStage->id,
                            'name' => $mapping->latestActivity->fromStage->name,
                            'slug' => $mapping->latestActivity->fromStage->slug,
                        ] : null,
                        'to_stage' => $mapping->latestActivity->toStage ? [
                            'id' => $mapping->latestActivity->toStage->id,
                            'name' => $mapping->latestActivity->toStage->name,
                            'slug' => $mapping->latestActivity->toStage->slug,
                        ] : null,
                        'actor_name' => $mapping->latestActivity->actor
                            ? trim(($mapping->latestActivity->actor->first_name ?? '').' '.($mapping->latestActivity->actor->last_name ?? ''))
                            : null,
                        'occurred_at' => $latestActivityOccurredAt
                            ? $latestActivityOccurredAt->format('Y-m-d H:i:s')
                            : null,
                        'occurred_at_display' => $latestActivityOccurredAt
                            ? $latestActivityOccurredAt->format('M d, Y h:i A')
                            : null,
                        'occurred_at_ago' => $latestActivityOccurredAt
                            ? $latestActivityOccurredAt->diffForHumans(
                                Carbon::now('Asia/Kolkata')
                            )
                            : null,
                    ] : null,

                    'resume' => $mapping->candidate_source === 'ats_candidate'
                        ? ($resume ? [
                            'id' => $resume->id,
                            'file_name' => $resume->file_name,
                            'file_path' => $resume->file_path,
                        ] : null)
                        : ($waCandidate['resume'] ?? null),

                    'added_on' => $mapping->created_at,
                    'added_on_display' => $mapping->created_at
                        ? Carbon::parse($mapping->created_at)->format('M d')
                        : null,
                    'audit_log' => null,
                ];
            };

            $pageMappingsById = $mappings->keyBy('id');

            $stages = $uniqueStages->map(function ($stageData) use (
                $boardStagePages,
                $pageMappingsById,
                $formatCandidate,
                $request
            ) {
                $stagePage = $boardStagePages[$stageData['stage_key']];
                $thisWeekCount = $stagePage['this_week_count'];

                $stageMappings = collect($stagePage['mapping_ids'])
                    ->map(fn ($id) => $pageMappingsById->get($id))
                    ->filter()
                    ->values();

                // Format only the already selected stage page, exactly as before.
                $candidates = $stageMappings
                    ->map(function ($mapping) use ($formatCandidate) {
                        return $formatCandidate($mapping);
                    })
                    ->values();

                $stagePagination = $stagePage['pagination'];
                $stagePagination['loaded_count'] = $candidates->count();

                // Use the same Laravel paginator metadata as JobDetailsController.
                // The total is already computed from the permission-filtered query;
                // constructing the paginator does not execute another count query.
                $query = $request->except(['page', 'masters_only']);
                $query['stage_key'] = (string) $stageData['stage_key'];
                $query['per_page'] = $stagePagination['per_page'];

                $paginator = new LengthAwarePaginator(
                    $candidates,
                    $stagePage['total'],
                    $stagePagination['per_page'],
                    $stagePagination['current_page'] ?? 1,
                    ['path' => $request->url(), 'query' => $query]
                );

                $pagination = $paginator->toArray();
                // Preserve stages[].candidates as the existing array, without
                // sending a second copy of every CV in pagination.data.
                unset($pagination['data']);

                // Preserve the existing stage-level load-more flags and semantics.
                $pagination = array_merge($pagination, $stagePagination);

                if (! $stagePagination['loaded']) {
                    $pagination['from'] = null;
                    $pagination['to'] = null;
                    $pagination['prev_page_url'] = null;
                    $pagination['next_page_url'] = $stagePagination['next_page'] !== null
                        ? $paginator->url($stagePagination['next_page'])
                        : null;

                    // An unrequested stage has no currently loaded page.
                    foreach ($pagination['links'] as &$link) {
                        $link['active'] = false;
                    }
                    unset($link);
                }

                return [
                    'stage_key' => $stageData['stage_key'],
                    'stage_name' => $stageData['stage_name'],
                    'stage_slug' => $stageData['stage_slug'],
                    'sort_order' => $stageData['sort_order'],
                    'is_required' => $stageData['is_required'],
                    'status' => $stageData['status'],

                    'pipeline_stages' => $stageData['pipeline_stages'],

                    'count' => $stagePage['total'],
                    'this_week_count' => $thisWeekCount,
                    'this_week_text' => $thisWeekCount.' this week',

                    'candidates' => $candidates,

                    'pagination' => $pagination,
                ];
            })->values();

            $markBoardTime('candidate_and_stage_formatting');

            $response = response()->json(data_res(200, 'Pipeline board fetched successfully.', [
                'master_data' => [
                    ...($isSuperAdmin ? [
                        'users' => $masterUsers,
                    ] : []),

                    'companies' => $masterCompanies,

                    'locations' => $masterLocations,

                    'jobs' => $masterJobs,

                    'worked_jobs' => $masterWorkedJobs,

                    'worked_locations' => $masterWorkedLocations,
                    'selected_pipeline_id' => $selectedPipeline->id,
                    'selected_pipeline_scope' => $request->filled('pipeline_id') ? 'single' : 'all_combined',
                    'selected_pipeline_status' => $selectedPipeline->status,
                    'pipelines' => $allPipelines,
                    'pipeline_status' => [
                        ['id' => 'all', 'name' => 'All Pipelines'],
                        ['id' => 'active', 'name' => 'Active'],
                        ['id' => 'inactive', 'name' => 'Inactive'],
                    ],
                    'job_source' => [
                        ['id' => 'all', 'name' => 'All Jobs'],
                        ['id' => 'ats_jobs_only', 'name' => 'ATS Jobs Only'],
                        ['id' => 'ats_posted_workassist_job', 'name' => 'ATS Posted Workassist Jobs'],
                        ['id' => 'workassist_job', 'name' => 'Workassist Jobs'],
                    ],

                    'candidate_source' => [
                        ['id' => 'all', 'name' => 'All Candidates'],
                        ['id' => 'ats_candidate', 'name' => 'ATS Candidates'],
                        ['id' => 'workassist_candidate', 'name' => 'Workassist Candidates'],
                    ],

                    'view' => [
                        ['id' => 'pipeline', 'name' => 'Pipeline'],
                        ['id' => 'list', 'name' => 'List'],
                    ],

                    'group_by' => [
                        ['id' => 'job', 'name' => 'Job'],
                        ['id' => 'pipeline', 'name' => 'Pipeline'],
                        ['id' => 'stage', 'name' => 'Stage'],
                    ],

                    'sort_by' => [
                        ['id' => 'new_to_old', 'name' => 'New to Old'],
                        ['id' => 'old_to_new', 'name' => 'Old to New'],
                        ['id' => 'a_to_z', 'name' => 'A to Z'],
                        ['id' => 'z_to_a', 'name' => 'Z to A'],
                    ],
                ],
                'job_details' => $selectedJob,
                'summary' => [

                    ...$boardSummary,

                    'stages_count' => $stages->count(),
                    'avg_time_to_hire' => null,
                    'conversion_rate' => null,
                ],
                'stages' => $stages,
            ]), 200);

            $markBoardTime('json_response_encoding');

            Log::info('PIPELINE_BOARD_PERFORMANCE', [
                'total_time_ms' => round(
                    (microtime(true) - $boardStartTime) * 1000,
                    2
                ),
                'total_candidates' => $boardSummary['total_candidates'],
                'loaded_candidates' => $mappings->count(),
                'total_stages' => $stages->count(),
                'response_size_mb' => round(
                    strlen($response->getContent()) / 1048576,
                    2
                ),
                'timings_ms' => $boardTimings,
            ]);

            return $response;

        } catch (Exception $e) {
            Log::error('Pipeline board error: '.$e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), [
                    'error' => $e->getMessage(),
                    'line' => $e->getLine(),
                ]),
                500
            );
        }
    }

    public function pipelineJobsList(Request $request)
    {
        try {
            $user = $request->user();

            $isSuperAdmin = $user->hasRole('super-admin');

            $validator = Validator::make($request->all(), [
                'pipeline_id' => 'nullable|exists:ats_pipelines,id',
                'job_source' => 'nullable|in:all,workassist_job,ats_posted_workassist_job,ats_jobs_only',
                'search' => 'nullable|string|max:255',
                'company_search' => 'nullable|string|max:255',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date',
                'company_id' => 'nullable|integer|min:0',
                'location' => 'nullable|string|max:255',
                'job_id' => 'nullable|integer|min:1',
                'user_id' => 'nullable|numeric',
                'per_page' => 'nullable|integer|min:1|max:100',
                'page' => 'nullable|integer|min:1',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                    201
                );
            }

            // All active tagged mappings for super-admin; own mappings for other users.
            $mappingQuery = JobPipelineMapping::with([
                'pipeline:id,name,status,created_by,created_at',
            ])->where('status', 'active');
            // Only active ATS jobs are eligible for the pipeline job list.
            $mappingQuery->where(function ($query) {

                $query->where('job_source', 'workassist_job')
                    ->orWhere(function ($atsQuery) {

                        $atsQuery->whereIn('job_source', [
                            'ats_jobs_only',
                            'ats_posted_workassist_job',
                        ])
                            ->whereIn(
                                'job_id',
                                JobBasicDetail::query()
                                    ->select('id')
                                    ->where('status_id', 26)
                            );
                    });
            });

            // START: Effective User Pipeline Job Permissions

            $effectiveUserId = (
                $isSuperAdmin
                && $request->filled('user_id')
            )
                ? (int) $request->user_id
                : (int) $user->id;

            $restrictToEffectiveUser =
                ! $isSuperAdmin
                || $request->filled('user_id');

            if ($restrictToEffectiveUser) {

                $accessibleAtsJobIds = JobBasicDetail::query()
                    ->select('id')
                    ->where(function ($query) use (
                        $effectiveUserId
                    ) {

                        $query->where(
                            'recruiter_id',
                            $effectiveUserId
                        )->orWhereHas(
                            'internalRecruiterResponsibilities',
                            function ($responsibility) use (
                                $effectiveUserId
                            ) {

                                $responsibility
                                    ->where('user_id', $effectiveUserId)
                                    ->where('sourcing', 1);
                            }
                        );
                    });

                $mappingQuery->where(function ($query) use (
                    $effectiveUserId,
                    $accessibleAtsJobIds
                ) {

                    $query->where(function ($atsQuery) use (
                        $accessibleAtsJobIds
                    ) {

                        $atsQuery->whereIn('job_source', [
                            'ats_jobs_only',
                            'ats_posted_workassist_job',
                        ])->whereIn(
                            'job_id',
                            $accessibleAtsJobIds
                        );

                    })->orWhere(function ($workassistQuery) use (
                        $effectiveUserId
                    ) {

                        $workassistQuery
                            ->where('job_source', 'workassist_job')
                            ->where('created_by', $effectiveUserId);
                    });
                });
            }

            // END: Effective User Pipeline Job Permissions

            if ($request->filled('pipeline_id')) {
                $mappingQuery->where('pipeline_id', $request->pipeline_id);
            }

            if ($request->filled('from_date')) {
                $mappingQuery->whereHas('pipeline', function ($q) use ($request) {
                    $q->whereDate('created_at', '>=', $request->from_date);
                });
            }

            if ($request->filled('to_date')) {
                $mappingQuery->whereHas('pipeline', function ($q) use ($request) {
                    $q->whereDate('created_at', '<=', $request->to_date);
                });
            }

            // Preserve existing additional mapping creator filter
            // for normal users selecting another mapping creator.

            if (
                ! $isSuperAdmin
                && $request->filled('user_id')
                && (int) $request->user_id !== (int) $user->id
            ) {
                $mappingQuery->where(
                    'created_by',
                    (int) $request->user_id
                );
            }

            if ($request->filled('job_source') && $request->job_source !== 'all') {
                $mappingQuery->where('job_source', $request->job_source);
            }

            $mappings = $mappingQuery->orderByDesc('id')->get();

            /*
            |--------------------------------------------------------------------------
            | Master Pipeline IDs
            |--------------------------------------------------------------------------
            */

            $pipelineIds = $mappings
                ->pluck('pipeline_id')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            /*
            |--------------------------------------------------------------------------
            | Master Pipelines
            |--------------------------------------------------------------------------
            */

            $masterPipelines = Pipeline::with([
                'activeStages:id,pipeline_id,name,slug,sort_order',
            ])
                ->whereIn('id', $pipelineIds)
                ->select('id', 'name', 'status')
                ->orderBy('name')
                ->get()
                ->map(function ($pipeline) {
                    return [
                        'id' => $pipeline->id,
                        'name' => $pipeline->name,
                        'status' => $pipeline->status,
                        'stages' => $pipeline->activeStages->map(function ($stage) {
                            return [
                                'id' => $stage->id,
                                'pipeline_id' => $stage->pipeline_id,
                                'name' => $stage->name,
                                'short_code' => $stage->slug,
                                'sort_order' => $stage->sort_order,
                            ];
                        })->values()->toArray(),
                    ];
                })
                ->values()
                ->toArray();

            /*
            |--------------------------------------------------------------------------
            | ATS Job IDs
            |--------------------------------------------------------------------------
            */

            $atsJobIds = $mappings
                ->whereIn('job_source', [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ])
                ->pluck('job_id')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            /*
            |--------------------------------------------------------------------------
            | Workassist Job IDs
            |--------------------------------------------------------------------------
            */

            $workassistJobIds = $mappings
                ->where('job_source', 'workassist_job')
                ->pluck('external_job_id')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            // Select optional columns only when present in the ATS job table.
            $atsJobColumns = ['id', 'job_title', 'slug'];
            foreach (['company_id', 'company_name', 'location', 'job_location'] as $column) {
                if (Schema::hasColumn((new JobBasicDetail)->getTable(), $column)) {
                    $atsJobColumns[] = $column;
                }
            }

            $atsJobsQuery = JobBasicDetail::select($atsJobColumns)
                ->with([
                    'companyDetail:id,job_basic_detail_id,company_id',
                    'companyDetail.company:id,company_name',
                    'jobLocation',
                ])
                ->whereIn(
                    'id',
                    $atsJobIds
                );

            $atsJobsById = $atsJobsQuery
                ->get()
                ->keyBy('id');

            // Resolve ATS company names from ats_companies when a job stores company_id.
            $atsCompanyNames = collect();
            if (in_array('company_id', $atsJobColumns, true)) {
                $companyIds = $atsJobsById->pluck('company_id')->filter()->unique()->values();
                $atsCompanyNames = AtsCompany::query()
                    ->whereIn('id', $companyIds)
                    ->pluck('company_name', 'id');
            }

            /*
            |--------------------------------------------------------------------------
            | Workassist Jobs
            |--------------------------------------------------------------------------
            */

            $workassistJobsById = collect();

            if (! empty($workassistJobIds)) {
                try {
                    $response = Http::withHeaders([
                        'authkey' => env(
                            'WORKASSIST_ATS_AUTH_KEY',
                            'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                        ),
                        'Accept' => 'application/json',
                    ])->post(
                        rtrim(env('WORKASSIST_API_URL', 'https://dev-api.workassist.tech'), '/').'/api/v1/ats/job-status-details',
                        [
                            'external_job_ids' => $workassistJobIds,
                        ]
                    );

                    if (
                        $response->successful()
                        &&
                        (($response->json()['status'] ?? null) == 200)
                    ) {
                        $workassistJobsById = collect(
                            data_get(
                                $response->json(),
                                'data.jobs',
                                []
                            )
                        )->keyBy('external_job_id');
                    }
                } catch (\Throwable $e) {
                    Log::warning('Workassist pipeline job details unavailable: '.$e->getMessage());
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Prepare Jobs
            |--------------------------------------------------------------------------
            */

            $jobs = $mappings->map(
                function ($mapping) use (
                    $atsJobsById,
                    $workassistJobsById,
                    $atsCompanyNames
                ) {
                    if (
                        in_array(
                            $mapping->job_source,
                            [
                                'ats_jobs_only',
                                'ats_posted_workassist_job',
                            ]
                        )
                    ) {
                        $job = $atsJobsById->get(
                            $mapping->job_id
                        );

                        return [
                            'id' => $job?->id ?? $mapping->job_id,
                            'job_id' => $mapping->job_id,
                            'external_job_id' => null,
                            'pipeline_id' => $mapping->pipeline_id,
                            'job_title' => $job?->job_title ?? ('ATS Job #'.$mapping->job_id),
                            'slug' => $job?->slug,
                            'job_source' => $mapping->job_source,
                            'job_location' => ($job?->jobLocation ?? collect())
                                ->pluck('city_name')
                                ->filter()
                                ->unique()
                                ->implode(', ') ?: ($job?->job_location ?? $job?->location ?? null),
                            'company_name' => data_get($job, 'companyDetail.company.company_name')
                                ?? $atsCompanyNames->get($job->company_id ?? null)
                                ?? $job?->company_name ?? null,
                            'pipeline_tagged_at' => $mapping->created_at
                                ? $mapping->created_at->format('Y-m-d H:i:s') : null,
                        ];
                    }

                    $job = $workassistJobsById->get(
                        $mapping->external_job_id
                    );

                    return [
                        'id' => $mapping->external_job_id,
                        'job_id' => null,
                        'external_job_id' => $mapping->external_job_id,
                        'pipeline_id' => $mapping->pipeline_id,
                        'job_title' => $job['job_title']
                            ?? (
                                'Workassist Job #'.
                                $mapping->external_job_id
                            ),
                        'slug' => $job['slug']
                            ?? null,
                        'job_source' => 'workassist_job',
                        'job_location' => $job['job_location'] ?? $job['location'] ?? null,
                        'company_name' => $job['company_name'] ?? data_get($job, 'company.name')
                            ?? data_get($job, 'company_details.company_name') ?? null,
                        'pipeline_tagged_at' => $mapping->created_at
                            ? $mapping->created_at->format('Y-m-d H:i:s') : null,
                    ];
                }
            )
                ->filter()
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Search
            |--------------------------------------------------------------------------
            */

            if ($request->filled('search')) {
                $search = strtolower(
                    $request->search
                );

                $jobs = $jobs
                    ->filter(
                        function ($job) use ($search) {
                            return
                                str_contains(
                                    strtolower(
                                        $job['job_title']
                                        ?? ''
                                    ),
                                    $search
                                )
                                ||
                                str_contains(
                                    (string)
                                    ($job['id'] ?? ''),
                                    $search
                                )
                                ||
                                str_contains((string) ($job['job_id'] ?? ''), $search)
                                ||
                                str_contains((string) ($job['external_job_id'] ?? ''), $search)
                                ||
str_contains(
    mb_strtolower((string) ($job['company_name'] ?? '')),
    $search
)
||
str_contains(
    mb_strtolower((string) ($job['job_location'] ?? '')),
    $search
)
                                ||
                                str_contains(
                                    strtolower(
                                        $job['job_source']
                                        ?? ''
                                    ),
                                    $search
                                );
                        }
                    )
                    ->values();
            }

            // START: Permission-wise Company Master

            $masterCompanies = $jobs
                ->map(function ($job) use ($atsJobsById) {

                    $localJob = $atsJobsById->get(
                        $job['job_id'] ?? null
                    );

                    $companyId =
                        $localJob?->companyDetail?->company_id
                        ?? $localJob?->company_id;

                    $companyName = trim(
                        (string) ($job['company_name'] ?? '')
                    );

                    return [
                        'id' => $companyName,

                        'company_id' => $companyId !== null
                            ? (int) $companyId
                            : null,

                        'name' => $companyName,
                    ];
                })
                ->filter(fn ($company) => $company['name'] !== '')
                ->whereNotIn(
                    'company_id',
                    DB::table('ats_companies')
                        ->where('company_code', 'WTG-DEFAULT')
                        ->pluck('id')
                        ->all()
                )
                ->unique(function ($company) {

                    return $company['company_id'] !== null

                        ? 'ats:'.$company['company_id']

                        : 'external:'.mb_strtolower($company['name']);
                })
                ->sortBy(
                    'name',
                    SORT_NATURAL | SORT_FLAG_CASE
                )
                ->values()
                ->toArray();

            // END: Permission-wise Company Master

            if ($request->filled('company_search')) {
                $companySearch = mb_strtolower(trim($request->company_search));
                $jobs = $jobs->filter(function ($job) use ($companySearch) {
                    return str_contains(mb_strtolower((string) ($job['company_name'] ?? '')), $companySearch);
                })->values();
            }

            $jobs = $jobs->values();
            /*
|--------------------------------------------------------------------------
| Company, Location and Job Filters
|--------------------------------------------------------------------------
*/

            if ($request->filled('company_id')) {

                $companyId = (int) $request->company_id;

                $jobs = $jobs->filter(function ($job) use (
                    $companyId,
                    $atsJobsById
                ) {
                    $localJob = $atsJobsById->get(
                        $job['job_id'] ?? null
                    );

                    $actualCompanyId =
                        $localJob?->companyDetail?->company_id
                        ?? $localJob?->company_id;

                    return $actualCompanyId !== null
                        && (int) $actualCompanyId === $companyId;

                })->values();
            }

            // START: Company-wise Location Master

            $masterLocations = $jobs
                ->flatMap(function ($job) {

                    return collect(
                        explode(
                            ',',
                            (string) ($job['job_location'] ?? '')
                        )
                    )->map(
                        fn ($location) => trim($location)
                    );
                })
                ->filter()
                ->unique(
                    fn ($location) => mb_strtolower($location)
                )
                ->sort(SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->map(fn ($location) => [
                    'id' => $location,
                    'name' => $location,
                    'value' => $location,
                ])
                ->values()
                ->toArray();

            // END: Company-wise Location Master
            if ($request->filled('location')) {

                $location = mb_strtolower(
                    trim((string) $request->location)
                );

                $jobs = $jobs->filter(function ($job) use ($location) {

                    $locations = explode(
                        ',',
                        (string) ($job['job_location'] ?? '')
                    );

                    foreach ($locations as $city) {

                        if (mb_strtolower(trim($city)) === $location) {
                            return true;
                        }
                    }

                    return false;

                })->values();
            }
            // START: Company And Location-wise Job Title Master

            $masterJobs = $jobs
                ->filter(
                    fn ($job) => ! empty($job['job_title'])
                )
                ->map(fn ($job) => [

                    'id' => $job['id'],

                    'name' => $job['job_title'],

                    'job_title' => $job['job_title'],

                    'job_id' => $job['job_id'],

                    'external_job_id' => $job['external_job_id'],

                    'job_source' => $job['job_source'],

                    'pipeline_id' => $job['pipeline_id'],
                ])
                ->unique(function ($job) {

                    return $job['job_source']
                        .'-'
                        .$job['id'];
                })
                ->sortBy(
                    'job_title',
                    SORT_NATURAL | SORT_FLAG_CASE
                )
                ->values()
                ->toArray();

            // END: Company And Location-wise Job Title Master
            if ($request->filled('job_id')) {

                $jobId = (int) $request->job_id;

                $jobs = $jobs->filter(function ($job) use ($jobId) {

                    return (int) ($job['job_id'] ?? 0) === $jobId
                        || (int) ($job['external_job_id'] ?? 0) === $jobId;

                })->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Pagination
            |--------------------------------------------------------------------------
            */

            $perPage = (int)
                $request->get(
                    'per_page',
                    10
                );

            $currentPage = (int)
                $request->get(
                    'page',
                    1
                );

            $paginatedJobs = new LengthAwarePaginator(
                $jobs
                    ->slice(
                        ($currentPage - 1)
                        * $perPage,
                        $perPage
                    )
                    ->values(),
                $jobs->count(),
                $perPage,
                $currentPage,
                [
                    'path' => $request->url(),

                    'query' => $request->query(),
                ]
            );

            /*
            |--------------------------------------------------------------------------
            | Master Users
            |--------------------------------------------------------------------------
            */

            $masterUsers = User::query()
                ->where(
                    'organization_id',
                    $user->organization_id ?? 1
                )
                ->where('status', 'active')
                ->select(
                    'id',
                    'first_name',
                    'last_name',
                    'email'
                )
                ->get()
                ->map(function ($user) {
                    return [
                        'id' => $user->id,

                        'name' => trim(
                            ($user->first_name ?? '')
                            .' '
                            .($user->last_name ?? '')
                        ),

                        'email' => $user->email,
                    ];
                })
                ->values()
                ->toArray();

            /*
            |--------------------------------------------------------------------------
            | Response
            |--------------------------------------------------------------------------
            */

            return response()->json(
                data_res(
                    200,
                    'Pipeline jobs fetched successfully.',
                    [
                        'master_data' => [
                            'users' => $masterUsers,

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

                            'pipelines' => $masterPipelines,
                            'companies' => $masterCompanies, 'locations' => $masterLocations,
                            'jobs' => $masterJobs,
                        ],

                        'jobs' => $paginatedJobs,
                    ]
                ),
                200
            );

        } catch (Exception $e) {
            Log::error(
                'Pipeline jobs list error: '.
                $e->getMessage(),
                [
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
                    [
                        'error' => $e->getMessage(),

                        'line' => $e->getLine(),
                    ]
                ),
                500
            );
        }
    }

    public function destroy($id)
    {
        DB::beginTransaction();

        try {
            $user = request()->user();
            $organizationId = $user->organization_id ?? 1;

            $isSuperAdmin =
                (int) $user->id === 1
                ||
                (
                    method_exists($user, 'hasRole')
                    &&
                    $user->hasRole('super-admin')
                );

            $pipelineQuery = Pipeline::query()
                ->where('id', $id)
                ->where('organization_id', $organizationId);

            if (! $isSuperAdmin) {
                $pipelineQuery->where('created_by', $user->id);
            }

            $pipeline = $pipelineQuery->lockForUpdate()->first();

            if (! $pipeline) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        404,
                        'Pipeline not found.',
                        null
                    ),
                    404
                );
            }

            // Repair a missing company default without removing the existing
            // protection against deleting any pipeline already marked default.
            if (! $pipeline->is_default) {
                $this->ensureCompanyDefaultPipeline($organizationId, $pipeline->company_id);
                $pipeline->refresh();
            }

            $pipelineOwnerUserId = (int) $pipeline->created_by;
            $auditDeletedPipeline = $this->pipelineAuditSnapshot(
                $pipeline->fresh()->load('stages')
            );

            /*
            |--------------------------------------------------------------------------
            | Prevent deleting default pipeline
            |--------------------------------------------------------------------------
            */
            if ($pipeline->is_default) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        201,
                        'This is your default pipeline. Please mark another pipeline as the default before deleting this pipeline.',
                        [
                            'pipeline_id' => $pipeline->id,
                            'pipeline_name' => $pipeline->name,
                            'is_default' => true,
                        ]
                    ),
                    201
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Check whether any job is aligned with pipeline
            |--------------------------------------------------------------------------
            */
            $alignedJobsCount = JobPipelineMapping::query()
                ->where('pipeline_id', $pipeline->id)
                ->count();

            /*
            |--------------------------------------------------------------------------
            | Job is aligned: do not delete, only mark pipeline inactive
            |--------------------------------------------------------------------------
            */
            if ($alignedJobsCount > 0) {
                $pipeline->update([
                    'status' => 'inactive',
                ]);

                $auditFreshPipeline = $pipeline->fresh()->load('stages');
                $auditNewPipeline = $this->pipelineAuditSnapshot($auditFreshPipeline);
                $auditChangedFields = $this->auditChangedFields(
                    $auditDeletedPipeline,
                    $auditNewPipeline
                );

                if (! empty($auditChangedFields)) {
                    AuditLogService::log(
                        module: 'pipelines',
                        entityType: 'pipeline',
                        entityId: $pipeline->id,
                        action: 'status_updated',
                        actor: $user,
                        data: [
                            'pipeline' => $auditNewPipeline,
                            'changed_fields' => $auditChangedFields,
                            'owner_user_id' => $pipelineOwnerUserId,
                            'edited_on_behalf_of' => $isSuperAdmin
                                &&
                                (int) $pipelineOwnerUserId !== (int) $user->id,
                        ],
                        organizationId: $organizationId
                    );
                }

                DB::commit();

                return response()->json(
                    data_res(
                        200,
                        'Pipeline has aligned jobs, so it has been marked inactive instead of being deleted.',
                        [
                            'pipeline_id' => $pipeline->id,
                            'pipeline_name' => $pipeline->name,
                            'status' => 'inactive',
                            'aligned_jobs_count' => $alignedJobsCount,
                            'deleted' => false,
                        ]
                    ),
                    200
                );
            }

            /*
            |--------------------------------------------------------------------------
            | No job aligned: remove candidate activities first
            |--------------------------------------------------------------------------
            */
            $candidateMappingIds =
                CandidatePipelineMapping::query()
                    ->where('pipeline_id', $pipeline->id)
                    ->pluck('id');

            if ($candidateMappingIds->isNotEmpty()) {
                AtsCandidateActivity::query()
                    ->whereIn(
                        'candidate_pipeline_mapping_id',
                        $candidateMappingIds
                    )
                    ->delete();
            }

            /*
            |--------------------------------------------------------------------------
            | Delete candidate mappings
            |--------------------------------------------------------------------------
            */
            CandidatePipelineMapping::query()
                ->where('pipeline_id', $pipeline->id)
                ->delete();

            /*
            |--------------------------------------------------------------------------
            | Remove any inactive/orphan job mapping records
            |--------------------------------------------------------------------------
            */
            JobPipelineMapping::query()
                ->where('pipeline_id', $pipeline->id)
                ->delete();

            /*
            |--------------------------------------------------------------------------
            | Delete pipeline stages
            |--------------------------------------------------------------------------
            */
            PipelineStage::query()
                ->where('pipeline_id', $pipeline->id)
                ->delete();

            /*
            |--------------------------------------------------------------------------
            | Delete pipeline
            |--------------------------------------------------------------------------
            */
            $pipeline->delete();

            AuditLogService::log(
                module: 'pipelines',
                entityType: 'pipeline',
                entityId: (int) $id,
                action: 'deleted',
                actor: $user,
                data: [
                    'pipeline' => $auditDeletedPipeline,
                    'owner_user_id' => $pipelineOwnerUserId,
                    'edited_on_behalf_of' => $isSuperAdmin
                        &&
                        (int) $pipelineOwnerUserId !== (int) $user->id,
                ],
                organizationId: $organizationId
            );

            DB::commit();

            return response()->json(
                data_res(
                    200,
                    'Pipeline deleted successfully.',
                    [
                        'pipeline_id' => (int) $id,
                        'deleted' => true,
                    ]
                ),
                200
            );

        } catch (Exception $e) {
            DB::rollBack();

            Log::error(
                'Pipeline delete error: '.
                $e->getMessage(),
                [
                    'pipeline_id' => $id,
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

    public function removeCandidate($mapping_id)
    {
        DB::beginTransaction();

        try {
            $user = request()->user();
            $organizationId = $user->organization_id ?? 1;

            $isSuperAdmin =
                (int) $user->id === 1
                ||
                (
                    method_exists($user, 'hasRole')
                    &&
                    $user->hasRole('super-admin')
                );

            $mapping = CandidatePipelineMapping::with([
                'pipeline',
                'candidate',
            ])
                ->where('id', $mapping_id)
                ->first();

            if (! $mapping || ! $mapping->pipeline) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        404,
                        'Candidate mapping not found.',
                        null
                    ),
                    404
                );
            }

            if (
                (int) $mapping->pipeline->organization_id !==
                (int) $organizationId
                ||
                (
                    ! $isSuperAdmin
                    &&
                    (int) $mapping->pipeline->created_by !==
                    (int) $user->id
                )
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        403,
                        'You are not authorized to remove this candidate.',
                        null
                    ),
                    403
                );
            }

            // Reset only this candidate/job CV approval when removing from pipeline.
            $cvApprovalQuery = AtsCandidateCvApproval::query()
                ->where('organization_id', $organizationId)
                ->where('candidate_source', $mapping->candidate_source)
                ->where('job_source', $mapping->job_source)
                ->where('status', 'Approved');

            if ($mapping->candidate_source === 'ats_candidate') {
                $cvApprovalQuery->where('candidate_id', $mapping->candidate_id);
            } elseif ($mapping->candidate_source === 'workassist_candidate') {
                $cvApprovalQuery->where('external_candidate_id', $mapping->external_candidate_id);
            } else {
                $cvApprovalQuery->whereRaw('1 = 0');
            }

            if ($mapping->job_source === 'workassist_job') {
                $cvApprovalQuery->where('external_job_id', $mapping->external_job_id);
            } else {
                $cvApprovalQuery->where('job_id', $mapping->job_id);
            }

            $cvApprovalQuery->update(['status' => 'Pending']);

            $auditDeletedMapping = $this->candidatePipelineMappingAuditSnapshot($mapping);

            $pipelineNotificationUserIds =
                $this->jobFlowNotificationUserIds(
                    $mapping,
                    $organizationId,
                    (int) $user->id
                );

            $candidateName =
                $mapping->candidate_source === 'ats_candidate'
                    ? $mapping->candidate?->full_name
                    : 'Workassist Candidate';

            $pipelineName = $mapping->pipeline?->name;

            /*
            |--------------------------------------------------------------------------
            | Permanently delete all activity feed and notes
            |--------------------------------------------------------------------------
            |
            | Notes bhi isi table me activity_type = note_added ke saath store hain.
            | DB::table()->delete() physical database deletion karta hai.
            |
            */
            $deletedActivitiesCount = DB::table(
                'ats_candidate_activities'
            )
                ->where(
                    'candidate_pipeline_mapping_id',
                    $mapping->id
                )
                ->delete();

            /*
            |--------------------------------------------------------------------------
            | Verify that no activity or note remains
            |--------------------------------------------------------------------------
            */
            $remainingActivitiesCount = DB::table(
                'ats_candidate_activities'
            )
                ->where(
                    'candidate_pipeline_mapping_id',
                    $mapping->id
                )
                ->count();

            if ($remainingActivitiesCount > 0) {
                throw new \RuntimeException(
                    'Candidate activities could not be deleted completely.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Permanently delete candidate pipeline mapping
            |--------------------------------------------------------------------------
            */
            $deletedMappingCount = DB::table(
                'ats_candidate_pipeline_mappings'
            )
                ->where('id', $mapping->id)
                ->delete();

            if ($deletedMappingCount !== 1) {
                throw new \RuntimeException(
                    'Candidate pipeline mapping could not be deleted.'
                );
            }

            AuditLogService::log(
                module: 'candidate_pipeline_mappings',
                entityType: 'candidate_pipeline_mapping',
                entityId: (int) $mapping_id,
                action: 'deleted',
                actor: $user,
                data: [
                    'mapping' => $auditDeletedMapping,
                    'owner_user_id' => (int) ($auditDeletedMapping['created_by'] ?? 0),
                    'edited_on_behalf_of' => $isSuperAdmin
                        &&
                        (int) ($auditDeletedMapping['created_by'] ?? 0) !== (int) $user->id,
                ],
                organizationId: $organizationId
            );

            DB::commit();

            if (! empty($pipelineNotificationUserIds)) {
                AtsNotificationService::sendToUsers(
                    userIds: $pipelineNotificationUserIds,

                    module: 'pipeline',

                    process: 'candidate_removed',

                    type: 'candidate_removed_from_pipeline',

                    title: 'Candidate Removed From Pipeline',

                    message: ($candidateName ?: 'Candidate').
                        ' has been removed from pipeline "'.
                        ($pipelineName ?: 'Pipeline').
                        '".',

                    entityType: 'candidate_pipeline_mapping',

                    entityId: (int) $mapping_id,

                    data: [
                        'mapping_id' => (int) $mapping_id,

                        'candidate_name' => $candidateName,

                        'pipeline_id' => (int) $mapping->pipeline_id,

                        'pipeline_name' => $pipelineName,

                        'job_id' => $mapping->job_id
                                ? (int) $mapping->job_id
                                : null,

                        'external_job_id' => $mapping->external_job_id
                                ? (int) $mapping->external_job_id
                                : null,

                        'job_source' => $mapping->job_source,
                    ],

                    redirectData: [
                        'module' => 'pipeline',

                        'screen' => 'pipeline_board',

                        'pipeline_id' => (int) $mapping->pipeline_id,

                        'job_id' => $mapping->job_id
                                ? (int) $mapping->job_id
                                : null,

                        'external_job_id' => $mapping->external_job_id
                                ? (int) $mapping->external_job_id
                                : null,

                        'job_source' => $mapping->job_source,
                    ],

                    organizationId: $organizationId,

                    createdBy: (int) $user->id
                );
            }

            return response()->json(
                data_res(
                    200,
                    'Candidate removed from pipeline successfully.',
                    [
                        'mapping_id' => (int) $mapping_id,
                        'candidate_name' => $candidateName,
                        'pipeline_name' => $pipelineName,
                        'deleted_activities_count' => $deletedActivitiesCount,
                        'remaining_activities_count' => 0,
                        'activities_deleted_permanently' => true,
                        'notes_deleted_permanently' => true,
                        'mapping_deleted_permanently' => true,
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error(
                'Candidate mapping permanent delete error: '.
                $e->getMessage(),
                [
                    'mapping_id' => $mapping_id,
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
                    ]
                ),
                500
            );
        }
    }

    public function assignCandidate(Request $request, $job_id)
    {
        DB::beginTransaction();

        try {
            $user = $request->user();
            $organizationId = $user->organization_id ?? 1;

            $visibleUserIds = method_exists($user, 'visibleUserIds')
                ? $user->visibleUserIds()
                : [$user->id];

            /*
            |--------------------------------------------------------------------------
            | Super Admin
            |--------------------------------------------------------------------------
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
                'job_source' => 'required|in:workassist_job,ats_posted_workassist_job,ats_jobs_only',

                'candidate_source' => 'required|in:ats_candidate,workassist_candidate',

                'candidate_id' => $request->candidate_source == 'ats_candidate'
                        ? 'required|exists:ats_candidates,id'
                        : 'nullable',

                'external_candidate_id' => $request->candidate_source == 'workassist_candidate'
                        ? 'required|numeric'
                        : 'nullable',

                'pipeline_stage_id' => 'nullable|exists:ats_pipeline_stages,id',
            ]);

            if ($validator->fails()) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        201,
                        Config::get('api_messages.invalid'),
                        $validator->errors()
                    ),
                    201
                );
            }

            $externalRecruiterIds =
                AtsUserRecruiterMapping::whereIn(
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
                        fn ($id) => (int) $id
                    )
                    ->unique()
                    ->values()
                    ->toArray();

            /*
            |--------------------------------------------------------------------------
            | ATS Candidate Access
            |--------------------------------------------------------------------------
            */

            if (
                $request->candidate_source ==
                'ats_candidate'
            ) {
                $candidate =
                    Candidate::where(
                        'id',
                        $request->candidate_id
                    )
                        ->where(
                            'organization_id',
                            $organizationId
                        )
                        ->whereIn(
                            'created_by',
                            $visibleUserIds
                        )
                        ->first();

                if (! $candidate) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            404,
                            'ATS candidate not found or you are not allowed to manage this candidate.',
                            null
                        ),
                        404
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | ATS Job
            |--------------------------------------------------------------------------
            */

            if (
                in_array(
                    $request->job_source,
                    [
                        'ats_posted_workassist_job',
                        'ats_jobs_only',
                    ],
                    true
                )
            ) {
                /*
                |--------------------------------------------------------------------------
                | IMPORTANT
                |--------------------------------------------------------------------------
                |
                | Job ko visibleUserIds se restrict nahi kar rahe because sourcing permission
                | wala user bhi candidate assign kar sakta hai even when he is not creator.
                |
                */

                $job =
                    JobBasicDetail::where(
                        'id',
                        $job_id
                    )
                        ->first();

                if (! $job) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            404,
                            'ATS job not found.',
                            [
                                'job_id' => $job_id,
                            ]
                        ),
                        404
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Job Management Permission
                |--------------------------------------------------------------------------
                |
                | Allowed:
                |
                | 1. Super Admin
                | 2. Job Creator
                | 3. Internal recruiter with sourcing = true
                |
                */

                $isJobCreator =
                    (int) $job->recruiter_id ===
                    (int) $user->id;

                $hasSourcingPermission =
                    AtsJobInternalRecruiterResponsibility::query()
                        ->where(
                            'job_basic_detail_id',
                            $job->id
                        )
                        ->where(
                            'user_id',
                            $user->id
                        )
                        ->where(
                            'sourcing',
                            true
                        )
                        ->exists();

                $canManageJob =
                    $isSuperAdmin
                    ||
                    $isJobCreator
                    ||
                    $hasSourcingPermission;

                if (! $canManageJob) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            403,
                            'You are not authorized to assign candidates to this job pipeline.',
                            [
                                'job_id' => $job->id,

                                'job_source' => $request->job_source,

                                'is_super_admin' => $isSuperAdmin,

                                'is_job_creator' => $isJobCreator,

                                'has_sourcing_permission' => $hasSourcingPermission,

                                'required_permission' => 'Job creator, Super Admin, or sourcing permission is required.',
                            ]
                        ),
                        403
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Resolve Pipeline From JobPipelineMapping
                |--------------------------------------------------------------------------
                |
                | pipeline_id is managed in ats_job_pipeline_mappings.
                |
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
                            $request->job_source
                        )
                        ->where(
                            'status',
                            'active'
                        )
                        ->first();

                if (! $jobPipelineMapping) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            201,
                            'No pipeline is aligned with this ATS job. Please align pipeline to this job first.',
                            [
                                'job_id' => $job->id,

                                'job_source' => $request->job_source,
                            ]
                        ),
                        201
                    );
                }

                $pipelineId =
                    $jobPipelineMapping->pipeline_id;

                /*
                |--------------------------------------------------------------------------
                | Candidate CV Approval Validation
                |--------------------------------------------------------------------------
                |
                | Candidate MUST have Approved CV for this exact job.
                |
                | Same candidate approved for Job A cannot be assigned to Job B.
                |--------------------------------------------------------------------------
                */

                $cvApprovalQuery =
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
                            'job_source',
                            $request->job_source
                        )
                        ->where(
                            'candidate_source',
                            $request->candidate_source
                        );

                if (
                    $request->candidate_source ===
                    'ats_candidate'
                ) {
                    $cvApprovalQuery
                        ->where(
                            'candidate_id',
                            $request->candidate_id
                        )
                        ->whereNull(
                            'external_candidate_id'
                        );
                } else {
                    $cvApprovalQuery
                        ->whereNull(
                            'candidate_id'
                        )
                        ->where(
                            'external_candidate_id',
                            $request->external_candidate_id
                        );
                }

                $cvApproval =
                    $cvApprovalQuery
                        ->latest('id')
                        ->first();

                /*
                |--------------------------------------------------------------------------
                | Approval Request Not Found
                |--------------------------------------------------------------------------
                */

                if (! $cvApproval) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            422,
                            'Candidate CV approval is required before assigning the candidate to this job pipeline.',
                            [
                                'action_required' => 'send_for_cv_approval',

                                'job_id' => $job->id,

                                'job_source' => $request->job_source,

                                'candidate_source' => $request->candidate_source,

                                'candidate_id' => $request->candidate_source ===
                                    'ats_candidate'
                                        ? (int) $request->candidate_id
                                        : null,

                                'external_candidate_id' => $request->candidate_source ===
                                    'workassist_candidate'
                                        ? (int) $request->external_candidate_id
                                        : null,

                                'cv_approval_status' => null,

                                'can_assign_to_pipeline' => false,
                            ]
                        ),
                        422
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Approval Must Be Approved
                |--------------------------------------------------------------------------
                */

                if (
                    $cvApproval->status !==
                    'Approved'
                ) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            422,
                            'Candidate CV must be approved before assigning the candidate to this job pipeline.',
                            [
                                'action_required' => $cvApproval->status === 'Pending'
                                        ? 'wait_for_cv_approval'
                                        : 'cv_approval_required',

                                'cv_approval_id' => $cvApproval->id,

                                'cv_approval_status' => $cvApproval->status,

                                'job_id' => $job->id,

                                'job_source' => $request->job_source,

                                'candidate_source' => $request->candidate_source,

                                'candidate_id' => $cvApproval->candidate_id,

                                'external_candidate_id' => $cvApproval->external_candidate_id,

                                'can_assign_to_pipeline' => false,
                            ]
                        ),
                        422
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Workassist Job
            |--------------------------------------------------------------------------
            |
            | Existing Workassist logic unchanged.
            |--------------------------------------------------------------------------
            */

            if (
                $request->job_source ==
                'workassist_job'
            ) {
                if (empty($externalRecruiterIds)) {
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

                $jobCheckResponse =
                    Http::withHeaders([
                        'authkey' => env(
                            'WORKASSIST_ATS_AUTH_KEY',
                            'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                        ),

                        'Accept' => 'application/json',
                    ])
                        ->post(
                            'https://dev-api.workassist.tech/api/v1/ats/check-job-access',
                            [
                                'external_job_id' => $job_id,

                                'external_recruiter_ids' => $externalRecruiterIds,
                            ]
                        );

                if (
                    ! $jobCheckResponse
                        ->successful()
                ) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            500,
                            'Unable to verify Workassist job access.',
                            [
                                'workassist_response' => $jobCheckResponse
                                    ->json(),
                            ]
                        ),
                        500
                    );
                }

                $jobCheckData =
                    $jobCheckResponse->json();

                if (
                    (
                        $jobCheckData['status']
                        ?? null
                    ) != 200
                ) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            $jobCheckData['status']
                            ?? 403,

                            $jobCheckData['message']
                            ?? 'You are not authorized to manage this Workassist job.',

                            $jobCheckData['data']
                            ?? null
                        ),
                        $jobCheckData['status']
                        ?? 403
                    );
                }

                $pipelineId =
                    JobPipelineMapping::where(
                        'job_source',
                        'workassist_job'
                    )
                        ->where(
                            'external_job_id',
                            $job_id
                        )
                        ->where(
                            'status',
                            'active'
                        )
                        ->value(
                            'pipeline_id'
                        );

                if (! $pipelineId) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            201,
                            'No pipeline is aligned with this Workassist job. Please align pipeline to this job first.',
                            [
                                'external_job_id' => $job_id,
                            ]
                        ),
                        201
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Workassist Candidate Access
            |--------------------------------------------------------------------------
            */

            if (
                $request->candidate_source ==
                'workassist_candidate'
            ) {
                if (empty($externalRecruiterIds)) {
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

                $candidateCheckResponse =
                    Http::withHeaders([
                        'authkey' => env(
                            'WORKASSIST_ATS_AUTH_KEY',
                            'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                        ),

                        'Accept' => 'application/json',
                    ])
                        ->post(
                            'https://dev-api.workassist.tech/api/v1/ats/check-job-candidate-access',
                            [
                                'external_candidate_id' => $request
                                    ->external_candidate_id,

                                'external_recruiter_ids' => $externalRecruiterIds,

                                'check_job' => false,

                                'check_candidate' => true,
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
                                'workassist_response' => $candidateCheckResponse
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
                        $candidateCheckData['status']
                        ?? null
                    ) != 200
                ) {
                    DB::rollBack();

                    return response()->json(
                        data_res(
                            $candidateCheckData['status']
                            ?? 403,

                            $candidateCheckData['message']
                            ?? 'You are not authorized to manage this Workassist candidate.',

                            $candidateCheckData['data']
                            ?? null
                        ),
                        $candidateCheckData['status']
                        ?? 403
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Pipeline
            |--------------------------------------------------------------------------
            */

            $pipeline =
                Pipeline::where(
                    'id',
                    $pipelineId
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
                        404,
                        'Aligned pipeline is inactive or not found.',
                        null
                    ),
                    404
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve Requested / First Stage
            |--------------------------------------------------------------------------
            */

            $stageId =
                $request->pipeline_stage_id;

            if (! $stageId) {
                $stageId =
                    PipelineStage::where(
                        'pipeline_id',
                        $pipelineId
                    )
                        ->where(
                            'status',
                            'active'
                        )
                        ->orderBy(
                            'sort_order'
                        )
                        ->value('id');
            }

            $stage =
                PipelineStage::where(
                    'id',
                    $stageId
                )
                    ->where(
                        'pipeline_id',
                        $pipelineId
                    )
                    ->where(
                        'status',
                        'active'
                    )
                    ->first();

            if (! $stage) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        201,
                        'No active stage found in this pipeline.',
                        null
                    ),
                    201
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Find Existing Candidate Mapping
            |--------------------------------------------------------------------------
            */

            $existingMappingQuery =
                CandidatePipelineMapping::query()
                    ->where(
                        'candidate_source',
                        $request->candidate_source
                    )
                    ->where(
                        'job_source',
                        $request->job_source
                    );

            if (
                $request->candidate_source ===
                'ats_candidate'
            ) {
                $existingMappingQuery
                    ->where(
                        'candidate_id',
                        $request->candidate_id
                    )
                    ->whereNull(
                        'external_candidate_id'
                    );
            } else {
                $existingMappingQuery
                    ->whereNull(
                        'candidate_id'
                    )
                    ->where(
                        'external_candidate_id',
                        $request
                            ->external_candidate_id
                    );
            }

            if (
                in_array(
                    $request->job_source,
                    [
                        'ats_posted_workassist_job',
                        'ats_jobs_only',
                    ],
                    true
                )
            ) {
                $existingMappingQuery
                    ->where(
                        'job_id',
                        $job_id
                    )
                    ->whereNull(
                        'external_job_id'
                    );
            } else {
                $existingMappingQuery
                    ->whereNull(
                        'job_id'
                    )
                    ->where(
                        'external_job_id',
                        $job_id
                    );
            }

            $existingMapping =
    $existingMappingQuery
        ->lockForUpdate()
        ->first();

            /*
            |--------------------------------------------------------------------------
            | Recruitment Process Protection
            |--------------------------------------------------------------------------
            */

            if ($existingMapping) {

                if ($existingMapping->is_process_completed) {

                    DB::rollBack();

                    return response()->json(
                        data_res(
                            422,
                            'This recruitment process is already completed.',
                            [
                                'mapping_id' => (int) $existingMapping->id,

                                'recruitment_status' => $existingMapping->recruitment_status,

                                'is_process_completed' => true,
                            ]
                        ),
                        422
                    );
                }

                if (
                    (int) $existingMapping->pipeline_id !== (int) $pipelineId
                    ||
                    (int) $existingMapping->pipeline_stage_id !== (int) $stageId
                ) {

                    DB::rollBack();

                    return response()->json(
                        data_res(
                            422,
                            'Please use the move candidate API to change the existing candidate stage.',
                            [
                                'mapping_id' => (int) $existingMapping->id,

                                'pipeline_id' => (int) $existingMapping->pipeline_id,

                                'pipeline_stage_id' => (int) $existingMapping->pipeline_stage_id,
                            ]
                        ),
                        422
                    );
                }
            }

            if (
                ! $existingMapping
                && (
                    $stage->is_hired_stage
                    || $stage->is_rejection_stage
                    || $stage->is_offer_stage
                )
            ) {

                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'Candidate cannot be directly assigned to an offer, hired or rejection stage.',
                        [
                            'pipeline_id' => (int) $pipelineId,

                            'pipeline_stage_id' => (int) $stageId,
                        ]
                    ),
                    422
                );
            }

            $auditOldMapping = $existingMapping
                ? $this->candidatePipelineMappingAuditSnapshot($existingMapping)
                : null;

            $pipelineOwnerUserId = (int) (
                Pipeline::query()
                    ->whereKey($pipelineId)
                    ->value('created_by')
                ?? $user->id
            );

            $mappingCreatedBy = $existingMapping
                ? (int) $existingMapping->created_by
                : (
                    $isSuperAdmin
                        ? $pipelineOwnerUserId
                        : (int) $user->id
                );

            /*
            |--------------------------------------------------------------------------
            | Required Stage Validation While Assigning
            |--------------------------------------------------------------------------
            */

            $requiredStagesBeforeTarget =
                PipelineStage::query()
                    ->where(
                        'pipeline_id',
                        $pipelineId
                    )
                    ->where(
                        'status',
                        'active'
                    )
                    ->where(
                        'is_required',
                        true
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

            if ($existingMapping || $requiredStagesBeforeTarget->isNotEmpty()) {
                $missingRequiredStages = $existingMapping
                    ? $this->getMissingRequiredStagesForMove($existingMapping, $stage)
                    : $requiredStagesBeforeTarget->values();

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

                                'current_stage' => $existingMapping
                                        ? [
                                            'id' => $existingMapping
                                                ->pipeline_stage_id,

                                            'name' => PipelineStage::query()
                                                ->whereKey(
                                                    $existingMapping
                                                        ->pipeline_stage_id
                                                )
                                                ->value(
                                                    'name'
                                                ),

                                            'sort_order' => (int) (
                                                PipelineStage::query()
                                                    ->whereKey(
                                                        $existingMapping
                                                            ->pipeline_stage_id
                                                    )
                                                    ->value(
                                                        'sort_order'
                                                    )
                                                ?? 0
                                            ),
                                        ]
                                        : null,

                                'target_stage' => [
                                    'id' => $stage->id,

                                    'name' => $stage->name,

                                    'sort_order' => (int)
                                        $stage
                                            ->sort_order,
                                ],

                                'required_stages' => $missingRequiredStages
                                    ->map(
                                        function (
                                            $requiredStage
                                        ) {
                                            return [
                                                'id' => $requiredStage
                                                    ->id,

                                                'name' => $requiredStage
                                                    ->name,

                                                'slug' => $requiredStage
                                                    ->slug,

                                                'sort_order' => (int)
                                                    $requiredStage
                                                        ->sort_order,

                                                'is_required' => (bool)
                                                    $requiredStage
                                                        ->is_required,

                                                'requires_interview_schedule' => (bool)
                                                    $requiredStage
                                                        ->requires_interview_schedule,

                                                'requires_interview_completion' => (bool)
                                                    $requiredStage
                                                        ->requires_interview_completion,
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

            /*
            |--------------------------------------------------------------------------
            | Existing Mapping Create / Update
            |--------------------------------------------------------------------------
            */

            $mapping =
                CandidatePipelineMapping::updateOrCreate(
                    [
                        'candidate_source' => $request
                            ->candidate_source,

                        'candidate_id' => $request
                            ->candidate_source ==
                                'ats_candidate'
                                    ? $request
                                        ->candidate_id
                                    : null,

                        'external_candidate_id' => $request
                            ->candidate_source ==
                                'workassist_candidate'
                                    ? $request
                                        ->external_candidate_id
                                    : null,

                        'job_source' => $request
                            ->job_source,

                        'job_id' => in_array(
                            $request->job_source,
                            [
                                'ats_posted_workassist_job',
                                'ats_jobs_only',
                            ]
                        )
                                ? $job_id
                                : null,

                        'external_job_id' => $request
                            ->job_source ==
                                'workassist_job'
                                    ? $job_id
                                    : null,
                    ],
                    [
                        'pipeline_id' => $pipelineId,

                        'pipeline_stage_id' => $stageId,

                        'stage' => $stage->slug,

                        'status' => 'active',

                        'created_by' => $mappingCreatedBy,
                    ]
                );

            /*
            |--------------------------------------------------------------------------
            | Existing Activity Log
            |--------------------------------------------------------------------------
            */

            CandidateActivityLogger::log(
                $mapping,
                $mapping->wasRecentlyCreated
                    ? 'candidate_mapped'
                    : 'candidate_mapping_updated',

                $mapping->wasRecentlyCreated
                    ? 'Candidate added to pipeline'
                    : 'Candidate pipeline mapping updated',

                $mapping->wasRecentlyCreated
                    ? 'Candidate was mapped to the job pipeline.'
                    : 'Candidate pipeline mapping was updated.',

                [
                    'pipeline_stage_id' => $stage->id,

                    'to_stage_id' => $stage->id,

                    'actor_id' => $user->id,

                    'metadata' => [
                        'stage_name' => $stage->name,

                        'stage_slug' => $stage->slug,

                        'job_source' => $mapping->job_source,
                    ],
                ]
            );

            $auditFreshMapping = $mapping->fresh();
            $auditNewMapping = $this->candidatePipelineMappingAuditSnapshot($auditFreshMapping);
            $auditMappingChanges = $auditOldMapping
                ? $this->auditChangedFields($auditOldMapping, $auditNewMapping)
                : [];

            if (
                $mapping->wasRecentlyCreated
                ||
                ! empty($auditMappingChanges)
            ) {
                AuditLogService::log(
                    module: 'candidate_pipeline_mappings',
                    entityType: 'candidate_pipeline_mapping',
                    entityId: $mapping->id,
                    action: $mapping->wasRecentlyCreated ? 'created' : 'updated',
                    actor: $user,
                    data: [
                        'mapping' => $auditNewMapping,
                        'changed_fields' => $auditMappingChanges,
                        'owner_user_id' => $mappingCreatedBy,
                        'edited_on_behalf_of' => $isSuperAdmin
                            &&
                            (int) $mappingCreatedBy !== (int) $user->id,
                    ],
                    organizationId: $organizationId
                );
            }

            DB::commit();

            $pipelineNotificationUserIds =
                $this->jobFlowNotificationUserIds(
                    $mapping,
                    $organizationId,
                    (int) $user->id
                );

            if (! empty($pipelineNotificationUserIds)) {
                AtsNotificationService::sendToUsers(
                    userIds: $pipelineNotificationUserIds,

                    module: 'pipeline',

                    process: 'candidate_assigned',

                    type: 'candidate_assigned_to_pipeline',

                    title: 'Candidate Added To Pipeline',

                    message: 'Candidate has been added to pipeline stage "'.
                        $stage->name.
                        '".',

                    entityType: 'candidate_pipeline_mapping',

                    entityId: (int) $mapping->id,

                    data: [
                        'mapping_id' => (int) $mapping->id,

                        'candidate_source' => $mapping->candidate_source,

                        'candidate_id' => $mapping->candidate_id
                                ? (int) $mapping->candidate_id
                                : null,

                        'external_candidate_id' => $mapping->external_candidate_id
                                ? (int) $mapping->external_candidate_id
                                : null,

                        'job_id' => $mapping->job_id
                                ? (int) $mapping->job_id
                                : null,

                        'external_job_id' => $mapping->external_job_id
                                ? (int) $mapping->external_job_id
                                : null,

                        'job_source' => $mapping->job_source,

                        'pipeline_id' => (int) $mapping->pipeline_id,

                        'pipeline_stage_id' => (int) $mapping->pipeline_stage_id,
                    ],

                    redirectData: [
                        'module' => 'pipeline',

                        'screen' => 'pipeline_board',

                        'mapping_id' => (int) $mapping->id,

                        'pipeline_id' => (int) $mapping->pipeline_id,

                        'pipeline_stage_id' => (int) $mapping->pipeline_stage_id,

                        'job_id' => $mapping->job_id
                                ? (int) $mapping->job_id
                                : null,

                        'external_job_id' => $mapping->external_job_id
                                ? (int) $mapping->external_job_id
                                : null,

                        'job_source' => $mapping->job_source,
                    ],

                    organizationId: $organizationId,

                    createdBy: (int) $user->id
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Existing Response
            |--------------------------------------------------------------------------
            */

            $mapping =
                $mapping
                    ->fresh()
                    ->load([
                        'candidate',
                        'job',
                        'pipeline',
                        'pipelineStage',

                        'creator:id,first_name,last_name,email,mobile_number',
                    ]);

            return response()->json(
                data_res(
                    200,
                    'Candidate assigned to pipeline successfully.',
                    [
                        'mapping' => $mapping,

                        'created_by' => $mapping->creator
                                ? [
                                    'id' => $mapping
                                        ->creator
                                        ->id,

                                    'full_name' => $mapping
                                        ->creator
                                        ->full_name,

                                    'email' => $mapping
                                        ->creator
                                        ->email,

                                    'mobile_number' => $mapping
                                        ->creator
                                        ->mobile_number,
                                ]
                                : null,
                    ]
                ),
                200
            );

        } catch (Exception $e) {
            DB::rollBack();

            Log::error(
                'Candidate pipeline assign error: '.
                $e->getMessage(),
                [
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
                    [
                        'error' => $e->getMessage(),

                        'line' => $e->getLine(),
                    ]
                ),
                500
            );
        }
    }

    public function moveCandidate(Request $request, $mapping_id)
    {
        // Normalize the existing movement decisions without changing validation.
        $mapping = null;
        $targetStage = null;
        $moveResponse = function ($code, $message, $data) use (&$mapping, &$targetStage, $request) {
            // Preserve null and validation-error payloads, and do not expose
            // candidate eligibility to unauthorized callers.
            if (! $mapping || ! in_array($code, [200, 422], true)) {
                return data_res($code, $message, $data);
            }

            $details = is_array($data) ? $data : [];
            $action = $details['action_required'] ?? ($code === 200 ? 'none' : 'movement_blocked');
            $decision = [
                'action_required' => $action,
                'message' => $message,
                'can_skip' => ($details['can_skip'] ?? false) === true,
                'can_continue' => ($details['can_continue'] ?? false) === true,
            ];

            if ($action === 'email_approval_required') {
                $stageId = (int) ($details['pipeline_stage_id'] ?? 0);
                $current = $mapping->pipelineStage;
                $next = $current ? CandidateRecruitmentStatusService::getNextActiveStage($mapping, $current) : null;
                $isCurrent = $current && (int) $current->id === $stageId;
                $canEnter = $current && $next && (int) $next->id === $stageId
                    && CandidateRecruitmentStatusService::getStageRequirements($mapping, $current)['is_allowed'];
                $approval = AtsEmailApproval::query()
                    ->where('candidate_pipeline_mapping_id', $mapping->id)
                    ->where('pipeline_id', $mapping->pipeline_id)
                    ->where('pipeline_stage_id', $stageId)
                    ->latest('id')->first();
                $bulkApproval = $approval ? null : $this->findBulkEmailApproval($mapping, $stageId);
                if ($bulkApproval) {
                    $editable = $isCurrent
                        && $mapping->status === 'active'
                        && ! $mapping->is_process_completed
                        && $current->status === 'active'
                        && $this->canManageBulkBoardApproval($mapping, $request->user())
                        && $this->isBulkEmailApprovalOpen($bulkApproval);

                    $decision['can_skip'] = false;
                    $decision['can_continue'] = $editable;
                    $decision['action_required'] = $editable ? 'manage_email_approval' : 'movement_blocked';
                } else {
                    $editable = ($isCurrent || $canEnter) && (! $approval || ! in_array($approval->status, ['completed', 'skipped', 'rejected'], true));
                    $decision['can_skip'] = $editable && ! $approval;
                    $decision['can_continue'] = $editable;
                    if ($editable && $approval) {
                        $decision['action_required'] = 'manage_email_approval';
                    }
                }
            } elseif (in_array($action, ['schedule_interview', 'complete_interview', 'record_interview_result', 'create_offer', 'complete_offer', 'offer_acceptance'], true)) {
                // Opens the process UI; its own API still validates eligibility.
                $decision['can_continue'] = true;
            }

            $stageAction = CandidateRecruitmentStatusService::getStageAction($mapping, $targetStage, $decision);
            if ($data instanceof CandidatePipelineMapping) {
                $data->setAttribute('stage_action', $stageAction);
            } elseif (is_array($data)) {
                $data['stage_action'] = $stageAction;
            }

            return data_res($code, $message, $data);
        };

        DB::beginTransaction();

        try {
            $user = $request->user();
            $organizationId = $user->organization_id ?? 1;

            /*
            |--------------------------------------------------------------------------
            | Super Admin
            |--------------------------------------------------------------------------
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
                'pipeline_stage_id' => 'required|exists:ats_pipeline_stages,id',
            ]);

            if ($validator->fails()) {
                DB::rollBack();

                return response()->json(
                    $moveResponse(
                        201,
                        Config::get('api_messages.invalid'),
                        $validator->errors()
                    ),
                    201
                );
            }

            $mapping =
                CandidatePipelineMapping::with([
                    'pipeline',
                    'pipelineStage',
                ])
                    ->where(
                        'id',
                        $mapping_id
                    )
                    ->whereHas(
                        'pipeline',
                        function ($q) use (
                            $organizationId
                        ) {
                            $q->where(
                                'organization_id',
                                $organizationId
                            );
                        }
                    )
                    ->lockForUpdate()
                    ->first();

            if (! $mapping) {
                DB::rollBack();

                return response()->json(
                    $moveResponse(
                        404,
                        'Candidate pipeline mapping not found.',
                        null
                    ),
                    404
                );
            }

            $auditOldMapping = $this->candidatePipelineMappingAuditSnapshot($mapping);

            /*
            |--------------------------------------------------------------------------
            | ATS Job Permission + CV Approval Validation
            |--------------------------------------------------------------------------
            */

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
                /*
                |--------------------------------------------------------------------------
                | Job
                |--------------------------------------------------------------------------
                */

                $job =
                    JobBasicDetail::query()
                        ->where(
                            'id',
                            $mapping->job_id
                        )
                        ->first();

                if (! $job) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
                            404,
                            'ATS job not found for this candidate pipeline mapping.',
                            [
                                'mapping_id' => $mapping->id,

                                'job_id' => $mapping->job_id,

                                'job_source' => $mapping->job_source,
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
                | Super Admin
                | OR Job Creator
                | OR sourcing = true
                |--------------------------------------------------------------------------
                */

                $isJobCreator =
                    (int) $job->recruiter_id ===
                    (int) $user->id;

                $hasSourcingPermission =
                    AtsJobInternalRecruiterResponsibility::query()
                        ->where(
                            'job_basic_detail_id',
                            $job->id
                        )
                        ->where(
                            'user_id',
                            $user->id
                        )
                        ->where(
                            'sourcing',
                            true
                        )
                        ->exists();

                $canManageJob =
                    $isSuperAdmin
                    ||
                    $isJobCreator
                    ||
                    $hasSourcingPermission;

                if (! $canManageJob) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
                            403,
                            'You are not authorized to move candidates in this job pipeline.',
                            [
                                'mapping_id' => $mapping->id,

                                'job_id' => $job->id,

                                'job_source' => $mapping->job_source,

                                'is_super_admin' => $isSuperAdmin,

                                'is_job_creator' => $isJobCreator,

                                'has_sourcing_permission' => $hasSourcingPermission,

                                'required_permission' => 'Job creator, Super Admin, or sourcing permission is required.',
                            ]
                        ),
                        403
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Approved CV Validation
                |--------------------------------------------------------------------------
                */

                $cvApprovalQuery =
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
                            'job_source',
                            $mapping->job_source
                        )
                        ->where(
                            'candidate_source',
                            $mapping->candidate_source
                        );

                if (
                    $mapping->candidate_source ===
                    'ats_candidate'
                ) {
                    $cvApprovalQuery
                        ->where(
                            'candidate_id',
                            $mapping->candidate_id
                        )
                        ->whereNull(
                            'external_candidate_id'
                        );
                } else {
                    $cvApprovalQuery
                        ->whereNull(
                            'candidate_id'
                        )
                        ->where(
                            'external_candidate_id',
                            $mapping->external_candidate_id
                        );
                }

                $cvApproval =
                    $cvApprovalQuery
                        ->latest('id')
                        ->first();

                if (! $cvApproval) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
                            422,
                            'Candidate CV approval is required before moving the candidate in this job pipeline.',
                            [
                                'action_required' => 'send_for_cv_approval',

                                'mapping_id' => $mapping->id,

                                'job_id' => $job->id,

                                'job_source' => $mapping->job_source,

                                'candidate_source' => $mapping->candidate_source,

                                'candidate_id' => $mapping->candidate_id,

                                'external_candidate_id' => $mapping->external_candidate_id,

                                'cv_approval_status' => null,

                                'can_move_candidate' => false,
                            ]
                        ),
                        422
                    );
                }

                if (
                    $cvApproval->status !==
                    'Approved'
                ) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
                            422,
                            'Candidate CV must be approved before moving the candidate in this job pipeline.',
                            [
                                'action_required' => $cvApproval->status === 'Pending'
                                        ? 'wait_for_cv_approval'
                                        : 'cv_approval_required',

                                'cv_approval_id' => $cvApproval->id,

                                'cv_approval_status' => $cvApproval->status,

                                'mapping_id' => $mapping->id,

                                'job_id' => $job->id,

                                'job_source' => $mapping->job_source,

                                'candidate_source' => $mapping->candidate_source,

                                'candidate_id' => $mapping->candidate_id,

                                'external_candidate_id' => $mapping->external_candidate_id,

                                'can_move_candidate' => false,
                            ]
                        ),
                        422
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Target Stage
            |--------------------------------------------------------------------------
            */

            $targetStage =
                PipelineStage::where(
                    'id',
                    $request->pipeline_stage_id
                )
                    ->where(
                        'pipeline_id',
                        $mapping->pipeline_id
                    )
                    ->where(
                        'status',
                        'active'
                    )
                    ->first();

            if (! $targetStage) {
                DB::rollBack();

                return response()->json(
                    $moveResponse(
                        201,
                        'Invalid stage for this pipeline.',
                        null
                    ),
                    201
                );
            }

            if (
                $this->isEmailApprovalStage($targetStage)

                && in_array(
                    $mapping->job_source,
                    ['ats_jobs_only', 'ats_posted_workassist_job'],
                    true
                )

                && (int) $mapping->pipeline_stage_id
                    !== (int) $targetStage->id

                && ! $isSuperAdmin

                && ! ($isJobCreator ?? false)
            ) {

                DB::rollBack();

                return response()->json(
                    $moveResponse(
                        403,
                        'Only Super Admin or Job Creator can move candidates to the Email Approval stage.',
                        [
                            'candidate_pipeline_mapping_id' => (int) $mapping->id,

                            'pipeline_stage_id' => (int) $targetStage->id,

                            'requires_email_approval' => false,

                            'can_move' => false,

                            'can_move_candidate' => false,

                            'can_continue' => false,

                            'can_skip' => false,

                            'action_required' => 'movement_blocked',
                        ]
                    ),
                    403
                );
            }
            if (
                (int) $mapping->pipeline_stage_id ===
                (int) $targetStage->id
            ) {
                DB::rollBack();

                foreach ($this->emailApprovalStageFlags($mapping, $targetStage) as $key => $value) {
                    $mapping->setAttribute($key, $value);
                    $mapping->pipelineStage?->setAttribute($key, $value);
                }

                return response()->json(
                    $moveResponse(
                        200,
                        'Candidate is already in this stage.',
                        $mapping
                    ),
                    200
                );
            }

            $currentStage =
                $mapping->pipelineStage;

            $currentInterview =
                null;
            // Completed recruitment process validation.
            if (
                $mapping->is_process_completed
                && ! (
                    $mapping->recruitment_status === 'not_selected'
                    && $targetStage->is_rejection_stage
                )
            ) {
                DB::rollBack();

                return response()->json(
                    $moveResponse(
                        422,
                        'This recruitment process is already completed.',
                        [
                            'recruitment_status' => $mapping->recruitment_status,
                            'is_process_completed' => true,
                        ]
                    ),
                    422
                );
            }

            if ($currentStage) {

                $emailApprovalFlags = $this->emailApprovalStageFlags(
                    $mapping,
                    $currentStage
                );

                if ($emailApprovalFlags['requires_email_approval_completion'] && (int) $targetStage->sort_order > (int) $currentStage->sort_order) {

                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
                            422,
                            'Complete or skip the email approval before moving the candidate.',
                            array_merge(
                                [
                                    'action_required' => 'email_approval_required',
                                    'candidate_pipeline_mapping_id' => $mapping->id,
                                    'pipeline_stage_id' => $currentStage->id,
                                    'pipeline_stage_name' => $currentStage->name,
                                    'can_move_candidate' => false,
                                ],
                                $emailApprovalFlags
                            )
                        ),
                        422
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Current Stage Interview Schedule Validation
            |--------------------------------------------------------------------------
            */

            if (
                $currentStage
                && $currentStage->requires_interview_schedule
                && $currentStage->is_required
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

                if (! $currentInterview) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
                            422,
                            'Schedule the current stage interview before moving the candidate.',
                            [
                                'action_required' => 'schedule_interview',

                                'current_stage_id' => $currentStage->id,

                                'current_stage_name' => $currentStage->name,
                            ]
                        ),
                        422
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Current Stage Interview Completion Validation
            |--------------------------------------------------------------------------
            */

            if ($currentStage && ! $currentInterview) {
                $currentInterview = AtsInterview::query()
                    ->where('candidate_pipeline_mapping_id', $mapping->id)
                    ->where('pipeline_stage_id', $currentStage->id)
                    ->latest('id')->first();
            }

            if ($currentStage && ($currentInterview || (
                $currentStage->is_required && (
                    $currentStage->requires_interview_schedule || $currentStage->requires_interview_completion
                )
            ))) {
                if (! $currentInterview) {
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
                }

                if (! $currentInterview) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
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
                        $moveResponse(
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
                        $moveResponse(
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
                        $moveResponse(
                            422,
                            'Candidate is on hold and cannot be moved until the interview result is updated.',
                            null
                        ),
                        422
                    );
                }

                if (
                    $currentInterview->result ===
                    'rejected'
                    &&
                    ! $targetStage
                        ->is_rejection_stage
                ) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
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
                    )
                    &&
                    $targetStage
                        ->is_rejection_stage
                ) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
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
            | Required Stage Validation
            |--------------------------------------------------------------------------
            */

            if (
                $currentStage
                &&
                ! $targetStage
                    ->is_rejection_stage
                &&
                (int) $targetStage->sort_order >
                (int) $currentStage->sort_order
            ) {
                $missingRequiredStages =
                    $this
                        ->getMissingRequiredStagesForMove(
                            $mapping,
                            $targetStage
                        );

                if (
                    $missingRequiredStages
                        ->isNotEmpty()
                ) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
                            422,
                            'Candidate cannot skip required pipeline stages.',
                            [
                                'action_required' => 'complete_required_stage',

                                'current_stage' => [
                                    'id' => $currentStage->id,

                                    'name' => $currentStage->name,

                                    'sort_order' => (int)
                                        $currentStage
                                            ->sort_order,
                                ],

                                'target_stage' => [
                                    'id' => $targetStage->id,

                                    'name' => $targetStage->name,

                                    'sort_order' => (int)
                                        $targetStage
                                            ->sort_order,
                                ],

                                'required_stages' => $missingRequiredStages
                                    ->values()
                                    ->map(
                                        function ($stage) use ($mapping) {
                                            return array_merge([
                                                'id' => $stage->id,

                                                'name' => $stage->name,

                                                'slug' => $stage->slug,

                                                'sort_order' => (int)
                                                    $stage->sort_order,

                                                'is_required' => (bool)
                                                    $stage->is_required,

                                                'requires_interview_schedule' => (bool)
                                                    $stage
                                                        ->requires_interview_schedule,

                                                'requires_interview_completion' => (bool)
                                                    $stage
                                                        ->requires_interview_completion,
                                            ], $this->emailApprovalStageFlags($mapping, $stage));
                                        }
                                    ),
                            ]
                        ),
                        422
                    );
                }
            }

            $targetEmailFlags = $this->emailApprovalStageFlags($mapping, $targetStage);
            if ($targetEmailFlags['is_email_approval_stage']) {
                $approval = AtsEmailApproval::query()
                    ->where('candidate_pipeline_mapping_id', $mapping->id)
                    ->where('pipeline_id', $mapping->pipeline_id)
                    ->where('pipeline_stage_id', $targetStage->id)->latest('id')->first();

                if (! $approval && ($bulkApproval = $this->findBulkEmailApproval($mapping, (int) $targetStage->id))) {
                    DB::rollBack();

                    return response()->json($moveResponse(422, 'Bulk email approval already exists for this stage.', array_merge([
                        'action_required' => 'movement_blocked',
                        'candidate_pipeline_mapping_id' => $mapping->id,
                        'pipeline_stage_id' => $targetStage->id,
                        'current_stage' => ['id' => $currentStage?->id, 'name' => $currentStage?->name],
                        'target_stage' => ['id' => $targetStage->id, 'name' => $targetStage->name],
                        'show_popup' => false,
                        'can_skip' => false,
                        'can_continue' => false,
                        'can_move_candidate' => false,
                    ], $targetEmailFlags)), 422);
                }

                if (! $approval || in_array($approval->status, ['completed', 'skipped', 'rejected'], true)) {
                    DB::rollBack();

                    return response()->json($moveResponse(422, $approval ? 'Email approval already finalized.' : 'Email approval process is required.', array_merge([
                        'action_required' => 'email_approval_required',
                        'candidate_pipeline_mapping_id' => $mapping->id,
                        'pipeline_stage_id' => $targetStage->id,
                        'current_stage' => ['id' => $currentStage?->id, 'name' => $currentStage?->name],
                        'target_stage' => ['id' => $targetStage->id, 'name' => $targetStage->name],
                        'email_approval_id' => $approval?->id,
                        'show_popup' => ! $approval,
                        'can_skip' => ! $approval,
                        'can_continue' => ! $approval,
                        'can_move_candidate' => false,
                    ], $targetEmailFlags)), 422);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Target Stage Interview Schedule Validation
            |--------------------------------------------------------------------------
            */

            if (
                $targetStage->requires_interview_schedule
                || $targetStage->requires_interview_completion
            ) {
                $targetInterviewExists =
                    AtsInterview::query()
                        ->where(
                            'candidate_pipeline_mapping_id',
                            $mapping->id
                        )
                        ->where(
                            'pipeline_stage_id',
                            $targetStage->id
                        )
                        ->where('pipeline_id', $mapping->pipeline_id)
                        ->latest('id')
                        ->first();

                $targetInterviewExists = $targetInterviewExists && in_array(
                    $targetInterviewExists->status,
                    ['scheduled', 'rescheduled', 'in_progress', 'completed'],
                    true
                );

                if (! $targetInterviewExists) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
                            422,
                            'Schedule an interview for this stage before moving the candidate.',
                            [
                                'action_required' => 'schedule_interview',

                                'candidate_pipeline_mapping_id' => $mapping->id,

                                'pipeline_stage_id' => $targetStage->id,

                                'pipeline_stage_name' => $targetStage->name,
                            ]
                        ),
                        422
                    );
                }
            }

            if (
                $targetStage
                    ->is_rejection_stage
                &&
                $currentInterview
                &&
                $currentInterview->result !==
                    'rejected'
            ) {
                DB::rollBack();

                return response()->json(
                    $moveResponse(
                        422,
                        'Candidate can be moved to the rejection stage only after a rejected interview result.',
                        null
                    ),
                    422
                );
            }

            // Current offer stage completion validation.
            $currentOffer = $currentStage ? $mapping->offers()
                ->where('pipeline_stage_id', $currentStage->id)
                ->latest('id')->first() : null;

            if ($currentStage && ($currentOffer || $currentStage->is_offer_stage || $currentStage->requires_offer_completion)) {

                if (
                    ($currentStage->is_required || $currentOffer)
                    && (
                        ! $currentOffer
                        || $currentOffer->status !== 'completed'
                        || $currentOffer->result !== 'accepted'
                    )
                ) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
                            422,
                            'Complete and accept the current stage offer before moving the candidate.',
                            [
                                'action_required' => $currentOffer
                                    ? 'complete_offer'
                                    : 'create_offer',

                                'candidate_pipeline_mapping_id' => $mapping->id,

                                'pipeline_stage_id' => $currentStage->id,

                                'pipeline_stage_name' => $currentStage->name,
                            ]
                        ),
                        422
                    );
                }
            }
            /*
|--------------------------------------------------------------------------
| Target Offer Stage Validation
|--------------------------------------------------------------------------
*/

            if ($targetStage->is_offer_stage || $targetStage->requires_offer_completion) {

                $targetOfferExists = $mapping->offers()
                    ->where('pipeline_stage_id', $targetStage->id)
                    ->exists();

                if (! $targetOfferExists) {

                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
                            422,
                            'Create an offer for this stage before moving the candidate.',
                            [
                                'action_required' => 'create_offer',

                                'candidate_pipeline_mapping_id' => $mapping->id,

                                'pipeline_stage_id' => $targetStage->id,

                                'pipeline_stage_name' => $targetStage->name,
                            ]
                        ),
                        422
                    );
                }
            }
            // Hired stage requires an accepted, sent offer.
            if ($targetStage->is_hired_stage) {

                $latestOffer = $mapping->offers()
                    ->orderByDesc('id')
                    ->first();

                if (
                    ! $latestOffer
                    || $latestOffer->status !== 'completed'
                    || $latestOffer->result !== 'accepted'
                ) {
                    DB::rollBack();

                    return response()->json(
                        $moveResponse(
                            422,
                            'Candidate offer must be accepted before hiring.',
                            [
                                'action_required' => 'offer_acceptance',
                                'candidate_pipeline_mapping_id' => $mapping->id,
                                'pipeline_stage_id' => $targetStage->id,
                                'pipeline_stage_name' => $targetStage->name,
                            ]
                        ),
                        422
                    );
                }
            }

            $fromStageId =
                $mapping
                    ->pipeline_stage_id;

            $fromStageName =
                $currentStage?->name;

            $mapping->update([
                'pipeline_stage_id' => $targetStage->id,

                'stage' => $targetStage->slug,

                'status' => 'active',
            ]);
            // Synchronize recruitment status.
            $mapping = CandidateRecruitmentStatusService::syncFromStage(
                $mapping,
                $targetStage,
                $user,
                $targetStage->is_rejection_stage
                    ? $mapping->recruitment_remarks
                    : null
            );

            CandidateActivityLogger::log(
                $mapping,
                'stage_moved',
                'Moved to '.
                    $targetStage->name,
                trim(
                    (
                        $fromStageName
                            ? 'Moved from '.
                                $fromStageName.
                                ' to '
                            : 'Moved to '
                    ).
                        $targetStage->name.
                        '.'
                ),
                [
                    'pipeline_stage_id' => $targetStage->id,

                    'from_stage_id' => $fromStageId,

                    'to_stage_id' => $targetStage->id,

                    'actor_id' => $user->id,

                    'subject_type' => 'pipeline_stage',

                    'subject_id' => $targetStage->id,

                    'metadata' => [
                        'from_stage_name' => $fromStageName,

                        'to_stage_name' => $targetStage->name,

                        'interview_id' => $currentInterview?->id,

                        'interview_result' => $currentInterview?->result,
                    ],
                ]
            );

            $auditFreshMapping = $mapping->fresh();
            $auditNewMapping = $this->candidatePipelineMappingAuditSnapshot($auditFreshMapping);
            $auditMappingChanges = $this->auditChangedFields(
                $auditOldMapping,
                $auditNewMapping
            );

            if (! empty($auditMappingChanges)) {
                AuditLogService::log(
                    module: 'candidate_pipeline_mappings',
                    entityType: 'candidate_pipeline_mapping',
                    entityId: $mapping->id,
                    action: 'stage_moved',
                    actor: $user,
                    data: [
                        'mapping' => $auditNewMapping,
                        'changed_fields' => $auditMappingChanges,
                        'from_stage_id' => $fromStageId,
                        'from_stage_name' => $fromStageName,
                        'to_stage_id' => $targetStage->id,
                        'to_stage_name' => $targetStage->name,
                        'owner_user_id' => (int) $mapping->created_by,
                        'edited_on_behalf_of' => $isSuperAdmin
                            &&
                            (int) $mapping->created_by !== (int) $user->id,
                    ],
                    organizationId: $organizationId
                );
            }

            DB::commit();

            $pipelineNotificationUserIds =
                $this->jobFlowNotificationUserIds(
                    $mapping,
                    $organizationId,
                    (int) $user->id
                );

            if (! empty($pipelineNotificationUserIds)) {
                AtsNotificationService::sendToUsers(
                    userIds: $pipelineNotificationUserIds,

                    module: 'pipeline',

                    process: 'candidate_stage_moved',

                    type: 'candidate_pipeline_stage_moved',

                    title: 'Candidate Pipeline Stage Updated',

                    message: 'Candidate moved from "'.
                        ($fromStageName ?: 'Previous Stage').
                        '" to "'.
                        $targetStage->name.
                        '".',

                    entityType: 'candidate_pipeline_mapping',

                    entityId: (int) $mapping->id,

                    data: [
                        'mapping_id' => (int) $mapping->id,

                        'candidate_source' => $mapping->candidate_source,

                        'candidate_id' => $mapping->candidate_id
                                ? (int) $mapping->candidate_id
                                : null,

                        'external_candidate_id' => $mapping->external_candidate_id
                                ? (int) $mapping->external_candidate_id
                                : null,

                        'job_id' => $mapping->job_id
                                ? (int) $mapping->job_id
                                : null,

                        'external_job_id' => $mapping->external_job_id
                                ? (int) $mapping->external_job_id
                                : null,

                        'job_source' => $mapping->job_source,

                        'pipeline_id' => (int) $mapping->pipeline_id,

                        'from_stage_id' => $fromStageId
                                ? (int) $fromStageId
                                : null,

                        'from_stage_name' => $fromStageName,

                        'to_stage_id' => (int) $targetStage->id,

                        'to_stage_name' => $targetStage->name,
                    ],

                    redirectData: [
                        'module' => 'pipeline',

                        'screen' => 'pipeline_board',

                        'mapping_id' => (int) $mapping->id,

                        'pipeline_id' => (int) $mapping->pipeline_id,

                        'pipeline_stage_id' => (int) $targetStage->id,

                        'job_id' => $mapping->job_id
                                ? (int) $mapping->job_id
                                : null,

                        'external_job_id' => $mapping->external_job_id
                                ? (int) $mapping->external_job_id
                                : null,

                        'job_source' => $mapping->job_source,
                    ],

                    organizationId: $organizationId,

                    createdBy: (int) $user->id
                );
            }
            $freshMapping = $mapping
                ->fresh()
                ->load([
                    'candidate',
                    'job',
                    'pipeline',
                    'pipelineStage',
                    'creator',
                    'interviews.pipelineStage',
                ]);

            $emailApprovalFlags = $this->emailApprovalStageFlags(
                $freshMapping,
                $targetStage
            );

            foreach ($emailApprovalFlags as $key => $value) {
                $freshMapping->setAttribute($key, $value);

                $freshMapping->pipelineStage->setAttribute(
                    $key,
                    $value
                );
            }

            return response()->json(
                $moveResponse(
                    200,
                    'Candidate moved successfully.',
                    $freshMapping
                ),
                200
            );

        } catch (Exception $e) {
            DB::rollBack();

            Log::error(
                'Candidate move pipeline error: '.
                    $e->getMessage(),
                [
                    'line' => $e->getLine(),

                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                $moveResponse(
                    500,
                    Config::get(
                        'api_messages.went_wrong'
                    ),
                    [
                        'error' => $e->getMessage(),

                        'line' => $e->getLine(),
                    ]
                ),
                500
            );
        }
    }

    public function getMissingRequiredStagesForMove(
        CandidatePipelineMapping $mapping,
        PipelineStage $targetStage
    ) {
        $stages = PipelineStage::query()
            ->where('pipeline_id', $mapping->pipeline_id)
            ->where('status', 'active')
            ->where('sort_order', '<', $targetStage->sort_order)
            ->orderBy('sort_order')
            ->get();

        $visitedStageIds = AtsCandidateActivity::query()
            ->where('candidate_pipeline_mapping_id', $mapping->id)
            ->whereNotNull('to_stage_id')
            ->pluck('to_stage_id')
            ->map(fn ($id) => (int) $id)
            ->push((int) $mapping->pipeline_stage_id)
            ->unique();

        $interviews = AtsInterview::query()
            ->where('candidate_pipeline_mapping_id', $mapping->id)
            ->whereIn('pipeline_stage_id', $stages->pluck('id'))
            ->orderByDesc('id')->get()->unique('pipeline_stage_id')
            ->keyBy('pipeline_stage_id');

        $offers = $mapping->offers()
            ->whereIn('pipeline_stage_id', $stages->pluck('id'))
            ->orderByDesc('id')->get()->unique('pipeline_stage_id')
            ->keyBy('pipeline_stage_id');

        $emailApprovals = AtsEmailApproval::query()
            ->where('candidate_pipeline_mapping_id', $mapping->id)
            ->where('pipeline_id', $mapping->pipeline_id)
            ->whereIn('pipeline_stage_id', $stages->pluck('id'))
            ->orderByDesc('id')->get()->unique('pipeline_stage_id')->keyBy('pipeline_stage_id');

        $bulkEmailApprovals = $this->bulkEmailApprovalQuery($mapping)
            ->whereHas('batch', function ($query) use ($stages) {
                $query->whereIn('pipeline_stage_id', $stages->pluck('id'));
            })
            ->with('batch')
            ->orderByDesc('id')
            ->get()
            ->unique(fn ($item) => (int) $item->batch->pipeline_stage_id)
            ->keyBy(fn ($item) => (int) $item->batch->pipeline_stage_id);

        return $stages->filter(function ($stage) use ($visitedStageIds, $interviews, $offers, $emailApprovals, $bulkEmailApprovals, $mapping) {
            if (in_array($mapping->job_source, ['ats_jobs_only', 'ats_posted_workassist_job'], true)
                && $this->isEmailApprovalStage($stage)) {
                $approval = $emailApprovals->get($stage->id)
                    ?? $bulkEmailApprovals->get($stage->id);
                if ($approval) {
                    if (! in_array($approval->status, ['completed', 'skipped'], true)) {
                        return true;
                    }
                } elseif ($stage->is_required
                    || (int) $stage->id === (int) $mapping->pipeline_stage_id) {
                    return true;
                }
            }

            $interview = $interviews->get($stage->id);
            $offer = $offers->get($stage->id);

            if ($interview || $stage->requires_interview_schedule || $stage->requires_interview_completion) {
                if ($interview || $stage->is_required) {
                    if (! $interview || $interview->status !== 'completed'
                        || ! in_array($interview->result, ['selected', 'next_round'], true)) {
                        return true;
                    }
                }
            }

            if ($offer || $stage->is_offer_stage || $stage->requires_offer_completion) {
                if ($offer || $stage->is_required) {
                    if (! $offer || $offer->status !== 'completed' || $offer->result !== 'accepted') {
                        return true;
                    }
                }
            }

            if ($interview || $offer || (isset($approval) && $approval)) {
                return false;
            }

            return $stage->is_required && ! $visitedStageIds->contains((int) $stage->id);
        })->values();
    }

    private function isEmailApprovalStage(PipelineStage $stage): bool
    {
        return $stage->status === 'active' && ((bool) $stage->is_email_approval_stage || (bool) $stage->requires_email_approval || (bool) $stage->requires_email_approval_completion || $stage->slug === 'email_approval');
    }

    private function bulkEmailApprovalQuery(CandidatePipelineMapping $mapping)
    {
        return AtsEmailApprovalBatchItem::query()
            ->where('candidate_pipeline_mapping_id', $mapping->id)
            ->whereHas('batch', function ($query) use ($mapping) {
                $query->where('organization_id', $mapping->pipeline?->organization_id)
                    ->where('pipeline_id', $mapping->pipeline_id);
            });
    }

    private function findBulkEmailApproval(
        CandidatePipelineMapping $mapping,
        int $stageId
    ): ?AtsEmailApprovalBatchItem {
        return $this->bulkEmailApprovalQuery($mapping)
            ->whereHas('batch', function ($query) use ($stageId) {
                $query->where('pipeline_stage_id', $stageId);
            })
            ->with('batch')
            ->latest('id')
            ->first();
    }

    private function canManageBulkBoardApproval(CandidatePipelineMapping $mapping, ?User $user): bool
    {
        return $user !== null && (
            (int) $user->id === 1
            || (method_exists($user, 'hasRole') && $user->hasRole('super-admin'))
            || ($mapping->job !== null && (int) $mapping->job->recruiter_id === (int) $user->id)
        );
    }

    private function isBulkEmailApprovalOpen(AtsEmailApprovalBatchItem $item): bool
    {
        return in_array($item->status, ['pending', 'in_progress'], true)
            && in_array($item->batch->status, ['pending', 'in_progress'], true);
    }

    private function bulkEmailApprovalFlags(
        AtsEmailApprovalBatchItem $item,
        bool $canManageEmailApproval
    ): array {
        $status = $item->status;
        $completed = $status === 'completed';
        $skipped = $status === 'skipped';
        $rejected = $status === 'rejected';
        $required = (int) $item->batch->required_approval_count;

        return [
            'approval_mode' => 'bulk',
            'email_approval_id' => null,
            'batch_id' => (int) $item->batch_id,
            'batch_item_id' => (int) $item->id,
            'batch_status' => $item->batch->status,
            'show_popup' => false,
            'can_skip' => false,
            'can_send_email' => false,
            'is_email_approval_stage' => true,
            'requires_email_approval' => $canManageEmailApproval && $this->isBulkEmailApprovalOpen($item),
            'requires_email_approval_completion' => ! $completed && ! $skipped,
            'email_approval_status' => $status,
            'is_email_approval_completed' => $completed,
            'is_email_approval_rejected' => $rejected,
            'is_email_approval_skipped' => $skipped,
            'is_approval_condition_met' => ! $skipped && ! $rejected
                && ($completed || ($required > 0 && (int) $item->approved_count >= $required)),
        ];
    }

    private function formatBulkBoardEmailApproval(
        CandidatePipelineMapping $mapping,
        PipelineStage $stage,
        AtsEmailApprovalBatchItem $item,
        bool $canManageEmailApproval,
        $pipelineRecordsById
    ): array {
        $flags = $this->bulkEmailApprovalFlags($item, $canManageEmailApproval);
        $current = (int) $mapping->pipeline_stage_id === (int) $stage->id;
        $active = $mapping->status === 'active' && ! $mapping->is_process_completed;
        $editable = $canManageEmailApproval && $current && $active
            && $stage->status === 'active' && $this->isBulkEmailApprovalOpen($item);

        $canMoveNext = false;
        if ($canManageEmailApproval && $current && $active
            && ($flags['is_email_approval_completed'] || $flags['is_email_approval_skipped'])) {
            $nextStage = $pipelineRecordsById
                ->get((int) $mapping->pipeline_id)
                ?->stages->where('status', 'active')
                ->filter(fn ($next) => $next->sort_order > $stage->sort_order)
                ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                ->first();

            $canMoveNext = $nextStage
                && ! $nextStage->is_hired_stage
                && ! $nextStage->is_rejection_stage
                && CandidateRecruitmentStatusService::getStageRequirements($mapping, $stage)['is_allowed']
                && CandidateRecruitmentStatusService::getStageRequirements($mapping, $nextStage, false)['is_allowed']
                && $this->getMissingRequiredStagesForMove($mapping, $nextStage)->isEmpty();
        }

        return array_merge($flags, [
            'pipeline_stage_id' => $stage->id,
            'status' => $item->status,
            'is_required' => (bool) $stage->is_required,
            'is_current_stage' => $current,
            'is_email_approval_started' => ! $flags['is_email_approval_skipped'],
            'show_popup' => false,
            'show_manage_popup' => $editable,
            'can_skip' => false,
            'can_continue' => $editable,
            'can_send_email' => false,
            'can_mark_completed' => false,
            'can_move_to_next_stage' => $canMoveNext,
            'total_recipients' => (int) $item->batch->recipients_count,
            'required_approval_count' => (int) $item->batch->required_approval_count,
            'approval_condition_type' => 'minimum_approvals',
            'mandatory_approval_count' => 0,
            'mandatory_approved_count' => 0,
            'mandatory_pending_count' => 0,
            'mandatory_rejected_count' => 0,
            'approved_count' => (int) $item->approved_count,
            'rejected_count' => (int) $item->rejected_count,
            'pending_count' => (int) $item->pending_count,
            'validity_days' => (int) $item->batch->validity_days,
        ]);
    }

    private function emailApprovalStageFlags(
        CandidatePipelineMapping $mapping,
        PipelineStage $stage
    ): array {
        $isEmailApprovalStage =
            $this->isEmailApprovalStage($stage)
            && in_array(
                $mapping->job_source,
                ['ats_jobs_only', 'ats_posted_workassist_job'],
                true
            );

        $approval = null;
        $isFinalized = false;

        if ($isEmailApprovalStage) {
            $approval = AtsEmailApproval::query()
                ->with('recipients')
                ->where(
                    'candidate_pipeline_mapping_id',
                    $mapping->id
                )
                ->where('pipeline_id', $mapping->pipeline_id)
                ->where('pipeline_stage_id', $stage->id)
                ->latest('id')
                ->first();

            if (! $approval && ($bulkApproval = $this->findBulkEmailApproval($mapping, (int) $stage->id))) {
                return $this->bulkEmailApprovalFlags(
                    $bulkApproval,
                    $this->canManageBulkBoardApproval($mapping, request()->user())
                );
            }

            $isFinalized = $approval && in_array(
                $approval->status,
                ['completed', 'skipped', 'rejected'],
                true
            );
        }

        $status = $approval?->status ?? ($isEmailApprovalStage ? 'not_started' : null);
        $recipients = $approval?->recipients ?? collect();
        $mandatoryRecipients = $recipients->where('mandatory_approval', 1);
        $mandatoryCount = $mandatoryRecipients->count();
        $allEmailsSent = $recipients->isNotEmpty()
            && $recipients->every(fn ($recipient) => (int) $recipient->send_count > 0);

        $conditionMet = $approval !== null && ! in_array($status, ['skipped', 'rejected'], true)
            && $recipients->isNotEmpty()
            && ($mandatoryCount > 0
                ? $mandatoryRecipients->where('status', 'approved')->count() === $mandatoryCount
                : $allEmailsSent);

        return [
            'is_email_approval_stage' => $isEmailApprovalStage,

            'requires_email_approval' => $isEmailApprovalStage && ! $isFinalized,

            'requires_email_approval_completion' => $isEmailApprovalStage && ! $isFinalized,

            'email_approval_status' => $status,
            'is_email_approval_completed' => $status === 'completed',
            'is_email_approval_rejected' => $status === 'rejected'
                || (! $isFinalized && $mandatoryRecipients->where('status', 'rejected')->isNotEmpty()),
            'is_email_approval_skipped' => $status === 'skipped',
            'is_approval_condition_met' => $conditionMet,
        ];
    }

    private function candidateStageProcessFlags(CandidatePipelineMapping $mapping, PipelineStage $stage): array
    {
        $interviewStarted = $mapping->interviews->contains(
            fn ($interview) => (int) $interview->pipeline_stage_id === (int) $stage->id
        );
        $offerStarted = $mapping->offers->contains(
            fn ($offer) => (int) $offer->pipeline_stage_id === (int) $stage->id
        );

        return array_merge([
            'requires_interview_schedule' => $interviewStarted,
            'requires_interview_completion' => $interviewStarted,
            'requires_offer_completion' => $offerStarted,
            'is_interview_stage' => (bool) ($stage->requires_interview_schedule || $stage->requires_interview_completion || $interviewStarted),
        ], $this->emailApprovalStageFlags($mapping, $stage));
    }

    private function formatPipeline($pipeline)
    {
        $stageLocks = $this->getPipelineStageLocks(
            (int) $pipeline->id
        );

        $lockedStageIds = $stageLocks['locked_stage_ids'];

        return [
            'id' => $pipeline->id,
            'organization_id' => $pipeline->organization_id,
            'company_id' => $pipeline->company_id,

            'company_name' => $pipeline->company_id !== null
                && (int) $pipeline->company_id === 0
                    ? 'Way To Go'
                    : $pipeline->company?->company_name,

            'created_by' => $pipeline->created_by,

            'created_by_name' => $pipeline->creator
                ? trim(($pipeline->creator->first_name ?? '').' '.($pipeline->creator->last_name ?? ''))
                : null,

            'name' => $pipeline->name,
            'description' => $pipeline->description,
            'is_default' => (bool) $pipeline->getRawOriginal('is_default'),
            'status' => $pipeline->status,

            'jobs_count' => $pipeline->jobs_count
                ?? $pipeline->jobPipelineMappings()->where('status', 'active')->count(),

            'candidates_count' => $pipeline->candidates_count
                ?? $pipeline->candidateMappings()->where('status', 'active')->count(),

            'stages_count' => $pipeline->stages_count
                ?? $pipeline->stages()->where('status', 'active')->count(),

            'last_updated' => $pipeline->updated_at,

            'last_updated_display' => $pipeline->updated_at
                ? \Carbon\Carbon::parse($pipeline->updated_at)->format('M d, Y')
                : null,

            'stages' => $pipeline->stages
                ->where('status', 'active')
                ->sortBy('sort_order')
                ->values()
                ->map(function ($stage) use ($lockedStageIds) {

                    $isLocked = in_array(
                        (int) $stage->id,
                        $lockedStageIds,
                        true
                    );

                    return [
                        'id' => $stage->id,
                        'name' => $stage->name,
                        'slug' => $stage->slug,
                        'sort_order' => $stage->sort_order,

                        'is_required' => $stage->is_required,

                        'requires_email_approval' => (bool) $stage->requires_email_approval,

                        'requires_interview_schedule' => $stage->requires_interview_schedule,

                        'requires_interview_completion' => $stage->requires_interview_completion,

                        'is_rejection_stage' => $stage->is_rejection_stage,

                        'is_hired_stage' => $stage->is_hired_stage,

                        'is_offer_stage' => $stage->is_offer_stage,

                        'requires_offer_completion' => (bool) $stage->requires_offer_completion,

                        'status' => $stage->status,

                        'is_locked' => $isLocked,
                        'can_update' => ! $isLocked,
                        'can_remove' => ! $isLocked,
                        'can_reorder' => ! $isLocked,
                    ];
                }),
        ];
    }

    public function jobTracking(Request $request, $job_id)
    {
        try {

            /*
            |--------------------------------------------------------------------------
            | Logged In User
            |--------------------------------------------------------------------------
            */

            $user = $request->user();

            $organizationId =
                $user->organization_id
                ?? 1;

            /*
            |--------------------------------------------------------------------------
            | Validation
            |--------------------------------------------------------------------------
            */

            $validator = Validator::make(
                array_merge(
                    $request->all(),
                    [
                        'job_id' => $job_id,
                    ]
                ),
                [
                    'job_id' => [
                        'required',
                        'integer',
                        'exists:ats_job_basic_details,id',
                    ],

                    'search' => [
                        'nullable',
                        'string',
                        'max:255',
                    ],

                    'pipeline_stage_id' => [
                        'nullable',
                        'integer',
                    ],

                    'stage_id' => [
                        'nullable',
                        'integer',
                    ],

                    'status' => [
                        'nullable',
                        'string',
                    ],

                    'candidate_source' => [
                        'nullable',
                        'in:ats_candidate,workassist_candidate',
                    ],

                    'sort_by' => [
                        'nullable',
                        'in:last_updated,new_to_old,old_to_new,a_to_z,z_to_a',
                    ],

                    'page' => [
                        'nullable',
                        'integer',
                        'min:1',
                    ],

                    'per_page' => [
                        'nullable',
                        'integer',
                        'min:1',
                        'max:100',
                    ],
                ]
            );

            if ($validator->fails()) {

                return response()->json(
                    data_res(
                        201,
                        Config::get('api_messages.invalid'),
                        $validator->errors()
                    ),
                    201
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Stage ID Alias
            |--------------------------------------------------------------------------
            |
            | Existing pipeline_stage_id flow remains unchanged.
            | stage_id is only an additional request alias.
            |
            */

            if (
                $request->filled('stage_id')
                &&
                ! $request->filled('pipeline_stage_id')
            ) {
                $request->merge([
                    'pipeline_stage_id' => (int) $request->stage_id,
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Get Job
            |--------------------------------------------------------------------------
            */

            $job =
                JobBasicDetail::query()
                    ->where(
                        'id',
                        $job_id
                    )
                    // ->where(
                    //     'organization_id',
                    //     $organizationId
                    // )
                    ->first();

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
            | Super Admin
            |--------------------------------------------------------------------------
            */

            $isSuperAdmin =
                (int) $user->id === 1
                ||
                $user->hasRole('super-admin');

            /*
            |--------------------------------------------------------------------------
            | Job Permission
            |--------------------------------------------------------------------------
            |
            | Existing job permissions remain independent.
            |
            |--------------------------------------------------------------------------
            */

            $isJobCreator =
                (int) $job->recruiter_id ===
                (int) $user->id;

            $hasJobResponsibility =
                AtsJobInternalRecruiterResponsibility::query()
                    ->where(
                        'job_basic_detail_id',
                        $job->id
                    )
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->exists();

            $hasVisibility =
                AtsJobVisibilityUser::query()
                    ->where(
                        'job_basic_detail_id',
                        $job->id
                    )
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->exists();

            if (
                ! $isSuperAdmin
                &&
                ! $isJobCreator
                &&
                ! $hasJobResponsibility
                &&
                ! $hasVisibility
            ) {

                return response()->json(
                    data_res(
                        403,
                        'You are not authorized to view this job tracking.',
                        null
                    ),
                    403
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve Job Source
            |--------------------------------------------------------------------------
            */

            $workassistMapping =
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

            $jobSource =
                $workassistMapping
                    ? 'ats_posted_workassist_job'
                    : 'ats_jobs_only';

            $externalJobId =
                $workassistMapping
                    ? (int) $workassistMapping->external_job_id
                    : null;

            /*
            |--------------------------------------------------------------------------
            | Job Pipeline Mapping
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
                        $jobSource
                    )
                    ->where(
                        'status',
                        true
                    )
                    ->with([
                        'pipeline',
                    ])
                    ->first();

            if (! $jobPipelineMapping) {

                return response()->json(
                    data_res(
                        404,
                        'No active pipeline is aligned with this job.',
                        [
                            'job_id' => (int) $job->id,

                            'job_source' => $jobSource,
                        ]
                    ),
                    404
                );
            }

            $pipeline =
                $jobPipelineMapping->pipeline;

            if (! $pipeline) {

                return response()->json(
                    data_res(
                        404,
                        'Pipeline not found.',
                        null
                    ),
                    404
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Pipeline Stages
            |--------------------------------------------------------------------------
            */

            $stages =
                PipelineStage::query()
                    ->where(
                        'pipeline_id',
                        $pipeline->id
                    )
                    ->where(
                        'status',
                        true
                    )
                    ->orderBy(
                        'sort_order',
                        'asc'
                    )
                    ->get();

            /*
            |--------------------------------------------------------------------------
            | Base Candidate Pipeline Query
            |--------------------------------------------------------------------------
            */

            $baseMappingQuery =
                CandidatePipelineMapping::query()
                    ->where(
                        'pipeline_id',
                        $pipeline->id
                    )
                    ->where(
                        'job_id',
                        $job->id
                    );

            /*
            |--------------------------------------------------------------------------
            | Overall Master Base Query
            |--------------------------------------------------------------------------
            |
            | Master data must always come from the complete job/pipeline data set.
            | It must not depend on page size or currently selected filters.
            |
            */

            $masterBaseMappingQuery =
                clone $baseMappingQuery;

            /*
            |--------------------------------------------------------------------------
            | Candidate Source Filter
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled(
                    'candidate_source'
                )
            ) {

                $baseMappingQuery->where(
                    'candidate_source',
                    $request->candidate_source
                );
            }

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

                $baseMappingQuery->where(
                    'status',
                    $request->status
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Stage Counts
            |--------------------------------------------------------------------------
            |
            | Counts intentionally do NOT use pipeline_stage_id filter.
            | Otherwise clicking one tab would make all other stage counts zero.
            |
            |--------------------------------------------------------------------------
            */

            $stageCounts =
                (clone $baseMappingQuery)
                    ->selectRaw(
                        'pipeline_stage_id, COUNT(*) as total'
                    )
                    ->groupBy(
                        'pipeline_stage_id'
                    )
                    ->pluck(
                        'total',
                        'pipeline_stage_id'
                    );

            $totalCandidates =
                (clone $baseMappingQuery)
                    ->count();

            /*
            |--------------------------------------------------------------------------
            | Stage Master + Overview
            |--------------------------------------------------------------------------
            */

            $stageMasterData =
                $stages
                    ->map(
                        function ($stage) use ($stageCounts) {

                            return [
                                'id' => (int) $stage->id,

                                'name' => $stage->name,

                                'slug' => $stage->slug,

                                'sort_order' => (int) $stage->sort_order,

                                'is_required' => (bool) $stage->is_required,

                                'candidate_count' => (int) (
                                    $stageCounts[
                                        $stage->id
                                    ]
                                    ?? 0
                                ),
                            ];
                        }
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Candidate Listing Query
            |--------------------------------------------------------------------------
            */

            $candidateMappingQuery =
                clone $baseMappingQuery;

            /*
            |--------------------------------------------------------------------------
            | Stage Filter
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled(
                    'pipeline_stage_id'
                )
            ) {

                $validStage =
                    $stages
                        ->firstWhere(
                            'id',
                            (int) $request->pipeline_stage_id
                        );

                if (! $validStage) {

                    return response()->json(
                        data_res(
                            422,
                            'Selected stage does not belong to this job pipeline.',
                            [
                                'pipeline_stage_id' => (int) $request->pipeline_stage_id,
                            ]
                        ),
                        422
                    );
                }

                $candidateMappingQuery
                    ->where(
                        'pipeline_stage_id',
                        $request->pipeline_stage_id
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Search
            |--------------------------------------------------------------------------
            |
            | ATS candidates can be searched directly.
            | Workassist candidate search is handled after details are fetched.
            |
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled(
                    'search'
                )
            ) {

                $search =
                    trim(
                        $request->search
                    );

                $atsCandidateIds =
                    Candidate::query()
                        ->where(
                            'organization_id',
                            $organizationId
                        )
                        ->where(
                            function ($query) use ($search) {

                                $query
                                    ->where(
                                        'full_name',
                                        'LIKE',
                                        '%'.$search.'%'
                                    )
                                    ->orWhere(
                                        'email',
                                        'LIKE',
                                        '%'.$search.'%'
                                    )
                                    ->orWhere(
                                        'mobile_number',
                                        'LIKE',
                                        '%'.$search.'%'
                                    );
                            }
                        )
                        ->pluck(
                            'id'
                        )
                        ->toArray();

                /*
                |--------------------------------------------------------------------------
                | Keep ATS matching here.
                | Workassist search will be additionally handled from fetched details.
                |--------------------------------------------------------------------------
                */

                $candidateMappingQuery
                    ->where(
                        function ($query) use ($atsCandidateIds) {

                            $query
                                ->where(
                                    function ($atsQuery) use ($atsCandidateIds) {

                                        $atsQuery
                                            ->where(
                                                'candidate_source',
                                                'ats_candidate'
                                            )
                                            ->whereIn(
                                                'candidate_id',
                                                $atsCandidateIds
                                            );
                                    }
                                )
                                ->orWhere(
                                    'candidate_source',
                                    'workassist_candidate'
                                );
                        }
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Sort
            |--------------------------------------------------------------------------
            */

            switch (
                $request->input(
                    'sort_by',
                    'last_updated'
                )
            ) {

                case 'old_to_new':

                    $candidateMappingQuery
                        ->orderBy(
                            'updated_at',
                            'asc'
                        );

                    break;

                case 'new_to_old':
                case 'last_updated':

                    $candidateMappingQuery
                        ->orderBy(
                            'updated_at',
                            'desc'
                        );

                    break;

                default:

                    $candidateMappingQuery
                        ->orderBy(
                            'updated_at',
                            'desc'
                        );

                    break;
            }

            /*
            |--------------------------------------------------------------------------
            | Get Mappings
            |--------------------------------------------------------------------------
            |
            | We resolve candidate details before manual pagination so ATS and
            | Workassist candidates can be handled in one combined response.
            |
            |--------------------------------------------------------------------------
            */
            $candidateMappings =
                $candidateMappingQuery
                    ->with([
                        'recruitmentStatusUpdatedBy:id,first_name,last_name',
                    ])
                    ->get();

            /*
            |--------------------------------------------------------------------------
            | ATS Candidate IDs
            |--------------------------------------------------------------------------
            */

            $atsCandidateIds =
                $candidateMappings
                    ->where(
                        'candidate_source',
                        'ats_candidate'
                    )
                    ->pluck(
                        'candidate_id'
                    )
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

            /*
            |--------------------------------------------------------------------------
            | ATS Candidates
            |--------------------------------------------------------------------------
            */

            $atsCandidates =
                Candidate::query()
                    ->whereIn(
                        'id',
                        $atsCandidateIds
                    )
                    ->get()
                    ->keyBy(
                        'id'
                    );

            /*
            |--------------------------------------------------------------------------
            | Workassist Candidate IDs
            |--------------------------------------------------------------------------
            */

            $workassistCandidateIds =
                $candidateMappings
                    ->where(
                        'candidate_source',
                        'workassist_candidate'
                    )
                    ->pluck(
                        'external_candidate_id'
                    )
                    ->filter()
                    ->map(
                        fn ($id) => (int) $id
                    )
                    ->unique()
                    ->values()
                    ->all();

            /*
            |--------------------------------------------------------------------------
            | Workassist Candidate Details
            |--------------------------------------------------------------------------
            */

            $workassistCandidates =
                collect();

            if (
                ! empty(
                    $workassistCandidateIds
                )
            ) {

                try {

                    $response =
                        Http::withHeaders([
                            'authkey' => env(
                                'WORKASSIST_ATS_AUTH_KEY',
                                'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                            ),

                            'Accept' => 'application/json',
                        ])
                            ->post(
                                'https://dev-api.workassist.tech/api/v1/ats/job-seekers-details',
                                [
                                    'job_seeker_ids' => $workassistCandidateIds,
                                ]
                            );

                    if (
                        $response->successful()
                    ) {

                        $responseData =
                            $response->json();

                        $workassistRows =
                            data_get(
                                $responseData,
                                'data',
                                []
                            );

                        /*
                        |--------------------------------------------------------------------------
                        | Support data array / candidates array / job_seekers array
                        |--------------------------------------------------------------------------
                        */

                        if (
                            isset(
                                $workassistRows[
                                    'candidates'
                                ]
                            )
                        ) {

                            $workassistRows =
                                $workassistRows[
                                    'candidates'
                                ];
                        }

                        if (
                            isset(
                                $workassistRows[
                                    'job_seekers'
                                ]
                            )
                        ) {

                            $workassistRows =
                                $workassistRows[
                                    'job_seekers'
                                ];
                        }

                        $workassistCandidates =
                            collect(
                                $workassistRows
                            )
                                ->keyBy(
                                    function ($candidate) {

                                        return (int) (
                                            $candidate['id']
                                            ??
                                            $candidate['job_seeker_id']
                                            ??
                                            0
                                        );
                                    }
                                );
                    }

                } catch (\Throwable $workassistException) {

                    Log::warning(
                        'Job tracking Workassist candidate details error: '.
                        $workassistException->getMessage()
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Stage Lookup
            |--------------------------------------------------------------------------
            */

            $stageLookup =
                $stages
                    ->keyBy(
                        'id'
                    );

            /*
            |--------------------------------------------------------------------------
            | User IDs For Owner / Last Updated By
            |--------------------------------------------------------------------------
            */

            $ownerIds =
                $candidateMappings
                    ->pluck(
                        'created_by'
                    )
                    ->filter()
                    ->map(
                        fn ($id) => (int) $id
                    )
                    ->unique()
                    ->values()
                    ->all();

            $owners =
                User::query()
                    ->whereIn(
                        'id',
                        $ownerIds
                    )
                    ->get([
                        'id',
                        'first_name',
                        'last_name',
                        'email',
                    ])
                    ->keyBy(
                        'id'
                    );

            /*
            |--------------------------------------------------------------------------
            | Build Candidate Rows
            |--------------------------------------------------------------------------
            */

            $candidateRows =
                $candidateMappings
                    ->map(
                        function ($mapping) use (
                            $atsCandidates,
                            $workassistCandidates,
                            $stageLookup,
                            $owners
                        ) {

                            $stage =
                                $stageLookup->get(
                                    $mapping->pipeline_stage_id
                                );

                            $owner =
                                $owners->get(
                                    $mapping->created_by
                                );

                            /*
                            |--------------------------------------------------------------------------
                            | Default Candidate Fields
                            |--------------------------------------------------------------------------
                            */

                            $name = null;
                            $email = null;
                            $mobileNumber = null;
                            $profileImage = null;
                            $experience = null;
                            $currentCtc = null;
                            $expectedCtc = null;
                            $location = null;

                            /*
                            |--------------------------------------------------------------------------
                            | ATS Candidate
                            |--------------------------------------------------------------------------
                            */

                            if (
                                $mapping->candidate_source ===
                                'ats_candidate'
                            ) {

                                $candidate =
                                    $atsCandidates->get(
                                        $mapping->candidate_id
                                    );

                                if ($candidate) {

                                    $name =
                                        $candidate->full_name;

                                    $email =
                                        $candidate->email;

                                    $mobileNumber =
                                        trim(
                                            (
                                                $candidate->mobile_country_code
                                                ?? ''
                                            )
                                            .
                                            ' '
                                            .
                                            (
                                                $candidate->mobile_number
                                                ?? ''
                                            )
                                        );

                                    $profileImage =
                                        $candidate->profile_image
                                        ?? null;

                                    $experience =
                                        $candidate->total_experience
                                        ?? null;

                                    $currentCtc =
                                        $candidate->current_ctc
                                        ?? null;

                                    $expectedCtc =
                                        $candidate->expected_ctc
                                        ?? null;

                                    $location =
                                        $candidate->current_location
                                        ?? null;
                                }
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Workassist Candidate
                            |--------------------------------------------------------------------------
                            */

                            if (
                                $mapping->candidate_source ===
                                'workassist_candidate'
                            ) {

                                $candidate =
                                    $workassistCandidates->get(
                                        (int) $mapping->external_candidate_id
                                    );

                                if ($candidate) {

                                    $name =
                                        $candidate['name']
                                        ??
                                        $candidate['full_name']
                                        ??
                                        null;

                                    $email =
                                        $candidate['email']
                                        ?? null;

                                    $mobileNumber =
                                        $candidate['mobile_number']
                                        ??
                                        $candidate['mobile']
                                        ??
                                        null;

                                    $profileImage =
                                        $candidate['profile_image']
                                        ??
                                        null;

                                    $experience =
                                        $candidate['experience']
                                        ??
                                        null;

                                    $currentCtc =
                                        $candidate['current_ctc']
                                        ??
                                        null;

                                    $expectedCtc =
                                        $candidate['expected_ctc']
                                        ??
                                        null;

                                    $location =
                                        $candidate['location']
                                        ??
                                        $candidate['current_location']
                                        ??
                                        null;
                                }
                            }

                            return [
                                'mapping_id' => (int) $mapping->id,

                                'candidate_id' => $mapping->candidate_source ===
                                    'ats_candidate'
                                        ? (
                                            $mapping->candidate_id
                                                ? (int) $mapping->candidate_id
                                                : null
                                        )
                                        : (
                                            $mapping->external_candidate_id
                                                ? (int) $mapping->external_candidate_id
                                                : null
                                        ),

                                'candidate_source' => $mapping->candidate_source,

                                'is_ats_registered' => $mapping->candidate_source ===
                                    'ats_candidate',

                                'is_workassist_registered' => $mapping->candidate_source ===
                                    'workassist_candidate',

                                'name' => $name,

                                'email' => $email,

                                'mobile_number' => $mobileNumber,

                                'profile_image' => $profileImage,

                                'experience' => $experience,

                                'current_ctc' => $currentCtc,

                                'expected_ctc' => $expectedCtc,

                                'location' => $location,

                                'current_stage' => $stage
                                        ? [
                                            'id' => (int) $stage->id,

                                            'name' => $stage->name,

                                            'slug' => $stage->slug,

                                            'is_required' => (bool) $stage->is_required,

                                            'moved_on' => optional(
                                                $mapping->updated_at
                                            )->format(
                                                'Y-m-d H:i:s'
                                            ),
                                        ]
                                        : null,
                                'status' => $mapping->status,

                                ...CandidateRecruitmentStatusService::format($mapping),

                                'last_updated' => [
                                    'datetime' => optional(
                                        $mapping->updated_at
                                    )->format(
                                        'Y-m-d H:i:s'
                                    ),

                                    'date' => optional(
                                        $mapping->updated_at
                                    )->format(
                                        'd M Y'
                                    ),

                                    'time' => optional(
                                        $mapping->updated_at
                                    )->format(
                                        'h:i A'
                                    ),

                                    'by' => $owner
                                            ? trim(
                                                (
                                                    $owner->first_name
                                                    ?? ''
                                                )
                                                .
                                                ' '
                                                .
                                                (
                                                    $owner->last_name
                                                    ?? ''
                                                )
                                            )
                                            : null,
                                ],

                                'owner' => $owner
                                        ? [
                                            'id' => (int) $owner->id,

                                            'name' => trim(
                                                (
                                                    $owner->first_name
                                                    ?? ''
                                                )
                                                .
                                                ' '
                                                .
                                                (
                                                    $owner->last_name
                                                    ?? ''
                                                )
                                            ),

                                            'email' => $owner->email,
                                        ]
                                        : null,
                            ];
                        }
                    );

            /*
            |--------------------------------------------------------------------------
            | Workassist Search
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled(
                    'search'
                )
            ) {

                $search =
                    strtolower(
                        trim(
                            $request->search
                        )
                    );

                $candidateRows =
                    $candidateRows
                        ->filter(
                            function ($candidate) use ($search) {

                                return str_contains(
                                    strtolower(
                                        (string) (
                                            $candidate['name']
                                            ?? ''
                                        )
                                    ),
                                    $search
                                )
                                ||
                                str_contains(
                                    strtolower(
                                        (string) (
                                            $candidate['email']
                                            ?? ''
                                        )
                                    ),
                                    $search
                                )
                                ||
                                str_contains(
                                    strtolower(
                                        (string) (
                                            $candidate['mobile_number']
                                            ?? ''
                                        )
                                    ),
                                    $search
                                );
                            }
                        )
                        ->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Alphabetical Sort
            |--------------------------------------------------------------------------
            */

            if (
                $request->sort_by ===
                'a_to_z'
            ) {

                $candidateRows =
                    $candidateRows
                        ->sortBy(
                            fn ($candidate) => strtolower(
                                $candidate['name']
                                ?? ''
                            )
                        )
                        ->values();
            }

            if (
                $request->sort_by ===
                'z_to_a'
            ) {

                $candidateRows =
                    $candidateRows
                        ->sortByDesc(
                            fn ($candidate) => strtolower(
                                $candidate['name']
                                ?? ''
                            )
                        )
                        ->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Manual Pagination
            |--------------------------------------------------------------------------
            */

            $page =
                max(
                    1,
                    (int) $request->input(
                        'page',
                        1
                    )
                );

            $perPage =
                min(
                    100,
                    max(
                        1,
                        (int) $request->input(
                            'per_page',
                            10
                        )
                    )
                );

            $filteredTotal =
                $candidateRows->count();

            $lastPage =
                max(
                    1,
                    (int) ceil(
                        $filteredTotal
                        /
                        $perPage
                    )
                );

            /*
            |--------------------------------------------------------------------------
            | Keep Requested Page In Valid Range
            |--------------------------------------------------------------------------
            */

            if (
                $page > $lastPage
                &&
                $filteredTotal > 0
            ) {
                $page = $lastPage;
            }

            $paginatedCandidates =
                $candidateRows
                    ->forPage(
                        $page,
                        $perPage
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Created By
            |--------------------------------------------------------------------------
            */

            $createdBy =
                User::query()
                    ->where(
                        'id',
                        $job->recruiter_id
                    )
                    ->first([
                        'id',
                        'first_name',
                        'last_name',
                        'email',
                    ]);

            /*
            |--------------------------------------------------------------------------
            | Status Master Data
            |--------------------------------------------------------------------------
            */

            $statusMaster =
                (clone $baseMappingQuery)
                    ->pluck(
                        'status'
                    )
                    ->filter()
                    ->unique()
                    ->values()
                    ->map(
                        function ($status) {

                            return [
                                'id' => $status,

                                'name' => ucfirst(
                                    str_replace(
                                        '_',
                                        ' ',
                                        $status
                                    )
                                ),
                            ];
                        }
                    );

            /*
            |--------------------------------------------------------------------------
            | Overall Unique Status Master
            |--------------------------------------------------------------------------
            |
            | Existing status master logic above is retained.
            | Final master is refreshed from the full unfiltered table data so it is
            | never limited by pagination or currently selected filters.
            |
            */

            $statusMaster =
                (clone $masterBaseMappingQuery)
                    ->pluck('status')
                    ->filter()
                    ->unique()
                    ->values()
                    ->map(
                        function ($status) {
                            return [
                                'id' => $status,
                                'name' => ucfirst(
                                    str_replace(
                                        '_',
                                        ' ',
                                        $status
                                    )
                                ),
                            ];
                        }
                    );

            /*
            |--------------------------------------------------------------------------
            | Candidate Source Master
            |--------------------------------------------------------------------------
            */

            $candidateSourceMaster = [
                [
                    'id' => 'ats_candidate',

                    'name' => 'ATS Candidate',
                ],

                [
                    'id' => 'workassist_candidate',

                    'name' => 'Workassist Candidate',
                ],
            ];

            /*
            |--------------------------------------------------------------------------
            | Sort Master
            |--------------------------------------------------------------------------
            */

            $sortMaster = [
                [
                    'id' => 'last_updated',

                    'name' => 'Last Updated',
                ],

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
            ];

            /*
            |--------------------------------------------------------------------------
            | Candidates Laravel Pagination Response
            |--------------------------------------------------------------------------
            |
            | Existing candidate/filter/master logic remains unchanged.
            | Only the candidate response is wrapped with Laravel paginator metadata
            | so it matches the Job List pagination structure including links.
            |
            |--------------------------------------------------------------------------
            */

            $candidatesPaginator =
                new LengthAwarePaginator(
                    $paginatedCandidates,
                    $filteredTotal,
                    $perPage,
                    $page,
                    [
                        'path' => $request->url(),

                        'query' => $request->except(
                            'page'
                        ),

                        'pageName' => 'page',
                    ]
                );

            $candidatesPaginationResponse =
                $candidatesPaginator
                    ->toArray();

            /*
            |--------------------------------------------------------------------------
            | Response
            |--------------------------------------------------------------------------
            */

            return response()->json(
                data_res(
                    200,
                    'Job tracking details retrieved successfully.',
                    [
                        /*
                        |--------------------------------------------------------------------------
                        | Job Details
                        |--------------------------------------------------------------------------
                        */

                        'job' => [
                            'id' => (int) $job->id,

                            'external_job_id' => $externalJobId,

                            'job_title' => $job->job_title,

                            'job_source' => $jobSource,

                            'created_on' => optional(
                                $job->created_at
                            )->format(
                                'Y-m-d H:i:s'
                            ),

                            'created_by' => $createdBy
                                    ? [
                                        'id' => (int) $createdBy->id,

                                        'name' => trim(
                                            (
                                                $createdBy->first_name
                                                ?? ''
                                            )
                                            .
                                            ' '
                                            .
                                            (
                                                $createdBy->last_name
                                                ?? ''
                                            )
                                        ),

                                        'email' => $createdBy->email,
                                    ]
                                    : null,
                        ],

                        /*
                    |--------------------------------------------------------------------------
                    | Pipeline
                    |--------------------------------------------------------------------------
                    */

                        'pipeline' => [
                            'mapping_id' => (int) $jobPipelineMapping->id,

                            'id' => (int) $pipeline->id,

                            'name' => $pipeline->name,

                            'status' => $pipeline->status,

                            'created_at' => $pipeline->created_at,

                            'total_stages' => $stages->count(),
                        ],

                        /*
                    |--------------------------------------------------------------------------
                    | Overview
                    |--------------------------------------------------------------------------
                    */

                        'overview' => [
                            'total_candidates' => (int) $totalCandidates,

                            'total_stages' => $stages->count(),
                        ],

                        /*
                    |--------------------------------------------------------------------------
                    | Master Data
                    |--------------------------------------------------------------------------
                    */

                        'master_data' => [
                            'stages' => $stageMasterData,

                            'statuses' => $statusMaster,

                            'candidate_sources' => $candidateSourceMaster,

                            'sort_by' => $sortMaster,
                        ],

                        /*
                    |--------------------------------------------------------------------------
                    | Candidates
                    |--------------------------------------------------------------------------
                    */

                        'candidates' => $candidatesPaginationResponse,
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'Job tracking details error: '.
                $e->getMessage(),
                [
                    'job_id' => $job_id,

                    'user_id' => $request->user()->id
                        ?? null,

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
                    [
                        'error' => $e->getMessage(),
                    ]
                ),
                500
            );
        }
    }

    private function pipelineJobs($pipelineId, $visibleUserIds)
    {
        return JobBasicDetail::select('id', 'job_title', 'slug', 'pipeline_id')
            ->whereIn('recruiter_id', $visibleUserIds)
            ->where('pipeline_id', $pipelineId)
            ->orderBy('job_title')
            ->get()
            ->map(function ($job) {
                return [
                    'id' => $job->id,
                    'name' => $job->job_title,
                    'slug' => $job->slug,
                    'pipeline_id' => $job->pipeline_id,
                ];
            });
    }

    private function pipelineAuditSnapshot(
        Pipeline $pipeline
    ): array {
        $pipeline->loadMissing('stages');

        return [
            'id' => (int) $pipeline->id,
            'organization_id' => (int) $pipeline->organization_id,
            'company_id' => $pipeline->company_id,
            'company_name' => $pipeline->company_name,
            'created_by' => (int) $pipeline->created_by,
            'name' => $pipeline->name,
            'description' => $pipeline->description,
            'is_default' => (bool) $pipeline->is_default,
            'status' => $pipeline->status,
            'stages' => $pipeline->stages
                ->sortBy('sort_order')
                ->values()
                ->map(function ($stage) {
                    return [
                        'id' => (int) $stage->id,
                        'name' => $stage->name,
                        'slug' => $stage->slug,
                        'sort_order' => (int) $stage->sort_order,
                        'is_required' => (bool) $stage->is_required,
                        'requires_email_approval' => (bool) $stage->requires_email_approval,
                        'requires_interview_schedule' => (bool) $stage->requires_interview_schedule,
                        'requires_interview_completion' => (bool) $stage->requires_interview_completion,
                        'is_rejection_stage' => (bool) $stage->is_rejection_stage,
                        'is_hired_stage' => (bool) $stage->is_hired_stage,
                        'is_offer_stage' => (bool) $stage->is_offer_stage,
                        'requires_offer_completion' => (bool) $stage->requires_offer_completion,
                        'status' => $stage->status,
                    ];
                })
                ->all(),
        ];
    }

    private function candidatePipelineMappingAuditSnapshot(
        CandidatePipelineMapping $mapping
    ): array {
        return [
            'id' => (int) $mapping->id,
            'candidate_source' => $mapping->candidate_source,
            'candidate_id' => $mapping->candidate_id ? (int) $mapping->candidate_id : null,
            'external_candidate_id' => $mapping->external_candidate_id ? (int) $mapping->external_candidate_id : null,
            'job_source' => $mapping->job_source,
            'job_id' => $mapping->job_id ? (int) $mapping->job_id : null,
            'external_job_id' => $mapping->external_job_id ? (int) $mapping->external_job_id : null,
            'pipeline_id' => (int) $mapping->pipeline_id,
            'pipeline_stage_id' => (int) $mapping->pipeline_stage_id,
            'stage' => $mapping->stage,
            'status' => $mapping->status,
            'created_by' => (int) $mapping->created_by,
        ];
    }

    private function auditChangedFields(
        array $oldData,
        array $newData
    ): array {
        $changedFields = [];

        foreach (array_unique(array_merge(array_keys($oldData), array_keys($newData))) as $key) {
            $oldValue = $oldData[$key] ?? null;
            $newValue = $newData[$key] ?? null;

            if ($oldValue !== $newValue) {
                $changedFields[$key] = [
                    'old' => $oldValue,
                    'new' => $newValue,
                ];
            }
        }

        return $changedFields;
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
