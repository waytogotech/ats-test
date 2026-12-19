<?php

namespace App\Http\Controllers\Api\Pipeline;

use App\Http\Controllers\Controller;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Candidates\AtsCandidateActivity;
use App\Models\Job\JobBasicDetail;
use App\Models\Job\AtsJobVisibilityUser;
use App\Models\Interview\AtsInterview;
use App\Services\CandidateActivityLogger;
use App\Services\AuditLogService;
use App\Services\AtsNotificationService;
use App\Models\Pipeline\JobPipelineMapping;
use App\Models\Pipeline\Pipeline;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;

class PipelineController extends Controller
{
  public function index(Request $request)
{
    try {
        $user = $request->user();
        $organizationId = $user->organization_id ?? 1;

        $query = Pipeline::with([
                'stages',
                'creator:id,first_name,last_name,email,mobile_number,status'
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

        $pipelines = $query->paginate($request->get('per_page', 10));

        $pipelines->getCollection()->transform(function ($pipeline) {
            return $this->formatPipeline($pipeline);
        });

        return response()->json(data_res(200, 'Pipelines fetched successfully.', [
            'filters' => [
                'search' => $request->search,
                'status' => $request->status,
                'sort_by' => $request->sort_by ?? 'new_to_old',
            ],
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
        Log::error('Pipeline list error: ' . $e->getMessage());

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
                'search' =>
                    'nullable|string|max:255',

                'job_id' =>
                    'nullable|integer|min:1',

                'page' =>
                    'nullable|integer|min:1',

                'per_page' =>
                    'nullable|integer|min:1|max:100',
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
                    fn ($jobId) =>
                        (int) $jobId
                )
                ->unique()
                ->values();

        /*
        |--------------------------------------------------------------------------
        | ATS Jobs
        |--------------------------------------------------------------------------
        */

        $atsJobs =
            JobBasicDetail::query()
                ->whereIn(
                    'id',
                    $atsJobIds
                )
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
                    fn ($jobId) =>
                        (int) $jobId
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
                        'authkey' =>
                            env(
                                'WORKASSIST_ATS_AUTH_KEY',
                                'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                            ),

                        'Accept' =>
                            'application/json',
                    ])
                        ->timeout(15)
                        ->post(
                            'https://dev-api.workassist.tech/api/v1/ats/job-status-details',
                            [
                                'external_job_ids' =>
                                    $externalJobIds,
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
                    'Pipeline usage Workassist job fetch failed: ' .
                    $e->getMessage(),
                    [
                        'pipeline_id' =>
                            $pipeline->id,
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
                    fn ($candidateId) =>
                        (int) $candidateId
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
                        'authkey' =>
                            env(
                                'WORKASSIST_ATS_AUTH_KEY',
                                'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                            ),

                        'Accept' =>
                            'application/json',
                    ])
                        ->timeout(15)
                        ->post(
                            'https://dev-api.workassist.tech/api/v1/ats/job-seekers-details',
                            [
                                'job_seeker_ids' =>
                                    $externalCandidateIds,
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
                    'Pipeline usage Workassist candidate fetch failed: ' .
                    $e->getMessage(),
                    [
                        'pipeline_id' =>
                            $pipeline->id,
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
                                'mapping_id' =>
                                    $mapping->id,

                                'candidate_id' =>
                                    null,

                                'external_candidate_id' =>
                                    $mapping
                                        ->external_candidate_id,

                                'candidate_source' =>
                                    $mapping
                                        ->candidate_source,

                                'name' =>
                                    data_get(
                                        $candidate,
                                        'full_name'
                                    )
                                    ?? data_get(
                                        $candidate,
                                        'name'
                                    )
                                    ?? 'Not Updated',

                                'email' =>
                                    data_get(
                                        $candidate,
                                        'email'
                                    )
                                    ?? 'Not Updated',

                                'mobile_number' =>
                                    data_get(
                                        $candidate,
                                        'mobile_number'
                                    )
                                    ?? data_get(
                                        $candidate,
                                        'mobile'
                                    )
                                    ?? 'Not Updated',

                                'pipeline_stage_id' =>
                                    $mapping
                                        ->pipeline_stage_id,

                                'stage' =>
                                    $mapping->pipelineStage
                                        ? [
                                            'id' =>
                                                $mapping
                                                    ->pipelineStage
                                                    ->id,

                                            'name' =>
                                                $mapping
                                                    ->pipelineStage
                                                    ->name,

                                            'slug' =>
                                                $mapping
                                                    ->pipelineStage
                                                    ->slug,
                                        ]
                                        : null,

                                'job_id' =>
                                    $mapping->job_id,

                                'external_job_id' =>
                                    $mapping
                                        ->external_job_id,

                                'job_source' =>
                                    $mapping
                                        ->job_source,
                            ];
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | ATS Candidate
                        |--------------------------------------------------------------------------
                        */

                        return [
                            'mapping_id' =>
                                $mapping->id,

                            'candidate_id' =>
                                $mapping
                                    ->candidate_id,

                            'external_candidate_id' =>
                                null,

                            'candidate_source' =>
                                $mapping
                                    ->candidate_source,

                            'name' =>
                                $mapping
                                    ->candidate
                                    ?->full_name
                                ?? 'Not Updated',

                            'email' =>
                                $mapping
                                    ->candidate
                                    ?->email
                                ?? 'Not Updated',

                            'mobile_number' =>
                                $mapping
                                    ->candidate
                                    ?->mobile_number
                                ?? 'Not Updated',

                            'pipeline_stage_id' =>
                                $mapping
                                    ->pipeline_stage_id,

                            'stage' =>
                                $mapping->pipelineStage
                                    ? [
                                        'id' =>
                                            $mapping
                                                ->pipelineStage
                                                ->id,

                                        'name' =>
                                            $mapping
                                                ->pipelineStage
                                                ->name,

                                        'slug' =>
                                            $mapping
                                                ->pipelineStage
                                                ->slug,
                                    ]
                                    : null,

                            'job_id' =>
                                $mapping
                                    ->job_id,

                            'external_job_id' =>
                                $mapping
                                    ->external_job_id,

                            'job_source' =>
                                $mapping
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

        $candidateMatchesSearch =
            function (
                array $candidate
            ) use (
                $search
            ): bool {
                if ($search === '') {
                    return true;
                }

                $searchValue =
                    mb_strtolower(
                        $search
                    );

                $candidateName =
                    mb_strtolower(
                        (string)
                        (
                            $candidate['name']
                            ?? ''
                        )
                    );

                $candidateEmail =
                    mb_strtolower(
                        (string)
                        (
                            $candidate['email']
                            ?? ''
                        )
                    );

                $candidateMobile =
                    mb_strtolower(
                        (string)
                        (
                            $candidate[
                                'mobile_number'
                            ]
                            ?? ''
                        )
                    );

                $candidateId =
                    mb_strtolower(
                        (string)
                        (
                            $candidate[
                                'candidate_id'
                            ]
                            ??
                            $candidate[
                                'external_candidate_id'
                            ]
                            ??
                            ''
                        )
                    );

                return
                    str_contains(
                        $candidateName,
                        $searchValue
                    )
                    ||
                    str_contains(
                        $candidateEmail,
                        $searchValue
                    )
                    ||
                    str_contains(
                        $candidateMobile,
                        $searchValue
                    )
                    ||
                    str_contains(
                        $candidateId,
                        $searchValue
                    );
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
                            $jobMatchesSearch =
                                true;
                        } else {
                            $searchValue =
                                mb_strtolower(
                                    $search
                                );

                            $jobTitleValue =
                                mb_strtolower(
                                    (string)
                                    $jobTitle
                                );

                            $jobIdValue =
                                mb_strtolower(
                                    (string)
                                    (
                                        $mapping->job_id
                                        ??
                                        $mapping->external_job_id
                                        ??
                                        ''
                                    )
                                );

                            $jobMatchesSearch =
                                str_contains(
                                    $jobTitleValue,
                                    $searchValue
                                )
                                ||
                                str_contains(
                                    $jobIdValue,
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
                                            'mapping_id' =>
                                                $candidate[
                                                    'mapping_id'
                                                ],

                                            'candidate_id' =>
                                                $candidate[
                                                    'candidate_id'
                                                ],

                                            'external_candidate_id' =>
                                                $candidate[
                                                    'external_candidate_id'
                                                ],

                                            'candidate_source' =>
                                                $candidate[
                                                    'candidate_source'
                                                ],

                                            'name' =>
                                                $candidate[
                                                    'name'
                                                ],

                                            'email' =>
                                                $candidate[
                                                    'email'
                                                ],

                                            'mobile_number' =>
                                                $candidate[
                                                    'mobile_number'
                                                ],

                                            'pipeline_stage_id' =>
                                                $candidate[
                                                    'pipeline_stage_id'
                                                ],

                                            'stage' =>
                                                $candidate[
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
                            'mapping_id' =>
                                $mapping->id,

                            'job_id' =>
                                $mapping->job_source ===
                                'workassist_job'
                                    ? null
                                    : $mapping->job_id,

                            'external_job_id' =>
                                $mapping
                                    ->external_job_id,

                            'job_source' =>
                                $mapping
                                    ->job_source,

                            'job_title' =>
                                $jobTitle,

                            'status' =>
                                $jobStatus,

                            'candidates_count' =>
                                $jobCandidates
                                    ->count(),

                            'matched_candidates_count' =>
                                $search === ''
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

                            'candidates' =>
                                $displayCandidates,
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
                        'id' =>
                            $pipeline->id,

                        'name' =>
                            $pipeline->name,

                        'description' =>
                            $pipeline
                                ->description,

                        'is_default' =>
                            (bool)
                            $pipeline
                                ->is_default,

                        'status' =>
                            $pipeline->status,
                    ],

                    'jobs_count' =>
                        $totalJobsCount,

                    'candidates_count' =>
                        $totalCandidatesCount,

                    'filtered_jobs_count' =>
                        $filteredJobsCount,

                    'filtered_candidates_count' =>
                        $filteredCandidatesCount,

                    /*
                    |--------------------------------------------------------------------------
                    | Paginated Jobs
                    |--------------------------------------------------------------------------
                    */

                    'jobs' => [
                        'current_page' =>
                            $page,

                        'data' =>
                            $paginatedJobs,

                        'from' =>
                            $from,

                        'last_page' =>
                            $lastPage,

                        'per_page' =>
                            $perPage,

                        'to' =>
                            $to,

                        'total' =>
                            $finalTotal,
                    ],
                ]
            ),
            200
        );

    } catch (Exception $e) {
        Log::error(
            'Pipeline usage details error: ' .
            $e->getMessage(),
            [
                'pipeline_id' =>
                    $id,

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

                    'line' =>
                        $e->getLine(),
                ]
            ),
            500
        );
    }
}

private function checkDuplicateStages(array $stages)
{
    $slugs = [];

    foreach ($stages as $stage) {
        $slug = Str::slug($stage['name'], '_');

        if (in_array($slug, $slugs)) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), [
                'stages' => ['Duplicate stage name found: ' . $stage['name']]
            ]), 201);
        }

        $slugs[] = $slug;
    }

    return null;
}

public function store(Request $request)
{
    DB::beginTransaction();

    try {
        $user = $request->user();
        $organizationId = $user->organization_id ?? 1;

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:50|unique:ats_pipelines,name,NULL,id,organization_id,' . $organizationId,
            'description' => 'nullable|string|max:150',
            'is_default' => 'nullable|boolean',
            'status' => 'nullable|in:active,inactive',

            'stages' => 'required|array|min:1',
            'stages.*.name' => 'required|string|max:100',
            'stages.*.is_required' => 'nullable|boolean',
            'stages.*.requires_interview_schedule' => 'nullable|boolean',
            'stages.*.requires_interview_completion' => 'nullable|boolean',
            'stages.*.is_rejection_stage' => 'nullable|boolean',
            'stages.*.is_hired_stage' => 'nullable|boolean',
            'stages.*.is_offer_stage' => 'nullable|boolean',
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

        $duplicateCheck = $this->checkDuplicateStages($request->stages);

        if ($duplicateCheck) {
            DB::rollBack();

            return $duplicateCheck;
        }

        $existingDefaultPipeline = Pipeline::where(
                'organization_id',
                $organizationId
            )
            ->where('is_default', true)
            ->first();

        $totalPipelines = Pipeline::where(
                'organization_id',
                $organizationId
            )
            ->count();

        $isDefault = $request->boolean('is_default');

        $message = 'Pipeline created successfully.';

        if ($totalPipelines == 0) {
            $isDefault = true;

            if (! $request->boolean('is_default')) {
                $message =
                    'Pipeline created successfully. This is your first pipeline, so it has been marked as default.';
            }
        } elseif (
            $request->boolean('is_default') &&
            $existingDefaultPipeline
        ) {
            Pipeline::where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'id',
                    $existingDefaultPipeline->id
                )
                ->update([
                    'is_default' => false,
                ]);

            $message =
                'Pipeline created successfully and marked as default. Previous default pipeline "' .
                $existingDefaultPipeline->name .
                '" has been marked as undefault.';
        }

        $pipeline = Pipeline::create([
            'organization_id' => $organizationId,
            'created_by' => $user->id,
            'name' => $request->name,
            'description' => $request->description,
            'is_default' => $isDefault,
            'status' => $request->status ?? 'active',
        ]);

        foreach (
            $request->stages as $index => $stageData
        ) {
            $stageStatus =
                $stageData['status'] ?? 'active';

            $isRequired =
                (bool) ($stageData['is_required'] ?? false);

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

                $requiresSchedule = false;

                $requiresCompletion = false;

                $isRejection = false;

                $isHired = false;

                $isOffer = false;
            }

            PipelineStage::create([
                'pipeline_id' => $pipeline->id,

                'name' =>
                    $stageData['name'],

                'slug' =>
                    Str::slug(
                        $stageData['name'],
                        '_'
                    ),

                'sort_order' =>
                    $index + 1,

                'is_required' =>
                    $isRequired,

                'requires_interview_schedule' =>
                    $requiresSchedule,

                'requires_interview_completion' =>
                    $requiresCompletion,

                'is_rejection_stage' =>
                    $isRejection,

                'is_hired_stage' =>
                    $isHired,

                'is_offer_stage' =>
                    $isOffer,

                'status' =>
                    $stageStatus,
            ]);
        }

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
            'Pipeline create error: ' .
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

        $pipeline = $pipelineQuery->first();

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

        $validator = Validator::make(
            $request->all(),
            [
                'name' =>
                    'required|string|max:50|unique:ats_pipelines,name,' .
                    $pipeline->id .
                    ',id,organization_id,' .
                    $organizationId,

                'description' =>
                    'nullable|string|max:150',

                'status' =>
                    'nullable|in:active,inactive',

                'is_default' =>
                    'nullable|boolean',

                'stages' =>
                    'required|array|min:1',

                'stages.*.id' =>
                    'nullable|exists:ats_pipeline_stages,id',

                'stages.*.name' =>
                    'required|string|max:100',

                'stages.*.is_required' =>
                    'nullable|boolean',

                'stages.*.requires_interview_schedule' =>
                    'nullable|boolean',

                'stages.*.requires_interview_completion' =>
                    'nullable|boolean',

                'stages.*.is_rejection_stage' =>
                    'nullable|boolean',

                'stages.*.is_hired_stage' =>
                    'nullable|boolean',

                'stages.*.is_offer_stage' =>
                    'nullable|boolean',

                'stages.*.status' =>
                    'nullable|in:active,inactive',

                'stages.*.sort_order' =>
                    'nullable|numeric',
            ]
        );

        $validator->after(
            function ($validator) use ($request) {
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
                            fn ($stage) =>
                                (bool) (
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
                            fn ($stage) =>
                                (bool) (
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

        if ($validator->fails()) {
            DB::rollBack();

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

        $duplicateCheck =
            $this->checkDuplicateStages(
                $request->stages
            );

        if ($duplicateCheck) {
            DB::rollBack();

            return $duplicateCheck;
        }

        $message =
            'Pipeline updated successfully.';

        /*
        |--------------------------------------------------------------------------
        | Default pipeline handling
        |--------------------------------------------------------------------------
        */

        if (
            $request->boolean(
                'is_default'
            )
        ) {
            $oldDefaultPipeline =
                Pipeline::where(
                    'organization_id',
                    $organizationId
                )
                    ->where(
                        'is_default',
                        true
                    )
                    ->where(
                        'id',
                        '!=',
                        $pipeline->id
                    )
                    ->first();

            Pipeline::where(
                'organization_id',
                $organizationId
            )
                ->where(
                    'id',
                    '!=',
                    $pipeline->id
                )
                ->update([
                    'is_default' => false,
                ]);

            $pipeline->is_default = true;

            if ($oldDefaultPipeline) {
                $message =
                    'Pipeline updated successfully. "' .
                    $pipeline->name .
                    '" has been marked as default. Previous default pipeline "' .
                    $oldDefaultPipeline->name .
                    '" has been marked as undefault.';
            } else {
                $message =
                    'Pipeline updated successfully and marked as default.';
            }
        } elseif (
            $request->has('is_default')
            &&
            ! $request->boolean('is_default')
        ) {
            $pipeline->is_default = false;
        }

        $pipeline->name =
            $request->name;

        $pipeline->description =
            $request->description;

        $pipeline->status =
            $request->status
            ?? $pipeline->status;

        $pipeline->save();

        $stageIds = [];

        foreach (
            $request->stages as
            $index => $stageData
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
                (bool) (
                    $stageData['is_required']
                    ?? false
                );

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

                $requiresSchedule = false;

                $requiresCompletion = false;

                $isRejection = false;

                $isHired = false;

                $isOffer = false;
            }

            $stagePayload = [
                'name' =>
                    $stageData['name'],

                'slug' =>
                    $slug,

                'sort_order' =>
                    $stageData[
                        'sort_order'
                    ]
                    ?? ($index + 1),

                'is_required' =>
                    $isRequired,

                'requires_interview_schedule' =>
                    $requiresSchedule,

                'requires_interview_completion' =>
                    $requiresCompletion,

                'is_rejection_stage' =>
                    $isRejection,

                'is_hired_stage' =>
                    $isHired,

                'is_offer_stage' =>
                    $isOffer,

                'status' =>
                    $stageStatus,
            ];

            $stage = null;

            if (
                ! empty(
                    $stageData['id']
                )
            ) {
                $stage =
                    PipelineStage::where(
                        'pipeline_id',
                        $pipeline->id
                    )
                        ->where(
                            'id',
                            $stageData['id']
                        )
                        ->first();
            }

            if (! $stage) {
                $stage =
                    PipelineStage::where(
                        'pipeline_id',
                        $pipeline->id
                    )
                        ->where(
                            'slug',
                            $slug
                        )
                        ->first();
            }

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
                                'pipeline_id' =>
                                    $pipeline->id,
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
                'status' =>
                    'inactive',

                'is_required' =>
                    false,

                'requires_interview_schedule' =>
                    false,

                'requires_interview_completion' =>
                    false,

                'is_rejection_stage' =>
                    false,

                'is_hired_stage' =>
                    false,

                'is_offer_stage' =>
                    false,
            ]);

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
                    'edited_on_behalf_of' =>
                        $isSuperAdmin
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
            'Pipeline update error: ' .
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

        $pipeline = $pipelineQuery->first();

        if (! $pipeline) {
            DB::rollBack();
            return response()->json(data_res(404, 'Pipeline not found.', null), 404);
        }

        $pipelineOwnerUserId = (int) $pipeline->created_by;

        $auditOldPipeline = $this->pipelineAuditSnapshot(
            $pipeline->fresh()->load('stages')
        );

        $oldDefaultPipeline = Pipeline::where('organization_id', $organizationId)
            ->where('is_default', true)
            ->first();

        if ($oldDefaultPipeline && $oldDefaultPipeline->id == $pipeline->id) {
            DB::rollBack();

            return response()->json(data_res(
                200,
                'This pipeline is already the default pipeline.',
                $this->formatPipeline($pipeline->load('stages', 'creator'))
            ), 200);
        }

        Pipeline::where('organization_id', $organizationId)
            ->update(['is_default' => false]);

        $pipeline->update(['is_default' => true]);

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
                    'edited_on_behalf_of' =>
                        $isSuperAdmin
                        &&
                        (int) $pipelineOwnerUserId !== (int) $user->id,
                ],
                organizationId: $organizationId
            );
        }

        DB::commit();

        $message = 'Default pipeline updated successfully.';

        if ($oldDefaultPipeline) {
            $message = 'Pipeline "' . $pipeline->name . '" has been marked as default. Previous default pipeline "' . $oldDefaultPipeline->name . '" has been marked as undefault.';
        }

        return response()->json(data_res(
            200,
            $message,
            $this->formatPipeline($pipeline->fresh()->load('stages', 'creator'))
        ), 200);

    } catch (Exception $e) {
        DB::rollBack();
        Log::error('Pipeline make default error: ' . $e->getMessage());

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
                'creator:id,first_name,last_name,email,mobile_number,status'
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
        Log::error('Pipeline show error: ' . $e->getMessage());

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

        $pipeline = $pipelineQuery->first();

        if (!$pipeline) {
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

            $activePipelineCount = Pipeline::where('organization_id', $organizationId)
                ->where('created_by', $pipelineOwnerUserId)
                ->where('status', 'active')
                ->count();

            if ($activePipelineCount <= 1) {

                DB::rollBack();

                return response()->json(
                    data_res(
                        201,
                        'At least one active pipeline is required.',
                        null
                    ),
                    201
                );
            }
        }

        $pipeline->update([
            'status' => $request->status,
        ]);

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
                    'edited_on_behalf_of' =>
                        $isSuperAdmin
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

        Log::error('Pipeline status update error: ' . $e->getMessage());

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
            'pipeline_id' => 'nullable|exists:ats_pipelines,id',
            'pipeline_stage_id' => 'nullable|exists:ats_pipeline_stages,id',
            'stage_id' => 'nullable|exists:ats_pipeline_stages,id',

            'job_source' => 'nullable|in:all,workassist_job,ats_posted_workassist_job,ats_jobs_only',
            'job_id' => 'nullable|numeric',

            'candidate_source' => 'nullable|in:all,ats_candidate,workassist_candidate',
            'search' => 'nullable|string|max:255',
            'status' => 'nullable|in:active,inactive,draft',
            'pipeline_status' => 'nullable|in:all,active,inactive',
            'group_by' => 'nullable|in:job,pipeline,stage',
            'view' => 'nullable|in:pipeline,list',
            'sort_by' => 'nullable|in:new_to_old,old_to_new,a_to_z,z_to_a',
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
        $selectedPipelineId = $request->pipeline_id;

        if (! $selectedPipelineId) {
            $selectedPipelineId = Pipeline::where('organization_id', $organizationId)
                ->where('is_default', true)
                ->where('status', 'active')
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
            'stages' => function ($q) {
                $q->orderBy('sort_order');
            }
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

        $mappingQuery = CandidatePipelineMapping::with([
            'candidate:id,organization_id,created_by,full_name,email,mobile_country_code,mobile_number,current_location,status,created_at',
            'candidate.creator:id,first_name,last_name,email,mobile_number',
            'candidate.professionalDetail:candidate_id,current_job_title,current_company,total_experience',
            'candidate.resumes:id,candidate_id,file_name,file_path',
            'job:id,job_title,slug',
            'pipeline:id,name,description,is_default,status',
            'pipelineStage:id,pipeline_id,name,slug,sort_order,is_required,requires_interview_schedule,requires_interview_completion,is_rejection_stage,is_hired_stage,is_offer_stage,status',
            'creator:id,first_name,last_name,email,mobile_number',
            'latestActivity.actor:id,first_name,last_name,email',
            'latestActivity.fromStage:id,name,slug',
            'latestActivity.toStage:id,name,slug',
            'activities.actor:id,first_name,last_name,email',
            'activities.fromStage:id,name,slug',
            'activities.toStage:id,name,slug',
        ])
            ->withCount('activities')
            ->whereIn('pipeline_id', $pipelineIdsForBoard)
            ->where('status', 'active');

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

        $mappingQuery->where(function ($q) use ($organizationId, $visibleUserIds, $request) {
            $q->where(function ($ats) use ($organizationId, $visibleUserIds, $request) {
                $ats->where('candidate_source', 'ats_candidate')
                    ->whereHas('candidate', function ($candidateQ) use ($organizationId, $visibleUserIds, $request) {
                        $candidateQ->where('organization_id', $organizationId)
                            ->whereIn('created_by', $visibleUserIds);

                        if ($request->filled('status')) {
                            $candidateQ->where('status', $request->status);
                        }

                        if ($request->filled('search')) {
                            $search = $request->search;

                            $candidateQ->where(function ($s) use ($search) {
                                $s->where('full_name', 'like', "%{$search}%")
                                    ->orWhere('email', 'like', "%{$search}%")
                                    ->orWhere('mobile_number', 'like', "%{$search}%")
                                    ->orWhereHas('professionalDetail', function ($p) use ($search) {
                                        $p->where('current_job_title', 'like', "%{$search}%")
                                            ->orWhere('current_company', 'like', "%{$search}%");
                                    });
                            });
                        }
                    });
            })
            ->orWhere(function ($wa) use ($request) {
                $wa->where('candidate_source', 'workassist_candidate');

                if ($request->filled('search')) {
                    $search = $request->search;

                    $wa->where(function ($s) use ($search) {
                        $s->where('external_candidate_id', 'like', "%{$search}%");
                    });
                }
            });
        });

        match ($request->sort_by ?? 'new_to_old') {
            'old_to_new' => $mappingQuery->oldest(),
            'a_to_z' => $mappingQuery->orderByRaw("COALESCE(candidate_id, external_candidate_id) ASC"),
            'z_to_a' => $mappingQuery->orderByRaw("COALESCE(candidate_id, external_candidate_id) DESC"),
            default => $mappingQuery->latest(),
        };

        $mappings = $mappingQuery->get();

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
                        . '|'
                        . $candidateKey
                        . '|'
                        . $approval->job_source
                        . '|'
                        . $jobKey;
                });
        }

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
                    'pipeline_description' => $pipe->description,
                    'pipeline_is_default' => $pipe->is_default,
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

        $formatCandidate = function ($mapping) use ($workassistCandidatesById, $workassistJobsById, $pipelineRecords, $cvApprovalsByKey, $isSuperAdmin, $organizationId) {
            $resume = $mapping->candidate?->resumes?->first();

            $waCandidate = $mapping->external_candidate_id
                ? $workassistCandidatesById->get($mapping->external_candidate_id)
                : null;

            $waJob = $mapping->external_job_id
                ? $workassistJobsById->get($mapping->external_job_id)
                : null;

            $candidatePipeline = $pipelineRecords->firstWhere('id', (int) $mapping->pipeline_id);

            $cvApprovalCandidateKey = $mapping->candidate_source === 'ats_candidate'
                ? (int) $mapping->candidate_id
                : (int) $mapping->external_candidate_id;

            $cvApprovalJobKey = $mapping->job_source === 'workassist_job'
                ? (int) $mapping->external_job_id
                : (int) $mapping->job_id;

            $cvApprovalKey = $mapping->candidate_source
                . '|'
                . $cvApprovalCandidateKey
                . '|'
                . $mapping->job_source
                . '|'
                . $cvApprovalJobKey;

            $cvApproval = $cvApprovalsByKey->get($cvApprovalKey);

            $pipelineStages = collect();

            if ($candidatePipeline) {
                $pipelineStages = $candidatePipeline->stages
                    ->filter(function ($stage) use ($candidatePipeline) {
                        return $candidatePipeline->status === 'inactive'
                            || $stage->status === 'active';
                    })
                    ->sortBy('sort_order')
                    ->values()
                    ->map(function ($stage) use ($mapping) {
                        return [
                            'id' => $stage->id,
                            'pipeline_id' => $stage->pipeline_id,
                            'name' => $stage->name,
                            'slug' => $stage->slug,
                            'sort_order' => $stage->sort_order,
                            'is_required' => $stage->is_required,
                            'requires_interview_schedule' => $stage->requires_interview_schedule,
                            'requires_interview_completion' => $stage->requires_interview_completion,
                            'is_rejection_stage' => $stage->is_rejection_stage,
                            'is_hired_stage' => $stage->is_hired_stage,
                            'is_offer_stage' => $stage->is_offer_stage,
                            'status' => $stage->status,
                            'mapping_id' => $mapping->id,
                            'is_current_stage' => (int) $stage->id === (int) $mapping->pipeline_stage_id,
                            'can_move' => (int) $stage->id !== (int) $mapping->pipeline_stage_id,
                        ];
                    });
            }

            $creator = $mapping->creator ? [
                'source' => 'ats',
                'id' => $mapping->creator->id,
                'name' => trim(($mapping->creator->first_name ?? '') . ' ' . ($mapping->creator->last_name ?? '')),
                'full_name' => trim(($mapping->creator->first_name ?? '') . ' ' . ($mapping->creator->last_name ?? '')),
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
                            'name' => trim(($activity->actor->first_name ?? '') . ' ' . ($activity->actor->last_name ?? '')),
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
                ],
                'mapping_id' => $mapping->id,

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
                    'name' => trim(($cvApproval->requester->first_name ?? '') . ' ' . ($cvApproval->requester->last_name ?? '')),
                    'email' => $cvApproval->requester->email,
                ] : null,
                'requested_at' => $cvApproval?->requested_at
                    ? $cvApproval->requested_at->format('Y-m-d H:i:s')
                    : null,
                'reviewed_by' => $cvApproval?->reviewer ? [
                    'id' => $cvApproval->reviewer->id,
                    'name' => trim(($cvApproval->reviewer->first_name ?? '') . ' ' . ($cvApproval->reviewer->last_name ?? '')),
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
                    ? ($waJob['job_title'] ?? ('Workassist Job #' . $mapping->external_job_id))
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
                    'id' => $mapping->pipelineStage->id,
                    'pipeline_id' => $mapping->pipelineStage->pipeline_id,
                    'name' => $mapping->pipelineStage->name,
                    'slug' => $mapping->pipelineStage->slug,
                    'sort_order' => $mapping->pipelineStage->sort_order,
                    'is_required' => $mapping->pipelineStage->is_required,
                    'requires_interview_schedule' => $mapping->pipelineStage->requires_interview_schedule,
                    'requires_interview_completion' => $mapping->pipelineStage->requires_interview_completion,
                    'is_rejection_stage' => $mapping->pipelineStage->is_rejection_stage,
                    'is_hired_stage' => $mapping->pipelineStage->is_hired_stage,
                    'is_offer_stage' => $mapping->pipelineStage->is_offer_stage,
                    'status' => $mapping->pipelineStage->status,
                ] : null,

                'pipeline_stages' => $pipelineStages,

                'stage_name' => $mapping->pipelineStage?->name,

                'activity_history_count' => (int) ($mapping->activities_count ?? 0),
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
                        ? trim(($mapping->latestActivity->actor->first_name ?? '') . ' ' . ($mapping->latestActivity->actor->last_name ?? ''))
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

                'audit_log' => $isSuperAdmin
                    ? AuditLogService::getEntityLog(
                        organizationId: $organizationId,
                        module: 'candidate_pipeline_mappings',
                        entityType: 'candidate_pipeline_mapping',
                        entityId: $mapping->id
                    )
                    : null,
            ];
        };

        $stages = $uniqueStages->map(function ($stageData) use ($mappings, $formatCandidate) {
            $stagePipelineStageIds = collect($stageData['pipeline_stages'])
                ->pluck('stage_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->toArray();

            $stageMappings = $mappings
                ->filter(function ($mapping) use ($stageData, $stagePipelineStageIds) {
                    return in_array((int) $mapping->pipeline_stage_id, $stagePipelineStageIds)
                        || $mapping->pipelineStage?->slug === $stageData['stage_slug'];
                })
                ->values();

            $thisWeekCount = $stageMappings->filter(function ($mapping) {
                return $mapping->created_at &&
                    Carbon::parse($mapping->created_at)->gte(now()->startOfWeek());
            })->count();

            return [
                'stage_key' => $stageData['stage_key'],
                'stage_name' => $stageData['stage_name'],
                'stage_slug' => $stageData['stage_slug'],
                'sort_order' => $stageData['sort_order'],
                'is_required' => $stageData['is_required'],
                'status' => $stageData['status'],

                'pipeline_stages' => $stageData['pipeline_stages'],

                'count' => $stageMappings->count(),
                'this_week_count' => $thisWeekCount,
                'this_week_text' => $thisWeekCount . ' this week',

                'candidates' => $stageMappings
                    ->map(function ($mapping) use ($formatCandidate) {
                        return $formatCandidate($mapping);
                    })
                    ->values(),
            ];
        })->values();

        return response()->json(data_res(200, 'Pipeline board fetched successfully.', [
            'master_data' => [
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

            'summary' => [
                'total_candidates' => $mappings->count(),
                'ats_candidates' => $mappings->where('candidate_source', 'ats_candidate')->count(),
                'workassist_candidates' => $mappings->where('candidate_source', 'workassist_candidate')->count(),

                'ats_jobs_only' => $mappings->where('job_source', 'ats_jobs_only')->pluck('job_id')->filter()->unique()->count(),
                'ats_posted_workassist_jobs' => $mappings->where('job_source', 'ats_posted_workassist_job')->pluck('job_id')->filter()->unique()->count(),
                'workassist_jobs' => $mappings->where('job_source', 'workassist_job')->pluck('external_job_id')->filter()->unique()->count(),

                'active_jobs' => $mappings->map(function ($m) {
                    return $m->job_source . '-' . ($m->job_id ?? $m->external_job_id);
                })->unique()->count(),

                'stages_count' => $stages->count(),
                'avg_time_to_hire' => null,
                'conversion_rate' => null,
            ],

            'stages' => $stages,
        ]), 200);

    } catch (Exception $e) {
        Log::error('Pipeline board error: ' . $e->getMessage(), [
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





// public function pipelineJobsList(Request $request)
// {
//     try {
//         $user = $request->user();

//         $isSuperAdmin = $user->hasRole('super-admin');

//         $validator = Validator::make($request->all(), [
//             'pipeline_id' => 'nullable|exists:ats_pipelines,id',
//             'job_source' => 'nullable|in:all,workassist_job,ats_posted_workassist_job,ats_jobs_only',
//             'search' => 'nullable|string|max:255',
//             'company_search' => 'nullable|string|max:255',
//             'from_date' => 'nullable|date',
//             'to_date' => 'nullable|date',
//             'user_id' => 'nullable|numeric',
//             'per_page' => 'nullable|integer|min:1|max:100',
//             'page' => 'nullable|integer|min:1',
//         ]);

//         if ($validator->fails()) {
//             return response()->json(
//                 data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
//                 201
//             );
//         }

//         // All active tagged mappings for super-admin; own mappings for other users.
//         $mappingQuery = JobPipelineMapping::with([
//             'pipeline:id,name,status,created_by,created_at',
//         ])->where('status', 'active');

//         if (! $isSuperAdmin) {
//             $mappingQuery->where('created_by', $user->id);
//         }

//         if ($request->filled('pipeline_id')) {
//             $mappingQuery->where('pipeline_id', $request->pipeline_id);
//         }

//         if ($request->filled('from_date')) {
//             $mappingQuery->whereHas('pipeline', function ($q) use ($request) {
//                 $q->whereDate('created_at', '>=', $request->from_date);
//             });
//         }

//         if ($request->filled('to_date')) {
//             $mappingQuery->whereHas('pipeline', function ($q) use ($request) {
//                 $q->whereDate('created_at', '<=', $request->to_date);
//             });
//         }

//         if ($request->filled('user_id')) {
//             $mappingQuery->where('created_by', $request->user_id);
//         }

//         if ($request->filled('job_source') && $request->job_source !== 'all') {
//             $mappingQuery->where('job_source', $request->job_source);
//         }

//         $mappings = $mappingQuery->orderByDesc('id')->get();

//         /*
//         |--------------------------------------------------------------------------
//         | Master Pipeline IDs
//         |--------------------------------------------------------------------------
//         */

//         $pipelineIds = $mappings
//             ->pluck('pipeline_id')
//             ->filter()
//             ->unique()
//             ->values()
//             ->toArray();

//         /*
//         |--------------------------------------------------------------------------
//         | Master Pipelines
//         |--------------------------------------------------------------------------
//         */

//         $masterPipelines = Pipeline::with([
//                 'activeStages:id,pipeline_id,name,slug,sort_order',
//             ])
//             ->whereIn('id', $pipelineIds)
//             ->select('id', 'name', 'status')
//             ->orderBy('name')
//             ->get()
//             ->map(function ($pipeline) {
//                 return [
//                     'id' => $pipeline->id,
//                     'name' => $pipeline->name,
//                     'status' => $pipeline->status,
//                     'stages' => $pipeline->activeStages->map(function ($stage) {
//                         return [
//                             'id' => $stage->id,
//                             'pipeline_id' => $stage->pipeline_id,
//                             'name' => $stage->name,
//                             'short_code' => $stage->slug,
//                             'sort_order' => $stage->sort_order,
//                         ];
//                     })->values()->toArray(),
//                 ];
//             })
//             ->values()
//             ->toArray();

//         /*
//         |--------------------------------------------------------------------------
//         | ATS Job IDs
//         |--------------------------------------------------------------------------
//         */

//         $atsJobIds = $mappings
//             ->whereIn('job_source', [
//                 'ats_jobs_only',
//                 'ats_posted_workassist_job',
//             ])
//             ->pluck('job_id')
//             ->filter()
//             ->unique()
//             ->values()
//             ->toArray();

//         /*
//         |--------------------------------------------------------------------------
//         | Workassist Job IDs
//         |--------------------------------------------------------------------------
//         */

//         $workassistJobIds = $mappings
//             ->where('job_source', 'workassist_job')
//             ->pluck('external_job_id')
//             ->filter()
//             ->unique()
//             ->values()
//             ->toArray();

//         // Select optional columns only when present in the ATS job table.
//         $atsJobColumns = ['id', 'job_title', 'slug'];
//         foreach (['company_id', 'company_name', 'location', 'job_location'] as $column) {
//             if (\Illuminate\Support\Facades\Schema::hasColumn((new JobBasicDetail)->getTable(), $column)) {
//                 $atsJobColumns[] = $column;
//             }
//         }

//         $atsJobsQuery = JobBasicDetail::select($atsJobColumns)
//             ->with([
//                 'companyDetail:id,job_basic_detail_id,company_id',
//                 'companyDetail.company:id,company_name',
//                 'jobLocation',
//             ])
//             ->whereIn(
//                 'id',
//                 $atsJobIds
//             );

//         $atsJobsById = $atsJobsQuery
//             ->get()
//             ->keyBy('id');

//         // Resolve ATS company names from ats_companies when a job stores company_id.
//         $atsCompanyNames = collect();
//         if (in_array('company_id', $atsJobColumns, true)) {
//             $companyIds = $atsJobsById->pluck('company_id')->filter()->unique()->values();
//             $atsCompanyNames = \App\Models\Company\AtsCompany::query()
//                 ->whereIn('id', $companyIds)
//                 ->pluck('company_name', 'id');
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Workassist Jobs
//         |--------------------------------------------------------------------------
//         */

//         $workassistJobsById = collect();

//         if (! empty($workassistJobIds)) {
//             try {
//             $response = Http::withHeaders([
//                 'authkey' => env(
//                     'WORKASSIST_ATS_AUTH_KEY',
//                     'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
//                 ),
//                 'Accept' => 'application/json',
//             ])->post(
//                 rtrim(env('WORKASSIST_API_URL', 'https://dev-api.workassist.tech'), '/') . '/api/v1/ats/job-status-details',
//                 [
//                     'external_job_ids' => $workassistJobIds,
//                 ]
//             );

//             if (
//                 $response->successful()
//                 &&
//                 (($response->json()['status'] ?? null) == 200)
//             ) {
//                 $workassistJobsById = collect(
//                     data_get(
//                         $response->json(),
//                         'data.jobs',
//                         []
//                     )
//                 )->keyBy('external_job_id');
//             }
//             } catch (\Throwable $e) {
//                 Log::warning('Workassist pipeline job details unavailable: ' . $e->getMessage());
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Prepare Jobs
//         |--------------------------------------------------------------------------
//         */

//         $jobs = $mappings->map(
//             function ($mapping) use (
//                 $atsJobsById,
//                 $workassistJobsById,
//                 $atsCompanyNames
//             ) {
//                 if (
//                     in_array(
//                         $mapping->job_source,
//                         [
//                             'ats_jobs_only',
//                             'ats_posted_workassist_job',
//                         ]
//                     )
//                 ) {
//                     $job = $atsJobsById->get(
//                         $mapping->job_id
//                     );


//                     return [
//                         'id' => $job?->id ?? $mapping->job_id,
//                         'job_id' => $mapping->job_id,
//                         'external_job_id' => null,
//                         'pipeline_id' => $mapping->pipeline_id,
//                         'job_title' => $job?->job_title ?? ('ATS Job #' . $mapping->job_id),
//                         'slug' => $job?->slug,
//                         'job_source' => $mapping->job_source,
//                         'job_location' => ($job?->jobLocation ?? collect())
//                             ->pluck('city_name')
//                             ->filter()
//                             ->unique()
//                             ->implode(', ') ?: ($job?->job_location ?? $job?->location ?? null),
//                         'company_name' => data_get($job, 'companyDetail.company.company_name')
//                             ?? $atsCompanyNames->get($job->company_id ?? null)
//                             ?? $job?->company_name ?? null,
//                         'pipeline_tagged_at' => $mapping->created_at
//                             ? $mapping->created_at->format('Y-m-d H:i:s') : null,
//                     ];
//                 }

//                 $job = $workassistJobsById->get(
//                     $mapping->external_job_id
//                 );

//                 return [
//                     'id' => $mapping->external_job_id,
//                     'job_id' => null,
//                     'external_job_id' => $mapping->external_job_id,
//                     'pipeline_id' => $mapping->pipeline_id,
//                     'job_title' =>
//                         $job['job_title']
//                         ?? (
//                             'Workassist Job #' .
//                             $mapping->external_job_id
//                         ),
//                     'slug' =>
//                         $job['slug']
//                         ?? null,
//                     'job_source' =>
//                         'workassist_job',
//                     'job_location' => $job['job_location'] ?? $job['location'] ?? null,
//                     'company_name' => $job['company_name'] ?? data_get($job, 'company.name')
//                         ?? data_get($job, 'company_details.company_name') ?? null,
//                     'pipeline_tagged_at' => $mapping->created_at
//                         ? $mapping->created_at->format('Y-m-d H:i:s') : null,
//                 ];
//             }
//         )
//         ->filter()
//         ->values();

//         /*
//         |--------------------------------------------------------------------------
//         | Search
//         |--------------------------------------------------------------------------
//         */

//         if ($request->filled('search')) {
//             $search = strtolower(
//                 $request->search
//             );

//             $jobs = $jobs
//                 ->filter(
//                     function ($job) use ($search) {
//                         return
//                             str_contains(
//                                 strtolower(
//                                     $job['job_title']
//                                     ?? ''
//                                 ),
//                                 $search
//                             )
//                             ||
//                             str_contains(
//                                 (string)
//                                 ($job['id'] ?? ''),
//                                 $search
//                             )
//                             ||
//                             str_contains((string) ($job['job_id'] ?? ''), $search)
//                             ||
//                             str_contains((string) ($job['external_job_id'] ?? ''), $search)
//                             ||
//                             str_contains(
//                                 strtolower(
//                                     $job['job_source']
//                                     ?? ''
//                                 ),
//                                 $search
//                             );
//                     }
//                 )
//                 ->values();
//         }

//         // Unique company dropdown from all accessible mapped jobs, before pagination.
//         $masterCompanies = $jobs->pluck('company_name')
//             ->filter(fn ($name) => is_string($name) && trim($name) !== '')
//             ->map(fn ($name) => trim($name))
//             ->unique(fn ($name) => mb_strtolower($name))
//             ->sort(SORT_NATURAL | SORT_FLAG_CASE)
//             ->values()
//             ->map(fn ($name) => ['id' => $name, 'name' => $name])
//             ->toArray();

//         if ($request->filled('company_search')) {
//             $companySearch = mb_strtolower(trim($request->company_search));
//             $jobs = $jobs->filter(function ($job) use ($companySearch) {
//                 return str_contains(mb_strtolower((string) ($job['company_name'] ?? '')), $companySearch);
//             })->values();
//         }

//         $jobs = $jobs->values();

//         /*
//         |--------------------------------------------------------------------------
//         | Pagination
//         |--------------------------------------------------------------------------
//         */

//         $perPage = (int)
//             $request->get(
//                 'per_page',
//                 10
//             );

//         $currentPage = (int)
//             $request->get(
//                 'page',
//                 1
//             );

//         $paginatedJobs = new LengthAwarePaginator(
//             $jobs
//                 ->slice(
//                     ($currentPage - 1)
//                     * $perPage,
//                     $perPage
//                 )
//                 ->values(),
//             $jobs->count(),
//             $perPage,
//             $currentPage,
//             [
//                 'path' =>
//                     $request->url(),

//                 'query' =>
//                     $request->query(),
//             ]
//         );

//         /*
//         |--------------------------------------------------------------------------
//         | Master Users
//         |--------------------------------------------------------------------------
//         */

//         $masterUsers = User::whereIn(
//                 'id',
//                 JobPipelineMapping::where(
//                         'status',
//                         'active'
//                     )
//                     ->whereHas(
//                         'pipeline'
//                     )
//                     ->with(
//                         'pipeline:id,created_by'
//                     )
//                     ->get()
//                     ->pluck(
//                         'pipeline.created_by'
//                     )
//                     ->filter()
//                     ->unique()
//                     ->values()
//                     ->toArray()
//             )
//             ->select(
//                 'id',
//                 'first_name',
//                 'last_name',
//                 'email'
//             )
//             ->get()
//             ->map(function ($user) {
//                 return [
//                     'id' =>
//                         $user->id,

//                     'name' =>
//                         trim(
//                             ($user->first_name ?? '')
//                             . ' '
//                             . ($user->last_name ?? '')
//                         ),

//                     'email' =>
//                         $user->email,
//                 ];
//             })
//             ->values()
//             ->toArray();

//         /*
//         |--------------------------------------------------------------------------
//         | Response
//         |--------------------------------------------------------------------------
//         */

//         return response()->json(
//             data_res(
//                 200,
//                 'Pipeline jobs fetched successfully.',
//                 [
//                     'master_data' => [
//                         'users' =>
//                             $masterUsers,

//                         'job_source' => [
//                             [
//                                 'id' => 'all',
//                                 'name' => 'All Jobs',
//                             ],
//                             [
//                                 'id' => 'ats_jobs_only',
//                                 'name' => 'ATS Jobs Only',
//                             ],
//                             [
//                                 'id' => 'ats_posted_workassist_job',
//                                 'name' => 'ATS Posted Jobs',
//                             ],
//                             [
//                                 'id' => 'workassist_job',
//                                 'name' => 'Workassist Jobs',
//                             ],
//                         ],

//                         'pipelines' =>
//                             $masterPipelines,
//                         'companies' => $masterCompanies,
//                     ],

//                     'jobs' =>
//                         $paginatedJobs,
//                 ]
//             ),
//             200
//         );

//     } catch (Exception $e) {
//         Log::error(
//             'Pipeline jobs list error: ' .
//             $e->getMessage(),
//             [
//                 'line' =>
//                     $e->getLine(),

//                 'file' =>
//                     $e->getFile(),
//             ]
//         );

//         return response()->json(
//             data_res(
//                 500,
//                 Config::get(
//                     'api_messages.went_wrong'
//                 ),
//                 [
//                     'error' =>
//                         $e->getMessage(),

//                     'line' =>
//                         $e->getLine(),
//                 ]
//             ),
//             500
//         );
//     }
// }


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

        if (! $isSuperAdmin) {
            $accessibleAtsJobIds = JobBasicDetail::query()
                ->select('id')
                ->where(function ($query) use ($user) {
                    $query->where('recruiter_id', $user->id)
                        ->orWhereHas('internalRecruiterResponsibilities', function ($responsibility) use ($user) {
                            $responsibility->where('user_id', $user->id)
                                ->where('sourcing', 1);
                        });
                });

            $mappingQuery->where(function ($query) use ($user, $accessibleAtsJobIds) {
                $query->where(function ($atsQuery) use ($accessibleAtsJobIds) {
                    $atsQuery->whereIn('job_source', ['ats_jobs_only', 'ats_posted_workassist_job'])
                        ->whereIn('job_id', $accessibleAtsJobIds);
                })->orWhere(function ($workassistQuery) use ($user) {
                    $workassistQuery->where('job_source', 'workassist_job')
                        ->where('created_by', $user->id);
                });
            });
        }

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

        if ($request->filled('user_id')) {
            $mappingQuery->where('created_by', $request->user_id);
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
            if (\Illuminate\Support\Facades\Schema::hasColumn((new JobBasicDetail)->getTable(), $column)) {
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
            $atsCompanyNames = \App\Models\Company\AtsCompany::query()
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
                rtrim(env('WORKASSIST_API_URL', 'https://dev-api.workassist.tech'), '/') . '/api/v1/ats/job-status-details',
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
                Log::warning('Workassist pipeline job details unavailable: ' . $e->getMessage());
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
                        'job_title' => $job?->job_title ?? ('ATS Job #' . $mapping->job_id),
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
                    'job_title' =>
                        $job['job_title']
                        ?? (
                            'Workassist Job #' .
                            $mapping->external_job_id
                        ),
                    'slug' =>
                        $job['slug']
                        ?? null,
                    'job_source' =>
                        'workassist_job',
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

        // Unique company dropdown from all accessible mapped jobs, before pagination.
        $masterCompanies = $jobs->pluck('company_name')
            ->filter(fn ($name) => is_string($name) && trim($name) !== '')
            ->map(fn ($name) => trim($name))
            ->unique(fn ($name) => mb_strtolower($name))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->map(fn ($name) => ['id' => $name, 'name' => $name])
            ->toArray();

        if ($request->filled('company_search')) {
            $companySearch = mb_strtolower(trim($request->company_search));
            $jobs = $jobs->filter(function ($job) use ($companySearch) {
                return str_contains(mb_strtolower((string) ($job['company_name'] ?? '')), $companySearch);
            })->values();
        }

        $jobs = $jobs->values();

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
                'path' =>
                    $request->url(),

                'query' =>
                    $request->query(),
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Master Users
        |--------------------------------------------------------------------------
        */

        $masterUsers = User::whereIn(
                'id',
                JobPipelineMapping::where(
                        'status',
                        'active'
                    )
                    ->whereHas(
                        'pipeline'
                    )
                    ->with(
                        'pipeline:id,created_by'
                    )
                    ->get()
                    ->pluck(
                        'pipeline.created_by'
                    )
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray()
            )
            ->select(
                'id',
                'first_name',
                'last_name',
                'email'
            )
            ->get()
            ->map(function ($user) {
                return [
                    'id' =>
                        $user->id,

                    'name' =>
                        trim(
                            ($user->first_name ?? '')
                            . ' '
                            . ($user->last_name ?? '')
                        ),

                    'email' =>
                        $user->email,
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
                        'users' =>
                            $masterUsers,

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

                        'pipelines' =>
                            $masterPipelines,
                        'companies' => $masterCompanies,
                    ],

                    'jobs' =>
                        $paginatedJobs,
                ]
            ),
            200
        );

    } catch (Exception $e) {
        Log::error(
            'Pipeline jobs list error: ' .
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

                    'line' =>
                        $e->getLine(),
                ]
            ),
            500
        );
    }
}



// public function destroy($id)
// {
//     DB::beginTransaction();

//     try {
//         $user = request()->user();
//         $organizationId = $user->organization_id ?? 1;

//         $pipeline = Pipeline::where('id', $id)
//             ->where('organization_id', $organizationId)
//             ->where('created_by', $user->id)
//             ->first();

//         if (! $pipeline) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(404, 'Pipeline not found.', null),
//                 404
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Prevent deleting default pipeline
//         |--------------------------------------------------------------------------
//         */
//         if ($pipeline->is_default) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     201,
//                     'This is your default pipeline. Please mark another pipeline as the default before deleting this pipeline.',
//                     [
//                         'pipeline_id'   => $pipeline->id,
//                         'pipeline_name' => $pipeline->name,
//                         'is_default'    => true,
//                     ]
//                 ),
//                 201
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Delete Candidate Pipeline Mappings
//         |--------------------------------------------------------------------------
//         */
//         CandidatePipelineMapping::where('pipeline_id', $pipeline->id)->delete();

//         /*
//         |--------------------------------------------------------------------------
//         | Delete Job Pipeline Mappings
//         |--------------------------------------------------------------------------
//         */
//         JobPipelineMapping::where('pipeline_id', $pipeline->id)->delete();

//         /*
//         |--------------------------------------------------------------------------
//         | Delete Pipeline Stages
//         |--------------------------------------------------------------------------
//         */
//         PipelineStage::where('pipeline_id', $pipeline->id)->delete();

//         /*
//         |--------------------------------------------------------------------------
//         | Delete Pipeline
//         |--------------------------------------------------------------------------
//         */
//         $pipeline->delete();

//         DB::commit();

//         return response()->json(
//             data_res(
//                 200,
//                 'Pipeline deleted successfully.',
//                 [
//                     'pipeline_id' => $id,
//                 ]
//             ),
//             200
//         );

//     } catch (Exception $e) {
//         DB::rollBack();

//         Log::error('Pipeline delete error: ' . $e->getMessage(), [
//             'pipeline_id' => $id,
//             'line'        => $e->getLine(),
//             'file'        => $e->getFile(),
//         ]);

//         return response()->json(
//             data_res(
//                 500,
//                 Config::get('api_messages.went_wrong'),
//                 [
//                     'error' => $e->getMessage(),
//                     'line'  => $e->getLine(),
//                 ]
//             ),
//             500
//         );
//     }
// }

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

        $pipeline = $pipelineQuery->first();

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
                        'edited_on_behalf_of' =>
                            $isSuperAdmin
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
                        'aligned_jobs_count' =>
                            $alignedJobsCount,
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
                'edited_on_behalf_of' =>
                    $isSuperAdmin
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
            'Pipeline delete error: ' .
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

// public function removeCandidate($mapping_id)
// {
//     DB::beginTransaction();

//     try {
//         $user = request()->user();
//         $organizationId = $user->organization_id ?? 1;

//         $mapping = CandidatePipelineMapping::with('pipeline')
//             ->where('id', $mapping_id)
//             ->first();

//         if (! $mapping || ! $mapping->pipeline) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(404, 'Candidate mapping not found.', null),
//                 404
//             );
//         }

//         if (
//             $mapping->pipeline->organization_id != $organizationId ||
//             $mapping->pipeline->created_by != $user->id
//         ) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(403, 'You are not authorized to remove this candidate.', null),
//                 403
//             );
//         }

//         $candidateName = $mapping->candidate_source === 'ats_candidate'
//             ? optional($mapping->candidate)->full_name
//             : 'Workassist Candidate';

//         $pipelineName = optional($mapping->pipeline)->name;

//         CandidateActivityLogger::log(
//             $mapping,
//             'candidate_removed',
//             'Candidate removed from pipeline',
//             'Candidate was removed from ' . ($pipelineName ?: 'the pipeline') . '.',
//             [
//                 'pipeline_stage_id' => $mapping->pipeline_stage_id,
//                 'from_stage_id' => $mapping->pipeline_stage_id,
//                 'actor_id' => $user->id,
//             ]
//         );

//         $mapping->delete();

//         DB::commit();

//         return response()->json(
//             data_res(
//                 200,
//                 'Candidate removed from pipeline successfully.',
//                 [
//                     'mapping_id'     => $mapping_id,
//                     'candidate_name' => $candidateName,
//                     'pipeline_name'  => $pipelineName,
//                 ]
//             ),
//             200
//         );

//     } catch (Exception $e) {
//         DB::rollBack();

//         Log::error('Candidate mapping delete error: ' . $e->getMessage(), [
//             'mapping_id' => $mapping_id,
//             'line'       => $e->getLine(),
//             'file'       => $e->getFile(),
//         ]);

//         return response()->json(
//             data_res(
//                 500,
//                 Config::get('api_messages.went_wrong'),
//                 [
//                     'error' => $e->getMessage(),
//                     'line'  => $e->getLine(),
//                 ]
//             ),
//             500
//         );
//     }
// }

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
                'edited_on_behalf_of' =>
                    $isSuperAdmin
                    &&
                    (int) ($auditDeletedMapping['created_by'] ?? 0) !== (int) $user->id,
            ],
            organizationId: $organizationId
        );

        DB::commit();

        if (! empty($pipelineNotificationUserIds)) {
            AtsNotificationService::sendToUsers(
                userIds:
                    $pipelineNotificationUserIds,

                module:
                    'pipeline',

                process:
                    'candidate_removed',

                type:
                    'candidate_removed_from_pipeline',

                title:
                    'Candidate Removed From Pipeline',

                message:
                    ($candidateName ?: 'Candidate') .
                    ' has been removed from pipeline "' .
                    ($pipelineName ?: 'Pipeline') .
                    '".',

                entityType:
                    'candidate_pipeline_mapping',

                entityId:
                    (int) $mapping_id,

                data: [
                    'mapping_id' =>
                        (int) $mapping_id,

                    'candidate_name' =>
                        $candidateName,

                    'pipeline_id' =>
                        (int) $mapping->pipeline_id,

                    'pipeline_name' =>
                        $pipelineName,

                    'job_id' =>
                        $mapping->job_id
                            ? (int) $mapping->job_id
                            : null,

                    'external_job_id' =>
                        $mapping->external_job_id
                            ? (int) $mapping->external_job_id
                            : null,

                    'job_source' =>
                        $mapping->job_source,
                ],

                redirectData: [
                    'module' =>
                        'pipeline',

                    'screen' =>
                        'pipeline_board',

                    'pipeline_id' =>
                        (int) $mapping->pipeline_id,

                    'job_id' =>
                        $mapping->job_id
                            ? (int) $mapping->job_id
                            : null,

                    'external_job_id' =>
                        $mapping->external_job_id
                            ? (int) $mapping->external_job_id
                            : null,

                    'job_source' =>
                        $mapping->job_source,
                ],

                organizationId:
                    $organizationId,

                createdBy:
                    (int) $user->id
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
                    'deleted_activities_count' =>
                        $deletedActivitiesCount,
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
            'Candidate mapping permanent delete error: ' .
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
// public function assignCandidate(Request $request, $job_id)
// {
//     DB::beginTransaction();

//     try {
//         $user = $request->user();
//         $organizationId = $user->organization_id ?? 1;

//         $visibleUserIds = method_exists($user, 'visibleUserIds')
//             ? $user->visibleUserIds()
//             : [$user->id];

//         $validator = Validator::make($request->all(), [
//             'job_source' =>
//                 'required|in:workassist_job,ats_posted_workassist_job,ats_jobs_only',

//             'candidate_source' =>
//                 'required|in:ats_candidate,workassist_candidate',

//             'candidate_id' =>
//                 $request->candidate_source == 'ats_candidate'
//                     ? 'required|exists:ats_candidates,id'
//                     : 'nullable',

//             'external_candidate_id' =>
//                 $request->candidate_source == 'workassist_candidate'
//                     ? 'required|numeric'
//                     : 'nullable',

//             'pipeline_stage_id' =>
//                 'nullable|exists:ats_pipeline_stages,id',
//         ]);

//         if ($validator->fails()) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     201,
//                     Config::get('api_messages.invalid'),
//                     $validator->errors()
//                 ),
//                 201
//             );
//         }

//         $externalRecruiterIds =
//             AtsUserRecruiterMapping::whereIn(
//                 'ats_user_id',
//                 $visibleUserIds
//             )
//                 ->where(
//                     'external_platform',
//                     'workassist'
//                 )
//                 ->where(
//                     'is_active',
//                     true
//                 )
//                 ->whereNotNull(
//                     'external_recruiter_id'
//                 )
//                 ->pluck(
//                     'external_recruiter_id'
//                 )
//                 ->filter()
//                 ->map(
//                     fn ($id) =>
//                         (int) $id
//                 )
//                 ->unique()
//                 ->values()
//                 ->toArray();

//         /*
//         |--------------------------------------------------------------------------
//         | ATS Candidate Access
//         |--------------------------------------------------------------------------
//         */

//         if (
//             $request->candidate_source ==
//             'ats_candidate'
//         ) {
//             $candidate =
//                 Candidate::where(
//                     'id',
//                     $request->candidate_id
//                 )
//                     ->where(
//                         'organization_id',
//                         $organizationId
//                     )
//                     ->whereIn(
//                         'created_by',
//                         $visibleUserIds
//                     )
//                     ->first();

//             if (! $candidate) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         404,
//                         'ATS candidate not found or you are not allowed to manage this candidate.',
//                         null
//                     ),
//                     404
//                 );
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | ATS Job
//         |--------------------------------------------------------------------------
//         */

//         if (
//             in_array(
//                 $request->job_source,
//                 [
//                     'ats_posted_workassist_job',
//                     'ats_jobs_only',
//                 ],
//                 true
//             )
//         ) {
//             $job =
//                 JobBasicDetail::where(
//                     'id',
//                     $job_id
//                 )
//                     ->whereIn(
//                         'recruiter_id',
//                         $visibleUserIds
//                     )
//                     ->first();

//             if (! $job) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         404,
//                         'ATS job not found or you are not allowed to manage this job.',
//                         [
//                             'job_id' =>
//                                 $job_id,
//                         ]
//                     ),
//                     404
//                 );
//             }

//             if (! $job->pipeline_id) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         201,
//                         'No pipeline is aligned with this ATS job. Please align pipeline to this job first.',
//                         [
//                             'job_id' =>
//                                 $job->id,
//                         ]
//                     ),
//                     201
//                 );
//             }

//             $pipelineId =
//                 $job->pipeline_id;
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Workassist Job
//         |--------------------------------------------------------------------------
//         */

//         if (
//             $request->job_source ==
//             'workassist_job'
//         ) {
//             if (empty($externalRecruiterIds)) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         403,
//                         'Workassist recruiter mapping not found for this ATS user.',
//                         null
//                     ),
//                     403
//                 );
//             }

//             $jobCheckResponse =
//                 Http::withHeaders([
//                     'authkey' =>
//                         env(
//                             'WORKASSIST_ATS_AUTH_KEY',
//                             'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
//                         ),

//                     'Accept' =>
//                         'application/json',
//                 ])
//                     ->post(
//                         'https://dev-api.workassist.tech/api/v1/ats/check-job-access',
//                         [
//                             'external_job_id' =>
//                                 $job_id,

//                             'external_recruiter_ids' =>
//                                 $externalRecruiterIds,
//                         ]
//                     );

//             if (
//                 ! $jobCheckResponse
//                     ->successful()
//             ) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         500,
//                         'Unable to verify Workassist job access.',
//                         [
//                             'workassist_response' =>
//                                 $jobCheckResponse
//                                     ->json(),
//                         ]
//                     ),
//                     500
//                 );
//             }

//             $jobCheckData =
//                 $jobCheckResponse->json();

//             if (
//                 (
//                     $jobCheckData['status']
//                     ?? null
//                 ) != 200
//             ) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         $jobCheckData['status']
//                         ?? 403,

//                         $jobCheckData['message']
//                         ?? 'You are not authorized to manage this Workassist job.',

//                         $jobCheckData['data']
//                         ?? null
//                     ),
//                     $jobCheckData['status']
//                     ?? 403
//                 );
//             }

//             $pipelineId =
//                 JobPipelineMapping::where(
//                     'job_source',
//                     'workassist_job'
//                 )
//                     ->where(
//                         'external_job_id',
//                         $job_id
//                     )
//                     ->where(
//                         'status',
//                         'active'
//                     )
//                     ->value(
//                         'pipeline_id'
//                     );

//             if (! $pipelineId) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         201,
//                         'No pipeline is aligned with this Workassist job. Please align pipeline to this job first.',
//                         [
//                             'external_job_id' =>
//                                 $job_id,
//                         ]
//                     ),
//                     201
//                 );
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Workassist Candidate Access
//         |--------------------------------------------------------------------------
//         */

//         if (
//             $request->candidate_source ==
//             'workassist_candidate'
//         ) {
//             if (empty($externalRecruiterIds)) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         403,
//                         'Workassist recruiter mapping not found for this ATS user.',
//                         null
//                     ),
//                     403
//                 );
//             }

//             $candidateCheckResponse =
//                 Http::withHeaders([
//                     'authkey' =>
//                         env(
//                             'WORKASSIST_ATS_AUTH_KEY',
//                             'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
//                         ),

//                     'Accept' =>
//                         'application/json',
//                 ])
//                     ->post(
//                         'https://dev-api.workassist.tech/api/v1/ats/check-job-candidate-access',
//                         [
//                             'external_candidate_id' =>
//                                 $request
//                                     ->external_candidate_id,

//                             'external_recruiter_ids' =>
//                                 $externalRecruiterIds,

//                             'check_job' =>
//                                 false,

//                             'check_candidate' =>
//                                 true,
//                         ]
//                     );

//             if (
//                 ! $candidateCheckResponse
//                     ->successful()
//             ) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         500,
//                         'Unable to verify Workassist candidate access.',
//                         [
//                             'workassist_response' =>
//                                 $candidateCheckResponse
//                                     ->json(),
//                         ]
//                     ),
//                     500
//                 );
//             }

//             $candidateCheckData =
//                 $candidateCheckResponse
//                     ->json();

//             if (
//                 (
//                     $candidateCheckData['status']
//                     ?? null
//                 ) != 200
//             ) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         $candidateCheckData['status']
//                         ?? 403,

//                         $candidateCheckData['message']
//                         ?? 'You are not authorized to manage this Workassist candidate.',

//                         $candidateCheckData['data']
//                         ?? null
//                     ),
//                     $candidateCheckData['status']
//                     ?? 403
//                 );
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Pipeline
//         |--------------------------------------------------------------------------
//         */

//         $pipeline =
//             Pipeline::where(
//                 'id',
//                 $pipelineId
//             )
//                 ->where(
//                     'organization_id',
//                     $organizationId
//                 )
//                 ->where(
//                     'status',
//                     'active'
//                 )
//                 ->first();

//         if (! $pipeline) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     404,
//                     'Aligned pipeline is inactive or not found.',
//                     null
//                 ),
//                 404
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Resolve Requested / First Stage
//         |--------------------------------------------------------------------------
//         */

//         $stageId =
//             $request->pipeline_stage_id;

//         if (! $stageId) {
//             $stageId =
//                 PipelineStage::where(
//                     'pipeline_id',
//                     $pipelineId
//                 )
//                     ->where(
//                         'status',
//                         'active'
//                     )
//                     ->orderBy(
//                         'sort_order'
//                     )
//                     ->value('id');
//         }

//         $stage =
//             PipelineStage::where(
//                 'id',
//                 $stageId
//             )
//                 ->where(
//                     'pipeline_id',
//                     $pipelineId
//                 )
//                 ->where(
//                     'status',
//                     'active'
//                 )
//                 ->first();

//         if (! $stage) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     201,
//                     'No active stage found in this pipeline.',
//                     null
//                 ),
//                 201
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Find Existing Candidate Mapping
//         |--------------------------------------------------------------------------
//         |
//         | assignCandidate currently uses updateOrCreate.
//         |
//         | So this API can be called both:
//         |
//         | 1. first time candidate is being assigned
//         | 2. existing mapping is being updated
//         |
//         | Existing mapping ki history preserve karke required-stage validation
//         | karni hai.
//         |
//         */

//         $existingMappingQuery =
//             CandidatePipelineMapping::query()
//                 ->where(
//                     'candidate_source',
//                     $request->candidate_source
//                 )
//                 ->where(
//                     'job_source',
//                     $request->job_source
//                 );

//         if (
//             $request->candidate_source ===
//             'ats_candidate'
//         ) {
//             $existingMappingQuery
//                 ->where(
//                     'candidate_id',
//                     $request->candidate_id
//                 )
//                 ->whereNull(
//                     'external_candidate_id'
//                 );
//         } else {
//             $existingMappingQuery
//                 ->whereNull(
//                     'candidate_id'
//                 )
//                 ->where(
//                     'external_candidate_id',
//                     $request
//                         ->external_candidate_id
//                 );
//         }

//         if (
//             in_array(
//                 $request->job_source,
//                 [
//                     'ats_posted_workassist_job',
//                     'ats_jobs_only',
//                 ],
//                 true
//             )
//         ) {
//             $existingMappingQuery
//                 ->where(
//                     'job_id',
//                     $job_id
//                 )
//                 ->whereNull(
//                     'external_job_id'
//                 );
//         } else {
//             $existingMappingQuery
//                 ->whereNull(
//                     'job_id'
//                 )
//                 ->where(
//                     'external_job_id',
//                     $job_id
//                 );
//         }

//         $existingMapping =
//             $existingMappingQuery
//                 ->first();

//         /*
//         |--------------------------------------------------------------------------
//         | Required Stage Validation While Assigning
//         |--------------------------------------------------------------------------
//         |
//         | Candidate ko directly kisi later stage me assign karke required stage
//         | skip nahi karne dena.
//         |
//         | Example:
//         |
//         | Applied             sort 1
//         | Screening required  sort 2
//         | Interview           sort 3
//         |
//         | Direct assignment to Interview is not allowed until Screening has
//         | already been visited.
//         |
//         | New mapping ke case me koi history nahi hogi, therefore all active
//         | required stages before selected target stage are missing.
//         |
//         | Existing mapping ke case me existing stage activity + completed
//         | interview stages consider honge, same as candidate move logic.
//         |
//         */

//         $requiredStagesBeforeTarget =
//             PipelineStage::query()
//                 ->where(
//                     'pipeline_id',
//                     $pipelineId
//                 )
//                 ->where(
//                     'status',
//                     'active'
//                 )
//                 ->where(
//                     'is_required',
//                     true
//                 )
//                 ->where(
//                     'sort_order',
//                     '<',
//                     $stage->sort_order
//                 )
//                 ->orderBy(
//                     'sort_order'
//                 )
//                 ->get();

//         if (
//             $requiredStagesBeforeTarget
//                 ->isNotEmpty()
//         ) {
//             /*
//             |--------------------------------------------------------------------------
//             | Brand new mapping
//             |--------------------------------------------------------------------------
//             */

//             if (! $existingMapping) {
//                 $missingRequiredStages =
//                     $requiredStagesBeforeTarget
//                         ->values();
//             } else {
//                 /*
//                 |--------------------------------------------------------------------------
//                 | Existing visited stages
//                 |--------------------------------------------------------------------------
//                 */

//                 $visitedStageIds =
//                     AtsCandidateActivity::query()
//                         ->where(
//                             'candidate_pipeline_mapping_id',
//                             $existingMapping->id
//                         )
//                         ->whereNotNull(
//                             'to_stage_id'
//                         )
//                         ->pluck(
//                             'to_stage_id'
//                         )
//                         ->map(
//                             fn ($id) =>
//                                 (int) $id
//                         )
//                         ->push(
//                             (int)
//                             $existingMapping
//                                 ->pipeline_stage_id
//                         )
//                         ->unique()
//                         ->values();

//                 /*
//                 |--------------------------------------------------------------------------
//                 | Completed interview stages
//                 |--------------------------------------------------------------------------
//                 |
//                 | Interview create ke time mapping automatically interview stage
//                 | par move hoti hai.
//                 |
//                 | Old activity records me to_stage_id null ho sakta hai, therefore
//                 | completed interview pipeline_stage_id bhi visited maana jayega.
//                 |
//                 */

//                 $completedInterviewStageIds =
//                     AtsInterview::query()
//                         ->where(
//                             'candidate_pipeline_mapping_id',
//                             $existingMapping->id
//                         )
//                         ->where(
//                             'status',
//                             'completed'
//                         )
//                         ->whereNotNull(
//                             'pipeline_stage_id'
//                         )
//                         ->pluck(
//                             'pipeline_stage_id'
//                         )
//                         ->map(
//                             fn ($id) =>
//                                 (int) $id
//                         )
//                         ->unique()
//                         ->values();

//                 $visitedStageIds =
//                     $visitedStageIds
//                         ->merge(
//                             $completedInterviewStageIds
//                         )
//                         ->push(
//                             (int)
//                             $existingMapping
//                                 ->pipeline_stage_id
//                         )
//                         ->unique()
//                         ->values();

//                 $missingRequiredStages =
//                     $requiredStagesBeforeTarget
//                         ->reject(
//                             function ($requiredStage)
//                             use ($visitedStageIds) {
//                                 return
//                                     $visitedStageIds
//                                         ->contains(
//                                             (int)
//                                             $requiredStage
//                                                 ->id
//                                         );
//                             }
//                         )
//                         ->values();
//             }

//             if (
//                 $missingRequiredStages
//                     ->isNotEmpty()
//             ) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Candidate cannot skip required pipeline stages.',
//                         [
//                             'action_required' =>
//                                 'complete_required_stage',

//                             'current_stage' =>
//                                 $existingMapping
//                                     ? [
//                                         'id' =>
//                                             $existingMapping
//                                                 ->pipeline_stage_id,

//                                         'name' =>
//                                             PipelineStage::query()
//                                                 ->whereKey(
//                                                     $existingMapping
//                                                         ->pipeline_stage_id
//                                                 )
//                                                 ->value(
//                                                     'name'
//                                                 ),

//                                         'sort_order' =>
//                                             (int) (
//                                                 PipelineStage::query()
//                                                     ->whereKey(
//                                                         $existingMapping
//                                                             ->pipeline_stage_id
//                                                     )
//                                                     ->value(
//                                                         'sort_order'
//                                                     )
//                                                 ?? 0
//                                             ),
//                                     ]
//                                     : null,

//                             'target_stage' => [
//                                 'id' =>
//                                     $stage->id,

//                                 'name' =>
//                                     $stage->name,

//                                 'sort_order' =>
//                                     (int)
//                                     $stage
//                                         ->sort_order,
//                             ],

//                             'required_stages' =>
//                                 $missingRequiredStages
//                                     ->map(
//                                         function (
//                                             $requiredStage
//                                         ) {
//                                             return [
//                                                 'id' =>
//                                                     $requiredStage
//                                                         ->id,

//                                                 'name' =>
//                                                     $requiredStage
//                                                         ->name,

//                                                 'slug' =>
//                                                     $requiredStage
//                                                         ->slug,

//                                                 'sort_order' =>
//                                                     (int)
//                                                     $requiredStage
//                                                         ->sort_order,

//                                                 'is_required' =>
//                                                     (bool)
//                                                     $requiredStage
//                                                         ->is_required,

//                                                 'requires_interview_schedule' =>
//                                                     (bool)
//                                                     $requiredStage
//                                                         ->requires_interview_schedule,

//                                                 'requires_interview_completion' =>
//                                                     (bool)
//                                                     $requiredStage
//                                                         ->requires_interview_completion,
//                                             ];
//                                         }
//                                     )
//                                     ->values(),
//                         ]
//                     ),
//                     422
//                 );
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Existing Mapping Create / Update
//         |--------------------------------------------------------------------------
//         |
//         | Existing code remains unchanged.
//         |
//         */

//         $mapping =
//             CandidatePipelineMapping::updateOrCreate(
//                 [
//                     'candidate_source' =>
//                         $request
//                             ->candidate_source,

//                     'candidate_id' =>
//                         $request
//                             ->candidate_source ==
//                             'ats_candidate'
//                                 ? $request
//                                     ->candidate_id
//                                 : null,

//                     'external_candidate_id' =>
//                         $request
//                             ->candidate_source ==
//                             'workassist_candidate'
//                                 ? $request
//                                     ->external_candidate_id
//                                 : null,

//                     'job_source' =>
//                         $request
//                             ->job_source,

//                     'job_id' =>
//                         in_array(
//                             $request->job_source,
//                             [
//                                 'ats_posted_workassist_job',
//                                 'ats_jobs_only',
//                             ]
//                         )
//                             ? $job_id
//                             : null,

//                     'external_job_id' =>
//                         $request
//                             ->job_source ==
//                             'workassist_job'
//                                 ? $job_id
//                                 : null,
//                 ],
//                 [
//                     'pipeline_id' =>
//                         $pipelineId,

//                     'pipeline_stage_id' =>
//                         $stageId,

//                     'stage' =>
//                         $stage->slug,

//                     'status' =>
//                         'active',

//                     'created_by' =>
//                         $user->id,
//                 ]
//             );

//         /*
//         |--------------------------------------------------------------------------
//         | Existing Activity Log
//         |--------------------------------------------------------------------------
//         */

//         CandidateActivityLogger::log(
//             $mapping,
//             $mapping->wasRecentlyCreated
//                 ? 'candidate_mapped'
//                 : 'candidate_mapping_updated',

//             $mapping->wasRecentlyCreated
//                 ? 'Candidate added to pipeline'
//                 : 'Candidate pipeline mapping updated',

//             $mapping->wasRecentlyCreated
//                 ? 'Candidate was mapped to the job pipeline.'
//                 : 'Candidate pipeline mapping was updated.',

//             [
//                 'pipeline_stage_id' =>
//                     $stage->id,

//                 'to_stage_id' =>
//                     $stage->id,

//                 'actor_id' =>
//                     $user->id,

//                 'metadata' => [
//                     'stage_name' =>
//                         $stage->name,

//                     'stage_slug' =>
//                         $stage->slug,

//                     'job_source' =>
//                         $mapping->job_source,
//                 ],
//             ]
//         );

//         DB::commit();

//         /*
//         |--------------------------------------------------------------------------
//         | Existing Response
//         |--------------------------------------------------------------------------
//         */

//         $mapping =
//             $mapping
//                 ->fresh()
//                 ->load([
//                     'candidate',
//                     'job',
//                     'pipeline',
//                     'pipelineStage',

//                     'creator:id,first_name,last_name,email,mobile_number',
//                 ]);

//         return response()->json(
//             data_res(
//                 200,
//                 'Candidate assigned to pipeline successfully.',
//                 [
//                     'mapping' =>
//                         $mapping,

//                     'created_by' =>
//                         $mapping->creator
//                             ? [
//                                 'id' =>
//                                     $mapping
//                                         ->creator
//                                         ->id,

//                                 'full_name' =>
//                                     $mapping
//                                         ->creator
//                                         ->full_name,

//                                 'email' =>
//                                     $mapping
//                                         ->creator
//                                         ->email,

//                                 'mobile_number' =>
//                                     $mapping
//                                         ->creator
//                                         ->mobile_number,
//                             ]
//                             : null,
//                 ]
//             ),
//             200
//         );

//     } catch (Exception $e) {
//         DB::rollBack();

//         Log::error(
//             'Candidate pipeline assign error: ' .
//             $e->getMessage(),
//             [
//                 'line' =>
//                     $e->getLine(),

//                 'file' =>
//                     $e->getFile(),
//             ]
//         );

//         return response()->json(
//             data_res(
//                 500,
//                 Config::get(
//                     'api_messages.went_wrong'
//                 ),
//                 [
//                     'error' =>
//                         $e->getMessage(),

//                     'line' =>
//                         $e->getLine(),
//                 ]
//             ),
//             500
//         );
//     }
// }

// public function moveCandidate(Request $request, $mapping_id)
// {
//     DB::beginTransaction();

//     try {
//         $user = $request->user();
//         $organizationId = $user->organization_id ?? 1;

//         $validator = Validator::make($request->all(), [
//             'pipeline_stage_id' => 'required|exists:ats_pipeline_stages,id',
//         ]);

//         if ($validator->fails()) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     201,
//                     Config::get('api_messages.invalid'),
//                     $validator->errors()
//                 ),
//                 201
//             );
//         }

//         $mapping = CandidatePipelineMapping::with([
//             'pipeline',
//             'pipelineStage',
//         ])
//             ->where('id', $mapping_id)
//             ->whereHas('pipeline', function ($q) use ($organizationId) {
//                 $q->where('organization_id', $organizationId);
//             })
//             ->first();

//         if (! $mapping) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     404,
//                     'Candidate pipeline mapping not found.',
//                     null
//                 ),
//                 404
//             );
//         }

//         $targetStage = PipelineStage::where(
//             'id',
//             $request->pipeline_stage_id
//         )
//             ->where(
//                 'pipeline_id',
//                 $mapping->pipeline_id
//             )
//             ->where(
//                 'status',
//                 'active'
//             )
//             ->first();

//         if (! $targetStage) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     201,
//                     'Invalid stage for this pipeline.',
//                     null
//                 ),
//                 201
//             );
//         }

//         if (
//             (int) $mapping->pipeline_stage_id ===
//             (int) $targetStage->id
//         ) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     200,
//                     'Candidate is already in this stage.',
//                     $mapping
//                 ),
//                 200
//             );
//         }

//         $currentStage = $mapping->pipelineStage;
//         $currentInterview = null;

//         /*
//         |--------------------------------------------------------------------------
//         | Current stage interview schedule validation
//         |--------------------------------------------------------------------------
//         |
//         | If the current stage requires an interview to be scheduled, make sure an
//         | interview exists for the current stage before the candidate can leave it.
//         |
//         */

//         if (
//             $currentStage &&
//             $currentStage->requires_interview_schedule
//         ) {
//             $currentInterview =
//                 AtsInterview::query()
//                     ->where(
//                         'candidate_pipeline_mapping_id',
//                         $mapping->id
//                     )
//                     ->where(
//                         'pipeline_stage_id',
//                         $currentStage->id
//                     )
//                     ->latest('id')
//                     ->first();

//             if (! $currentInterview) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Schedule the current stage interview before moving the candidate.',
//                         [
//                             'action_required' =>
//                                 'schedule_interview',

//                             'current_stage_id' =>
//                                 $currentStage->id,

//                             'current_stage_name' =>
//                                 $currentStage->name,
//                         ]
//                     ),
//                     422
//                 );
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Current stage interview completion validation
//         |--------------------------------------------------------------------------
//         */

//         if (
//             $currentStage &&
//             $currentStage->requires_interview_completion
//         ) {
//             if (! $currentInterview) {
//                 $currentInterview =
//                     AtsInterview::query()
//                         ->where(
//                             'candidate_pipeline_mapping_id',
//                             $mapping->id
//                         )
//                         ->where(
//                             'pipeline_stage_id',
//                             $currentStage->id
//                         )
//                         ->latest('id')
//                         ->first();
//             }

//             if (! $currentInterview) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Schedule and complete the current stage interview before moving the candidate.',
//                         [
//                             'action_required' =>
//                                 'schedule_interview',

//                             'current_stage_id' =>
//                                 $currentStage->id,

//                             'current_stage_name' =>
//                                 $currentStage->name,
//                         ]
//                     ),
//                     422
//                 );
//             }

//             if (
//                 $currentInterview->status !==
//                 'completed'
//             ) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Complete the current stage interview before moving the candidate.',
//                         [
//                             'action_required' =>
//                                 'complete_interview',

//                             'interview_id' =>
//                                 $currentInterview->id,

//                             'interview_status' =>
//                                 $currentInterview->status,
//                         ]
//                     ),
//                     422
//                 );
//             }

//             if (
//                 $currentInterview->result ===
//                 'pending'
//             ) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Record the interview decision before moving the candidate.',
//                         [
//                             'action_required' =>
//                                 'record_interview_result',

//                             'interview_id' =>
//                                 $currentInterview->id,
//                         ]
//                     ),
//                     422
//                 );
//             }

//             if (
//                 $currentInterview->result ===
//                 'on_hold'
//             ) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Candidate is on hold and cannot be moved until the interview result is updated.',
//                         null
//                     ),
//                     422
//                 );
//             }

//             if (
//                 $currentInterview->result ===
//                 'rejected' &&
//                 ! $targetStage->is_rejection_stage
//             ) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Rejected candidate can only be moved to the rejection stage.',
//                         [
//                             'required_target' =>
//                                 'rejection_stage',
//                         ]
//                     ),
//                     422
//                 );
//             }

//             if (
//                 in_array(
//                     $currentInterview->result,
//                     [
//                         'selected',
//                         'next_round',
//                     ],
//                     true
//                 ) &&
//                 $targetStage->is_rejection_stage
//             ) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Selected or next-round candidate cannot be moved to the rejection stage.',
//                         null
//                     ),
//                     422
//                 );
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Required stage validation
//         |--------------------------------------------------------------------------
//         |
//         | Forward movement cannot skip required stages.
//         |
//         | Activity history is used to check whether a required stage was already
//         | visited earlier. This also supports backward movement and then moving
//         | forward again without forcing an already visited required stage to be
//         | repeated.
//         |
//         | Rejection movement is excluded because a candidate can be rejected from
//         | an earlier interview round without completing later required stages.
//         |
//         */

//         if (
//             $currentStage &&
//             ! $targetStage->is_rejection_stage &&
//             (int) $targetStage->sort_order >
//             (int) $currentStage->sort_order
//         ) {
//             $missingRequiredStages =
//                 $this->getMissingRequiredStagesForMove(
//                     $mapping,
//                     $targetStage
//                 );

//             if (
//                 $missingRequiredStages
//                     ->isNotEmpty()
//             ) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Candidate cannot skip required pipeline stages.',
//                         [
//                             'action_required' =>
//                                 'complete_required_stage',

//                             'current_stage' => [
//                                 'id' =>
//                                     $currentStage->id,

//                                 'name' =>
//                                     $currentStage->name,

//                                 'sort_order' =>
//                                     (int)
//                                     $currentStage->sort_order,
//                             ],

//                             'target_stage' => [
//                                 'id' =>
//                                     $targetStage->id,

//                                 'name' =>
//                                     $targetStage->name,

//                                 'sort_order' =>
//                                     (int)
//                                     $targetStage->sort_order,
//                             ],

//                             'required_stages' =>
//                                 $missingRequiredStages
//                                     ->values()
//                                     ->map(
//                                         function ($stage) {
//                                             return [
//                                                 'id' =>
//                                                     $stage->id,

//                                                 'name' =>
//                                                     $stage->name,

//                                                 'slug' =>
//                                                     $stage->slug,

//                                                 'sort_order' =>
//                                                     (int)
//                                                     $stage->sort_order,

//                                                 'is_required' =>
//                                                     (bool)
//                                                     $stage->is_required,

//                                                 'requires_interview_schedule' =>
//                                                     (bool)
//                                                     $stage->requires_interview_schedule,

//                                                 'requires_interview_completion' =>
//                                                     (bool)
//                                                     $stage->requires_interview_completion,
//                                             ];
//                                         }
//                                     ),
//                         ]
//                     ),
//                     422
//                 );
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Target stage interview schedule validation
//         |--------------------------------------------------------------------------
//         */

//         if (
//             $targetStage
//                 ->requires_interview_schedule
//         ) {
//             $targetInterviewExists =
//                 AtsInterview::query()
//                     ->where(
//                         'candidate_pipeline_mapping_id',
//                         $mapping->id
//                     )
//                     ->where(
//                         'pipeline_stage_id',
//                         $targetStage->id
//                     )
//                     ->whereIn(
//                         'status',
//                         [
//                             'scheduled',
//                             'rescheduled',
//                             'in_progress',
//                             'completed',
//                         ]
//                     )
//                     ->exists();

//             if (! $targetInterviewExists) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Schedule an interview for this stage before moving the candidate.',
//                         [
//                             'action_required' =>
//                                 'schedule_interview',

//                             'candidate_pipeline_mapping_id' =>
//                                 $mapping->id,

//                             'pipeline_stage_id' =>
//                                 $targetStage->id,

//                             'pipeline_stage_name' =>
//                                 $targetStage->name,
//                         ]
//                     ),
//                     422
//                 );
//             }
//         }

//         if (
//             $targetStage->is_rejection_stage &&
//             $currentInterview &&
//             $currentInterview->result !==
//                 'rejected'
//         ) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     422,
//                     'Candidate can be moved to the rejection stage only after a rejected interview result.',
//                     null
//                 ),
//                 422
//             );
//         }

//         $fromStageId =
//             $mapping->pipeline_stage_id;

//         $fromStageName =
//             $currentStage?->name;

//         $mapping->update([
//             'pipeline_stage_id' =>
//                 $targetStage->id,

//             'stage' =>
//                 $targetStage->slug,

//             'status' =>
//                 'active',
//         ]);

//         CandidateActivityLogger::log(
//             $mapping,
//             'stage_moved',
//             'Moved to ' .
//                 $targetStage->name,
//             trim(
//                 (
//                     $fromStageName
//                         ? 'Moved from ' .
//                             $fromStageName .
//                             ' to '
//                         : 'Moved to '
//                 ) .
//                     $targetStage->name .
//                     '.'
//             ),
//             [
//                 'pipeline_stage_id' =>
//                     $targetStage->id,

//                 'from_stage_id' =>
//                     $fromStageId,

//                 'to_stage_id' =>
//                     $targetStage->id,

//                 'actor_id' =>
//                     $user->id,

//                 'subject_type' =>
//                     'pipeline_stage',

//                 'subject_id' =>
//                     $targetStage->id,

//                 'metadata' => [
//                     'from_stage_name' =>
//                         $fromStageName,

//                     'to_stage_name' =>
//                         $targetStage->name,

//                     'interview_id' =>
//                         $currentInterview?->id,

//                     'interview_result' =>
//                         $currentInterview?->result,
//                 ],
//             ]
//         );

//         DB::commit();

//         return response()->json(
//             data_res(
//                 200,
//                 'Candidate moved successfully.',
//                 $mapping
//                     ->fresh()
//                     ->load([
//                         'candidate',
//                         'job',
//                         'pipeline',
//                         'pipelineStage',
//                         'creator',
//                         'interviews.pipelineStage',
//                     ])
//             ),
//             200
//         );

//     } catch (Exception $e) {
//         DB::rollBack();

//         Log::error(
//             'Candidate move pipeline error: ' .
//                 $e->getMessage(),
//             [
//                 'line' =>
//                     $e->getLine(),

//                 'file' =>
//                     $e->getFile(),
//             ]
//         );

//         return response()->json(
//             data_res(
//                 500,
//                 Config::get(
//                     'api_messages.went_wrong'
//                 ),
//                 [
//                     'error' =>
//                         $e->getMessage(),

//                     'line' =>
//                         $e->getLine(),
//                 ]
//             ),
//             500
//         );
//     }
// }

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
            'job_source' =>
                'required|in:workassist_job,ats_posted_workassist_job,ats_jobs_only',

            'candidate_source' =>
                'required|in:ats_candidate,workassist_candidate',

            'candidate_id' =>
                $request->candidate_source == 'ats_candidate'
                    ? 'required|exists:ats_candidates,id'
                    : 'nullable',

            'external_candidate_id' =>
                $request->candidate_source == 'workassist_candidate'
                    ? 'required|numeric'
                    : 'nullable',

            'pipeline_stage_id' =>
                'nullable|exists:ats_pipeline_stages,id',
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
                    fn ($id) =>
                        (int) $id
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
                            'job_id' =>
                                $job_id,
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
                            'job_id' =>
                                $job->id,

                            'job_source' =>
                                $request->job_source,

                            'is_super_admin' =>
                                $isSuperAdmin,

                            'is_job_creator' =>
                                $isJobCreator,

                            'has_sourcing_permission' =>
                                $hasSourcingPermission,

                            'required_permission' =>
                                'Job creator, Super Admin, or sourcing permission is required.',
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
                            'job_id' =>
                                $job->id,

                            'job_source' =>
                                $request->job_source,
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
                            'action_required' =>
                                'send_for_cv_approval',

                            'job_id' =>
                                $job->id,

                            'job_source' =>
                                $request->job_source,

                            'candidate_source' =>
                                $request->candidate_source,

                            'candidate_id' =>
                                $request->candidate_source ===
                                'ats_candidate'
                                    ? (int) $request->candidate_id
                                    : null,

                            'external_candidate_id' =>
                                $request->candidate_source ===
                                'workassist_candidate'
                                    ? (int) $request->external_candidate_id
                                    : null,

                            'cv_approval_status' =>
                                null,

                            'can_assign_to_pipeline' =>
                                false,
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
                            'action_required' =>
                                $cvApproval->status === 'Pending'
                                    ? 'wait_for_cv_approval'
                                    : 'cv_approval_required',

                            'cv_approval_id' =>
                                $cvApproval->id,

                            'cv_approval_status' =>
                                $cvApproval->status,

                            'job_id' =>
                                $job->id,

                            'job_source' =>
                                $request->job_source,

                            'candidate_source' =>
                                $request->candidate_source,

                            'candidate_id' =>
                                $cvApproval->candidate_id,

                            'external_candidate_id' =>
                                $cvApproval->external_candidate_id,

                            'can_assign_to_pipeline' =>
                                false,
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
                    'authkey' =>
                        env(
                            'WORKASSIST_ATS_AUTH_KEY',
                            'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                        ),

                    'Accept' =>
                        'application/json',
                ])
                    ->post(
                        'https://dev-api.workassist.tech/api/v1/ats/check-job-access',
                        [
                            'external_job_id' =>
                                $job_id,

                            'external_recruiter_ids' =>
                                $externalRecruiterIds,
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
                            'workassist_response' =>
                                $jobCheckResponse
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
                            'external_job_id' =>
                                $job_id,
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
                    'authkey' =>
                        env(
                            'WORKASSIST_ATS_AUTH_KEY',
                            'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                        ),

                    'Accept' =>
                        'application/json',
                ])
                    ->post(
                        'https://dev-api.workassist.tech/api/v1/ats/check-job-candidate-access',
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
                ->first();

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

        if (
            $requiredStagesBeforeTarget
                ->isNotEmpty()
        ) {
            if (! $existingMapping) {
                $missingRequiredStages =
                    $requiredStagesBeforeTarget
                        ->values();
            } else {
                $visitedStageIds =
                    AtsCandidateActivity::query()
                        ->where(
                            'candidate_pipeline_mapping_id',
                            $existingMapping->id
                        )
                        ->whereNotNull(
                            'to_stage_id'
                        )
                        ->pluck(
                            'to_stage_id'
                        )
                        ->map(
                            fn ($id) =>
                                (int) $id
                        )
                        ->push(
                            (int)
                            $existingMapping
                                ->pipeline_stage_id
                        )
                        ->unique()
                        ->values();

                $completedInterviewStageIds =
                    AtsInterview::query()
                        ->where(
                            'candidate_pipeline_mapping_id',
                            $existingMapping->id
                        )
                        ->where(
                            'status',
                            'completed'
                        )
                        ->whereNotNull(
                            'pipeline_stage_id'
                        )
                        ->pluck(
                            'pipeline_stage_id'
                        )
                        ->map(
                            fn ($id) =>
                                (int) $id
                        )
                        ->unique()
                        ->values();

                $visitedStageIds =
                    $visitedStageIds
                        ->merge(
                            $completedInterviewStageIds
                        )
                        ->push(
                            (int)
                            $existingMapping
                                ->pipeline_stage_id
                        )
                        ->unique()
                        ->values();

                $missingRequiredStages =
                    $requiredStagesBeforeTarget
                        ->reject(
                            function ($requiredStage)
                            use ($visitedStageIds) {
                                return
                                    $visitedStageIds
                                        ->contains(
                                            (int)
                                            $requiredStage
                                                ->id
                                        );
                            }
                        )
                        ->values();
            }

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
                            'action_required' =>
                                'complete_required_stage',

                            'current_stage' =>
                                $existingMapping
                                    ? [
                                        'id' =>
                                            $existingMapping
                                                ->pipeline_stage_id,

                                        'name' =>
                                            PipelineStage::query()
                                                ->whereKey(
                                                    $existingMapping
                                                        ->pipeline_stage_id
                                                )
                                                ->value(
                                                    'name'
                                                ),

                                        'sort_order' =>
                                            (int) (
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
                                'id' =>
                                    $stage->id,

                                'name' =>
                                    $stage->name,

                                'sort_order' =>
                                    (int)
                                    $stage
                                        ->sort_order,
                            ],

                            'required_stages' =>
                                $missingRequiredStages
                                    ->map(
                                        function (
                                            $requiredStage
                                        ) {
                                            return [
                                                'id' =>
                                                    $requiredStage
                                                        ->id,

                                                'name' =>
                                                    $requiredStage
                                                        ->name,

                                                'slug' =>
                                                    $requiredStage
                                                        ->slug,

                                                'sort_order' =>
                                                    (int)
                                                    $requiredStage
                                                        ->sort_order,

                                                'is_required' =>
                                                    (bool)
                                                    $requiredStage
                                                        ->is_required,

                                                'requires_interview_schedule' =>
                                                    (bool)
                                                    $requiredStage
                                                        ->requires_interview_schedule,

                                                'requires_interview_completion' =>
                                                    (bool)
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
                    'candidate_source' =>
                        $request
                            ->candidate_source,

                    'candidate_id' =>
                        $request
                            ->candidate_source ==
                            'ats_candidate'
                                ? $request
                                    ->candidate_id
                                : null,

                    'external_candidate_id' =>
                        $request
                            ->candidate_source ==
                            'workassist_candidate'
                                ? $request
                                    ->external_candidate_id
                                : null,

                    'job_source' =>
                        $request
                            ->job_source,

                    'job_id' =>
                        in_array(
                            $request->job_source,
                            [
                                'ats_posted_workassist_job',
                                'ats_jobs_only',
                            ]
                        )
                            ? $job_id
                            : null,

                    'external_job_id' =>
                        $request
                            ->job_source ==
                            'workassist_job'
                                ? $job_id
                                : null,
                ],
                [
                    'pipeline_id' =>
                        $pipelineId,

                    'pipeline_stage_id' =>
                        $stageId,

                    'stage' =>
                        $stage->slug,

                    'status' =>
                        'active',

                    'created_by' =>
                        $mappingCreatedBy,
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
                'pipeline_stage_id' =>
                    $stage->id,

                'to_stage_id' =>
                    $stage->id,

                'actor_id' =>
                    $user->id,

                'metadata' => [
                    'stage_name' =>
                        $stage->name,

                    'stage_slug' =>
                        $stage->slug,

                    'job_source' =>
                        $mapping->job_source,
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
                    'edited_on_behalf_of' =>
                        $isSuperAdmin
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
                userIds:
                    $pipelineNotificationUserIds,

                module:
                    'pipeline',

                process:
                    'candidate_assigned',

                type:
                    'candidate_assigned_to_pipeline',

                title:
                    'Candidate Added To Pipeline',

                message:
                    'Candidate has been added to pipeline stage "' .
                    $stage->name .
                    '".',

                entityType:
                    'candidate_pipeline_mapping',

                entityId:
                    (int) $mapping->id,

                data: [
                    'mapping_id' =>
                        (int) $mapping->id,

                    'candidate_source' =>
                        $mapping->candidate_source,

                    'candidate_id' =>
                        $mapping->candidate_id
                            ? (int) $mapping->candidate_id
                            : null,

                    'external_candidate_id' =>
                        $mapping->external_candidate_id
                            ? (int) $mapping->external_candidate_id
                            : null,

                    'job_id' =>
                        $mapping->job_id
                            ? (int) $mapping->job_id
                            : null,

                    'external_job_id' =>
                        $mapping->external_job_id
                            ? (int) $mapping->external_job_id
                            : null,

                    'job_source' =>
                        $mapping->job_source,

                    'pipeline_id' =>
                        (int) $mapping->pipeline_id,

                    'pipeline_stage_id' =>
                        (int) $mapping->pipeline_stage_id,
                ],

                redirectData: [
                    'module' =>
                        'pipeline',

                    'screen' =>
                        'pipeline_board',

                    'mapping_id' =>
                        (int) $mapping->id,

                    'pipeline_id' =>
                        (int) $mapping->pipeline_id,

                    'pipeline_stage_id' =>
                        (int) $mapping->pipeline_stage_id,

                    'job_id' =>
                        $mapping->job_id
                            ? (int) $mapping->job_id
                            : null,

                    'external_job_id' =>
                        $mapping->external_job_id
                            ? (int) $mapping->external_job_id
                            : null,

                    'job_source' =>
                        $mapping->job_source,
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
                    'mapping' =>
                        $mapping,

                    'created_by' =>
                        $mapping->creator
                            ? [
                                'id' =>
                                    $mapping
                                        ->creator
                                        ->id,

                                'full_name' =>
                                    $mapping
                                        ->creator
                                        ->full_name,

                                'email' =>
                                    $mapping
                                        ->creator
                                        ->email,

                                'mobile_number' =>
                                    $mapping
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
            'Candidate pipeline assign error: ' .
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

                    'line' =>
                        $e->getLine(),
                ]
            ),
            500
        );
    }
}

public function moveCandidate(Request $request, $mapping_id)
{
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
            'pipeline_stage_id' =>
                'required|exists:ats_pipeline_stages,id',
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
                ->first();

        if (! $mapping) {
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
                    data_res(
                        404,
                        'ATS job not found for this candidate pipeline mapping.',
                        [
                            'mapping_id' =>
                                $mapping->id,

                            'job_id' =>
                                $mapping->job_id,

                            'job_source' =>
                                $mapping->job_source,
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
                    data_res(
                        403,
                        'You are not authorized to move candidates in this job pipeline.',
                        [
                            'mapping_id' =>
                                $mapping->id,

                            'job_id' =>
                                $job->id,

                            'job_source' =>
                                $mapping->job_source,

                            'is_super_admin' =>
                                $isSuperAdmin,

                            'is_job_creator' =>
                                $isJobCreator,

                            'has_sourcing_permission' =>
                                $hasSourcingPermission,

                            'required_permission' =>
                                'Job creator, Super Admin, or sourcing permission is required.',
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
                    data_res(
                        422,
                        'Candidate CV approval is required before moving the candidate in this job pipeline.',
                        [
                            'action_required' =>
                                'send_for_cv_approval',

                            'mapping_id' =>
                                $mapping->id,

                            'job_id' =>
                                $job->id,

                            'job_source' =>
                                $mapping->job_source,

                            'candidate_source' =>
                                $mapping->candidate_source,

                            'candidate_id' =>
                                $mapping->candidate_id,

                            'external_candidate_id' =>
                                $mapping->external_candidate_id,

                            'cv_approval_status' =>
                                null,

                            'can_move_candidate' =>
                                false,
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
                    data_res(
                        422,
                        'Candidate CV must be approved before moving the candidate in this job pipeline.',
                        [
                            'action_required' =>
                                $cvApproval->status === 'Pending'
                                    ? 'wait_for_cv_approval'
                                    : 'cv_approval_required',

                            'cv_approval_id' =>
                                $cvApproval->id,

                            'cv_approval_status' =>
                                $cvApproval->status,

                            'mapping_id' =>
                                $mapping->id,

                            'job_id' =>
                                $job->id,

                            'job_source' =>
                                $mapping->job_source,

                            'candidate_source' =>
                                $mapping->candidate_source,

                            'candidate_id' =>
                                $mapping->candidate_id,

                            'external_candidate_id' =>
                                $mapping->external_candidate_id,

                            'can_move_candidate' =>
                                false,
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
                data_res(
                    201,
                    'Invalid stage for this pipeline.',
                    null
                ),
                201
            );
        }

        if (
            (int) $mapping->pipeline_stage_id ===
            (int) $targetStage->id
        ) {
            DB::rollBack();

            return response()->json(
                data_res(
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

        /*
        |--------------------------------------------------------------------------
        | Current Stage Interview Schedule Validation
        |--------------------------------------------------------------------------
        */

        if (
            $currentStage &&
            $currentStage
                ->requires_interview_schedule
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
                    data_res(
                        422,
                        'Schedule the current stage interview before moving the candidate.',
                        [
                            'action_required' =>
                                'schedule_interview',

                            'current_stage_id' =>
                                $currentStage->id,

                            'current_stage_name' =>
                                $currentStage->name,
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

        if (
            $currentStage &&
            $currentStage
                ->requires_interview_completion
        ) {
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
                    data_res(
                        422,
                        'Schedule and complete the current stage interview before moving the candidate.',
                        [
                            'action_required' =>
                                'schedule_interview',

                            'current_stage_id' =>
                                $currentStage->id,

                            'current_stage_name' =>
                                $currentStage->name,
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
                            'action_required' =>
                                'complete_interview',

                            'interview_id' =>
                                $currentInterview->id,

                            'interview_status' =>
                                $currentInterview->status,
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
                            'action_required' =>
                                'record_interview_result',

                            'interview_id' =>
                                $currentInterview->id,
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
                'rejected'
                &&
                ! $targetStage
                    ->is_rejection_stage
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'Rejected candidate can only be moved to the rejection stage.',
                        [
                            'required_target' =>
                                'rejection_stage',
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
                    data_res(
                        422,
                        'Candidate cannot skip required pipeline stages.',
                        [
                            'action_required' =>
                                'complete_required_stage',

                            'current_stage' => [
                                'id' =>
                                    $currentStage->id,

                                'name' =>
                                    $currentStage->name,

                                'sort_order' =>
                                    (int)
                                    $currentStage
                                        ->sort_order,
                            ],

                            'target_stage' => [
                                'id' =>
                                    $targetStage->id,

                                'name' =>
                                    $targetStage->name,

                                'sort_order' =>
                                    (int)
                                    $targetStage
                                        ->sort_order,
                            ],

                            'required_stages' =>
                                $missingRequiredStages
                                    ->values()
                                    ->map(
                                        function ($stage) {
                                            return [
                                                'id' =>
                                                    $stage->id,

                                                'name' =>
                                                    $stage->name,

                                                'slug' =>
                                                    $stage->slug,

                                                'sort_order' =>
                                                    (int)
                                                    $stage->sort_order,

                                                'is_required' =>
                                                    (bool)
                                                    $stage->is_required,

                                                'requires_interview_schedule' =>
                                                    (bool)
                                                    $stage
                                                        ->requires_interview_schedule,

                                                'requires_interview_completion' =>
                                                    (bool)
                                                    $stage
                                                        ->requires_interview_completion,
                                            ];
                                        }
                                    ),
                        ]
                    ),
                    422
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Target Stage Interview Schedule Validation
        |--------------------------------------------------------------------------
        */

        if (
            $targetStage
                ->requires_interview_schedule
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
                    ->whereIn(
                        'status',
                        [
                            'scheduled',
                            'rescheduled',
                            'in_progress',
                            'completed',
                        ]
                    )
                    ->exists();

            if (! $targetInterviewExists) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'Schedule an interview for this stage before moving the candidate.',
                        [
                            'action_required' =>
                                'schedule_interview',

                            'candidate_pipeline_mapping_id' =>
                                $mapping->id,

                            'pipeline_stage_id' =>
                                $targetStage->id,

                            'pipeline_stage_name' =>
                                $targetStage->name,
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
                data_res(
                    422,
                    'Candidate can be moved to the rejection stage only after a rejected interview result.',
                    null
                ),
                422
            );
        }

        $fromStageId =
            $mapping
                ->pipeline_stage_id;

        $fromStageName =
            $currentStage?->name;

        $mapping->update([
            'pipeline_stage_id' =>
                $targetStage->id,

            'stage' =>
                $targetStage->slug,

            'status' =>
                'active',
        ]);

        CandidateActivityLogger::log(
            $mapping,
            'stage_moved',
            'Moved to ' .
                $targetStage->name,
            trim(
                (
                    $fromStageName
                        ? 'Moved from ' .
                            $fromStageName .
                            ' to '
                        : 'Moved to '
                ) .
                    $targetStage->name .
                    '.'
            ),
            [
                'pipeline_stage_id' =>
                    $targetStage->id,

                'from_stage_id' =>
                    $fromStageId,

                'to_stage_id' =>
                    $targetStage->id,

                'actor_id' =>
                    $user->id,

                'subject_type' =>
                    'pipeline_stage',

                'subject_id' =>
                    $targetStage->id,

                'metadata' => [
                    'from_stage_name' =>
                        $fromStageName,

                    'to_stage_name' =>
                        $targetStage->name,

                    'interview_id' =>
                        $currentInterview?->id,

                    'interview_result' =>
                        $currentInterview?->result,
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
                    'edited_on_behalf_of' =>
                        $isSuperAdmin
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
                userIds:
                    $pipelineNotificationUserIds,

                module:
                    'pipeline',

                process:
                    'candidate_stage_moved',

                type:
                    'candidate_pipeline_stage_moved',

                title:
                    'Candidate Pipeline Stage Updated',

                message:
                    'Candidate moved from "' .
                    ($fromStageName ?: 'Previous Stage') .
                    '" to "' .
                    $targetStage->name .
                    '".',

                entityType:
                    'candidate_pipeline_mapping',

                entityId:
                    (int) $mapping->id,

                data: [
                    'mapping_id' =>
                        (int) $mapping->id,

                    'candidate_source' =>
                        $mapping->candidate_source,

                    'candidate_id' =>
                        $mapping->candidate_id
                            ? (int) $mapping->candidate_id
                            : null,

                    'external_candidate_id' =>
                        $mapping->external_candidate_id
                            ? (int) $mapping->external_candidate_id
                            : null,

                    'job_id' =>
                        $mapping->job_id
                            ? (int) $mapping->job_id
                            : null,

                    'external_job_id' =>
                        $mapping->external_job_id
                            ? (int) $mapping->external_job_id
                            : null,

                    'job_source' =>
                        $mapping->job_source,

                    'pipeline_id' =>
                        (int) $mapping->pipeline_id,

                    'from_stage_id' =>
                        $fromStageId
                            ? (int) $fromStageId
                            : null,

                    'from_stage_name' =>
                        $fromStageName,

                    'to_stage_id' =>
                        (int) $targetStage->id,

                    'to_stage_name' =>
                        $targetStage->name,
                ],

                redirectData: [
                    'module' =>
                        'pipeline',

                    'screen' =>
                        'pipeline_board',

                    'mapping_id' =>
                        (int) $mapping->id,

                    'pipeline_id' =>
                        (int) $mapping->pipeline_id,

                    'pipeline_stage_id' =>
                        (int) $targetStage->id,

                    'job_id' =>
                        $mapping->job_id
                            ? (int) $mapping->job_id
                            : null,

                    'external_job_id' =>
                        $mapping->external_job_id
                            ? (int) $mapping->external_job_id
                            : null,

                    'job_source' =>
                        $mapping->job_source,
                ],

                organizationId:
                    $organizationId,

                createdBy:
                    (int) $user->id
            );
        }

        return response()->json(
            data_res(
                200,
                'Candidate moved successfully.',
                $mapping
                    ->fresh()
                    ->load([
                        'candidate',
                        'job',
                        'pipeline',
                        'pipelineStage',
                        'creator',
                        'interviews.pipelineStage',
                    ])
            ),
            200
        );

    } catch (Exception $e) {
        DB::rollBack();

        Log::error(
            'Candidate move pipeline error: ' .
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

                    'line' =>
                        $e->getLine(),
                ]
            ),
            500
        );
    }
}

private function getMissingRequiredStagesForMove(
    CandidatePipelineMapping $mapping,
    PipelineStage $targetStage
) {
    /*
    |--------------------------------------------------------------------------
    | Required stages before target
    |--------------------------------------------------------------------------
    */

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
                'is_required',
                true
            )
            ->where(
                'sort_order',
                '<',
                $targetStage->sort_order
            )
            ->orderBy(
                'sort_order'
            )
            ->get();

    if ($requiredStages->isEmpty()) {
        return collect();
    }

    /*
    |--------------------------------------------------------------------------
    | Stages already visited by candidate
    |--------------------------------------------------------------------------
    |
    | candidate_mapped and stage_moved activities store to_stage_id.
    | The current stage is also included defensively.
    |
    */

    $visitedStageIds =
        AtsCandidateActivity::query()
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
            ->push(
                (int)
                $mapping->pipeline_stage_id
            )
            ->unique()
            ->values();

    /*
    |--------------------------------------------------------------------------
    | Completed interview stages are also completed / visited stages
    |--------------------------------------------------------------------------
    |
    | Interview create flow candidate mapping ko automatically selected
    | interview stage par move karta hai.
    |
    | Older interview activity records me to_stage_id null ho sakta hai,
    | isliye completed interviews ke pipeline_stage_id ko bhi visited
    | consider karna zaroori hai.
    |
    | Existing candidate_mapped / stage_moved history remove nahi ki gayi.
    | Ye completed interview stages us existing history me sirf merge hote hain.
    |
    */

    $completedInterviewStageIds =
        AtsInterview::query()
            ->where(
                'candidate_pipeline_mapping_id',
                $mapping->id
            )
            ->where(
                'status',
                'completed'
            )
            ->whereNotNull(
                'pipeline_stage_id'
            )
            ->pluck(
                'pipeline_stage_id'
            )
            ->map(
                fn ($id) => (int) $id
            )
            ->unique()
            ->values();

    $visitedStageIds =
        $visitedStageIds
            ->merge(
                $completedInterviewStageIds
            )
            ->push(
                (int)
                $mapping->pipeline_stage_id
            )
            ->unique()
            ->values();

    return $requiredStages
        ->reject(
            function ($stage)
            use ($visitedStageIds) {
                return
                    $visitedStageIds
                        ->contains(
                            (int)
                            $stage->id
                        );
            }
        )
        ->values();
}

private function formatPipeline($pipeline)
{
    return [
        'id' => $pipeline->id,
        'organization_id' => $pipeline->organization_id,
        'created_by' => $pipeline->created_by,
        'created_by_name' => $pipeline->creator
            ? trim(($pipeline->creator->first_name ?? '') . ' ' . ($pipeline->creator->last_name ?? ''))
            : null,
        'name' => $pipeline->name,
        'description' => $pipeline->description,
        'is_default' => $pipeline->is_default,
        'status' => $pipeline->status,
        'jobs_count' => $pipeline->jobs_count ?? $pipeline->jobPipelineMappings()->where('status', 'active')->count(),
        'candidates_count' => $pipeline->candidates_count ?? $pipeline->candidateMappings()->where('status', 'active')->count(),
        'stages_count' => $pipeline->stages_count ?? $pipeline->stages()->where('status', 'active')->count(),
        'last_updated' => $pipeline->updated_at,
        'last_updated_display' => $pipeline->updated_at
            ? \Carbon\Carbon::parse($pipeline->updated_at)->format('M d, Y')
            : null,
        'stages' => $pipeline->stages
            ->where('status', 'active')
            ->sortBy('sort_order')
            ->values()
            ->map(function ($stage) {
                return [
                    'id' => $stage->id,
                    'name' => $stage->name,
                    'slug' => $stage->slug,
                    'sort_order' => $stage->sort_order,
                    'is_required' => $stage->is_required,
                    'requires_interview_schedule' => $stage->requires_interview_schedule,
                    'requires_interview_completion' => $stage->requires_interview_completion,
                    'is_rejection_stage' => $stage->is_rejection_stage,
                    'is_hired_stage' => $stage->is_hired_stage,
                    'is_offer_stage' => $stage->is_offer_stage,
                    'status' => $stage->status,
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
                'pipeline_stage_id' =>
                    (int) $request->stage_id,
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
                        'job_id' =>
                            (int) $job->id,

                        'job_source' =>
                            $jobSource,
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
                            'id' =>
                                (int) $stage->id,

                            'name' =>
                                $stage->name,

                            'slug' =>
                                $stage->slug,

                            'sort_order' =>
                                (int) $stage->sort_order,

                            'is_required' =>
                                (bool) $stage->is_required,

                            'candidate_count' =>
                                (int) (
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
                            'pipeline_stage_id' =>
                                (int) $request->pipeline_stage_id,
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
                                    '%' . $search . '%'
                                )
                                ->orWhere(
                                    'email',
                                    'LIKE',
                                    '%' . $search . '%'
                                )
                                ->orWhere(
                                    'mobile_number',
                                    'LIKE',
                                    '%' . $search . '%'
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
                    fn ($id) =>
                        (int) $id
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
                        'authkey' =>
                            env(
                                'WORKASSIST_ATS_AUTH_KEY',
                                'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                            ),

                        'Accept' =>
                            'application/json',
                    ])
                        ->post(
                            'https://dev-api.workassist.tech/api/v1/ats/job-seekers-details',
                            [
                                'job_seeker_ids' =>
                                    $workassistCandidateIds,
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
                    'Job tracking Workassist candidate details error: ' .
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
                    fn ($id) =>
                        (int) $id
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
                            'mapping_id' =>
                                (int) $mapping->id,

                            'candidate_id' =>
                                $mapping->candidate_source ===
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

                            'candidate_source' =>
                                $mapping->candidate_source,

                            'is_ats_registered' =>
                                $mapping->candidate_source ===
                                'ats_candidate',

                            'is_workassist_registered' =>
                                $mapping->candidate_source ===
                                'workassist_candidate',

                            'name' =>
                                $name,

                            'email' =>
                                $email,

                            'mobile_number' =>
                                $mobileNumber,

                            'profile_image' =>
                                $profileImage,

                            'experience' =>
                                $experience,

                            'current_ctc' =>
                                $currentCtc,

                            'expected_ctc' =>
                                $expectedCtc,

                            'location' =>
                                $location,

                            'current_stage' =>
                                $stage
                                    ? [
                                        'id' =>
                                            (int) $stage->id,

                                        'name' =>
                                            $stage->name,

                                        'slug' =>
                                            $stage->slug,

                                        'is_required' =>
                                            (bool) $stage->is_required,

                                        'moved_on' =>
                                            optional(
                                                $mapping->updated_at
                                            )->format(
                                                'Y-m-d H:i:s'
                                            ),
                                    ]
                                    : null,

                            'status' =>
                                $mapping->status,

                            'last_updated' => [
                                'datetime' =>
                                    optional(
                                        $mapping->updated_at
                                    )->format(
                                        'Y-m-d H:i:s'
                                    ),

                                'date' =>
                                    optional(
                                        $mapping->updated_at
                                    )->format(
                                        'd M Y'
                                    ),

                                'time' =>
                                    optional(
                                        $mapping->updated_at
                                    )->format(
                                        'h:i A'
                                    ),

                                'by' =>
                                    $owner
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

                            'owner' =>
                                $owner
                                    ? [
                                        'id' =>
                                            (int) $owner->id,

                                        'name' =>
                                            trim(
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

                                        'email' =>
                                            $owner->email,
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
                        fn ($candidate) =>
                            strtolower(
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
                        fn ($candidate) =>
                            strtolower(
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
                            'id' =>
                                $status,

                            'name' =>
                                ucfirst(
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
                'id' =>
                    'ats_candidate',

                'name' =>
                    'ATS Candidate',
            ],

            [
                'id' =>
                    'workassist_candidate',

                'name' =>
                    'Workassist Candidate',
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | Sort Master
        |--------------------------------------------------------------------------
        */

        $sortMaster = [
            [
                'id' =>
                    'last_updated',

                'name' =>
                    'Last Updated',
            ],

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
            new \Illuminate\Pagination\LengthAwarePaginator(
                $paginatedCandidates,
                $filteredTotal,
                $perPage,
                $page,
                [
                    'path' =>
                        $request->url(),

                    'query' =>
                        $request->except(
                            'page'
                        ),

                    'pageName' =>
                        'page',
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
                        'id' =>
                            (int) $job->id,

                        'external_job_id' =>
                            $externalJobId,

                        'job_title' =>
                            $job->job_title,

                        'job_source' =>
                            $jobSource,

                        'created_on' =>
                            optional(
                                $job->created_at
                            )->format(
                                'Y-m-d H:i:s'
                            ),

                        'created_by' =>
                            $createdBy
                                ? [
                                    'id' =>
                                        (int) $createdBy->id,

                                    'name' =>
                                        trim(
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

                                    'email' =>
                                        $createdBy->email,
                                ]
                                : null,
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Pipeline
                    |--------------------------------------------------------------------------
                    */

                    'pipeline' => [
                        'mapping_id' =>
                            (int) $jobPipelineMapping->id,

                        'id' =>
                            (int) $pipeline->id,

                        'name' =>
                            $pipeline->name,

                        'status' =>
                            $pipeline->status,

                        'created_at' =>
                            $pipeline->created_at,

                        'total_stages' =>
                            $stages->count(),
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Overview
                    |--------------------------------------------------------------------------
                    */

                    'overview' => [
                        'total_candidates' =>
                            (int) $totalCandidates,

                        'total_stages' =>
                            $stages->count(),
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Master Data
                    |--------------------------------------------------------------------------
                    */

                    'master_data' => [
                        'stages' =>
                            $stageMasterData,

                        'statuses' =>
                            $statusMaster,

                        'candidate_sources' =>
                            $candidateSourceMaster,

                        'sort_by' =>
                            $sortMaster,
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Candidates
                    |--------------------------------------------------------------------------
                    */

                    'candidates' =>
                        $candidatesPaginationResponse,
                ]
            ),
            200
        );

    } catch (\Throwable $e) {

        Log::error(
            'Job tracking details error: ' .
            $e->getMessage(),
            [
                'job_id' =>
                    $job_id,

                'user_id' =>
                    $request->user()->id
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
                    'requires_interview_schedule' => (bool) $stage->requires_interview_schedule,
                    'requires_interview_completion' => (bool) $stage->requires_interview_completion,
                    'is_rejection_stage' => (bool) $stage->is_rejection_stage,
                    'is_hired_stage' => (bool) $stage->is_hired_stage,
                    'is_offer_stage' => (bool) $stage->is_offer_stage,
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
                fn ($userId) =>
                    (int) $userId
            )
            ->when(
                $excludeUserId !== null,
                fn ($userIds) =>
                    $userIds->reject(
                        fn ($userId) =>
                            (int) $userId ===
                            (int) $excludeUserId
                    )
            )
            ->unique()
            ->values()
            ->all();
    }

}