<?php

namespace App\Http\Controllers\Api\Approval;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Services\AtsNotificationService;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\Job\JobBasicDetail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Config;
use Carbon\Carbon;  

class ApprovalController extends Controller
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
            'profile_image' => $person->avatar_url ?: ($person->profile_image ?? null),
            'initials' => $initials,
        ];
    }


public function myApprovalStatus(
    Request $request
) {
    try {
        $user =
            $request->user();

        $organizationId =
            $user->organization_id
            ?? 1;

        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        */

        $validator =
            Validator::make(
                $request->all(),
                [
                    'type' => [
                        'required',
                        Rule::in([
                            'job',
                            'cv',
                        ]),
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
                    'job_search' => [
                        'nullable',
                        'string',
                    ],
                    'from_date' => ['nullable', 'date_format:Y-m-d'],
                  'query_status' => [
    'nullable',
    'in:Open,In Progress,Closed'
],
                    'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
                ]
            );

        if (
            $validator->fails()
        ) {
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
        | Internal Super Admin Proxy
        |--------------------------------------------------------------------------
        |
        | Existing approval APIs are reviewer APIs.
        |
        | Job approval intentionally excludes creator's own jobs.
        | CV approval listing also applies reviewer permission.
        |
        | This API is only a tracking API.
        |
        | Therefore existing formatter/response is reused internally with a
        | temporary Super Admin context, while requested_by is forcefully fixed
        | to the logged-in user's ID.
        |
        | No permission is given to approve/reject anything.
        |--------------------------------------------------------------------------
        */

        $proxyUser =
            User::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'id',
                    '!=',
                    $user->id
                )
                ->whereHas(
                    'roles',
                    function ($query) {
                        $query->where(
                            'name',
                            'super-admin'
                        );
                    }
                )
                ->first();

        /*
        |--------------------------------------------------------------------------
        | Fallback Proxy
        |--------------------------------------------------------------------------
        */

        if (
            ! $proxyUser
        ) {
            $proxyUser =
                new User();

            $proxyUser->id =
                0;

            $proxyUser->organization_id =
                $organizationId;

            $superAdminRole =
                new \Spatie\Permission\Models\Role();

            $superAdminRole->name =
                'super-admin';

            $superAdminRole->guard_name =
                'web';

            $proxyUser->setRelation(
                'roles',
                collect([
                    $superAdminRole,
                ])
            );
        }

        /*
        |--------------------------------------------------------------------------
        | JOB APPROVAL STATUS
        |--------------------------------------------------------------------------
        */

        if (
            $request->type ===
            'job'
        ) {
            /*
            |--------------------------------------------------------------------------
            | Clone Original Request
            |--------------------------------------------------------------------------
            */

            $jobRequest =
                clone $request;

            /* Job title search: reuse the existing jobApprovals search and API enrichment. */
            if ($request->filled('job_search')) {
                $jobRequest->merge([
                    'search' => trim((string) $request->input('job_search')),
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Force Logged-in User As Job Creator
            |--------------------------------------------------------------------------
            |
            | Existing job approval filter:
            |
            | requested_by => recruiter_id
            |
            |--------------------------------------------------------------------------
            */

            $jobRequest->merge([
                'requested_by' =>
                    (int) $user->id,
            ]);

            $jobRequest
                ->setUserResolver(
                    function () use (
                        $proxyUser
                    ) {
                        return $proxyUser;
                    }
                );

            /*
            |--------------------------------------------------------------------------
            | Existing Job Approval Response
            |--------------------------------------------------------------------------
            */

            $jobRequest->attributes->set('internal_my_approval_tracking', true);
            $jobRequest->attributes->set('internal_approval_query_viewer', $user);

            $response =
                $this->jobApprovals(
                    $jobRequest
                );

            $payload =
                $response->getData(
                    true
                );

            /*
            |--------------------------------------------------------------------------
            | My Approvals: remove unnecessary filter masters and include job creation date
            |--------------------------------------------------------------------------
            */
            if (isset($payload['data']['master_data']) && is_array($payload['data']['master_data'])) {
                unset(
                    $payload['data']['master_data']['internal_recruiters'],
                    $payload['data']['master_data']['requested_by']
                );
            }

            if (isset($payload['data']['approvals']) && is_array($payload['data']['approvals'])) {
            $jobIds = collect($payload['data']['approvals'])
                    ->pluck('ats_job_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                $jobCreationDates = JobBasicDetail::query()
                    ->where('recruiter_id', $user->id)
                    ->whereIn('id', $jobIds)
                    ->get(['id', 'job_post_date', 'created_at'])->keyBy('id');

                foreach ($payload['data']['approvals'] as &$approval) {
                    $jobId = (int) ($approval['ats_job_id'] ?? $approval['job_id'] ?? 0);
                    $jobDateRecord = $jobCreationDates->get($jobId);
                    $approval['job_post_date'] = $jobDateRecord
                        ? (string) ($jobDateRecord->job_post_date ?? $jobDateRecord->created_at)
                        : null;
                    $approval['job_created_at'] = $jobDateRecord && $jobDateRecord->created_at
                        ? Carbon::parse($jobDateRecord->created_at)->format('Y-m-d h:i:s A')
                        : null;
                }
                unset($approval);
            }

            /*
            |--------------------------------------------------------------------------
            | Own Job Status Master
            |--------------------------------------------------------------------------
            |
            | IMPORTANT:
            |
            | Status master comes from ALL jobs created by this user.
            | It does NOT depend on current pagination.
            |--------------------------------------------------------------------------
            */

            $ownJobStatusIds =
                JobBasicDetail::query()
                    ->where(
                        'recruiter_id',
                        $user->id
                    )
                    ->whereNotNull(
                        'status_id'
                    )
                    ->select(
                        'status_id'
                    )
                    ->distinct()
                    ->pluck(
                        'status_id'
                    )
                    ->filter()
                    ->map(
                        fn ($id) =>
                            (int) $id
                    )
                    ->values();

            $ownStatuses =
                \App\Models\Common\Status::query()
                    ->whereIn(
                        'id',
                        $ownJobStatusIds
                            ->all()
                    )
                    ->get([
                        'id',
                        'name',
                        'short_code',
                    ])
                    ->map(
                        fn ($status) => [
                            'id' =>
                                $status->id,

                            'name' =>
                                $status->name,

                            'short_code' =>
                                $status
                                    ->short_code,
                        ]
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Daily Count Query
            |--------------------------------------------------------------------------
            */

            $dailyJobQuery =
                JobBasicDetail::query()
                    ->where(
                        'recruiter_id',
                        $user->id
                    );

            /*
            |--------------------------------------------------------------------------
            | Same Status Filter
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled(
                    'status_id'
                )
            ) {
                $dailyJobQuery
                    ->where(
                        'status_id',
                        (int)
                        $request->status_id
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Same Job Filter
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled(
                    'job_id'
                )
            ) {
                $dailyJobQuery
                    ->where(
                        'id',
                        (int)
                        $request->job_id
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Company Filter
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled(
                    'company_id'
                )
            ) {
                $dailyJobQuery
                    ->whereHas(
                        'companyDetail',
                        function ($query) use (
                            $request
                        ) {
                            $query->where(
                                'company_id',
                                (int)
                                $request
                                    ->company_id
                            );
                        }
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Internal Recruiter Filter
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled(
                    'internal_recruiter_id'
                )
            ) {
                $dailyJobQuery
                    ->whereHas(
                        'internalRecruiterResponsibilities',
                        function ($query) use (
                            $request
                        ) {
                            $query
                                ->where(
                                    'user_id',
                                    (int)
                                    $request
                                        ->internal_recruiter_id
                                )
                                ->where(
                                    'job_approval',
                                    true
                                );
                        }
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Job Source Filter
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled(
                    'job_source'
                )
                &&
                $request->job_source
                !== 'all'
            ) {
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
                        ->whereNotNull(
                            'ats_job_id'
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
                        ->toArray();

                if (
                    $request->job_source ===
                    'ats_posted_workassist_job'
                ) {
                    $dailyJobQuery
                        ->whereIn(
                            'id',
                            $mappedAtsJobIds
                        );
                }

                if (
                    $request->job_source ===
                    'ats_jobs_only'
                ) {
                    if (
                        ! empty(
                            $mappedAtsJobIds
                        )
                    ) {
                        $dailyJobQuery
                            ->whereNotIn(
                                'id',
                                $mappedAtsJobIds
                            );
                    }
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Date Filters
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled(
                    'from_date'
                )
            ) {
                $dailyJobQuery
                    ->whereDate(
                        'created_at',
                        '>=',
                        $request->from_date
                    );
            }

            if (
                $request->filled(
                    'to_date'
                )
            ) {
                $dailyJobQuery
                    ->whereDate(
                        'created_at',
                        '<=',
                        $request->to_date
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Search
            |--------------------------------------------------------------------------
            */
           // START: My Job Approval Query Status Filter

$visibleJobQueries = app(
    \App\Services\Approvals\ApprovalQueryService::class
)->scope($user)
    ->where('approval_type', 'job');

if ($request->filled('query_status')) {

    $queryStatus = $request->input('query_status');

    $dailyJobQuery->whereHas(
        'approvalQueries',
        function ($approvalQuery) use (
            $visibleJobQueries,
            $queryStatus
        ) {
            $approvalQuery
                ->where(
                    'ats_approval_queries.status',
                    $queryStatus
                )
                ->whereIn(
                    'ats_approval_queries.id',
                    (clone $visibleJobQueries)
                        ->where('status', $queryStatus)
                        ->select('ats_approval_queries.id')
                );
        }
    );
}

// END: My Job Approval Query Status Filter

            if (
                $request->filled('job_search')
                || $request->filled('search')
            ) {
                $search = trim((string) (
                    $request->filled('job_search')
                        ? $request->input('job_search')
                        : $request->input('search')
                ));

                $dailyJobQuery
                    ->where(
                       function ($query) use (
    $search,
    $visibleJobQueries
) {
                            $query
                                ->where(
                                    'job_title',
                                    'like',
                                    '%' .
                                    $search .
                                    '%'
                                );

                            if (
                                is_numeric(
                                    $search
                                )
                            ) {
                                $query
                                    ->orWhere(
                                        'id',
                                        (int)
                                        $search
                                    );
                            }

                            $query
                                ->orWhereHas(
                                    'jobLocation',
                                    function ($locationQuery) use (
                                        $search
                                    ) {
                                        $locationQuery
                                            ->where(
                                                'city_name',
                                                'like',
                                                '%' .
                                                $search .
                                                '%'
                                            );
                                    }
                                )

                                ->orWhereHas(
                                    'companyDetail.company',
                                    function ($companyQuery) use (
                                        $search
                                    ) {
                                        $companyQuery
                                            ->where(
                                                'company_name',
                                                'like',
                                                '%' .
                                                $search .
                                                '%'
                                            )
                                            ->orWhere(
                                                'company_code',
                                                'like',
                                                '%' .
                                                $search .
                                                '%'
                                            );
                                                                        }
                                );

                            // Company ID and Query ID Search
                            if (ctype_digit($search)) {

                                $query->orWhereHas(
                                    'companyDetail.company',
                                    function ($companyQuery) use ($search) {
                                        $companyQuery->where(
                                            'id',
                                            (int) $search
                                        );
                                    }
                                );

                                $query->orWhereHas(
                                    'approvalQueries',
                                    function ($approvalQuery) use (
                                        $search,
                                        $visibleJobQueries
                                    ) {
                                        $approvalQuery
                                            ->where(
                                                'ats_approval_queries.id',
                                                (int) $search
                                            )
                                            ->whereIn(
                                                'ats_approval_queries.id',
                                                (clone $visibleJobQueries)
                                                    ->select('ats_approval_queries.id')
                                            );
                                    }
                                );
                            }
                        }
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Daily Counts
            |--------------------------------------------------------------------------
            */

            $dailyJobRows =
                $dailyJobQuery
                    ->selectRaw(
                        'DATE(created_at) as report_date, status_id, COUNT(*) as total'
                    )
                    ->groupBy(
                        DB::raw(
                            'DATE(created_at)'
                        ),
                        'status_id'
                    )
                    ->orderByDesc(
                        'report_date'
                    )
                    ->get();

            $statusNames =
                \App\Models\Common\Status::query()
                    ->whereIn(
                        'id',
                        $dailyJobRows
                            ->pluck(
                                'status_id'
                            )
                            ->filter()
                            ->unique()
                            ->values()
                            ->all()
                    )
                    ->get([
                        'id',
                        'name',
                        'short_code',
                    ])
                    ->keyBy(
                        'id'
                    );

            $dailyCounts =
                $dailyJobRows
                    ->groupBy(
                        'report_date'
                    )
                    ->map(
                        function (
                            $rows,
                            $date
                        ) use (
                            $statusNames
                        ) {
                            return [
                                'date' =>
                                    $date,

                                'total' =>
                                    (int)
                                    $rows
                                        ->sum(
                                            'total'
                                        ),

                                'statuses' =>
                                    $rows
                                        ->map(
                                            function (
                                                $row
                                            ) use (
                                                $statusNames
                                            ) {
                                                $status =
                                                    $statusNames
                                                        ->get(
                                                            $row
                                                                ->status_id
                                                        );

                                                return [
                                                    'id' =>
                                                        (int)
                                                        $row
                                                            ->status_id,

                                                    'name' =>
                                                        $status
                                                            ?->name,

                                                    'short_code' =>
                                                        $status
                                                            ?->short_code,

                                                    'count' =>
                                                        (int)
                                                        $row
                                                            ->total,
                                                ];
                                            }
                                        )
                                        ->values(),
                            ];
                        }
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Replace Only Status Master
            |--------------------------------------------------------------------------
            */

            if (
                isset(
                    $payload['data']
                        ['master_data']
                )
            ) {
                $payload['data']
                    ['master_data']
                    ['statuses'] =
                        $ownStatuses;
            }

            /*
            |--------------------------------------------------------------------------
            | Daily Count
            |--------------------------------------------------------------------------
            */

            $payload['data']
                ['daily_counts'] =
                    $dailyCounts;

            /*
            |--------------------------------------------------------------------------
            | Pagination Links
            |--------------------------------------------------------------------------
            */

            if (
                isset(
                    $payload['data']
                        ['pagination']
                )
            ) {
                $pagination =
                    $payload['data']
                        ['pagination'];

                $currentPage =
                    (int)
                    (
                        $pagination[
                            'current_page'
                        ]
                        ?? 1
                    );

                $lastPage =
                    max(
                        1,
                        (int)
                        (
                            $pagination[
                                'last_page'
                            ]
                            ?? 1
                        )
                    );

                $buildUrl =
                    function (
                        int $page
                    ) use (
                        $request
                    ) {
                        return
                            $request->url()
                            .
                            '?'
                            .
                            http_build_query(
                                array_merge(
                                    $request
                                        ->except(
                                            'page'
                                        ),
                                    [
                                        'page' =>
                                            $page,
                                    ]
                                )
                            );
                    };

                $payload['data']
                    ['pagination']
                    ['first_page_url'] =
                        $buildUrl(
                            1
                        );

                $payload['data']
                    ['pagination']
                    ['last_page_url'] =
                        $buildUrl(
                            $lastPage
                        );

                $payload['data']
                    ['pagination']
                    ['prev_page_url'] =
                        $currentPage > 1
                            ? $buildUrl(
                                $currentPage - 1
                            )
                            : null;

                $payload['data']
                    ['pagination']
                    ['next_page_url'] =
                        $currentPage <
                        $lastPage
                            ? $buildUrl(
                                $currentPage + 1
                            )
                            : null;

                $links =
                    [];

                $links[] = [
                    'url' =>
                        $currentPage > 1
                            ? $buildUrl(
                                $currentPage - 1
                            )
                            : null,

                    'label' =>
                        '&laquo; Previous',

                    'active' =>
                        false,
                ];

                for (
                    $linkPage = 1;
                    $linkPage <= $lastPage;
                    $linkPage++
                ) {
                    $links[] = [
                        'url' =>
                            $buildUrl(
                                $linkPage
                            ),

                        'label' =>
                            (string)
                            $linkPage,

                        'active' =>
                            $linkPage ===
                            $currentPage,
                    ];
                }

                $links[] = [
                    'url' =>
                        $currentPage <
                        $lastPage
                            ? $buildUrl(
                                $currentPage + 1
                            )
                            : null,

                    'label' =>
                        'Next &raquo;',

                    'active' =>
                        false,
                ];

                $payload['data']
                    ['pagination']
                    ['links'] =
                        $links;
            }


            /* My Approval response: one status master and no repeated card details. */
            if (isset($payload['data']['master_data']) && is_array($payload['data']['master_data'])) {
                unset(
                    $payload['data']['master_data']['status'],
                    $payload['data']['master_data']['internal_recruiters'],
                    $payload['data']['master_data']['requested_by'],
                    $payload['data']['master_data']['owners'],
                    $payload['data']['master_data']['owner'],
                    $payload['data']['master_data']['recruiters']
                );
            }
            // My Approval card: resolve ATS profile images using the same avatar_url accessor as Job List.
            // Preserve the existing card fields and the response shape.
            if (isset($payload['data']['approvals']) && is_array($payload['data']['approvals'])) {
                $cardUserIds = collect($payload['data']['approvals'])
                    ->flatMap(function ($row) {
                        return [
                            data_get($row, 'approval_card.requested_by.id'),
                            data_get($row, 'approval_card.approved_by.id'),
                        ];
                    })
                    ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
                    ->map(fn ($id) => (int) $id)
                    ->unique()->values()->all();

                $cardUsers = User::query()
                    ->where('organization_id', $organizationId)
                    ->whereIn('id', $cardUserIds)
                    ->get()->keyBy('id');

                foreach ($payload['data']['approvals'] as &$item) {
                    foreach (['requested_by', 'approved_by'] as $actorKey) {
                        $actorId = data_get($item, 'approval_card.' . $actorKey . '.id');
                        $actor = $actorId ? $cardUsers->get((int) $actorId) : null;
                        if ($actor && isset($item['approval_card'][$actorKey]) && is_array($item['approval_card'][$actorKey])) {
                            $item['approval_card'][$actorKey]['profile_image'] = $actor->avatar_url ?: ($actor->profile_image ?? null);
                        }
                    }

                    // Keep remarks in the approval card only, not duplicated outside it.
                    if (isset($item['approval_card']) && is_array($item['approval_card'])) {
                        $remarks = data_get($item, 'approval_card.remarks');
                        if ($remarks === null || $remarks === '') {
                            $remarks = $item['remarks'] ?? $item['remark'] ?? $item['rejection_reason'] ?? null;
                        }
                        $item['approval_card']['remarks'] = $remarks;
                    }
                }
                unset($item);
            }

            if (isset($payload['data']['approvals']) && is_array($payload['data']['approvals'])) {
                foreach ($payload['data']['approvals'] as &$item) {
                    unset(
                        $item['requested_by'], $item['requested_on'],
                        $item['approved_by'], $item['reviewed_by'], $item['reviewed_on'],
                        $item['approvers'], $item['approval_progress'],
                        $item['internal_recruiters'], $item['owners'], $item['owner'],
                        $item['audit_log']
                    );
                }
                unset($item);
            }

            return response()->json(
                $payload,
                $response->getStatusCode()
            );
        }

        /*
        |--------------------------------------------------------------------------
        | CV APPROVAL STATUS
        |--------------------------------------------------------------------------
        */

        $cvRequest =
            clone $request;

        /*
        |--------------------------------------------------------------------------
        | Force Logged-in User As Requester
        |--------------------------------------------------------------------------
        */

        $cvRequest->attributes->set('internal_my_approval_tracking', true);
        $cvRequest->attributes->set('internal_approval_query_viewer', $user);

        $cvRequest->merge([
            'requested_by' =>
                (int) $user->id,
        ]);

        $cvRequest
            ->setUserResolver(
                function () use (
                    $proxyUser
                ) {
                    return $proxyUser;
                }
            );

        /*
        |--------------------------------------------------------------------------
        | Existing CV Approval Controller
        |--------------------------------------------------------------------------
        */

        $cvController =
            app(
                CvApprovalController::class
            );

        $response =
            $cvController->index(
                $cvRequest
            );

        $payload =
            $response->getData(
                true
            );

        /*
        |--------------------------------------------------------------------------
        | Own CV Status Master
        |--------------------------------------------------------------------------
        |
        | Complete logged-in user's approval table.
        | Never based on current page.
        |--------------------------------------------------------------------------
        */

        $ownCvStatuses =
            \App\Models\Approval\AtsCandidateCvApproval::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'requested_by',
                    $user->id
                )
                ->whereNotNull(
                    'status'
                )
                ->select(
                    'status'
                )
                ->distinct()
                ->pluck(
                    'status'
                )
                ->filter()
                ->map(
                    fn ($status) => [
                        'id' =>
                            $status,

                        'name' =>
                            $status,

                        'short_code' =>
                            strtolower(
                                str_replace(
                                    ' ',
                                    '_',
                                    $status
                                )
                            ),
                    ]
                )
                ->values();

        /*
        |--------------------------------------------------------------------------
        | Daily CV Count Query
        |--------------------------------------------------------------------------
        */

        $dailyCvQuery =
            \App\Models\Approval\AtsCandidateCvApproval::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'requested_by',
                    $user->id
                );

        if (
            $request->filled(
                'status'
            )
        ) {
            $dailyCvQuery
                ->where(
                    'status',
                    $request->status
                );
        }

        if (
            $request->filled(
                'job_id'
            )
        ) {
            $dailyCvQuery
                ->where(
                    'job_id',
                    (int)
                    $request->job_id
                );
        }

        if (
            $request->filled(
                'candidate_source'
            )
        ) {
            $dailyCvQuery
                ->where(
                    'candidate_source',
                    $request
                        ->candidate_source
                );
        }

        if (
            $request->filled(
                'job_source'
            )
        ) {
            $dailyCvQuery
                ->where(
                    'job_source',
                    $request
                        ->job_source
                );
        }

        if (
            $request->filled(
                'pipeline_id'
            )
        ) {
            $pipelineJobIds =
                \App\Models\Pipeline\JobPipelineMapping::query()
                    ->where(
                        'organization_id',
                        $organizationId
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

            $dailyCvQuery
                ->whereIn(
                    'job_id',
                    $pipelineJobIds
                );
        }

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

            $dailyCvQuery
                ->whereIn(
                    'job_id',
                    $internalRecruiterJobIds
                );
        }

        if (
            $request->filled(
                'from_date'
            )
        ) {
            $dailyCvQuery
                ->whereDate(
                    'requested_at',
                    '>=',
                    $request->from_date
                );
        }

        if (
            $request->filled(
                'to_date'
            )
        ) {
            $dailyCvQuery
                ->whereDate(
                    'requested_at',
                    '<=',
                    $request->to_date
                );
        }

// START: My CV Approval Query Status Filter

$visibleCvQueries = app(
    \App\Services\Approvals\ApprovalQueryService::class
)->scope($user)
    ->where('approval_type', 'cv');

if ($request->filled('query_status')) {

    $queryStatus = $request->input('query_status');

    $dailyCvQuery->whereHas(
        'approvalQueries',
        function ($approvalQuery) use (
            $visibleCvQueries,
            $queryStatus
        ) {
            $approvalQuery
                ->where(
                    'ats_approval_queries.status',
                    $queryStatus
                )
                ->whereIn(
                    'ats_approval_queries.id',
                    (clone $visibleCvQueries)
                        ->where('status', $queryStatus)
                        ->select('ats_approval_queries.id')
                );
        }
    );
}

// END: My CV Approval Query Status Filter
if ($request->filled('search')) {

    $search = trim((string) $request->search);

    $dailyCvQuery->where(
        function ($query) use (
            $search,
            $visibleCvQueries
        ) {

            if (is_numeric($search)) {
                $query
                    ->where('id', (int) $search)
                    ->orWhere('job_id', (int) $search)
                    ->orWhere('candidate_id', (int) $search)
                    ->orWhere('external_candidate_id', (int) $search);
            }

            $query->orWhereHas(
                'candidate',
                function ($candidateQuery) use ($search) {
                    $candidateQuery
                        ->where('full_name', 'like', '%' . $search . '%')
                        ->orWhere('email', 'like', '%' . $search . '%')
                        ->orWhere('mobile_number', 'like', '%' . $search . '%');
                }
            );

            // Company Name and Company ID Search
            $query->orWhereHas(
                'job.companyDetail.company',
                function ($companyQuery) use ($search) {
                    $companyQuery
                        ->where('company_name', 'like', '%' . $search . '%')
                        ->orWhere('company_code', 'like', '%' . $search . '%');

                    if (ctype_digit($search)) {
                        $companyQuery->orWhere('id', (int) $search);
                    }
                }
            );

            // Query ID Search
            if (ctype_digit($search)) {
                $query->orWhereHas(
                    'approvalQueries',
                    function ($approvalQuery) use (
                        $search,
                        $visibleCvQueries
                    ) {
                        $approvalQuery
                            ->where(
                                'ats_approval_queries.id',
                                (int) $search
                            )
                            ->whereIn(
                                'ats_approval_queries.id',
                                (clone $visibleCvQueries)
                                    ->select('ats_approval_queries.id')
                            );
                    }
                );
            }
        }
    );
}


        /*
        |--------------------------------------------------------------------------
        | Daily CV Counts
        |--------------------------------------------------------------------------
        */

        $dailyCvRows =
            $dailyCvQuery
                ->selectRaw(
                    'DATE(requested_at) as report_date, status, COUNT(*) as total'
                )
                ->groupBy(
                    DB::raw(
                        'DATE(requested_at)'
                    ),
                    'status'
                )
                ->orderByDesc(
                    'report_date'
                )
                ->get();

        $dailyCounts =
            $dailyCvRows
                ->groupBy(
                    'report_date'
                )
                ->map(
                    function (
                        $rows,
                        $date
                    ) {
                        return [
                            'date' =>
                                $date,

                            'total' =>
                                (int)
                                $rows
                                    ->sum(
                                        'total'
                                    ),

                            'statuses' =>
                                $rows
                                    ->map(
                                        fn ($row) => [
                                            'id' =>
                                                $row
                                                    ->status,

                                            'name' =>
                                                $row
                                                    ->status,

                                            'short_code' =>
                                                strtolower(
                                                    str_replace(
                                                        ' ',
                                                        '_',
                                                        $row
                                                            ->status
                                                    )
                                                ),

                                            'count' =>
                                                (int)
                                                $row
                                                    ->total,
                                        ]
                                    )
                                    ->values(),
                        ];
                    }
                )
                ->values();

        /*
        |--------------------------------------------------------------------------
        | Replace Status Master
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $payload['data']
                    ['master_data']
            )
        ) {
            $payload['data']
                ['master_data']
                ['statuses'] =
                    $ownCvStatuses;
        }

        $payload['data']
            ['daily_counts'] =
                $dailyCounts;

        /*
        |--------------------------------------------------------------------------
        | Pagination Links
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $payload['data']
                    ['pagination']
            )
        ) {
            $pagination =
                $payload['data']
                    ['pagination'];

            $currentPage =
                (int)
                (
                    $pagination[
                        'current_page'
                    ]
                    ?? 1
                );

            $lastPage =
                max(
                    1,
                    (int)
                    (
                        $pagination[
                            'last_page'
                        ]
                        ?? 1
                    )
                );

            $buildUrl =
                function (
                    int $page
                ) use (
                    $request
                ) {
                    return
                        $request->url()
                        .
                        '?'
                        .
                        http_build_query(
                            array_merge(
                                $request
                                    ->except(
                                        'page'
                                    ),
                                [
                                    'page' =>
                                        $page,
                                ]
                            )
                        );
                };

            $payload['data']
                ['pagination']
                ['first_page_url'] =
                    $buildUrl(
                        1
                    );

            $payload['data']
                ['pagination']
                ['last_page_url'] =
                    $buildUrl(
                        $lastPage
                    );

            $payload['data']
                ['pagination']
                ['prev_page_url'] =
                    $currentPage > 1
                        ? $buildUrl(
                            $currentPage - 1
                        )
                        : null;

            $payload['data']
                ['pagination']
                ['next_page_url'] =
                    $currentPage <
                    $lastPage
                        ? $buildUrl(
                            $currentPage + 1
                        )
                        : null;

            $links =
                [];

            $links[] = [
                'url' =>
                    $currentPage > 1
                        ? $buildUrl(
                            $currentPage - 1
                        )
                        : null,

                'label' =>
                    '&laquo; Previous',

                'active' =>
                    false,
            ];

            for (
                $linkPage = 1;
                $linkPage <= $lastPage;
                $linkPage++
            ) {
                $links[] = [
                    'url' =>
                        $buildUrl(
                            $linkPage
                        ),

                    'label' =>
                        (string)
                        $linkPage,

                    'active' =>
                        $linkPage ===
                        $currentPage,
                ];
            }

            $links[] = [
                'url' =>
                    $currentPage <
                    $lastPage
                        ? $buildUrl(
                            $currentPage + 1
                        )
                        : null,

                'label' =>
                    'Next &raquo;',

                'active' =>
                    false,
            ];

            $payload['data']
                ['pagination']
                ['links'] =
                    $links;
        }

        // My CV: resolve actors from the approval's actual ATS user IDs, not
        // only from the nested response (which may have missing relationships).
        if (isset($payload['data']['approvals']) && is_array($payload['data']['approvals'])) {
            $cvApprovalIds = collect($payload['data']['approvals'])
                ->pluck('cv_approval_id')->filter()->unique()->values()->all();
            $cvApprovalRecords = \App\Models\Approval\AtsCandidateCvApproval::query()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $cvApprovalIds)
                ->get(['id', 'requested_by', 'reviewed_by'])->keyBy('id');

            $actorIds = $cvApprovalRecords->flatMap(fn ($record) => [
                $record->requested_by, $record->reviewed_by,
            ])->filter()->unique()->values()->all();
            $cvActors = User::query()->where('organization_id', $organizationId)
                ->whereIn('id', $actorIds)->get()->keyBy('id');

                // Resolve missing ATS avatars through mapped Workassist recruiter IDs.
            $workassistImages = [];
            $mappingByAtsUser = AtsUserRecruiterMapping::query()
                ->where('organization_id', $organizationId)
                ->where('external_platform', 'workassist')
                ->whereIn('ats_user_id', $actorIds)
                ->whereNotNull('external_recruiter_id')
                ->get(['ats_user_id', 'external_recruiter_id'])
                ->keyBy('ats_user_id');
            $externalIds = $mappingByAtsUser->pluck('external_recruiter_id')->unique()->values()->all();
            if ($externalIds && env('WORKASSIST_API_URL') && env('WORKASSIST_ATS_AUTH_KEY')) {
                try {
                    $imageResponse = Http::connectTimeout(3)->timeout(10)
                        ->withHeaders([
                            'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
                            'Accept' => 'application/json',
                        ])
                        ->post(rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/recruiter/profile-images', [
                            'recruiter_ids' => $externalIds,
                        ]);
                    if ($imageResponse->successful() && (int) $imageResponse->json('status') === 200) {
                        $workassistImages = collect($imageResponse->json('data', []))
                            ->pluck('profile_image', 'recruiter_id')->all();
                    }
                } catch (\Throwable $exception) {
                    Log::warning('My CV Workassist recruiter images unavailable', ['message' => $exception->getMessage()]);
                }
            }


            $jobIds = collect($payload['data']['approvals'])
                ->pluck('job.job_id')->filter()->unique()->values()->all();
            $jobs = JobBasicDetail::query()->whereIn('id', $jobIds)
                ->get(['id', 'created_at'])->keyBy('id');

            foreach ($payload['data']['approvals'] as &$cvItem) {
                $approvalRecord = $cvApprovalRecords->get($cvItem['cv_approval_id'] ?? null);
                foreach (['requested_by' => 'requested_by', 'approved_by' => 'reviewed_by'] as $cardKey => $column) {
                    $actorId = $approvalRecord?->{$column};
                    $actor = $actorId ? $cvActors->get((int) $actorId) : null;
                    if (! $actor) {
                        continue;
                    }
                    $person = $this->approvalCardPerson($actor);
                    // Keep existing nonempty fields and fill missing image/actor details.
                    $existing = data_get($cvItem, 'approval_card.' . $cardKey, []);
                    $cvItem['approval_card'][$cardKey] = array_merge(
                        $person,
                        is_array($existing) ? array_filter($existing, fn ($value) => $value !== null && $value !== '') : []
                    );
                    $externalId = $mappingByAtsUser->get((int) $actorId)?->external_recruiter_id;
                    $cvItem['approval_card'][$cardKey]['profile_image'] =
                        $actor->avatar_url ?: (
                            $actor->profile_image ?: (
                                ($externalId ? ($workassistImages[$externalId] ?? null) : null) ?: (
                                    $actor->avatar ? \Illuminate\Support\Facades\Storage::url($actor->avatar) : null
                                )
                            )
                        );
                }
                $job = $jobs->get(data_get($cvItem, 'job.job_id'));
                $cvItem['job']['created_at'] = $job?->created_at
                    ? Carbon::parse($job->created_at)->format('Y-m-d h:i:s A')
                    : null;
            }
            unset($cvItem);
        }


        if (isset($payload['data']['master_data']) && is_array($payload['data']['master_data'])) {
            unset(
                $payload['data']['master_data']['status'],
                $payload['data']['master_data']['internal_recruiters'],
                $payload['data']['master_data']['requested_by'],
                $payload['data']['master_data']['owners'],
                $payload['data']['master_data']['owner'],
                $payload['data']['master_data']['recruiters']
            );
        }
        if (isset($payload['data']['approvals']) && is_array($payload['data']['approvals'])) {
            foreach ($payload['data']['approvals'] as &$item) {
                unset(
                    $item['requested_by'], $item['requested_on'],
                    $item['reviewed_by'], $item['reviewed_on'],
                    $item['internal_recruiters'], $item['owners'], $item['owner'],
                    $item['audit_log']
                );
            }
            unset($item);
        }

        return response()->json(
            $payload,
            $response->getStatusCode()
        );

    } catch (\Throwable $e) {

        Log::error(
            'My approval status error: ' .
            $e->getMessage(),
            [
                'user_id' =>
                    $request->user()?->id,

                'type' =>
                    $request->type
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

public function myJobSourcing(Request $request)
{
    try {
        $user = $request->user();
        $organizationId = $user->organization_id;

        $validator = \Illuminate\Support\Facades\Validator::make(
            $request->all(),
            [
                'search' => 'nullable|string|max:255',
                'job_id' => 'nullable|integer|min:1',
                'job_title' => 'nullable|string|max:255',
                'candidate_id' => 'nullable|integer|min:1',
                'name' => 'nullable|string|max:255',
                'email' => 'nullable|string|max:255',
                'requested_by' => 'nullable|integer|min:1',
                'status' => 'nullable|in:all,Pending,Approved,Rejected',
                'page' => 'nullable|integer|min:1',
                'per_page' => 'nullable|integer|min:1|max:100',
            ]
        );

        if ($validator->fails()) {
           return response()->json(
    data_res(
        422,
        // config('api_messages.invalid'),
        $validator->errors()->first(),
        $validator->errors()
    ),
    422
);
        }

        $data = $validator->validated();

        $search = trim($data['search'] ?? '');
        $jobTitle = trim($data['job_title'] ?? '');
        $candidateName = trim($data['name'] ?? '');
        $email = trim($data['email'] ?? '');

        $page = (int) ($data['page'] ?? 1);
        $perPage = (int) ($data['per_page'] ?? 10);

        /*
        |--------------------------------------------------------------------------
        | Only Login User's Created Jobs
        |--------------------------------------------------------------------------
        */

        $jobsQuery = \App\Models\Job\JobBasicDetail::query()
            ->where('recruiter_id', $user->id);

        /*
        |--------------------------------------------------------------------------
        | Base Sourcing Query
        |--------------------------------------------------------------------------
        */

        $baseQuery =
            \App\Models\Approval\AtsCandidateCvApproval::query()
                ->where('organization_id', $organizationId)
                ->whereIn('job_source', [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ])
                ->where('requested_by', '!=', $user->id)
                ->whereIn(
                    'job_id',
                    (clone $jobsQuery)->select('id')
                );

        /*
        |--------------------------------------------------------------------------
        | Latest CV Approval Record
        |--------------------------------------------------------------------------
        */

        $approvalTable =
            (new \App\Models\Approval\AtsCandidateCvApproval())
                ->getTable();

        $baseQuery->whereNotExists(
            function ($query) use ($approvalTable) {
                $query->selectRaw('1')
                    ->from($approvalTable . ' as latest_cv')
                    ->whereColumn(
                        'latest_cv.organization_id',
                        $approvalTable . '.organization_id'
                    )
                    ->whereColumn(
                        'latest_cv.job_id',
                        $approvalTable . '.job_id'
                    )
                    ->whereColumn(
                        'latest_cv.job_source',
                        $approvalTable . '.job_source'
                    )
                    ->whereColumn(
                        'latest_cv.candidate_source',
                        $approvalTable . '.candidate_source'
                    )
                    ->whereColumn(
                        'latest_cv.id',
                        '>',
                        $approvalTable . '.id'
                    )
                    ->where(function ($candidateQuery) use (
                        $approvalTable
                    ) {
                        $candidateQuery->where(function ($local) use (
                            $approvalTable
                        ) {
                            $local->where(
                                'latest_cv.candidate_source',
                                'ats_candidate'
                            )->whereColumn(
                                'latest_cv.candidate_id',
                                $approvalTable . '.candidate_id'
                            );
                        })->orWhere(function ($remote) use (
                            $approvalTable
                        ) {
                            $remote->where(
                                'latest_cv.candidate_source',
                                'workassist_candidate'
                            )->whereColumn(
                                'latest_cv.external_candidate_id',
                                $approvalTable . '.external_candidate_id'
                            );
                        });
                    });
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Unique Sourcing Users Master
        |--------------------------------------------------------------------------
        */

        $sourcedUserIds = (clone $baseQuery)
            ->whereNotNull('requested_by')
            ->distinct()
            ->pluck('requested_by');

        $sourcedByMaster = \App\Models\User::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $sourcedUserIds)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get([
                'id',
                'first_name',
                'last_name',
            ])
            ->map(function ($person) {
                return [
                    'id' => (int) $person->id,
                    'name' => trim(
                        ($person->first_name ?? '')
                        . ' '
                        . ($person->last_name ?? '')
                    ),
                ];
            })
            ->values();

       $masterData = [
    'sourced_by' => $sourcedByMaster,
    'cv_approval_statuses' => [
        'Pending',
        'Approved',
        'Rejected',
    ],
];

        /*
        |--------------------------------------------------------------------------
        | Apply Job Filters
        |--------------------------------------------------------------------------
        */

        $approvalQuery = clone $baseQuery;

        if (! empty($data['job_id'])) {
            $jobId = (int) $data['job_id'];

            $approvalQuery->where(function ($query) use ($jobId) {
                $query->where('job_id', $jobId)
                    ->orWhere('external_job_id', $jobId);
            });
        }

        if ($jobTitle !== '') {
            $approvalQuery->whereHas(
                'job',
                function ($query) use ($jobTitle) {
                    $query->where(
                        'job_title',
                        'like',
                        '%' . $jobTitle . '%'
                    );
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate ID Filter
        |--------------------------------------------------------------------------
        */

        if (! empty($data['candidate_id'])) {
            $candidateId = (int) $data['candidate_id'];

            $approvalQuery->where(function ($query) use (
                $candidateId
            ) {
                $query->where(function ($local) use (
                    $candidateId
                ) {
                    $local->where(
                        'candidate_source',
                        'ats_candidate'
                    )->where(
                        'candidate_id',
                        $candidateId
                    );
                })->orWhere(function ($remote) use (
                    $candidateId
                ) {
                    $remote->where(
                        'candidate_source',
                        'workassist_candidate'
                    )->where(
                        'external_candidate_id',
                        $candidateId
                    );
                });
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Requested By Filter
        |--------------------------------------------------------------------------
        |
        | Common ATS parameter: requested_by
        |
        */

        if (! empty($data['requested_by'])) {
            $approvalQuery->where(
                'requested_by',
                (int) $data['requested_by']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Workassist Candidate Batch Fetch
        |--------------------------------------------------------------------------
        */

        $remoteCandidates = collect();

        $fetchWorkassistCandidates = function ($ids) {
            $result = collect();

            $ids = collect($ids)
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            foreach ($ids->chunk(100) as $chunk) {
                $response =
                    \Illuminate\Support\Facades\Http::connectTimeout(5)
                        ->timeout(20)
                        ->withHeaders([
                            'authkey' => env(
                                'WORKASSIST_ATS_AUTH_KEY'
                            ),
                            'Accept' => 'application/json',
                        ])
                        ->post(
                            rtrim(
                                (string) env('WORKASSIST_API_URL'),
                                '/'
                            ) . '/api/v1/ats/job-seekers-details',
                            [
                                'job_seeker_ids' =>
                                    $chunk->values()->all(),
                            ]
                        );

                if (
                    ! $response->successful()
                    || (int) $response->json('status') !== 200
                ) {
                    throw new \RuntimeException(
                        'Unable to fetch Workassist candidates.'
                    );
                }

                $payload = $response->json('data', []);

                $items =
                    data_get($payload, 'job_seekers.data')
                    ?? data_get($payload, 'job_seekers')
                    ?? data_get($payload, 'data')
                    ?? $payload;

                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $id = (int) (
                        $item['id']
                        ?? $item['job_seeker_id']
                        ?? 0
                    );

                    if ($id && $chunk->contains($id)) {
                        $result->put($id, $item);
                    }
                }
            }

            return $result;
        };

        /*
        |--------------------------------------------------------------------------
        | Candidate Name Resolver
        |--------------------------------------------------------------------------
        */

        $resolveCandidateName = function ($candidate) {
            if (! $candidate) {
                return null;
            }

            $name = data_get($candidate, 'full_name')
                ?: data_get($candidate, 'name');

            if (! $name) {
                $name = trim(
                    data_get($candidate, 'first_name', '')
                    . ' '
                    . data_get($candidate, 'middle_name', '')
                    . ' '
                    . data_get($candidate, 'last_name', '')
                );
            }

            return trim((string) $name) ?: null;
        };

        /*
        |--------------------------------------------------------------------------
        | Fetch Eligible Workassist Candidates For Search
        |--------------------------------------------------------------------------
        */

        if (
            $search !== ''
            || $candidateName !== ''
            || $email !== ''
        ) {
            $remoteIds = (clone $approvalQuery)
                ->where(
                    'candidate_source',
                    'workassist_candidate'
                )
                ->whereNotNull('external_candidate_id')
                ->distinct()
                ->pluck('external_candidate_id');

            $remoteCandidates =
                $fetchWorkassistCandidates($remoteIds);
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate Name And Email Filters
        |--------------------------------------------------------------------------
        */

        $applyCandidateFilter = function (
            $field,
            $value
        ) use (
            $approvalQuery,
            $remoteCandidates,
            $resolveCandidateName
        ) {
            if ($value === '') {
                return;
            }

            $matchedRemoteIds = $remoteCandidates
                ->filter(function ($candidate) use (
                    $field,
                    $value,
                    $resolveCandidateName
                ) {
                    $actualValue = $field === 'full_name'
                        ? $resolveCandidateName($candidate)
                        : data_get($candidate, 'email');

                    return mb_stripos(
                        (string) $actualValue,
                        $value
                    ) !== false;
                })
                ->keys()
                ->all();

            $approvalQuery->where(function ($query) use (
                $field,
                $value,
                $matchedRemoteIds
            ) {
                $query->where(function ($local) use (
                    $field,
                    $value
                ) {
                    $local->where(
                        'candidate_source',
                        'ats_candidate'
                    )->whereHas(
                        'candidate',
                        function ($candidate) use (
                            $field,
                            $value
                        ) {
                            $candidate->where(
                                $field,
                                'like',
                                '%' . $value . '%'
                            );
                        }
                    );
                })->orWhere(function ($remote) use (
                    $matchedRemoteIds
                ) {
                    $remote->where(
                        'candidate_source',
                        'workassist_candidate'
                    )->whereIn(
                        'external_candidate_id',
                        $matchedRemoteIds
                    );
                });
            });
        };

        $applyCandidateFilter(
            'full_name',
            $candidateName
        );

        $applyCandidateFilter(
            'email',
            $email
        );

        /*
        |--------------------------------------------------------------------------
        | Common Search
        |--------------------------------------------------------------------------
        |
        | Job ID
        | External Job ID
        | Job Title
        | ATS Candidate ID
        | Workassist Candidate ID
        | Candidate Name
        | Candidate Email
        |
        */

        if ($search !== '') {
            $matchedRemoteIds = $remoteCandidates
                ->filter(function ($candidate) use (
                    $search,
                    $resolveCandidateName
                ) {
                    return mb_stripos(
                        (string) $resolveCandidateName($candidate),
                        $search
                    ) !== false
                    || mb_stripos(
                        (string) data_get($candidate, 'email'),
                        $search
                    ) !== false;
                })
                ->keys()
                ->all();

            $approvalQuery->where(function ($query) use (
                $search,
                $matchedRemoteIds
            ) {
                $query->whereHas(
                    'job',
                    function ($job) use ($search) {
                        $job->where(
                            'job_title',
                            'like',
                            '%' . $search . '%'
                        );
                    }
                )->orWhere(function ($local) use ($search) {
                    $local->where(
                        'candidate_source',
                        'ats_candidate'
                    )->whereHas(
                        'candidate',
                        function ($candidate) use ($search) {
                            $candidate->where(
                                'full_name',
                                'like',
                                '%' . $search . '%'
                            )->orWhere(
                                'email',
                                'like',
                                '%' . $search . '%'
                            );
                        }
                    );
                })->orWhere(function ($remote) use (
                    $matchedRemoteIds
                ) {
                    $remote->where(
                        'candidate_source',
                        'workassist_candidate'
                    )->whereIn(
                        'external_candidate_id',
                        $matchedRemoteIds
                    );
                });

                if (ctype_digit($search)) {
                    $numericSearch = (int) $search;

                    $query->orWhere(
                        'job_id',
                        $numericSearch
                    )->orWhere(
                        'external_job_id',
                        $numericSearch
                    )->orWhere(function ($local) use (
                        $numericSearch
                    ) {
                        $local->where(
                            'candidate_source',
                            'ats_candidate'
                        )->where(
                            'candidate_id',
                            $numericSearch
                        );
                    })->orWhere(function ($remote) use (
                        $numericSearch
                    ) {
                        $remote->where(
                            'candidate_source',
                            'workassist_candidate'
                        )->where(
                            'external_candidate_id',
                            $numericSearch
                        );
                    });
                }
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Summary Before Status Filter And Pagination
        |--------------------------------------------------------------------------
        */

        $statusCounts = (clone $approvalQuery)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $summary = [
            'total_sourced' => (int) $statusCounts->sum(),

            'pending_cv' =>
                (int) $statusCounts->get('Pending', 0),

            'approved_cv' =>
                (int) $statusCounts->get('Approved', 0),

            'rejected_cv' =>
                (int) $statusCounts->get('Rejected', 0),
        ];

        /*
        |--------------------------------------------------------------------------
        | CV Approval Status Filter
        |--------------------------------------------------------------------------
        */

        if (
            ! empty($data['status'])
            && $data['status'] !== 'all'
        ) {
            $approvalQuery->where(
                'status',
                $data['status']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Latest 10 Jobs Pagination
        |--------------------------------------------------------------------------
        */

        $jobs = (clone $jobsQuery)
            ->whereIn(
                'id',
                (clone $approvalQuery)->select('job_id')
            )
            ->with([
                'companyDetail.company',
                'jobLocation',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(
                $perPage,
                ['*'],
                'page',
                $page
            )
            ->appends(
                collect($data)->except('page')->all()
            );

        $jobIds = $jobs->getCollection()
            ->pluck('id')
            ->all();

        /*
        |--------------------------------------------------------------------------
        | Fetch Candidates For Paginated Jobs Only
        |--------------------------------------------------------------------------
        */

        $approvals = (clone $approvalQuery)
            ->whereIn('job_id', $jobIds)
            ->with([
                'candidate',
                'requester',
            ])
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Fetch Remaining Workassist Candidate Details
        |--------------------------------------------------------------------------
        */

        $missingRemoteIds = $approvals
            ->where(
                'candidate_source',
                'workassist_candidate'
            )
            ->pluck('external_candidate_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->diff($remoteCandidates->keys());

        if ($missingRemoteIds->isNotEmpty()) {
            $remoteCandidates = $remoteCandidates->replace(
                $fetchWorkassistCandidates(
                    $missingRemoteIds
                )
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Current Pipeline Stage
        |--------------------------------------------------------------------------
        */

        $mappings =
            \App\Models\Candidates\CandidatePipelineMapping::query()
                ->whereIn('job_id', $jobIds)
                ->whereIn('job_source', [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ])
                ->whereIn(
                    'pipeline_id',
                    \Illuminate\Support\Facades\DB::table(
                        'ats_pipelines'
                    )
                        ->where(
                            'organization_id',
                            $organizationId
                        )
                        ->select('id')
                )
                ->orderByDesc('id')
                ->get([
                    'id',
                    'job_id',
                    'job_source',
                    'candidate_id',
                    'external_candidate_id',
                    'candidate_source',
                    'pipeline_id',
                    'pipeline_stage_id',
                ]);

        $stageIds = $mappings
            ->pluck('pipeline_stage_id')
            ->filter()
            ->unique();

        $stages =
            \Illuminate\Support\Facades\DB::table(
                'ats_pipeline_stages'
            )
                ->whereIn('id', $stageIds)
                ->get([
                    'id',
                    'pipeline_id',
                    'name',
                ])
                ->keyBy('id');

        /*
        |--------------------------------------------------------------------------
        | Candidate And Job Source Specific Mapping Key
        |--------------------------------------------------------------------------
        */

        $mappingKey = function ($record) {
            $candidateId =
                $record->candidate_source === 'workassist_candidate'
                    ? $record->external_candidate_id
                    : $record->candidate_id;

            return implode(':', [
                $record->job_source,
                $record->job_id,
                $record->candidate_source,
                $candidateId,
            ]);
        };

        $mappingByCandidate = $mappings
            ->unique($mappingKey)
            ->keyBy($mappingKey);

        /*
        |--------------------------------------------------------------------------
        | Date And Time Formatter
        |--------------------------------------------------------------------------
        */

        $formatDate = function ($value) {
            if (! $value) {
                return null;
            }

            $date = \Carbon\Carbon::parse($value)
                ->timezone('Asia/Kolkata');

            return [
                'date' => $date->format('d-m-Y'),
                'time' => $date->format('h:i A'),
            ];
        };

        /*
        |--------------------------------------------------------------------------
        | Group Candidates By Job
        |--------------------------------------------------------------------------
        */

        $approvalsByJob = $approvals->groupBy('job_id');

        /*
        |--------------------------------------------------------------------------
        | Necessary UI Listing Data Only
        |--------------------------------------------------------------------------
        */

        $rows = $jobs->getCollection()
            ->map(function ($job) use (
                $approvalsByJob,
                $remoteCandidates,
                $resolveCandidateName,
                $mappingByCandidate,
                $mappingKey,
                $stages,
                $formatDate
            ) {
                $jobApprovals = $approvalsByJob
                    ->get($job->id, collect());

                $candidates = $jobApprovals
                    ->map(function ($approval) use (
                        $remoteCandidates,
                        $resolveCandidateName,
                        $mappingByCandidate,
                        $mappingKey,
                        $stages,
                        $formatDate
                    ) {
                        $isWorkassist =
                            $approval->candidate_source
                            === 'workassist_candidate';

                        $candidateId = $isWorkassist
                            ? $approval->external_candidate_id
                            : $approval->candidate_id;

                        $candidate = $isWorkassist
                            ? $remoteCandidates->get(
                                $candidateId
                            )
                            : $approval->candidate;

                        /*
                        |--------------------------------------------------------------------------
                        | Current Pipeline Stage
                        |--------------------------------------------------------------------------
                        */

                        $mapping = $mappingByCandidate
                            ->get(
                                $mappingKey($approval)
                            );

                        $stage = $mapping
                            ? $stages->get(
                                $mapping->pipeline_stage_id
                            )
                            : null;

                        if (
                            $stage
                            && (int) $stage->pipeline_id
                                !== (int) $mapping->pipeline_id
                        ) {
                            $stage = null;
                        }

                        $pipelineStage = $stage?->name;

                        if (
                            ! $pipelineStage
                            && $approval->status === 'Pending'
                        ) {
                            $pipelineStage =
                                'Awaiting CV Approval';
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | Sourcing Recruiter
                        |--------------------------------------------------------------------------
                        */

                        $requester = $approval->requester;

                        return [
                            'candidate_id' => $candidateId
                                ? (int) $candidateId
                                : null,

                            'candidate_source' =>
                                $approval->candidate_source,

                            'candidate_name' =>
                                $resolveCandidateName(
                                    $candidate
                                ),

                            'sourced_by' => [
                                'id' =>
                                    (int) $approval->requested_by,

                                'name' => $requester
                                    ? trim(
                                        ($requester->first_name ?? '')
                                        . ' '
                                        . ($requester->last_name ?? '')
                                    )
                                    : null,
                            ],

                            'cv_approval_status' =>
                                $approval->status,

                            'pipeline_stage' =>
                                $pipelineStage,

                            'sourced_at' =>
                                $formatDate(
                                    $approval->requested_at
                                ),
                        ];
                    })
                    ->values();

                return [
                    'job_id' => (int) $job->id,

                    'external_job_id' =>
                        $jobApprovals->first()?->external_job_id,

                    'job_source' =>
                        $jobApprovals->first()?->job_source,

                    'job_title' =>
                        $job->job_title,

                    'company_name' =>
                        $job->companyDetail?->company?->company_name,

                    'job_location' =>
                        $job->jobLocation
                            ->pluck('city_name')
                            ->filter()
                            ->unique()
                            ->implode(', '),

                    'total_sourced' =>
                        $candidates->count(),

                    'candidates' =>
                        $candidates,
                ];
            })
            ->values();

        /*
        |--------------------------------------------------------------------------
        | Final Response
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'My job sourcing fetched successfully.',
                [
                    'is_read_only' => true,

                    'summary' => $summary,

                    'master_data' => $masterData,

                    'jobs' => $rows,

                    'pagination' => [
                        'current_page' =>
                            $jobs->currentPage(),

                        'last_page' =>
                            $jobs->lastPage(),

                        'per_page' =>
                            $jobs->perPage(),

                        'total' =>
                            $jobs->total(),

                        'from' =>
                            $jobs->firstItem(),

                        'to' =>
                            $jobs->lastItem(),

                        'first_page_url' =>
                            $jobs->url(1),

                        'last_page_url' =>
                            $jobs->url(
                                $jobs->lastPage()
                            ),

                        'next_page_url' =>
                            $jobs->nextPageUrl(),

                        'prev_page_url' =>
                            $jobs->previousPageUrl(),

                        'links' =>
                            $jobs->linkCollection()->values(),
                    ],
                ]
            ),
            200
        );

    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error(
            'My job sourcing error',
            [
                'user_id' => $request->user()?->id,
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]
        );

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


// public function jobApprovals(Request $request)
// {
//     try {
//         $user = $request->user();

//         /*
//         |--------------------------------------------------------------------------
//         | Super Admin
//         |--------------------------------------------------------------------------
//         */

//         $isSuperAdmin =
//             (int) $user->id === 1
//             ||
//             $user->hasRole('super-admin');

//         $hasJobApprovalModulePermission =
//             $user->can('approvals.job_approval');

//         /*
//         |--------------------------------------------------------------------------
//         | Filters
//         |--------------------------------------------------------------------------
//         */

//         $search = trim(
//             (string) $request->get(
//                 'search',
//                 ''
//             )
//         );

//         $statusId =
//             $request->filled('status_id')
//                 ? (int) $request->status_id
//                 : null;

//         $requestedBy =
//             $request->filled('requested_by')
//                 ? (int) $request->requested_by
//                 : null;

//         $internalRecruiterId =
//             $request->filled(
//                 'internal_recruiter_id'
//             )
//                 ? (int) $request->internal_recruiter_id
//                 : null;

//         $jobId =
//             $request->filled('job_id')
//                 ? (int) $request->job_id
//                 : null;

//         $companyId =
//             $request->filled('company_id')
//                 ? (int) $request->company_id
//                 : null;

//         $jobSource = trim(
//             (string) $request->get(
//                 'job_source',
//                 ''
//             )
//         );

//         $fromDate =
//             $request->get('from_date');

//         $toDate =
//             $request->get('to_date');

//         $sortBy =
//             $request->get(
//                 'sort_by',
//                 'new_to_old'
//             );

//         $page = max(
//             (int) $request->get(
//                 'page',
//                 1
//             ),
//             1
//         );

//         $perPage = max(
//             (int) $request->get(
//                 'per_page',
//                 10
//             ),
//             1
//         );

//         /*
//         |--------------------------------------------------------------------------
//         | Pagination Fetch Behaviour
//         |--------------------------------------------------------------------------
//         |
//         | Only page/per_page:
//         | fetch only requested page records from DB.
//         |
//         | Page + any actual filter:
//         | keep existing full-dataset filtering behaviour unchanged.
//         |--------------------------------------------------------------------------
//         */

//         $hasAdditionalFilters =
//             $search !== ''
//             ||
//             $statusId !== null
//             ||
//             $requestedBy !== null
//             ||
//             $internalRecruiterId !== null
//             ||
//             $jobId !== null
//             ||
//             $companyId !== null
//             ||
//             (
//                 $jobSource !== ''
//                 &&
//                 $jobSource !== 'all'
//             )
//             ||
//             ! empty($fromDate)
//             ||
//             ! empty($toDate)
//             ||
//             (
//                 $request->filled('sort_by')
//                 &&
//                 $sortBy !== 'new_to_old'
//             );

//         /*
//         |--------------------------------------------------------------------------
//         | Allowed Job Statuses
//         |--------------------------------------------------------------------------
//         */

//         $allowedStatusIds = [
//             24, // Draft
//             25, // Under Review
//             26, // Active
//             28, // Rejected
//             29, // Inactive
//             30, // Expired
//             31, // Approved
//             32, // Repost
//         ];

//         /*
//         |--------------------------------------------------------------------------
//         | Base ATS Query
//         |--------------------------------------------------------------------------
//         |
//         | IMPORTANT:
//         |
//         | Approval listing always starts from local ATS jobs.
//         |
//         | So pure Workassist jobs can never enter this listing.
//         |
//         | Allowed:
//         |
//         | ats_jobs_only
//         | ats_posted_workassist_job
//         |--------------------------------------------------------------------------
//         */

//         $baseQuery =
//             JobBasicDetail::query()
//                 ->whereIn(
//                     'status_id',
//                     $allowedStatusIds
//                 );

//         $isTracking = $request->attributes->get('internal_my_approval_tracking') === true;

//         if (! $isSuperAdmin) {
//             $baseQuery->where('recruiter_id', '!=', $user->id);
//             $baseQuery->whereHas('internalRecruiterResponsibilities', function ($query) use ($user) {
//                 $query->where('user_id', $user->id)
//                     ->where('job_approval', true);
//             });
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Status Filter
//         |--------------------------------------------------------------------------
//         */

//         if (
//             $statusId
//             &&
//             in_array(
//                 $statusId,
//                 $allowedStatusIds,
//                 true
//             )
//         ) {
//             $baseQuery->where(
//                 'status_id',
//                 $statusId
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Job Filter
//         |--------------------------------------------------------------------------
//         */

//         if ($jobId) {
//             $baseQuery->where(
//                 'id',
//                 $jobId
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Requested By Filter
//         |--------------------------------------------------------------------------
//         */

//         if ($requestedBy) {
//             $baseQuery->where(
//                 'recruiter_id',
//                 $requestedBy
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Company Filter
//         |--------------------------------------------------------------------------
//         */

//         if ($companyId) {
//             $baseQuery->whereHas(
//                 'companyDetail',
//                 function ($query) use ($companyId) {
//                     $query->where(
//                         'company_id',
//                         $companyId
//                     );
//                 }
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Internal Recruiter Filter
//         |--------------------------------------------------------------------------
//         */

//         if ($internalRecruiterId) {
//             $baseQuery->whereHas(
//                 'internalRecruiterResponsibilities',
//                 function ($query) use ($internalRecruiterId) {
//                     $query
//                         ->where(
//                             'user_id',
//                             $internalRecruiterId
//                         )
//                         ->where(
//                             'job_approval',
//                             true
//                         );
//                 }
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Date Range
//         |--------------------------------------------------------------------------
//         */

//         if ($fromDate) {
//             $baseQuery->whereDate(
//                 'created_at',
//                 '>=',
//                 $fromDate
//             );
//         }

//         if ($toDate) {
//             $baseQuery->whereDate(
//                 'created_at',
//                 '<=',
//                 $toDate
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Search
//         |--------------------------------------------------------------------------
//         |
//         | Search:
//         |
//         | Job title
//         | Job ID
//         | Location
//         | Company name
//         | Company code
//         | Display company name
//         |--------------------------------------------------------------------------
//         */

//         if ($search !== '') {
//             $baseQuery->where(
//                 function ($query) use ($search) {
//                     $query
//                         ->where(
//                             'job_title',
//                             'like',
//                             '%' . $search . '%'
//                         )

//                         ->orWhere(
//                             'id',
//                             $search
//                         )

//                         ->orWhereHas(
//                             'jobLocation',
//                             function ($locationQuery) use ($search) {
//                                 $locationQuery
//                                     ->where(
//                                         'city_name',
//                                         'like',
//                                         '%' . $search . '%'
//                                     );
//                             }
//                         )

//                         ->orWhereHas(
//                             'companyDetail.company',
//                             function ($companyQuery) use ($search) {
//                                 $companyQuery
//                                     ->where(
//                                         'company_name',
//                                         'like',
//                                         '%' . $search . '%'
//                                     )
//                                     ->orWhere(
//                                         'company_code',
//                                         'like',
//                                         '%' . $search . '%'
//                                     );
//                             }
//                         )

//                         ->orWhereHas(
//                             'primaryResponsibilityDetail',
//                             function ($primaryQuery) use ($search) {
//                                 $primaryQuery
//                                     ->where(
//                                         'display_company_name',
//                                         'like',
//                                         '%' . $search . '%'
//                                     );
//                             }
//                         );
//                 }
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Pagination Total / Summary Before DB Page Fetch
//         |--------------------------------------------------------------------------
//         |
//         | When there are no additional filters, only the requested page rows
//         | will be hydrated below. Total and summary are calculated separately
//         | so existing pagination/summary response remains correct.
//         |--------------------------------------------------------------------------
//         */

//         $dbPaginationTotal = null;
//         $dbPaginationSummaryCounts = null;

//         if (! $hasAdditionalFilters) {
//             $dbPaginationTotal =
//                 (int) (clone $baseQuery)
//                     ->count();

//             $dbPaginationSummaryCounts =
//                 (clone $baseQuery)
//                     ->select(
//                         'status_id',
//                         DB::raw('COUNT(*) as aggregate')
//                     )
//                     ->groupBy('status_id')
//                     ->pluck(
//                         'aggregate',
//                         'status_id'
//                     );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Complete Master Data Dataset Before Pagination
//         |--------------------------------------------------------------------------
//         |
//         | Master data must always come from the complete permitted/filtered
//         | approval dataset and must never depend on the current page records.
//         |--------------------------------------------------------------------------
//         */

//         $masterAtsJobs =
//             (clone $baseQuery)
//                 ->with([
//                     'status:id,name,short_code',

//                     'companyDetail:id,job_basic_detail_id,company_id',

//                     'companyDetail.company:id,company_code,company_name',

//                     'internalRecruiterResponsibilities' =>
//                         function ($query) {
//                             $query
//                                 ->where(
//                                     'job_approval',
//                                     true
//                                 )
//                                 ->with([
//                                     'user:id,first_name,last_name,email,mobile_country_code,mobile_number,avatar,status',
//                                 ]);
//                         },
//                 ])
//                 ->get();

//         $masterAtsJobIds =
//             $masterAtsJobs
//                 ->pluck('id')
//                 ->filter()
//                 ->map(
//                     fn ($id) =>
//                         (int) $id
//                 )
//                 ->unique()
//                 ->values();

//         $masterWorkassistMappings =
//             AtsJobMapping::query()
//                 ->whereIn(
//                     'ats_job_id',
//                     $masterAtsJobIds->all()
//                 )
//                 ->where(
//                     'external_platform',
//                     'workassist'
//                 )
//                 ->where(
//                     'sync_status',
//                     'published'
//                 )
//                 ->whereNotNull(
//                     'external_job_id'
//                 )
//                 ->get()
//                 ->keyBy(
//                     fn ($mapping) =>
//                         (int) $mapping->ats_job_id
//                 );

//         if (
//             $jobSource !== ''
//             &&
//             $jobSource !== 'all'
//         ) {
//             if (
//                 ! in_array(
//                     $jobSource,
//                     [
//                         'ats_jobs_only',
//                         'ats_posted_workassist_job',
//                     ],
//                     true
//                 )
//             ) {
//                 $masterAtsJobs = collect([]);
//             } else {
//                 $masterAtsJobs =
//                     $masterAtsJobs
//                         ->filter(
//                             function ($job) use (
//                                 $jobSource,
//                                 $masterWorkassistMappings
//                             ) {
//                                 $mapping =
//                                     $masterWorkassistMappings
//                                         ->get(
//                                             (int) $job->id
//                                         );

//                                 $resolvedSource =
//                                     $mapping
//                                         ? 'ats_posted_workassist_job'
//                                         : 'ats_jobs_only';

//                                 return
//                                     $resolvedSource
//                                     ===
//                                     $jobSource;
//                             }
//                         )
//                         ->values();
//             }
//         }

//         $masterRequestedByUserIds =
//             $masterAtsJobs
//                 ->pluck('recruiter_id')
//                 ->filter()
//                 ->map(
//                     fn ($id) =>
//                         (int) $id
//                 )
//                 ->unique()
//                 ->values();

//         $masterRequestedByUsers =
//             User::query()
//                 ->whereIn(
//                     'id',
//                     $masterRequestedByUserIds->all()
//                 )
//                 ->get([
//                     'id',
//                     'first_name',
//                     'last_name',
//                     'email',
//                     'avatar',
//                     'status',
//                 ])
//                 ->keyBy('id');

//         /*
//         |--------------------------------------------------------------------------
//         | Load ATS Jobs
//         |--------------------------------------------------------------------------
//         */

//         $atsJobs =
//             $baseQuery
//                 ->with([
//                     'jobLocation:id,country_id,state_id,city_name',

//                     'jobLocation.state',

//                     'status:id,name,short_code',

//                     'primaryResponsibilityDetail:id,job_basic_detail_id,display_company_name',

//                     'primaryResponsibilityDetail.jobType:id,type,name,short_code',

//                     'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',

//                     'companyDetail.company:id,company_code,company_name,legal_name,industry,status',

//                     'companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',

//                     'companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',

//                     'visibilityUsers:id,first_name,last_name,email,status',

//                     'internalRecruiterResponsibilities' =>
//                         function ($query) {
//                             $query
//                                 ->where(
//                                     'job_approval',
//                                     true
//                                 )
//                                 ->with([
//                                     'user:id,first_name,last_name,email,mobile_country_code,mobile_number,avatar,status',
//                                 ]);
//                         },
//                 ])
//                 ->when(
//                     ! $hasAdditionalFilters,
//                     function ($query) use (
//                         $page,
//                         $perPage
//                     ) {
//                         $query
//                             ->orderByRaw(
//                                 'COALESCE(job_post_date, created_at) DESC'
//                             )
//                             ->forPage(
//                                 $page,
//                                 $perPage
//                             );
//                     }
//                 )
//                 ->get();

//         /*
//         |--------------------------------------------------------------------------
//         | ATS Job IDs
//         |--------------------------------------------------------------------------
//         */

//         $atsJobIds =
//             $atsJobs
//                 ->pluck('id')
//                 ->filter()
//                 ->map(
//                     fn ($id) =>
//                         (int) $id
//                 )
//                 ->unique()
//                 ->values();

//         /*
//         |--------------------------------------------------------------------------
//         | ATS -> Workassist Mapping
//         |--------------------------------------------------------------------------
//         |
//         | Mapping present:
//         | ats_posted_workassist_job
//         |
//         | Mapping absent:
//         | ats_jobs_only
//         |--------------------------------------------------------------------------
//         */

//         $workassistMappings =
//             AtsJobMapping::query()
//                 ->whereIn(
//                     'ats_job_id',
//                     $atsJobIds->all()
//                 )
//                 ->where(
//                     'external_platform',
//                     'workassist'
//                 )
//                 ->where(
//                     'sync_status',
//                     'published'
//                 )
//                 ->whereNotNull(
//                     'external_job_id'
//                 )
//                 ->get();

//         $mappingByAtsJobId =
//             $workassistMappings
//                 ->keyBy(
//                     fn ($mapping) =>
//                         (int) $mapping->ats_job_id
//                 );

//         /*
//         |--------------------------------------------------------------------------
//         | Job Source Filter
//         |--------------------------------------------------------------------------
//         */

//         if (
//             $jobSource !== ''
//             &&
//             $jobSource !== 'all'
//         ) {
//             /*
//              * Only these 2 sources are allowed.
//              */
//             if (
//                 ! in_array(
//                     $jobSource,
//                     [
//                         'ats_jobs_only',
//                         'ats_posted_workassist_job',
//                     ],
//                     true
//                 )
//             ) {
//                 $atsJobs = collect([]);
//             } else {
//                 $atsJobs =
//                     $atsJobs
//                         ->filter(
//                             function ($job) use (
//                                 $jobSource,
//                                 $mappingByAtsJobId
//                             ) {
//                                 $mapping =
//                                     $mappingByAtsJobId
//                                         ->get(
//                                             (int)
//                                             $job->id
//                                         );

//                                 $resolvedSource =
//                                     $mapping
//                                         ? 'ats_posted_workassist_job'
//                                         : 'ats_jobs_only';

//                                 return
//                                     $resolvedSource
//                                     ===
//                                     $jobSource;
//                             }
//                         )
//                         ->values();
//             }

//             $atsJobIds =
//                 $atsJobs
//                     ->pluck('id')
//                     ->filter()
//                     ->map(
//                         fn ($id) =>
//                             (int) $id
//                     )
//                     ->values();
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Requested By Users
//         |--------------------------------------------------------------------------
//         */

//         $requestedByUserIds =
//             $atsJobs
//                 ->pluck(
//                     'recruiter_id'
//                 )
//                 ->filter()
//                 ->map(
//                     fn ($id) =>
//                         (int) $id
//                 )
//                 ->unique()
//                 ->values();

//         $requestedByUsers =
//             User::query()
//                 ->whereIn(
//                     'id',
//                     $requestedByUserIds->all()
//                 )
//                 ->get([
//                     'id',
//                     'first_name',
//                     'last_name',
//                     'email',
//                     'avatar',
//                     'status',
//                 ])
//                 ->keyBy('id');

//         /*
//         |--------------------------------------------------------------------------
//         | Approved By Users
//         |--------------------------------------------------------------------------
//         */

//         $approvedByUserIds =
//             $atsJobs
//                 ->pluck(
//                     'status_changed_by_id'
//                 )
//                 ->filter()
//                 ->map(
//                     fn ($id) =>
//                         (int) $id
//                 )
//                 ->unique()
//                 ->values();

//         $approvedByUsers =
//             User::query()
//                 ->whereIn(
//                     'id',
//                     $approvedByUserIds->all()
//                 )
//                 ->get([
//                     'id',
//                     'first_name',
//                     'last_name',
//                     'email',
//                     'avatar',
//                     'status',
//                 ])
//                 ->keyBy('id');

//         $approvedByMappings =
//             AtsUserRecruiterMapping::query()
//                 ->with(
//                     'atsUser'
//                 )
//                 ->whereIn(
//                     'ats_user_id',
//                     $approvedByUserIds->all()
//                 )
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
//                 ->get()
//                 ->keyBy(
//                     'ats_user_id'
//                 );

//         /*
//         |--------------------------------------------------------------------------
//         | ATS Posted Workassist Jobs
//         |--------------------------------------------------------------------------
//         |
//         | Only Workassist jobs having ATS mapping are fetched.
//         |
//         | Pure Workassist jobs are never included.
//         |--------------------------------------------------------------------------
//         */

//         $mappedJobs =
//             $workassistMappings
//                 ->whereIn(
//                     'ats_job_id',
//                     $atsJobIds->all()
//                 )
//                 ->values();

//         $externalJobIds =
//             $mappedJobs
//                 ->pluck(
//                     'external_job_id'
//                 )
//                 ->filter()
//                 ->map(
//                     fn ($id) =>
//                         (int) $id
//                 )
//                 ->unique()
//                 ->values();

//         $publishedByIds =
//             $mappedJobs
//                 ->pluck(
//                     'published_by'
//                 )
//                 ->filter()
//                 ->map(
//                     fn ($id) =>
//                         (int) $id
//                 )
//                 ->unique()
//                 ->values();

//         /*
//         |--------------------------------------------------------------------------
//         | External Recruiter IDs
//         |--------------------------------------------------------------------------
//         */

//         $externalRecruiterIds =
//             AtsUserRecruiterMapping::query()
//                 ->whereIn(
//                     'ats_user_id',
//                     $publishedByIds->all()
//                 )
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
//                 ->values();

//         /*
//         |--------------------------------------------------------------------------
//         | Workassist API
//         |--------------------------------------------------------------------------
//         */

//         $workassistJobs =
//             collect([]);

//         if (
//             $externalJobIds->isNotEmpty()
//             &&
//             $externalRecruiterIds->isNotEmpty()
//         ) {
//             try {
//                 $workassistPayload = [
//                     'external_recruiter_ids' =>
//                         $externalRecruiterIds->all(),

//                     'page' =>
//                         1,

//                     'per_page' =>
//                         max(
//                             $externalJobIds->count(),
//                             100
//                         ),
//                 ];

//                 /*
//                  * Status Filter
//                  */
//                 if ($statusId) {
//                     $workassistPayload[
//                         'status_id'
//                     ] = $statusId;
//                 }

//                 /*
//                  * Search Filter
//                  */
//                 if ($search !== '') {
//                     $workassistPayload[
//                         'search'
//                     ] = $search;
//                 }

//                 /*
//                  * Date Filters
//                  */
//                 if ($fromDate) {
//                     $workassistPayload[
//                         'from_date'
//                     ] = $fromDate;
//                 }

//                 if ($toDate) {
//                     $workassistPayload[
//                         'to_date'
//                     ] = $toDate;
//                 }

//                 $workassistCacheKey =
//                     'job_approval_ats_posted_' .
//                     md5(
//                         json_encode([
//                             'external_job_ids' =>
//                                 $externalJobIds->all(),

//                             'external_recruiter_ids' =>
//                                 $externalRecruiterIds->all(),

//                             'status_id' =>
//                                 $statusId,

//                             'search' =>
//                                 $search,

//                             'from_date' =>
//                                 $fromDate,

//                             'to_date' =>
//                                 $toDate,
//                         ])
//                     );

//                 $workassistResponse =
//                     Cache::remember(
//                         $workassistCacheKey,
//                         now()->addSeconds(60),
//                         function () use (
//                             $workassistPayload
//                         ) {
//                             $response =
//                                 Http::connectTimeout(5)
//                                     ->timeout(15)
//                                     ->withHeaders([
//                                         'authkey' =>
//                                             env(
//                                                 'WORKASSIST_ATS_AUTH_KEY',
//                                                 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
//                                             ),

//                                         'Accept' =>
//                                             'application/json',
//                                     ])
//                                     ->post(
//                                         rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/recruiter/jobs',
//                                         $workassistPayload
//                                     );

//                             if (
//                                 ! $response->successful()
//                             ) {
//                                 throw new \Exception(
//                                     'Unable to fetch ATS posted jobs from Workassist.'
//                                 );
//                             }

//                             return $response->json();
//                         }
//                     );

//                 $workassistJobs =
//                     collect(
//                         data_get(
//                             $workassistResponse,
//                             'data.jobs.data',
//                             []
//                         )
//                     );

//             } catch (\Throwable $e) {
//                 /*
//                  * Workassist failure must not hide ATS jobs.
//                  */

//                 Log::error(
//                     'Job approval Workassist API error: ' .
//                     $e->getMessage()
//                 );

//                 $workassistJobs =
//                     collect([]);
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Keep Only ATS-Mapped Workassist Jobs
//         |--------------------------------------------------------------------------
//         |
//         | Extra safety:
//         |
//         | even if Workassist API returns additional jobs,
//         | pure Workassist jobs are removed.
//         |--------------------------------------------------------------------------
//         */

//         $workassistJobs =
//             $workassistJobs
//                 ->filter(
//                     function ($job) use ($externalJobIds) {
//                         $externalJobId =
//                             $job['external_job_id']
//                             ??
//                             $job['workassist_job_id']
//                             ??
//                             $job['id']
//                             ??
//                             null;

//                         return
//                             $externalJobId
//                             &&
//                             $externalJobIds
//                                 ->contains(
//                                     (int)
//                                     $externalJobId
//                                 );
//                     }
//                 )
//                 ->values();

//         /*
//         |--------------------------------------------------------------------------
//         | Workassist Jobs By ID
//         |--------------------------------------------------------------------------
//         */

//         $workassistJobsById =
//             $workassistJobs
//                 ->mapWithKeys(
//                     function ($job) {
//                         $externalJobId =
//                             $job['external_job_id']
//                             ??
//                             $job['workassist_job_id']
//                             ??
//                             $job['id']
//                             ??
//                             null;

//                         if (! $externalJobId) {
//                             return [];
//                         }

//                         return [
//                             (int) $externalJobId =>
//                                 $job,
//                         ];
//                     }
//                 );

//         /*
//         |--------------------------------------------------------------------------
//         | Format Approval Listing
//         |--------------------------------------------------------------------------
//         */

//         $approvalJobs =
//             $atsJobs
//                 ->map(
//                     function ($job) use (
//                         $mappingByAtsJobId,
//                         $workassistJobsById,
//                         $requestedByUsers,
//                         $approvedByUsers,
//                         $approvedByMappings,
//                         $user,
//                         $isSuperAdmin,
//                         $hasJobApprovalModulePermission,
//                         $isTracking
//                     ) {
//                         /*
//                         |--------------------------------------------------------------------------
//                         | Job Source
//                         |--------------------------------------------------------------------------
//                         */

//                         $mapping =
//                             $mappingByAtsJobId
//                                 ->get(
//                                     (int) $job->id
//                                 );

//                         $resolvedJobSource =
//                             $mapping
//                                 ? 'ats_posted_workassist_job'
//                                 : 'ats_jobs_only';

//                         $externalJobId =
//                             $mapping
//                                 ? (int)
//                                     $mapping->external_job_id
//                                 : null;

//                         $workassistJob =
//                             $externalJobId
//                                 ? $workassistJobsById
//                                     ->get(
//                                         $externalJobId
//                                     )
//                                 : null;

//                         /*
//                         |--------------------------------------------------------------------------
//                         | Company
//                         |--------------------------------------------------------------------------
//                         */

//                         $companyDetail =
//                             $job->companyDetail;

//                         $company =
//                             $companyDetail
//                                 ? $companyDetail->company
//                                 : null;

//                         $companyName =
//                             $company
//                                 ? $company->company_name
//                                 : (
//                                     data_get(
//                                         $workassistJob,
//                                         'company_name'
//                                     )
//                                     ??
//                                     data_get(
//                                         $workassistJob,
//                                         'recruiter.company_name'
//                                     )
//                                     ??
//                                     optional(
//                                         $job
//                                             ->primaryResponsibilityDetail
//                                     )
//                                         ->display_company_name
//                                 );

//                         /*
//                         |--------------------------------------------------------------------------
//                         | Locations
//                         |--------------------------------------------------------------------------
//                         */

//                         $locations =
//                             collect([]);

//                         $locationNamesByCity = $job->jobLocation
//                             ->mapWithKeys(function ($location) {
//                                 $stateName = $location->state?->state_name;
//                                 return [
//                                     $location->city_name => $stateName
//                                         ? $location->city_name . '-' . $stateName
//                                         : $location->city_name,
//                                 ];
//                             });

//                         if (
//                             $workassistJob
//                             &&
//                             ! empty(
//                                 $workassistJob[
//                                     'locations'
//                                 ]
//                             )
//                         ) {
//                             $locations =
//                                 collect(
//                                     $workassistJob[
//                                         'locations'
//                                     ]
//                                 )
//                                     ->map(
//                                         function ($location) use ($locationNamesByCity) {
//                                             if (
//                                                 is_string(
//                                                     $location
//                                                 )
//                                             ) {
//                                                 return [
//                                                     'id' =>
//                                                         null,

//                                                     'name' =>
//                                                         $locationNamesByCity->get($location, $location),
//                                                 ];
//                                             }

//                                             return [
//                                                 'id' =>
//                                                     $location['id']
//                                                     ?? null,

//                                                 'name' =>
//                                                     $locationNamesByCity->get(
//                                                         $location['name'] ?? $location['city_name'] ?? null,
//                                                         $location['name'] ?? $location['city_name'] ?? null
//                                                     ),
//                                             ];
//                                         }
//                                     )
//                                     ->filter(
//                                         fn ($location) =>
//                                             ! empty(
//                                                 $location['name']
//                                             )
//                                     )
//                                     ->values();
//                         }

//                         if (
//                             $locations->isEmpty()
//                         ) {
//                             $locations =
//                                 $job
//                                     ->jobLocation
//                                     ->map(
//                                         function ($location) use ($locationNamesByCity) {
//                                             return [
//                                                 'id' =>
//                                                     $location->id,

//                                                 'name' =>
//                                                     $locationNamesByCity->get($location->city_name, $location->city_name),
//                                             ];
//                                         }
//                                     )
//                                     ->values();
//                         }

//                         /*
//                         |--------------------------------------------------------------------------
//                         | Requested By
//                         |--------------------------------------------------------------------------
//                         */

//                         $requestedByUser =
//                             $requestedByUsers
//                                 ->get(
//                                     (int)
//                                     $job->recruiter_id
//                                 );

//                         /*
//                         |--------------------------------------------------------------------------
//                         | Approvers
//                         |--------------------------------------------------------------------------
//                         */

//                         $approvers =
//                             $job
//                                 ->internalRecruiterResponsibilities
//                                 ->map(
//                                     function ($responsibility) {
//                                         $approver =
//                                             $responsibility->user;

//                                         return [
//                                             'id' =>
//                                                 $approver
//                                                     ? $approver->id
//                                                     : null,

//                                             'name' =>
//                                                 $approver
//                                                     ? trim(
//                                                         ($approver->first_name ?? '') .
//                                                         ' ' .
//                                                         ($approver->last_name ?? '')
//                                                     )
//                                                     : null,

//                                             'email' =>
//                                                 $approver
//                                                     ? $approver->email
//                                                     : null,

//                                             'avatar' =>
//                                                 $approver
//                                                     ? $approver->avatar_url
//                                                     : null,

//                                             'status' =>
//                                                 $approver
//                                                     ? $approver->status
//                                                     : null,
//                                         ];
//                                     }
//                                 )
//                                 ->filter(
//                                     fn ($approver) =>
//                                         ! empty(
//                                             $approver['id']
//                                         )
//                                 )
//                                 ->values();

//                         /*
//                         |--------------------------------------------------------------------------
//                         | Approved By
//                         |--------------------------------------------------------------------------
//                         */

//                         $approvedByMapping =
//                             $approvedByMappings
//                                 ->get(
//                                     (int) $job->status_changed_by_id
//                                 );

//                         $approvedByUser =
//                             $approvedByMapping
//                             &&
//                             $approvedByMapping->atsUser
//                                 ? $approvedByMapping->atsUser
//                                 : $approvedByUsers
//                                     ->get(
//                                         (int) $job->status_changed_by_id
//                                     );

//                         $approvedBy =
//                             $resolvedJobSource === 'ats_posted_workassist_job'
//                                 ? data_get(
//                                     $workassistJob,
//                                     'approved_by'
//                                 )
//                                 : (
//                                     $approvedByUser
//                                         ? [
//                                             'id' =>
//                                                 $approvedByUser->id,

//                                             'name' =>
//                                                 trim(
//                                                     ($approvedByUser->first_name ?? '') .
//                                                     ' ' .
//                                                     ($approvedByUser->last_name ?? '')
//                                                 ),

//                                             'email' =>
//                                                 $approvedByUser->email,

//                                             'avatar' =>
//                                                 $approvedByUser->avatar_url,
//                                             'profile_image' =>
//                                                 $approvedByUser->avatar_url,
//                                             'designation' =>
//                                                 $this->approvalCardPerson($approvedByUser)['designation'] ?? null,
//                                             'initials' =>
//                                                 $this->approvalCardPerson($approvedByUser)['initials'] ?? null,

//                                             'status' =>
//                                                 $approvedByUser->status,
//                                         ]
//                                         : null
//                                 );

//                         /*
//                         |--------------------------------------------------------------------------
//                         | Can Review
//                         |--------------------------------------------------------------------------
//                         |
//                         | SUPER ADMIN:
//                         | Always true.
//                         |
//                         | NORMAL USER:
//                         |
//                         | - cannot review own job
//                         | - must have job_approval responsibility
//                         |--------------------------------------------------------------------------
//                         */

//                         $reviewerId = (int) $job->status_changed_by_id;
//                         $hasStarted = $reviewerId > 0 && $reviewerId !== (int) $job->recruiter_id;
//                         $canReview = ! $isTracking && (
//                             $isSuperAdmin || (
//                                 (int) $job->recruiter_id !== (int) $user->id
//                                 && $job->internalRecruiterResponsibilities->contains(
//                                     fn ($responsibility) => (int) $responsibility->user_id === (int) $user->id
//                                         && (bool) $responsibility->job_approval
//                                 )
//                                 && (! $hasStarted || $reviewerId === (int) $user->id)
//                             )
//                         );

//                         /*
//                         |--------------------------------------------------------------------------
//                         | Final Response Row
//                         |--------------------------------------------------------------------------
//                         */

//                         return [
//                             'job_id' =>
//                                 $job->id,

//                             'ats_job_id' =>
//                                 $job->id,

//                             'workassist_job_id' =>
//                                 $externalJobId,

//                             'job_source' =>
//                                 $resolvedJobSource,

//                             'job_title' =>
//                                 data_get(
//                                     $workassistJob,
//                                     'job_title'
//                                 )
//                                 ??
//                                 $job->job_title,

//                             'slug' =>
//                                 data_get(
//                                     $workassistJob,
//                                     'slug'
//                                 )
//                                 ??
//                                 $job->slug,

//                             'company' => [
//                                 'id' =>
//                                     $company
//                                         ? $company->id
//                                         : null,

//                                 'company_code' =>
//                                     $company
//                                         ? $company->company_code
//                                         : null,

//                                 'name' =>
//                                     $companyName,

//                                 'has_company_mapping' =>
//                                     $companyDetail
//                                         ? true
//                                         : false,
//                             ],

//                             'locations' =>
//                                 $locations,

//                             'positions' =>
//                                 $job
//                                     ->num_open_position,

//                             'approval_type' =>
//                                 'job_approval',

//                             'requested_by' =>
//                                 $requestedByUser
//                                     ? [
//                                         'id' =>
//                                             $requestedByUser->id,

//                                         'name' =>
//                                             trim(
//                                                 ($requestedByUser->first_name ?? '') .
//                                                 ' ' .
//                                                 ($requestedByUser->last_name ?? '')
//                                             ),

//                                         'email' =>
//                                             $requestedByUser->email,

//                                         'avatar' =>
//                                             $requestedByUser->avatar_url,
//                                         'profile_image' =>
//                                             $requestedByUser->avatar_url,
//                                         'designation' =>
//                                             $this->approvalCardPerson($requestedByUser)['designation'] ?? null,
//                                         'initials' =>
//                                             $this->approvalCardPerson($requestedByUser)['initials'] ?? null,
//                                     ]
//                                     : null,

//                             'requested_on' => [
//                                 'date' =>
//                                     ($job->job_post_date ?? $job->created_at)
//                                         ? Carbon::parse($job->job_post_date ?? $job->created_at)->format('Y-m-d h:i:s A')
//                                         : null,

//                                 'time' =>
//                                     null,
//                             ],

//                             'approvers' =>
//                                 $approvers,

//                             'approved_by' =>
//                                 $approvedBy,

//                             /*
//                              * Actual approval action progress
//                              * will be handled later.
//                              */
//                             'approval_progress' => [
//                                 'approved' =>
//                                     0,

//                                 'total' =>
//                                     $approvers->count(),
//                             ],

//                             /*
//                             |--------------------------------------------------------------------------
//                             | Job Status
//                             |--------------------------------------------------------------------------
//                             */

//                             'status' => [
//                                 'id' =>
//                                     $job->status_id,

//                                 'name' =>
//                                     $job->status
//                                         ? $job->status->name
//                                         : null,

//                                 'short_code' =>
//                                     $job->status
//                                         ? $job->status->short_code
//                                         : null,
//                             ],

//                             /*
//                             |--------------------------------------------------------------------------
//                             | Review Permission
//                             |--------------------------------------------------------------------------
//                             */

//                             'can_review' =>
//                                 $canReview,

//                             'audit_log' =>
//                                 $isSuperAdmin
//                                     ? AuditLogService::getEntityLog(
//                                         organizationId:
//                                             $user->organization_id
//                                             ?? 1,

//                                         module:
//                                             'job_approvals',

//                                         entityType:
//                                             'job_approval',

//                                         entityId:
//                                             $job->id
//                                     )
//                                     : null,
//                         ];
//                     }
//                 )
//                 ->values();

//         /*
//         |--------------------------------------------------------------------------
//         | Global Sorting
//         |--------------------------------------------------------------------------
//         */

//         switch ($sortBy) {
//             case 'old_to_new':
//                 $approvalJobs =
//                     $approvalJobs
//                         ->sortBy(
//                             function ($job) {
//                                 return strtotime(
//                                     (string)
//                                     data_get(
//                                         $job,
//                                         'requested_on.date'
//                                     )
//                                 ) ?: 0;
//                             }
//                         )
//                         ->values();
//                 break;

//             case 'a_to_z':
//                 $approvalJobs =
//                     $approvalJobs
//                         ->sortBy(
//                             'job_title',
//                             SORT_NATURAL |
//                             SORT_FLAG_CASE
//                         )
//                         ->values();
//                 break;

//             case 'z_to_a':
//                 $approvalJobs =
//                     $approvalJobs
//                         ->sortByDesc(
//                             'job_title',
//                             SORT_NATURAL |
//                             SORT_FLAG_CASE
//                         )
//                         ->values();
//                 break;

//             case 'new_to_old':
//             default:
//                 $approvalJobs =
//                     $approvalJobs
//                         ->sortByDesc(
//                             function ($job) {
//                                 return strtotime(
//                                     (string)
//                                     data_get(
//                                         $job,
//                                         'requested_on.date'
//                                     )
//                                 ) ?: 0;
//                             }
//                         )
//                         ->values();
//                 break;
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Summary
//         |--------------------------------------------------------------------------
//         |
//         | Current approval listing summary uses Job Status.
//         |--------------------------------------------------------------------------
//         */

//         $summary = [
//             'draft' =>
//                 $approvalJobs
//                     ->where(
//                         'status.id',
//                         24
//                     )
//                     ->count(),

//             'under_review' =>
//                 $approvalJobs
//                     ->where(
//                         'status.id',
//                         25
//                     )
//                     ->count(),

//             'active' =>
//                 $approvalJobs
//                     ->where(
//                         'status.id',
//                         26
//                     )
//                     ->count(),

//             'rejected' =>
//                 $approvalJobs
//                     ->where(
//                         'status.id',
//                         28
//                     )
//                     ->count(),

//             'inactive' =>
//                 $approvalJobs
//                     ->where(
//                         'status.id',
//                         29
//                     )
//                     ->count(),

//             'expired' =>
//                 $approvalJobs
//                     ->where(
//                         'status.id',
//                         30
//                     )
//                     ->count(),

//             'approved' =>
//                 $approvalJobs
//                     ->where(
//                         'status.id',
//                         31
//                     )
//                     ->count(),

//             'repost' =>
//                 $approvalJobs
//                     ->where(
//                         'status.id',
//                         32
//                     )
//                     ->count(),

//             'total' =>
//                 $approvalJobs->count(),
//         ];

//         if (
//             ! $hasAdditionalFilters
//             &&
//             $dbPaginationSummaryCounts !== null
//         ) {
//             $summary = [
//                 'draft' =>
//                     (int) (
//                         $dbPaginationSummaryCounts[24]
//                         ?? 0
//                     ),

//                 'under_review' =>
//                     (int) (
//                         $dbPaginationSummaryCounts[25]
//                         ?? 0
//                     ),

//                 'active' =>
//                     (int) (
//                         $dbPaginationSummaryCounts[26]
//                         ?? 0
//                     ),

//                 'rejected' =>
//                     (int) (
//                         $dbPaginationSummaryCounts[28]
//                         ?? 0
//                     ),

//                 'inactive' =>
//                     (int) (
//                         $dbPaginationSummaryCounts[29]
//                         ?? 0
//                     ),

//                 'expired' =>
//                     (int) (
//                         $dbPaginationSummaryCounts[30]
//                         ?? 0
//                     ),

//                 'approved' =>
//                     (int) (
//                         $dbPaginationSummaryCounts[31]
//                         ?? 0
//                     ),

//                 'repost' =>
//                     (int) (
//                         $dbPaginationSummaryCounts[32]
//                         ?? 0
//                     ),

//                 'total' =>
//                     (int) $dbPaginationTotal,
//             ];
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Master Data
//         |--------------------------------------------------------------------------
//         |
//         | IMPORTANT:
//         |
//         | Master data is generated from complete permitted approval dataset
//         | before pagination.
//         |--------------------------------------------------------------------------
//         */

//         $masterData = [

//             /*
//             |--------------------------------------------------------------------------
//             | Unique Available Statuses
//             |--------------------------------------------------------------------------
//             |
//             | Only statuses actually available in current permitted
//             | approval job dataset are returned.
//             |--------------------------------------------------------------------------
//             */

//             'status' =>
//                 $masterAtsJobs
//                     ->map(
//                         function ($job) {
//                             return [
//                                 'id' =>
//                                     $job->status
//                                         ? $job->status->id
//                                         : null,

//                                 'name' =>
//                                     $job->status
//                                         ? $job->status->name
//                                         : null,

//                                 'short_code' =>
//                                     $job->status
//                                         ? $job->status->short_code
//                                         : null,
//                             ];
//                         }
//                     )
//                     ->filter(
//                         function ($status) {
//                             return
//                                 ! empty(
//                                     $status['id']
//                                 );
//                         }
//                     )
//                     ->unique('id')
//                     ->sortBy(
//                         'name',
//                         SORT_NATURAL |
//                         SORT_FLAG_CASE
//                     )
//                     ->values(),

//             /*
//             |--------------------------------------------------------------------------
//             | Job Sources
//             |--------------------------------------------------------------------------
//             */

//             'job_source' => [
//                 [
//                     'id' =>
//                         'all',

//                     'name' =>
//                         'All Jobs',
//                 ],
//                 [
//                     'id' =>
//                         'ats_jobs_only',

//                     'name' =>
//                         'ATS Jobs Only',
//                 ],
//                 [
//                     'id' =>
//                         'ats_posted_workassist_job',

//                     'name' =>
//                         'ATS Posted Workassist Jobs',
//                 ],
//             ],

//             /*
//             |--------------------------------------------------------------------------
//             | Jobs
//             |--------------------------------------------------------------------------
//             */

//             'jobs' =>
//                 $masterAtsJobs
//                     ->map(
//                         function ($job) use ($masterWorkassistMappings) {
//                             $mapping =
//                                 $masterWorkassistMappings
//                                     ->get(
//                                         (int) $job->id
//                                     );

//                             return [
//                                 'id' =>
//                                     $job->id,

//                                 'ats_job_id' =>
//                                     $job->id,

//                                 'workassist_job_id' =>
//                                     $mapping
//                                         ? (int) $mapping->external_job_id
//                                         : null,

//                                 'job_source' =>
//                                     $mapping
//                                         ? 'ats_posted_workassist_job'
//                                         : 'ats_jobs_only',

//                                 'name' =>
//                                     $job->job_title,
//                             ];
//                         }
//                     )
//                     ->unique(
//                         function ($job) {
//                             return
//                                 $job['job_source']
//                                 .
//                                 '-'
//                                 .
//                                 $job['id'];
//                         }
//                     )
//                     ->sortBy(
//                         'name',
//                         SORT_NATURAL |
//                         SORT_FLAG_CASE
//                     )
//                     ->values(),

//             /*
//             |--------------------------------------------------------------------------
//             | Requested By
//             |--------------------------------------------------------------------------
//             */

//             'requested_by' =>
//                 $masterAtsJobs
//                     ->map(
//                         function ($job) use ($masterRequestedByUsers) {
//                             $requestedByUser =
//                                 $masterRequestedByUsers
//                                     ->get(
//                                         (int) $job->recruiter_id
//                                     );

//                             return
//                                 $requestedByUser
//                                     ? [
//                                         'id' =>
//                                             $requestedByUser->id,

//                                         'name' =>
//                                             trim(
//                                                 ($requestedByUser->first_name ?? '') .
//                                                 ' ' .
//                                                 ($requestedByUser->last_name ?? '')
//                                             ),

//                                         'email' =>
//                                             $requestedByUser->email,

//                                         'avatar' =>
//                                             $requestedByUser->avatar_url,
//                                     ]
//                                     : null;
//                         }
//                     )
//                     ->filter()
//                     ->unique('id')
//                     ->sortBy(
//                         'name',
//                         SORT_NATURAL |
//                         SORT_FLAG_CASE
//                     )
//                     ->values(),

//             /*
//             |--------------------------------------------------------------------------
//             | Internal Recruiters
//             |--------------------------------------------------------------------------
//             */

//             'internal_recruiters' =>
//                 $masterAtsJobs
//                     ->flatMap(
//                         function ($job) {
//                             return
//                                 $job
//                                     ->internalRecruiterResponsibilities
//                                     ->map(
//                                         function ($responsibility) {
//                                             $approver =
//                                                 $responsibility->user;

//                                             return [
//                                                 'id' =>
//                                                     $approver
//                                                         ? $approver->id
//                                                         : null,

//                                                 'name' =>
//                                                     $approver
//                                                         ? trim(
//                                                             ($approver->first_name ?? '') .
//                                                             ' ' .
//                                                             ($approver->last_name ?? '')
//                                                         )
//                                                         : null,

//                                                 'email' =>
//                                                     $approver
//                                                         ? $approver->email
//                                                         : null,

//                                                 'avatar' =>
//                                                     $approver
//                                                         ? $approver->avatar_url
//                                                         : null,

//                                                 'status' =>
//                                                     $approver
//                                                         ? $approver->status
//                                                         : null,
//                                             ];
//                                         }
//                                     );
//                         }
//                     )
//                     ->filter(
//                         fn ($recruiter) =>
//                             ! empty(
//                                 $recruiter['id']
//                             )
//                     )
//                     ->unique('id')
//                     ->sortBy(
//                         'name',
//                         SORT_NATURAL |
//                         SORT_FLAG_CASE
//                     )
//                     ->values(),

//             /*
//             |--------------------------------------------------------------------------
//             | Companies
//             |--------------------------------------------------------------------------
//             */

//             'companies' =>
//                 $masterAtsJobs
//                     ->map(
//                         function ($job) {
//                             $company =
//                                 $job->companyDetail
//                                     ? $job->companyDetail->company
//                                     : null;

//                             return [
//                                 'id' =>
//                                     $company
//                                         ? $company->id
//                                         : null,

//                                 'name' =>
//                                     $company
//                                         ? $company->company_name
//                                         : null,
//                             ];
//                         }
//                     )
//                     ->filter(
//                         fn ($company) =>
//                             ! empty(
//                                 $company['id']
//                             )
//                     )
//                     ->unique('id')
//                     ->sortBy(
//                         'name',
//                         SORT_NATURAL |
//                         SORT_FLAG_CASE
//                     )
//                     ->values(),

//             /*
//             |--------------------------------------------------------------------------
//             | Sort By
//             |--------------------------------------------------------------------------
//             */

//             'sort_by' => [
//                 [
//                     'id' =>
//                         'new_to_old',

//                     'name' =>
//                         'New to Old',
//                 ],
//                 [
//                     'id' =>
//                         'old_to_new',

//                     'name' =>
//                         'Old to New',
//                 ],
//                 [
//                     'id' =>
//                         'a_to_z',

//                     'name' =>
//                         'A to Z',
//                 ],
//                 [
//                     'id' =>
//                         'z_to_a',

//                     'name' =>
//                         'Z to A',
//                 ],
//             ],
//         ];

//         /*
//         |--------------------------------------------------------------------------
//         | Pagination
//         |--------------------------------------------------------------------------
//         */

//         $total =
//             ! $hasAdditionalFilters
//                 ? (int) $dbPaginationTotal
//                 : $approvalJobs->count();

//         $lastPage =
//             max(
//                 (int)
//                 ceil(
//                     $total /
//                     $perPage
//                 ),
//                 1
//             );

//         $offset =
//             ($page - 1)
//             *
//             $perPage;

//         $paginatedJobs =
//             ! $hasAdditionalFilters
//                 ? $approvalJobs
//                     ->values()
//                 : $approvalJobs
//                     ->slice(
//                         $offset,
//                         $perPage
//                     )
//                     ->values();

//         /*
//         |--------------------------------------------------------------------------
//         | Response
//         |--------------------------------------------------------------------------
//         */

//         return response()->json(
//             data_res(
//                 200,
//                 'Job approval list fetched successfully.',
//                 [
//                     'summary' =>
//                         $summary,

//                     'master_data' =>
//                         $masterData,

//                     'approvals' =>
//                         $paginatedJobs,

//                     'pagination' => [
//                         'current_page' =>
//                             $page,

//                         'per_page' =>
//                             $perPage,

//                         'total' =>
//                             $total,

//                         'last_page' =>
//                             $lastPage,

//                         'from' =>
//                             $total > 0
//                                 ? $offset + 1
//                                 : null,

//                         'to' =>
//                             $total > 0
//                                 ? min(
//                                     $offset +
//                                     $perPage,
//                                     $total
//                                 )
//                                 : null,

//                         'has_more_pages' =>
//                             $page <
//                             $lastPage,
//                     ],
//                 ]
//             ),
//             200
//         );

//     } catch (\Throwable $e) {
//         Log::error(
//             'Job approval listing error: ' .
//             $e->getMessage()
//         );

//         return response()->json(
//             data_res(
//                 500,
//                 'Oops! Something went wrong. Please try again later.',
//                 [
//                     'error' =>
//                         $e->getMessage(),
//                 ]
//             ),
//             500
//         );
//     }
// }

public function jobApprovals(Request $request)
{
    try {
        $user = $request->user();

        /*
        |--------------------------------------------------------------------------
        | Super Admin
        |--------------------------------------------------------------------------
        */

        $isSuperAdmin =
            (int) $user->id === 1
            ||
            $user->hasRole('super-admin');

        $hasJobApprovalModulePermission =
            $user->can('approvals.job_approval');

        /*
        |--------------------------------------------------------------------------
        | Filters
        |--------------------------------------------------------------------------
        */

        $search = trim(
            (string) $request->get(
                'search',
                ''
            )
        );
      // START: Approval Query Status Filter

$queryStatus = $request->input('query_status');

$queryViewer = $request->attributes->get(
    'internal_approval_query_viewer',
    $user
);

$visibleApprovalQueries = app(
    \App\Services\Approvals\ApprovalQueryService::class
)->scope($queryViewer)
    ->where('approval_type', 'job');

// END: Approval Query Status Filter

        $statusId =
            $request->filled('status_id')
                ? (int) $request->status_id
                : null;

        $requestedBy =
            $request->filled('requested_by')
                ? (int) $request->requested_by
                : null;

        $internalRecruiterId =
            $request->filled(
                'internal_recruiter_id'
            )
                ? (int) $request->internal_recruiter_id
                : null;

        $jobId =
            $request->filled('job_id')
                ? (int) $request->job_id
                : null;

        $companyId =
            $request->filled('company_id')
                ? (int) $request->company_id
                : null;

        $jobSource = trim(
            (string) $request->get(
                'job_source',
                ''
            )
        );

        $fromDate =
            $request->get('from_date');

        $toDate =
            $request->get('to_date');

        $sortBy =
            $request->get(
                'sort_by',
                'new_to_old'
            );

        $page = max(
            (int) $request->get(
                'page',
                1
            ),
            1
        );

        $perPage = max(
            (int) $request->get(
                'per_page',
                10
            ),
            1
        );

        /*
        |--------------------------------------------------------------------------
        | Pagination Fetch Behaviour
        |--------------------------------------------------------------------------
        |
        | Only page/per_page:
        | fetch only requested page records from DB.
        |
        | Page + any actual filter:
        | keep existing full-dataset filtering behaviour unchanged.
        |--------------------------------------------------------------------------
        */

   $hasAdditionalFilters =
    (
        ! empty($queryStatus)
        && in_array(
            $queryStatus,
            ['Open', 'In Progress', 'Closed'],
            true
        )
    )
   
    ||
    $search !== ''
            ||
            $statusId !== null
            ||
            $requestedBy !== null
            ||
            $internalRecruiterId !== null
            ||
            $jobId !== null
            ||
            $companyId !== null
            ||
            (
                $jobSource !== ''
                &&
                $jobSource !== 'all'
            )
            ||
            ! empty($fromDate)
            ||
            ! empty($toDate)
            ||
            (
                $request->filled('sort_by')
                &&
                $sortBy !== 'new_to_old'
            );

        /*
        |--------------------------------------------------------------------------
        | Allowed Job Statuses
        |--------------------------------------------------------------------------
        */

        $allowedStatusIds = [
            24, // Draft
            25, // Under Review
            26, // Active
            28, // Rejected
            29, // Inactive
            30, // Expired
            31, // Approved
            32, // Repost
        ];

        /*
        |--------------------------------------------------------------------------
        | Base ATS Query
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | Approval listing always starts from local ATS jobs.
        |
        | So pure Workassist jobs can never enter this listing.
        |
        | Allowed:
        |
        | ats_jobs_only
        | ats_posted_workassist_job
        |--------------------------------------------------------------------------
        */

        $baseQuery =
            JobBasicDetail::query()
                ->whereIn(
                    'status_id',
                    $allowedStatusIds
                );

        $isTracking = $request->attributes->get('internal_my_approval_tracking') === true;

        if (! $isSuperAdmin) {
            $baseQuery->where('recruiter_id', '!=', $user->id);
            $baseQuery->whereHas('internalRecruiterResponsibilities', function ($query) use ($user) {
                $query->where('user_id', $user->id)
                    ->where('job_approval', true);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Status Filter
        |--------------------------------------------------------------------------
        */

        if (
            $statusId
            &&
            in_array(
                $statusId,
                $allowedStatusIds,
                true
            )
        ) {
            $baseQuery->where(
                'status_id',
                $statusId
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Job Filter
        |--------------------------------------------------------------------------
        */

        if ($jobId) {
            $baseQuery->where(
                'id',
                $jobId
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Requested By Filter
        |--------------------------------------------------------------------------
        */

        if ($requestedBy) {
            $baseQuery->where(
                'recruiter_id',
                $requestedBy
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Company Filter
        |--------------------------------------------------------------------------
        */

        if ($companyId) {
            $baseQuery->whereHas(
                'companyDetail',
                function ($query) use ($companyId) {
                    $query->where(
                        'company_id',
                        $companyId
                    );
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Internal Recruiter Filter
        |--------------------------------------------------------------------------
        */

        if ($internalRecruiterId) {
            $baseQuery->whereHas(
                'internalRecruiterResponsibilities',
                function ($query) use ($internalRecruiterId) {
                    $query
                        ->where(
                            'user_id',
                            $internalRecruiterId
                        )
                        ->where(
                            'job_approval',
                            true
                        );
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Date Range
        |--------------------------------------------------------------------------
        */

        if ($fromDate) {
            $baseQuery->whereDate(
                'created_at',
                '>=',
                $fromDate
            );
        }

        if ($toDate) {
            $baseQuery->whereDate(
                'created_at',
                '<=',
                $toDate
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        |
        | Search:
        |
        | Job title
        | Job ID
        | Location
        | Company name
        | Company code
        | Display company name
        |--------------------------------------------------------------------------
        */
        // START: Query Status Filter

if (
    ! empty($queryStatus)
    && in_array(
        $queryStatus,
        ['Open', 'In Progress', 'Closed'],
        true
    )
) {

  $baseQuery->whereHas(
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
                    ->where('status', $queryStatus)
                    ->select('ats_approval_queries.id')
            );
    }
);
}

// END: Query Status Filter
if ($search !== '') {

    $baseQuery->where(
        function ($query) use (
            $search,
            $visibleApprovalQueries
        ) {
            $query
                ->where(
                    'job_title',
                    'like',
                    '%' . $search . '%'
                )

                ->orWhere(
                    'id',
                    $search
                )

                ->orWhereHas(
                    'jobLocation',
                    function ($locationQuery) use ($search) {
                        $locationQuery
                            ->where(
                                'city_name',
                                'like',
                                '%' . $search . '%'
                            );
                    }
                )

                ->orWhereHas(
                    'companyDetail.company',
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
                )

                ->orWhereHas(
                    'primaryResponsibilityDetail',
                    function ($primaryQuery) use ($search) {
                        $primaryQuery
                            ->where(
                                'display_company_name',
                                'like',
                                '%' . $search . '%'
                            );
                    }
                );

            // Query ID Search
            if (ctype_digit($search)) {

                $query->orWhereHas(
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
        | Pagination Total / Summary Before DB Page Fetch
        |--------------------------------------------------------------------------
        |
        | When there are no additional filters, only the requested page rows
        | will be hydrated below. Total and summary are calculated separately
        | so existing pagination/summary response remains correct.
        |--------------------------------------------------------------------------
        */

        $dbPaginationTotal = null;
        $dbPaginationSummaryCounts = null;

        if (! $hasAdditionalFilters) {
            $dbPaginationTotal =
                (int) (clone $baseQuery)
                    ->count();

            $dbPaginationSummaryCounts =
                (clone $baseQuery)
                    ->select(
                        'status_id',
                        DB::raw('COUNT(*) as aggregate')
                    )
                    ->groupBy('status_id')
                    ->pluck(
                        'aggregate',
                        'status_id'
                    );
        }

        /*
        |--------------------------------------------------------------------------
        | Complete Master Data Dataset Before Pagination
        |--------------------------------------------------------------------------
        |
        | Master data must always come from the complete permitted/filtered
        | approval dataset and must never depend on the current page records.
        |--------------------------------------------------------------------------
        */

        $masterAtsJobs =
            (clone $baseQuery)
                ->with([
                    'status:id,name,short_code',

                    'companyDetail:id,job_basic_detail_id,company_id',

                    'companyDetail.company:id,company_code,company_name',

                    'internalRecruiterResponsibilities' =>
                        function ($query) {
                            $query
                                ->where(
                                    'job_approval',
                                    true
                                )
                                ->with([
                                    'user:id,first_name,last_name,email,mobile_country_code,mobile_number,avatar,status',
                                ]);
                        },
                ])
                ->get();

        $masterAtsJobIds =
            $masterAtsJobs
                ->pluck('id')
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values();

        $masterWorkassistMappings =
            AtsJobMapping::query()
                ->whereIn(
                    'ats_job_id',
                    $masterAtsJobIds->all()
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
                ->get()
                ->keyBy(
                    fn ($mapping) =>
                        (int) $mapping->ats_job_id
                );

        if (
            $jobSource !== ''
            &&
            $jobSource !== 'all'
        ) {
            if (
                ! in_array(
                    $jobSource,
                    [
                        'ats_jobs_only',
                        'ats_posted_workassist_job',
                    ],
                    true
                )
            ) {
                $masterAtsJobs = collect([]);
            } else {
                $masterAtsJobs =
                    $masterAtsJobs
                        ->filter(
                            function ($job) use (
                                $jobSource,
                                $masterWorkassistMappings
                            ) {
                                $mapping =
                                    $masterWorkassistMappings
                                        ->get(
                                            (int) $job->id
                                        );

                                $resolvedSource =
                                    $mapping
                                        ? 'ats_posted_workassist_job'
                                        : 'ats_jobs_only';

                                return
                                    $resolvedSource
                                    ===
                                    $jobSource;
                            }
                        )
                        ->values();
            }
        }

        $masterRequestedByUserIds =
            $masterAtsJobs
                ->pluck('recruiter_id')
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values();

        $masterRequestedByUsers =
            User::query()
                ->whereIn(
                    'id',
                    $masterRequestedByUserIds->all()
                )
                ->get([
                    'id',
                    'first_name',
                    'last_name',
                    'email',
                    'avatar',
                    'status',
                ])
                ->keyBy('id');

        /*
        |--------------------------------------------------------------------------
        | Load ATS Jobs
        |--------------------------------------------------------------------------
        */

        $atsJobs =
            $baseQuery
                ->with([
                    'jobLocation:id,country_id,state_id,city_name',

                    'jobLocation.state',

                    'status:id,name,short_code',

                    'primaryResponsibilityDetail:id,job_basic_detail_id,display_company_name',

                    'primaryResponsibilityDetail.jobType:id,type,name,short_code',

                    'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',

                    'companyDetail.company:id,company_code,company_name,legal_name,industry,status',

                    'companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',

                    'companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',

                    'visibilityUsers:id,first_name,last_name,email,status',

                    'internalRecruiterResponsibilities' =>
                        function ($query) {
                            $query
                                ->where(
                                    'job_approval',
                                    true
                                )
                                ->with([
                                    'user:id,first_name,last_name,email,mobile_country_code,mobile_number,avatar,status',
                                ]);
                        },
                ])
                ->when(
                    ! $hasAdditionalFilters,
                    function ($query) use (
                        $page,
                        $perPage
                    ) {
                        $query
                            ->orderByRaw(
                                'COALESCE(job_post_date, created_at) DESC'
                            )
                            ->forPage(
                                $page,
                                $perPage
                            );
                    }
                )
                ->get();

        /*
        |--------------------------------------------------------------------------
        | ATS Job IDs
        |--------------------------------------------------------------------------
        */

        $atsJobIds =
            $atsJobs
                ->pluck('id')
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values();

        /*
        |--------------------------------------------------------------------------
        | ATS -> Workassist Mapping
        |--------------------------------------------------------------------------
        |
        | Mapping present:
        | ats_posted_workassist_job
        |
        | Mapping absent:
        | ats_jobs_only
        |--------------------------------------------------------------------------
        */

        $workassistMappings =
            AtsJobMapping::query()
                ->whereIn(
                    'ats_job_id',
                    $atsJobIds->all()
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
                ->get();

        $mappingByAtsJobId =
            $workassistMappings
                ->keyBy(
                    fn ($mapping) =>
                        (int) $mapping->ats_job_id
                );

        /*
        |--------------------------------------------------------------------------
        | Job Source Filter
        |--------------------------------------------------------------------------
        */

        if (
            $jobSource !== ''
            &&
            $jobSource !== 'all'
        ) {
            /*
             * Only these 2 sources are allowed.
             */
            if (
                ! in_array(
                    $jobSource,
                    [
                        'ats_jobs_only',
                        'ats_posted_workassist_job',
                    ],
                    true
                )
            ) {
                $atsJobs = collect([]);
            } else {
                $atsJobs =
                    $atsJobs
                        ->filter(
                            function ($job) use (
                                $jobSource,
                                $mappingByAtsJobId
                            ) {
                                $mapping =
                                    $mappingByAtsJobId
                                        ->get(
                                            (int)
                                            $job->id
                                        );

                                $resolvedSource =
                                    $mapping
                                        ? 'ats_posted_workassist_job'
                                        : 'ats_jobs_only';

                                return
                                    $resolvedSource
                                    ===
                                    $jobSource;
                            }
                        )
                        ->values();
            }

            $atsJobIds =
                $atsJobs
                    ->pluck('id')
                    ->filter()
                    ->map(
                        fn ($id) =>
                            (int) $id
                    )
                    ->values();
        }

        /*
        |--------------------------------------------------------------------------
        | Requested By Users
        |--------------------------------------------------------------------------
        */

        $requestedByUserIds =
            $atsJobs
                ->pluck(
                    'recruiter_id'
                )
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values();

        $requestedByUsers =
            User::query()
                ->whereIn(
                    'id',
                    $requestedByUserIds->all()
                )
                ->get([
                    'id',
                    'first_name',
                    'last_name',
                    'email',
                    'avatar',
                    'status',
                ])
                ->keyBy('id');

        /*
        |--------------------------------------------------------------------------
        | Approved By Users
        |--------------------------------------------------------------------------
        */

        $approvedByUserIds =
            $atsJobs
                ->pluck(
                    'status_changed_by_id'
                )
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values();

        $approvedByUsers =
            User::query()
                ->whereIn(
                    'id',
                    $approvedByUserIds->all()
                )
                ->get([
                    'id',
                    'first_name',
                    'last_name',
                    'email',
                    'avatar',
                    'status',
                ])
                ->keyBy('id');

        $approvedByMappings =
            AtsUserRecruiterMapping::query()
                ->with(
                    'atsUser'
                )
                ->whereIn(
                    'ats_user_id',
                    $approvedByUserIds->all()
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
                ->get()
                ->keyBy(
                    'ats_user_id'
                );

        /*
        |--------------------------------------------------------------------------
        | ATS Posted Workassist Jobs
        |--------------------------------------------------------------------------
        |
        | Only Workassist jobs having ATS mapping are fetched.
        |
        | Pure Workassist jobs are never included.
        |--------------------------------------------------------------------------
        */

        $mappedJobs =
            $workassistMappings
                ->whereIn(
                    'ats_job_id',
                    $atsJobIds->all()
                )
                ->values();

        $externalJobIds =
            $mappedJobs
                ->pluck(
                    'external_job_id'
                )
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values();

        $publishedByIds =
            $mappedJobs
                ->pluck(
                    'published_by'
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
        | External Recruiter IDs
        |--------------------------------------------------------------------------
        */

        $externalRecruiterIds =
            AtsUserRecruiterMapping::query()
                ->whereIn(
                    'ats_user_id',
                    $publishedByIds->all()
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
                ->values();

        /*
        |--------------------------------------------------------------------------
        | Workassist API
        |--------------------------------------------------------------------------
        */

        $workassistJobs =
            collect([]);

        if (
            $externalJobIds->isNotEmpty()
            &&
            $externalRecruiterIds->isNotEmpty()
        ) {
            try {
                $workassistPayload = [
                    'external_recruiter_ids' =>
                        $externalRecruiterIds->all(),

                    'page' =>
                        1,

                    'per_page' =>
                        max(
                            $externalJobIds->count(),
                            100
                        ),
                ];

                /*
                 * Status Filter
                 */
                if ($statusId) {
                    $workassistPayload[
                        'status_id'
                    ] = $statusId;
                }

                /*
                 * Search Filter
                 */
                if ($search !== '') {
                    $workassistPayload[
                        'search'
                    ] = $search;
                }

                /*
                 * Date Filters
                 */
                if ($fromDate) {
                    $workassistPayload[
                        'from_date'
                    ] = $fromDate;
                }

                if ($toDate) {
                    $workassistPayload[
                        'to_date'
                    ] = $toDate;
                }

                $workassistCacheKey =
                    'job_approval_ats_posted_' .
                    md5(
                        json_encode([
                            'external_job_ids' =>
                                $externalJobIds->all(),

                            'external_recruiter_ids' =>
                                $externalRecruiterIds->all(),

                            'status_id' =>
                                $statusId,

                            'search' =>
                                $search,

                            'from_date' =>
                                $fromDate,

                            'to_date' =>
                                $toDate,
                        ])
                    );

                $workassistResponse =
                    Cache::remember(
                        $workassistCacheKey,
                        now()->addSeconds(60),
                        function () use (
                            $workassistPayload
                        ) {
                            $response =
                                Http::connectTimeout(5)
                                    ->timeout(15)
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
                                        rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/recruiter/jobs',
                                        $workassistPayload
                                    );

                            if (
                                ! $response->successful()
                            ) {
                                throw new \Exception(
                                    'Unable to fetch ATS posted jobs from Workassist.'
                                );
                            }

                            return $response->json();
                        }
                    );

                $workassistJobs =
                    collect(
                        data_get(
                            $workassistResponse,
                            'data.jobs.data',
                            []
                        )
                    );

            } catch (\Throwable $e) {
                /*
                 * Workassist failure must not hide ATS jobs.
                 */

                Log::error(
                    'Job approval Workassist API error: ' .
                    $e->getMessage()
                );

                $workassistJobs =
                    collect([]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Keep Only ATS-Mapped Workassist Jobs
        |--------------------------------------------------------------------------
        |
        | Extra safety:
        |
        | even if Workassist API returns additional jobs,
        | pure Workassist jobs are removed.
        |--------------------------------------------------------------------------
        */

        $workassistJobs =
            $workassistJobs
                ->filter(
                    function ($job) use ($externalJobIds) {
                        $externalJobId =
                            $job['external_job_id']
                            ??
                            $job['workassist_job_id']
                            ??
                            $job['id']
                            ??
                            null;

                        return
                            $externalJobId
                            &&
                            $externalJobIds
                                ->contains(
                                    (int)
                                    $externalJobId
                                );
                    }
                )
                ->values();

        /*
        |--------------------------------------------------------------------------
        | Workassist Jobs By ID
        |--------------------------------------------------------------------------
        */

        $workassistJobsById =
            $workassistJobs
                ->mapWithKeys(
                    function ($job) {
                        $externalJobId =
                            $job['external_job_id']
                            ??
                            $job['workassist_job_id']
                            ??
                            $job['id']
                            ??
                            null;

                        if (! $externalJobId) {
                            return [];
                        }

                        return [
                            (int) $externalJobId =>
                                $job,
                        ];
                    }
                );

        /*
        |--------------------------------------------------------------------------
        | Format Approval Listing
        |--------------------------------------------------------------------------
        */

        $approvalJobs =
            $atsJobs
                ->map(
                    function ($job) use (
                        $mappingByAtsJobId,
                        $workassistJobsById,
                        $requestedByUsers,
                        $approvedByUsers,
                        $approvedByMappings,
                        $user,
                        $isSuperAdmin,
                        $hasJobApprovalModulePermission,
                        $isTracking
                    ) {
                        /*
                        |--------------------------------------------------------------------------
                        | Job Source
                        |--------------------------------------------------------------------------
                        */

                        $mapping =
                            $mappingByAtsJobId
                                ->get(
                                    (int) $job->id
                                );

                        $resolvedJobSource =
                            $mapping
                                ? 'ats_posted_workassist_job'
                                : 'ats_jobs_only';

                        $externalJobId =
                            $mapping
                                ? (int)
                                    $mapping->external_job_id
                                : null;

                        $workassistJob =
                            $externalJobId
                                ? $workassistJobsById
                                    ->get(
                                        $externalJobId
                                    )
                                : null;

                        /*
                        |--------------------------------------------------------------------------
                        | Company
                        |--------------------------------------------------------------------------
                        */

                        $companyDetail =
                            $job->companyDetail;

                        $company =
                            $companyDetail
                                ? $companyDetail->company
                                : null;

                        $companyName =
                            $company
                                ? $company->company_name
                                : (
                                    data_get(
                                        $workassistJob,
                                        'company_name'
                                    )
                                    ??
                                    data_get(
                                        $workassistJob,
                                        'recruiter.company_name'
                                    )
                                    ??
                                    optional(
                                        $job
                                            ->primaryResponsibilityDetail
                                    )
                                        ->display_company_name
                                );

                        /*
                        |--------------------------------------------------------------------------
                        | Locations
                        |--------------------------------------------------------------------------
                        */

                        $locations =
                            collect([]);

                        $locationNamesByCity = $job->jobLocation
                            ->mapWithKeys(function ($location) {
                                $stateName = $location->state?->state_name;
                                return [
                                    $location->city_name => $stateName
                                        ? $location->city_name . '-' . $stateName
                                        : $location->city_name,
                                ];
                            });

                        if (
                            $workassistJob
                            &&
                            ! empty(
                                $workassistJob[
                                    'locations'
                                ]
                            )
                        ) {
                            $locations =
                                collect(
                                    $workassistJob[
                                        'locations'
                                    ]
                                )
                                    ->map(
                                        function ($location) use ($locationNamesByCity) {
                                            if (
                                                is_string(
                                                    $location
                                                )
                                            ) {
                                                return [
                                                    'id' =>
                                                        null,

                                                    'name' =>
                                                        $locationNamesByCity->get($location, $location),
                                                ];
                                            }

                                            return [
                                                'id' =>
                                                    $location['id']
                                                    ?? null,

                                                'name' =>
                                                    $locationNamesByCity->get(
                                                        $location['name'] ?? $location['city_name'] ?? null,
                                                        $location['name'] ?? $location['city_name'] ?? null
                                                    ),
                                            ];
                                        }
                                    )
                                    ->filter(
                                        fn ($location) =>
                                            ! empty(
                                                $location['name']
                                            )
                                    )
                                    ->values();
                        }

                        if (
                            $locations->isEmpty()
                        ) {
                            $locations =
                                $job
                                    ->jobLocation
                                    ->map(
                                        function ($location) use ($locationNamesByCity) {
                                            return [
                                                'id' =>
                                                    $location->id,

                                                'name' =>
                                                    $locationNamesByCity->get($location->city_name, $location->city_name),
                                            ];
                                        }
                                    )
                                    ->values();
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | Requested By
                        |--------------------------------------------------------------------------
                        */

                        $requestedByUser =
                            $requestedByUsers
                                ->get(
                                    (int)
                                    $job->recruiter_id
                                );

                        /*
                        |--------------------------------------------------------------------------
                        | Approvers
                        |--------------------------------------------------------------------------
                        */

                        $approvers =
                            $job
                                ->internalRecruiterResponsibilities
                                ->map(
                                    function ($responsibility) {
                                        $approver =
                                            $responsibility->user;

                                        return [
                                            'id' =>
                                                $approver
                                                    ? $approver->id
                                                    : null,

                                            'name' =>
                                                $approver
                                                    ? trim(
                                                        ($approver->first_name ?? '') .
                                                        ' ' .
                                                        ($approver->last_name ?? '')
                                                    )
                                                    : null,

                                            'email' =>
                                                $approver
                                                    ? $approver->email
                                                    : null,

                                            'avatar' =>
                                                $approver
                                                    ? $approver->avatar_url
                                                    : null,

                                            'status' =>
                                                $approver
                                                    ? $approver->status
                                                    : null,
                                        ];
                                    }
                                )
                                ->filter(
                                    fn ($approver) =>
                                        ! empty(
                                            $approver['id']
                                        )
                                )
                                ->values();

                        /*
                        |--------------------------------------------------------------------------
                        | Approved By
                        |--------------------------------------------------------------------------
                        */

                        $approvedByMapping =
                            $approvedByMappings
                                ->get(
                                    (int) $job->status_changed_by_id
                                );

                        $approvedByUser =
                            $approvedByMapping
                            &&
                            $approvedByMapping->atsUser
                                ? $approvedByMapping->atsUser
                                : $approvedByUsers
                                    ->get(
                                        (int) $job->status_changed_by_id
                                    );

                        $approvedBy =
                            $resolvedJobSource === 'ats_posted_workassist_job'
                                ? data_get(
                                    $workassistJob,
                                    'approved_by'
                                )
                                : (
                                    $approvedByUser
                                        ? [
                                            'id' =>
                                                $approvedByUser->id,

                                            'name' =>
                                                trim(
                                                    ($approvedByUser->first_name ?? '') .
                                                    ' ' .
                                                    ($approvedByUser->last_name ?? '')
                                                ),

                                            'email' =>
                                                $approvedByUser->email,

                                            'avatar' =>
                                                $approvedByUser->avatar_url,
                                            'profile_image' =>
                                                $approvedByUser->avatar_url,
                                            'designation' =>
                                                $this->approvalCardPerson($approvedByUser)['designation'] ?? null,
                                            'initials' =>
                                                $this->approvalCardPerson($approvedByUser)['initials'] ?? null,

                                            'status' =>
                                                $approvedByUser->status,
                                        ]
                                        : null
                                );

                        /*
                        |--------------------------------------------------------------------------
                        | Can Review
                        |--------------------------------------------------------------------------
                        |
                        | SUPER ADMIN:
                        | Always true.
                        |
                        | NORMAL USER:
                        |
                        | - cannot review own job
                        | - must have job_approval responsibility
                        |--------------------------------------------------------------------------
                        */

                        $reviewerId = (int) $job->status_changed_by_id;
                        $hasStarted = $reviewerId > 0 && $reviewerId !== (int) $job->recruiter_id;
                        $canReview = ! $isTracking && (
                            $isSuperAdmin || (
                                (int) $job->recruiter_id !== (int) $user->id
                                && $job->internalRecruiterResponsibilities->contains(
                                    fn ($responsibility) => (int) $responsibility->user_id === (int) $user->id
                                        && (bool) $responsibility->job_approval
                                )
                                && (! $hasStarted || $reviewerId === (int) $user->id)
                            )
                        );

                        /*
                        |--------------------------------------------------------------------------
                        | Final Response Row
                        |--------------------------------------------------------------------------
                        */

                        $reviewedAt = (int) $job->status_id === 28
                            ? (data_get($workassistJob, 'rejected_date') ?? $job->rejected_date)
                            : (data_get($workassistJob, 'approved_date') ?? $job->approved_date);

                        $cardApprovedBy = null;

                        if ($reviewedAt) {
                            if ($resolvedJobSource === 'ats_posted_workassist_job' && is_array($approvedBy)) {
                                $name = trim((string) ($approvedBy['name'] ?? ''));
                                $parts = preg_split('/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY);
                                $cardApprovedBy = [
                                    'id' => $approvedBy['id'] ?? null,
                                    'name' => $name ?: null,
                                    'email' => $approvedBy['email'] ?? null,
                                    'designation' => (array) ($approvedBy['designation'] ?? []),
                                    'profile_image' => $approvedBy['profile_image'] ?? $approvedBy['avatar'] ?? null,
                                    'initials' => $approvedBy['initials'] ?? ($parts ? strtoupper(mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '')) : null),
                                ];
                            } else {
                                $cardApprovedBy = $this->approvalCardPerson($approvedByUser);
                            }
                        }

                        return [
                            'job_id' =>
                                $job->id,

                            'ats_job_id' =>
                                $job->id,

                            'workassist_job_id' =>
                                $externalJobId,

                            'job_source' =>
                                $resolvedJobSource,

                            'job_title' =>
                                data_get(
                                    $workassistJob,
                                    'job_title'
                                )
                                ??
                                $job->job_title,

                            'slug' =>
                                data_get(
                                    $workassistJob,
                                    'slug'
                                )
                                ??
                                $job->slug,

                            'company' => [
                                'id' =>
                                    $company
                                        ? $company->id
                                        : null,

                                'company_code' =>
                                    $company
                                        ? $company->company_code
                                        : null,

                                'name' =>
                                    $companyName,

                                'has_company_mapping' =>
                                    $companyDetail
                                        ? true
                                        : false,
                            ],

                            'locations' =>
                                $locations,

                            'positions' =>
                                $job
                                    ->num_open_position,

                            'approval_type' =>
                                'job_approval',

                            'approval_card' => [
                                'requested_by' => $this->approvalCardPerson($requestedByUser),
                                'requested_at' => $job->job_post_date ?? $job->created_at,
                                'approved_by' => $cardApprovedBy,
                                'reviewed_at' => $reviewedAt,
                                'status' => $job->status?->name,
                            ],

                            'requested_by' =>
                                $requestedByUser
                                    ? [
                                        'id' =>
                                            $requestedByUser->id,

                                        'name' =>
                                            trim(
                                                ($requestedByUser->first_name ?? '') .
                                                ' ' .
                                                ($requestedByUser->last_name ?? '')
                                            ),

                                        'email' =>
                                            $requestedByUser->email,

                                        'avatar' =>
                                            $requestedByUser->avatar_url,
                                        'profile_image' =>
                                            $requestedByUser->avatar_url,
                                        'designation' =>
                                            $this->approvalCardPerson($requestedByUser)['designation'] ?? null,
                                        'initials' =>
                                            $this->approvalCardPerson($requestedByUser)['initials'] ?? null,
                                    ]
                                    : null,

                            'requested_on' => [
                                'date' =>
                                    ($job->job_post_date ?? $job->created_at)
                                        ? Carbon::parse($job->job_post_date ?? $job->created_at)->format('Y-m-d h:i:s A')
                                        : null,

                                'time' =>
                                    null,
                            ],

                            'approvers' =>
                                $approvers,

                            'approved_by' =>
                                $approvedBy,

                            /*
                             * Actual approval action progress
                             * will be handled later.
                             */
                            'approval_progress' => [
                                'approved' =>
                                    0,

                                'total' =>
                                    $approvers->count(),
                            ],

                            /*
                            |--------------------------------------------------------------------------
                            | Job Status
                            |--------------------------------------------------------------------------
                            */

                            'status' => [
                                'id' =>
                                    $job->status_id,

                                'name' =>
                                    $job->status
                                        ? $job->status->name
                                        : null,

                                'short_code' =>
                                    $job->status
                                        ? $job->status->short_code
                                        : null,
                            ],

                            /*
                            |--------------------------------------------------------------------------
                            | Review Permission
                            |--------------------------------------------------------------------------
                            */

                            'can_review' =>
                                $canReview,

                            'audit_log' =>
                                $isSuperAdmin
                                    ? AuditLogService::getEntityLog(
                                        organizationId:
                                            $user->organization_id
                                            ?? 1,

                                        module:
                                            'job_approvals',

                                        entityType:
                                            'job_approval',

                                        entityId:
                                            $job->id
                                    )
                                    : null,
                        ];
                    }
                )
                ->values();

        /*
        |--------------------------------------------------------------------------
        | Global Sorting
        |--------------------------------------------------------------------------
        */

        switch ($sortBy) {
            case 'old_to_new':
                $approvalJobs =
                    $approvalJobs
                        ->sortBy(
                            function ($job) {
                                return strtotime(
                                    (string)
                                    data_get(
                                        $job,
                                        'requested_on.date'
                                    )
                                ) ?: 0;
                            }
                        )
                        ->values();
                break;

            case 'a_to_z':
                $approvalJobs =
                    $approvalJobs
                        ->sortBy(
                            'job_title',
                            SORT_NATURAL |
                            SORT_FLAG_CASE
                        )
                        ->values();
                break;

            case 'z_to_a':
                $approvalJobs =
                    $approvalJobs
                        ->sortByDesc(
                            'job_title',
                            SORT_NATURAL |
                            SORT_FLAG_CASE
                        )
                        ->values();
                break;

            case 'new_to_old':
            default:
                $approvalJobs =
                    $approvalJobs
                        ->sortByDesc(
                            function ($job) {
                                return strtotime(
                                    (string)
                                    data_get(
                                        $job,
                                        'requested_on.date'
                                    )
                                ) ?: 0;
                            }
                        )
                        ->values();
                break;
        }

        /*
        |--------------------------------------------------------------------------
        | Summary
        |--------------------------------------------------------------------------
        |
        | Current approval listing summary uses Job Status.
        |--------------------------------------------------------------------------
        */

        $summary = [
            'draft' =>
                $approvalJobs
                    ->where(
                        'status.id',
                        24
                    )
                    ->count(),

            'under_review' =>
                $approvalJobs
                    ->where(
                        'status.id',
                        25
                    )
                    ->count(),

            'active' =>
                $approvalJobs
                    ->where(
                        'status.id',
                        26
                    )
                    ->count(),

            'rejected' =>
                $approvalJobs
                    ->where(
                        'status.id',
                        28
                    )
                    ->count(),

            'inactive' =>
                $approvalJobs
                    ->where(
                        'status.id',
                        29
                    )
                    ->count(),

            'expired' =>
                $approvalJobs
                    ->where(
                        'status.id',
                        30
                    )
                    ->count(),

            'approved' =>
                $approvalJobs
                    ->where(
                        'status.id',
                        31
                    )
                    ->count(),

            'repost' =>
                $approvalJobs
                    ->where(
                        'status.id',
                        32
                    )
                    ->count(),

            'total' =>
                $approvalJobs->count(),
        ];

        if (
            ! $hasAdditionalFilters
            &&
            $dbPaginationSummaryCounts !== null
        ) {
            $summary = [
                'draft' =>
                    (int) (
                        $dbPaginationSummaryCounts[24]
                        ?? 0
                    ),

                'under_review' =>
                    (int) (
                        $dbPaginationSummaryCounts[25]
                        ?? 0
                    ),

                'active' =>
                    (int) (
                        $dbPaginationSummaryCounts[26]
                        ?? 0
                    ),

                'rejected' =>
                    (int) (
                        $dbPaginationSummaryCounts[28]
                        ?? 0
                    ),

                'inactive' =>
                    (int) (
                        $dbPaginationSummaryCounts[29]
                        ?? 0
                    ),

                'expired' =>
                    (int) (
                        $dbPaginationSummaryCounts[30]
                        ?? 0
                    ),

                'approved' =>
                    (int) (
                        $dbPaginationSummaryCounts[31]
                        ?? 0
                    ),

                'repost' =>
                    (int) (
                        $dbPaginationSummaryCounts[32]
                        ?? 0
                    ),

                'total' =>
                    (int) $dbPaginationTotal,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Master Data
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | Master data is generated from complete permitted approval dataset
        | before pagination.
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

            /*
            |--------------------------------------------------------------------------
            | Unique Available Statuses
            |--------------------------------------------------------------------------
            |
            | Only statuses actually available in current permitted
            | approval job dataset are returned.
            |--------------------------------------------------------------------------
            */

            'status' =>
                $masterAtsJobs
                    ->map(
                        function ($job) {
                            return [
                                'id' =>
                                    $job->status
                                        ? $job->status->id
                                        : null,

                                'name' =>
                                    $job->status
                                        ? $job->status->name
                                        : null,

                                'short_code' =>
                                    $job->status
                                        ? $job->status->short_code
                                        : null,
                            ];
                        }
                    )
                    ->filter(
                        function ($status) {
                            return
                                ! empty(
                                    $status['id']
                                );
                        }
                    )
                    ->unique('id')
                    ->sortBy(
                        'name',
                        SORT_NATURAL |
                        SORT_FLAG_CASE
                    )
                    ->values(),

            /*
            |--------------------------------------------------------------------------
            | Job Sources
            |--------------------------------------------------------------------------
            */

            'job_source' => [
                [
                    'id' =>
                        'all',

                    'name' =>
                        'All Jobs',
                ],
                [
                    'id' =>
                        'ats_jobs_only',

                    'name' =>
                        'ATS Jobs Only',
                ],
                [
                    'id' =>
                        'ats_posted_workassist_job',

                    'name' =>
                        'ATS Posted Workassist Jobs',
                ],
            ],

            /*
            |--------------------------------------------------------------------------
            | Jobs
            |--------------------------------------------------------------------------
            */

            'jobs' =>
                $masterAtsJobs
                    ->map(
                        function ($job) use ($masterWorkassistMappings) {
                            $mapping =
                                $masterWorkassistMappings
                                    ->get(
                                        (int) $job->id
                                    );

                            return [
                                'id' =>
                                    $job->id,

                                'ats_job_id' =>
                                    $job->id,

                                'workassist_job_id' =>
                                    $mapping
                                        ? (int) $mapping->external_job_id
                                        : null,

                                'job_source' =>
                                    $mapping
                                        ? 'ats_posted_workassist_job'
                                        : 'ats_jobs_only',

                                'name' =>
                                    $job->job_title,
                            ];
                        }
                    )
                    ->unique(
                        function ($job) {
                            return
                                $job['job_source']
                                .
                                '-'
                                .
                                $job['id'];
                        }
                    )
                    ->sortBy(
                        'name',
                        SORT_NATURAL |
                        SORT_FLAG_CASE
                    )
                    ->values(),

            /*
            |--------------------------------------------------------------------------
            | Requested By
            |--------------------------------------------------------------------------
            */

            'requested_by' =>
                $masterAtsJobs
                    ->map(
                        function ($job) use ($masterRequestedByUsers) {
                            $requestedByUser =
                                $masterRequestedByUsers
                                    ->get(
                                        (int) $job->recruiter_id
                                    );

                            return
                                $requestedByUser
                                    ? [
                                        'id' =>
                                            $requestedByUser->id,

                                        'name' =>
                                            trim(
                                                ($requestedByUser->first_name ?? '') .
                                                ' ' .
                                                ($requestedByUser->last_name ?? '')
                                            ),

                                        'email' =>
                                            $requestedByUser->email,

                                        'avatar' =>
                                            $requestedByUser->avatar_url,
                                    ]
                                    : null;
                        }
                    )
                    ->filter()
                    ->unique('id')
                    ->sortBy(
                        'name',
                        SORT_NATURAL |
                        SORT_FLAG_CASE
                    )
                    ->values(),

            /*
            |--------------------------------------------------------------------------
            | Internal Recruiters
            |--------------------------------------------------------------------------
            */

            'internal_recruiters' =>
                $masterAtsJobs
                    ->flatMap(
                        function ($job) {
                            return
                                $job
                                    ->internalRecruiterResponsibilities
                                    ->map(
                                        function ($responsibility) {
                                            $approver =
                                                $responsibility->user;

                                            return [
                                                'id' =>
                                                    $approver
                                                        ? $approver->id
                                                        : null,

                                                'name' =>
                                                    $approver
                                                        ? trim(
                                                            ($approver->first_name ?? '') .
                                                            ' ' .
                                                            ($approver->last_name ?? '')
                                                        )
                                                        : null,

                                                'email' =>
                                                    $approver
                                                        ? $approver->email
                                                        : null,

                                                'avatar' =>
                                                    $approver
                                                        ? $approver->avatar_url
                                                        : null,

                                                'status' =>
                                                    $approver
                                                        ? $approver->status
                                                        : null,
                                            ];
                                        }
                                    );
                        }
                    )
                    ->filter(
                        fn ($recruiter) =>
                            ! empty(
                                $recruiter['id']
                            )
                    )
                    ->unique('id')
                    ->sortBy(
                        'name',
                        SORT_NATURAL |
                        SORT_FLAG_CASE
                    )
                    ->values(),

            /*
            |--------------------------------------------------------------------------
            | Companies
            |--------------------------------------------------------------------------
            */

            'companies' =>
                $masterAtsJobs
                    ->map(
                        function ($job) {
                            $company =
                                $job->companyDetail
                                    ? $job->companyDetail->company
                                    : null;

                            return [
                                'id' =>
                                    $company
                                        ? $company->id
                                        : null,

                                'name' =>
                                    $company
                                        ? $company->company_name
                                        : null,
                            ];
                        }
                    )
                    ->filter(
                        fn ($company) =>
                            ! empty(
                                $company['id']
                            )
                    )
                    ->unique('id')
                    ->sortBy(
                        'name',
                        SORT_NATURAL |
                        SORT_FLAG_CASE
                    )
                    ->values(),

            /*
            |--------------------------------------------------------------------------
            | Sort By
            |--------------------------------------------------------------------------
            */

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
        | Pagination
        |--------------------------------------------------------------------------
        */

        $total =
            ! $hasAdditionalFilters
                ? (int) $dbPaginationTotal
                : $approvalJobs->count();

        $lastPage =
            max(
                (int)
                ceil(
                    $total /
                    $perPage
                ),
                1
            );

        $offset =
            ($page - 1)
            *
            $perPage;

        $paginatedJobs =
            ! $hasAdditionalFilters
                ? $approvalJobs
                    ->values()
                : $approvalJobs
                    ->slice(
                        $offset,
                        $perPage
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

$approvalJobIds = $paginatedJobs
    ->pluck('ats_job_id')
    ->all();

$queryFlagsById = $queryService->listQueryFlags(
    $queryViewer,
    'job',
    $approvalJobIds
);

$queryDetailsById = $queryService->listQueryDetails(
    $queryViewer,
    'job',
    $approvalJobIds
);

$paginatedJobs = $paginatedJobs->map(
    function ($item) use (
        $queryFlagsById,
        $queryDetailsById,
        $queryService
    ) {

        $atsJobId = (int) (
            $item['ats_job_id'] ?? 0
        );

        $item['query'] =
            $queryFlagsById[$atsJobId] ?? null;

        $item['query_details'] =
            $queryDetailsById[$atsJobId]
            ?? $queryService->emptyListQueryDetails();

        return $item;
    }
);

// END: APPROVAL QUERY SECTION

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'Job approval list fetched successfully.',
                [
                    'summary' =>
                        $summary,

                    'master_data' =>
                        $masterData,

                    'approvals' =>
                        $paginatedJobs,

                    'pagination' => [
                        'current_page' =>
                            $page,

                        'per_page' =>
                            $perPage,

                        'total' =>
                            $total,

                        'last_page' =>
                            $lastPage,

                        'from' =>
                            $total > 0
                                ? $offset + 1
                                : null,

                        'to' =>
                            $total > 0
                                ? min(
                                    $offset +
                                    $perPage,
                                    $total
                                )
                                : null,

                        'has_more_pages' =>
                            $page <
                            $lastPage,
                    ],
                ]
            ),
            200
        );

    } catch (\Throwable $e) {
        Log::error(
            'Job approval listing error: ' .
            $e->getMessage()
        );

        return response()->json(
            data_res(
                500,
                'Oops! Something went wrong. Please try again later.',
                [
                    'error' =>
                        $e->getMessage(),
                ]
            ),
            500
        );
    }
}


public function changeJobApprovalStatus(
    Request $request,
    $jobId
) {
    DB::beginTransaction();

    try {
        $user = $request->user();

        /*
        |--------------------------------------------------------------------------
        | Super Admin
        |--------------------------------------------------------------------------
        */

        $isSuperAdmin =
            (int) $user->id === 1
            ||
            $user->hasRole('super-admin');

        $hasJobApprovalModulePermission =
            $user->can('approvals.job_approval');

        /*
        |--------------------------------------------------------------------------
        | Exact Job Status Mapping
        |--------------------------------------------------------------------------
        |
        | These names are exactly same as ats_master_statuses.
        |--------------------------------------------------------------------------
        */

        $statusMap = [
            'Draft' => 24,
            'Under Review' => 25,
            'Active' => 26,
            'Rejected' => 28,
            'Inactive' => 29,
            'Expired' => 30,
            'Approved' => 31,
            'Repost' => 32,
        ];

        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        */

        $validator =
            Validator::make(
                array_merge(
                    $request->all(),
                    [
                        'job_id' =>
                            $jobId,
                    ]
                ),
                [
                    'job_id' => [
                        'required',
                        'integer',
                        'exists:ats_job_basic_details,id',
                    ],

                    'action' => [
                        'required',
                        'string',
                        Rule::in(
                            array_keys(
                                $statusMap
                            )
                        ),
                    ],

                    'remark' => [
                        Rule::requiredIf(
                            fn () =>
                                $request->action ===
                                'Rejected'
                        ),
                        'nullable',
                        'string',
                    ],
                ]
            );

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
        | Target Status
        |--------------------------------------------------------------------------
        */

        $targetStatusId =
            $statusMap[
                $request->action
            ];

        /*
        |--------------------------------------------------------------------------
        | Get ATS Job
        |--------------------------------------------------------------------------
        */

        $job =
            JobBasicDetail::query()
                ->with([
                    'companyDetail',

                    'visibilityUsers:id',

                    'internalRecruiterResponsibilities',
                ])
                ->where(
                    'id',
                    $jobId
                )
                ->lockForUpdate()
                ->first();

        if (! $job) {
            DB::rollBack();

            return response()->json(
                data_res(
                    404,
                    'Job not found.',
                    null
                ),
                404
            );
        }

        $auditOldStatusId =
            $job->status_id;

        $auditOldAdminStatusId =
            $job->admin_status_id;

        $auditOldIsPublished =
            $job->is_published;

        // The row is locked above, so competing reviewers cannot claim it simultaneously.
        if (! $isSuperAdmin) {
            if ((int) $job->recruiter_id === (int) $user->id) {
                DB::rollBack();
                return response()->json(data_res(403, 'You cannot change approval status of a job created by you.', null), 403);
            }

            $hasJobApprovalPermission = $job->internalRecruiterResponsibilities->contains(
                fn ($responsibility) => (int) $responsibility->user_id === (int) $user->id
                    && (bool) $responsibility->job_approval
            );

            if (! $hasJobApprovalPermission) {
                DB::rollBack();
                return response()->json(data_res(403, 'You do not have job approval permission for this job.', null), 403);
            }

            $reviewerId = (int) $job->status_changed_by_id;
            $hasStarted = $reviewerId > 0 && $reviewerId !== (int) $job->recruiter_id;
            if ($hasStarted && $reviewerId !== (int) $user->id) {
                DB::rollBack();
                return response()->json(data_res(403, 'Only the existing reviewer or Super Admin can change the approval status of this job.', null), 403);
            }
        }

        if (in_array((int) $targetStatusId, [26, 28, 31], true)
    && app(\App\Services\Approvals\ApprovalQueryService::class)->hasActiveQueries(
        (int) (User::query()->whereKey($job->recruiter_id)->value('organization_id') ?? 1),
        'job', (int) $job->id
    )) {
    DB::rollBack();
    return response()->json(data_res(409, 'Approval process is restricted. Please close all active queries before approving or rejecting.', ['has_active_queries' => true]), 409);
}

        /*
        |--------------------------------------------------------------------------
        | Same Status Check
        |--------------------------------------------------------------------------
        */

        if (
            (int) $job->status_id
            ===
            (int) $targetStatusId
        ) {
            DB::rollBack();

            return response()->json(
                data_res(
                    200,
                    'Job is already in ' .
                    $request->action .
                    ' status.',
                    [
                        'job_id' =>
                            $job->id,

                        'current_status' => [
                            'id' =>
                                $job->status_id,

                            'name' =>
                                $request->action,
                        ],
                    ]
                ),
                200
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Resolve Job Source
        |--------------------------------------------------------------------------
        |
        | Mapping exists:
        | ats_posted_workassist_job
        |
        | Mapping absent:
        | ats_jobs_only
        |--------------------------------------------------------------------------
        */

        $mapping =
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
            $mapping
                ? 'ats_posted_workassist_job'
                : 'ats_jobs_only';

        /*
        |--------------------------------------------------------------------------
        | Update ATS Job
        |--------------------------------------------------------------------------
        |
        | status_id + admin_status_id always remain synchronized.
        |--------------------------------------------------------------------------
        */

        $job->status_id =
            $targetStatusId;

        $job->admin_status_id =
            (int) $targetStatusId === 26 ? 31 : (int) $targetStatusId;

        $job->status_changed_by_id =
            $user->id;

        /*
        |--------------------------------------------------------------------------
        | Publish Flag
        |--------------------------------------------------------------------------
        |
        | Active means live/published.
        |
        | Other status changes do not blindly force any old custom logic.
        |--------------------------------------------------------------------------
        */

        if ((int) $job->is_published !== 3) {
            $job->is_published = (int) $targetStatusId === 26 ? 3 : 2;
        }

        /*
        |--------------------------------------------------------------------------
        | Status Change / Approval Time
        |--------------------------------------------------------------------------
        |
        | Exact India current time.
        |
        | Example:
        | Approve at 02:30 PM
        | => 2026-08-29 14:30:00
        |--------------------------------------------------------------------------
        */

        $changedAt =
            Carbon::now(
                'Asia/Kolkata'
            )->format(
                'Y-m-d H:i:s'
            );

        /*
        |--------------------------------------------------------------------------
        | Keep Existing Job Update Flow
        |--------------------------------------------------------------------------
        */

        if ($request->action === 'Active') {
            $job->approved_date = $changedAt;
            $job->rejected_date = null;
            $job->read_at_by_admin = $changedAt;
        }

        if ($request->action === 'Rejected') {
            $job->admin_status_id = 28;
            $job->approved_date = null;
            $job->rejected_date = $changedAt;
            $job->read_at_by_admin = $changedAt;
        }

        // Ensure approval/rejection dates are mutually exclusive for every target status.
        if ((int) $job->status_id === 28) {
            $job->approved_date = null;
            $job->rejected_date = $job->rejected_date ?: $changedAt;
        } else {
            $job->approved_date = $job->approved_date ?: $changedAt;
            $job->rejected_date = null;
        }

        $job->updated_at =
            $changedAt;

        $job->save();

        if ($request->action === 'Rejected') {
            \App\Models\JobChecklistRemark::updateOrCreate(
                ['ats_job_id' => $job->id],
                ['remark' => $request->remark]
            );
        }

        if ($request->action === 'Active') {
            \App\Models\JobChecklistRemark::where('ats_job_id', $job->id)->delete();
        }

        // Non-rejected statuses must not retain rejection remarks.
        if ((int) $job->status_id !== 28 && $request->action !== 'Active') {
            \App\Models\JobChecklistRemark::where('ats_job_id', $job->id)->delete();
        }

        /*
        |--------------------------------------------------------------------------
        | ATS Posted Workassist Job
        |--------------------------------------------------------------------------
        |
        | Update Workassist after saving ATS inside the transaction.
        |
        | If Workassist fails:
        | ATS local changes will be rolled back.
        |--------------------------------------------------------------------------
        */

        if ($mapping) {
            $approverWorkassistMapping =
                AtsUserRecruiterMapping::query()
                    ->where(
                        'organization_id',
                        $user->organization_id
                    )
                    ->where(
                        'ats_user_id',
                        $user->id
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
                    ->first();

            if (! $approverWorkassistMapping) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        'Workassist mapping not found for the approving user.',
                        null
                    ),
                    422
                );
            }

            $workassistResponse =
                Http::connectTimeout(5)
                    ->timeout(15)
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
                        rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job/approval-status-change',
                        [
                            'external_job_id' =>
                                $mapping
                                    ->external_job_id,

                            /*
                             * Exact same status name.
                             */

                            'action' =>
                                $request->action,

                            'status_changed_by_id' =>
                                (int) $approverWorkassistMapping
                                    ->external_recruiter_id,

                            ...(
                                $request->action ===
                                'Rejected'
                                    ? [
                                        'remark' =>
                                            $request->remark,
                                    ]
                                    : []
                            ),
                        ]
                    );

            $workassistData =
                $workassistResponse
                    ->json();

            if (
                ! $workassistResponse
                    ->successful()
                ||
                (int)
                (
                    $workassistData[
                        'status'
                    ]
                    ?? 0
                )
                !==
                200
            ) {
                DB::rollBack();

                Log::error(
                    'Workassist job status change failed.',
                    [
                        'ats_job_id' =>
                            $job->id,

                        'external_job_id' =>
                            $mapping
                                ->external_job_id,

                        'action' =>
                            $request->action,

                        'response' =>
                            $workassistData,
                    ]
                );

                return response()->json(
                    data_res(
                        422,
                        'Unable to update job status on Workassist.',
                        [
                            'job_id' =>
                                $job->id,

                            'external_job_id' =>
                                $mapping
                                    ->external_job_id,

                            'action' =>
                                $request->action,

                            'workassist_response' =>
                                $workassistData,
                        ]
                    ),
                    422
                );
            }
        }



        $auditChangedFields = [];

        if (
            (int) $auditOldStatusId !==
            (int) $job->status_id
        ) {
            $auditChangedFields['status_id'] = [
                'old' => $auditOldStatusId,
                'new' => $job->status_id,
            ];
        }

        if (
            (int) $auditOldAdminStatusId !==
            (int) $job->admin_status_id
        ) {
            $auditChangedFields['admin_status_id'] = [
                'old' => $auditOldAdminStatusId,
                'new' => $job->admin_status_id,
            ];
        }

        if (
            (int) $auditOldIsPublished !==
            (int) $job->is_published
        ) {
            $auditChangedFields['is_published'] = [
                'old' => $auditOldIsPublished,
                'new' => $job->is_published,
            ];
        }

        if (! empty($auditChangedFields)) {
            AuditLogService::log(
                module: 'job_approvals',
                entityType: 'job_approval',
                entityId: $job->id,
                action: 'updated',
                actor: $user,
                data: [
                    'approval' => [
                        'job_id' => $job->id,
                        'job_source' => $jobSource,
                        'external_job_id' => $mapping
                            ? $mapping->external_job_id
                            : null,
                        'action' => $request->action,
                        'remark' => $request->action === 'Rejected'
                            ? $request->remark
                            : null,
                    ],
                    'changed_fields' => $auditChangedFields,
                ],
                organizationId: $user->organization_id ?? 1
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
        | Job Approval Notification
        |--------------------------------------------------------------------------
        */

        $jobApprovalNotificationUserIds =
            AtsJobInternalRecruiterResponsibility::query()
                ->where(
                    'job_basic_detail_id',
                    $job->id
                )
                ->where(
                    'job_approval',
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

        $superAdminUserIds =
            User::query()
                ->where(
                    'organization_id',
                    $user->organization_id
                    ?? 1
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

        $jobApprovalNotificationUserIds =
            $jobApprovalNotificationUserIds
                ->merge(
                    $superAdminUserIds
                )
                ->push((int) $job->recruiter_id)
                ->filter(
                    fn ($userId) =>
                        (int) $userId > 0
                        && (int) $userId
                        !==
                        (int) $user->id
                )
                ->unique()
                ->values()
                ->all();

        if (
            ! empty(
                $jobApprovalNotificationUserIds
            )
        ) {
            AtsNotificationService::sendToUsers(
                userIds:
                    $jobApprovalNotificationUserIds,

                module:
                    'approvals',

                process:
                    'job_approval',

                type:
                    'job_status_changed',

                title:
                    'Job Status Changed',

                message:
                    'Job "' .
                    $job->job_title .
                    '" status has been changed to ' .
                    $request->action .
                    '.',

                entityType:
                    'job',

                entityId:
                    (int) $job->id,

                data: [
                    'job_id' =>
                        (int) $job->id,

                    'ats_job_id' =>
                        (int) $job->id,

                    'workassist_job_id' =>
                        $mapping
                            ? (int) $mapping->external_job_id
                            : null,

                    'job_source' =>
                        $jobSource,

                    'job_title' =>
                        $job->job_title,

                    'action' =>
                        $request->action,

                    'status_id' =>
                        (int) $job->status_id,

                    'changed_by' => [
                        'id' =>
                            (int) $user->id,

                        'name' =>
                            trim(
                                ($user->first_name ?? '') .
                                ' ' .
                                ($user->last_name ?? '')
                            ),

                        'email' =>
                            $user->email,
                    ],

                    'remark' =>
                        $request->action === 'Rejected'
                            ? $request->remark
                            : null,
                ],

                redirectData: [
                    'module' =>
                        'approvals',

                    'screen' =>
                        'job_approval',

                    'job_id' =>
                        (int) $job->id,

                    'ats_job_id' =>
                        (int) $job->id,

                    'workassist_job_id' =>
                        $mapping
                            ? (int) $mapping->external_job_id
                            : null,

                    'job_source' =>
                        $jobSource,

                    'tab' =>
                        'job_approval',
                ],

                organizationId:
                    $user->organization_id
                    ?? 1,

                createdBy:
                    (int) $user->id
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Load Fresh Status
        |--------------------------------------------------------------------------
        */

        $job->load(
            'status:id,name,short_code'
        );

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'Job status changed to ' .
                $request->action .
                ' successfully.',
                [
                    'job_id' =>
                        $job->id,

                    'ats_job_id' =>
                        $job->id,

                    'workassist_job_id' =>
                        $mapping
                            ? $mapping
                                ->external_job_id
                            : null,

                    'job_source' =>
                        $jobSource,

                    'action' =>
                        $request->action,

                    'previous_status_id' =>
                        $job->getOriginal(
                            'status_id'
                        ),

                    'status' => [
                        'id' =>
                            $job->status_id,

                        'name' =>
                            $job->status
                                ? $job
                                    ->status
                                    ->name
                                : $request
                                    ->action,

                        'short_code' =>
                            $job->status
                                ? $job
                                    ->status
                                    ->short_code
                                : null,
                    ],

                    'admin_status_id' =>
                        $job
                            ->admin_status_id,

                    'is_published' =>
                        $job
                            ->is_published,

                    'changed_by' => [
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
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Correct India Time
                    |--------------------------------------------------------------------------
                    */

                    'changed_at' =>
                        $changedAt,
                ]
            ),
            200
        );

    } catch (\Throwable $e) {
        DB::rollBack();

        Log::error(
            'Job approval status change error: ' .
            $e->getMessage(),
            [
                'job_id' =>
                    $jobId,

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
                'Oops! Something went wrong. Please try again later.',
                [
                    'error' =>
                        $e->getMessage(),
                ]
            ),
            500
        );
    }
}



// public function changeJobApprovalStatus(
//     Request $request,
//     $jobId
// ) {
//     DB::beginTransaction();

//     try {
//         $user = $request->user();

//         /*
//         |--------------------------------------------------------------------------
//         | Super Admin
//         |--------------------------------------------------------------------------
//         */

//         $isSuperAdmin =
//             (int) $user->id === 1
//             ||
//             $user->hasRole('super-admin');

//         $hasJobApprovalModulePermission =
//             $user->can('approvals.job_approval');

//         /*
//         |--------------------------------------------------------------------------
//         | Exact Job Status Mapping
//         |--------------------------------------------------------------------------
//         |
//         | These names are exactly same as ats_master_statuses.
//         |--------------------------------------------------------------------------
//         */

//         $statusMap = [
//             'Draft' => 24,
//             'Under Review' => 25,
//             'Active' => 26,
//             'Rejected' => 28,
//             'Inactive' => 29,
//             'Expired' => 30,
//             'Approved' => 31,
//             'Repost' => 32,
//         ];

//         /*
//         |--------------------------------------------------------------------------
//         | Validation
//         |--------------------------------------------------------------------------
//         */

//         $validator =
//             Validator::make(
//                 array_merge(
//                     $request->all(),
//                     [
//                         'job_id' =>
//                             $jobId,
//                     ]
//                 ),
//                 [
//                     'job_id' => [
//                         'required',
//                         'integer',
//                         'exists:ats_job_basic_details,id',
//                     ],

//                     'action' => [
//                         'required',
//                         'string',
//                         Rule::in(
//                             array_keys(
//                                 $statusMap
//                             )
//                         ),
//                     ],

//                     'remark' => [
//                         Rule::requiredIf(
//                             fn () =>
//                                 $request->action ===
//                                 'Rejected'
//                         ),
//                         'nullable',
//                         'string',
//                     ],
//                 ]
//             );

//         if ($validator->fails()) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     201,
//                     Config::get(
//                         'api_messages.invalid'
//                     ),
//                     $validator->errors()
//                 ),
//                 201
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Target Status
//         |--------------------------------------------------------------------------
//         */

//         $targetStatusId =
//             $statusMap[
//                 $request->action
//             ];

//         /*
//         |--------------------------------------------------------------------------
//         | Get ATS Job
//         |--------------------------------------------------------------------------
//         */

//         $job =
//             JobBasicDetail::query()
//                 ->with([
//                     'companyDetail',

//                     'visibilityUsers:id',

//                     'internalRecruiterResponsibilities',
//                 ])
//                 ->where(
//                     'id',
//                     $jobId
//                 )
//                 ->lockForUpdate()
//                 ->first();

//         if (! $job) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     404,
//                     'Job not found.',
//                     null
//                 ),
//                 404
//             );
//         }

//         $auditOldStatusId =
//             $job->status_id;

//         $auditOldAdminStatusId =
//             $job->admin_status_id;

//         $auditOldIsPublished =
//             $job->is_published;

//         // The row is locked above, so competing reviewers cannot claim it simultaneously.
//         if (! $isSuperAdmin) {
//             if ((int) $job->recruiter_id === (int) $user->id) {
//                 DB::rollBack();
//                 return response()->json(data_res(403, 'You cannot change approval status of a job created by you.', null), 403);
//             }

//             $hasJobApprovalPermission = $job->internalRecruiterResponsibilities->contains(
//                 fn ($responsibility) => (int) $responsibility->user_id === (int) $user->id
//                     && (bool) $responsibility->job_approval
//             );

//             if (! $hasJobApprovalPermission) {
//                 DB::rollBack();
//                 return response()->json(data_res(403, 'You do not have job approval permission for this job.', null), 403);
//             }

//             $reviewerId = (int) $job->status_changed_by_id;
//             $hasStarted = $reviewerId > 0 && $reviewerId !== (int) $job->recruiter_id;
//             if ($hasStarted && $reviewerId !== (int) $user->id) {
//                 DB::rollBack();
//                 return response()->json(data_res(403, 'Only the existing reviewer or Super Admin can change the approval status of this job.', null), 403);
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Same Status Check
//         |--------------------------------------------------------------------------
//         */

//         if (
//             (int) $job->status_id
//             ===
//             (int) $targetStatusId
//         ) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     200,
//                     'Job is already in ' .
//                     $request->action .
//                     ' status.',
//                     [
//                         'job_id' =>
//                             $job->id,

//                         'current_status' => [
//                             'id' =>
//                                 $job->status_id,

//                             'name' =>
//                                 $request->action,
//                         ],
//                     ]
//                 ),
//                 200
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Resolve Job Source
//         |--------------------------------------------------------------------------
//         |
//         | Mapping exists:
//         | ats_posted_workassist_job
//         |
//         | Mapping absent:
//         | ats_jobs_only
//         |--------------------------------------------------------------------------
//         */

//         $mapping =
//             AtsJobMapping::query()
//                 ->where(
//                     'ats_job_id',
//                     $job->id
//                 )
//                 ->where(
//                     'external_platform',
//                     'workassist'
//                 )
//                 ->where(
//                     'sync_status',
//                     'published'
//                 )
//                 ->whereNotNull(
//                     'external_job_id'
//                 )
//                 ->first();

//         $jobSource =
//             $mapping
//                 ? 'ats_posted_workassist_job'
//                 : 'ats_jobs_only';

//         /*
//         |--------------------------------------------------------------------------
//         | Update ATS Job
//         |--------------------------------------------------------------------------
//         |
//         | status_id + admin_status_id always remain synchronized.
//         |--------------------------------------------------------------------------
//         */

//         $job->status_id =
//             $targetStatusId;

//         $job->admin_status_id =
//             (int) $targetStatusId === 26 ? 31 : (int) $targetStatusId;

//         $job->status_changed_by_id =
//             $user->id;

//         /*
//         |--------------------------------------------------------------------------
//         | Publish Flag
//         |--------------------------------------------------------------------------
//         |
//         | Active means live/published.
//         |
//         | Other status changes do not blindly force any old custom logic.
//         |--------------------------------------------------------------------------
//         */

//         if (
//             $request->action ===
//             'Active'
//         ) {
//             $job->is_published = 2;
//         }

//         if (
//             in_array(
//                 $request->action,
//                 [
//                     'Draft',
//                     'Under Review',
//                     'Rejected',
//                     'Inactive',
//                     'Expired',
//                 ],
//                 true
//             )
//         ) {
//             $job->is_published = 0;
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Status Change / Approval Time
//         |--------------------------------------------------------------------------
//         |
//         | Exact India current time.
//         |
//         | Example:
//         | Approve at 02:30 PM
//         | => 2026-08-29 14:30:00
//         |--------------------------------------------------------------------------
//         */

//         $changedAt =
//             Carbon::now(
//                 'Asia/Kolkata'
//             )->format(
//                 'Y-m-d H:i:s'
//             );

//         /*
//         |--------------------------------------------------------------------------
//         | Keep Existing Job Update Flow
//         |--------------------------------------------------------------------------
//         */

//         if ($request->action === 'Active') {
//             $job->approved_date = $changedAt;
//             $job->rejected_date = null;
//             $job->read_at_by_admin = $changedAt;
//         }

//         if ($request->action === 'Rejected') {
//             $job->admin_status_id = 28;
//             $job->approved_date = null;
//             $job->rejected_date = $changedAt;
//             $job->read_at_by_admin = $changedAt;
//         }

//         // Ensure approval/rejection dates are mutually exclusive for every target status.
//         if ((int) $job->status_id === 28) {
//             $job->approved_date = null;
//             $job->rejected_date = $job->rejected_date ?: $changedAt;
//         } else {
//             $job->approved_date = $job->approved_date ?: $changedAt;
//             $job->rejected_date = null;
//         }

//         $job->updated_at =
//             $changedAt;

//         $job->save();

//         if ($request->action === 'Rejected') {
//             \App\Models\JobChecklistRemark::updateOrCreate(
//                 ['ats_job_id' => $job->id],
//                 ['remark' => $request->remark]
//             );
//         }

//         if ($request->action === 'Active') {
//             \App\Models\JobChecklistRemark::where('ats_job_id', $job->id)->delete();
//         }

//         // Non-rejected statuses must not retain rejection remarks.
//         if ((int) $job->status_id !== 28 && $request->action !== 'Active') {
//             \App\Models\JobChecklistRemark::where('ats_job_id', $job->id)->delete();
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | ATS Posted Workassist Job
//         |--------------------------------------------------------------------------
//         |
//         | Update Workassist after saving ATS inside the transaction.
//         |
//         | If Workassist fails:
//         | ATS local changes will be rolled back.
//         |--------------------------------------------------------------------------
//         */

//         if ($mapping) {
//             $approverWorkassistMapping =
//                 AtsUserRecruiterMapping::query()
//                     ->where(
//                         'organization_id',
//                         $user->organization_id
//                     )
//                     ->where(
//                         'ats_user_id',
//                         $user->id
//                     )
//                     ->where(
//                         'external_platform',
//                         'workassist'
//                     )
//                     ->where(
//                         'is_active',
//                         true
//                     )
//                     ->whereNotNull(
//                         'external_recruiter_id'
//                     )
//                     ->first();

//             if (! $approverWorkassistMapping) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Workassist mapping not found for the approving user.',
//                         null
//                     ),
//                     422
//                 );
//             }

//             $workassistResponse =
//                 Http::connectTimeout(5)
//                     ->timeout(15)
//                     ->withHeaders([
//                         'authkey' =>
//                             env(
//                                 'WORKASSIST_ATS_AUTH_KEY',
//                                 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
//                             ),

//                         'Accept' =>
//                             'application/json',
//                     ])
//                     ->post(
//                         rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job/approval-status-change',
//                         [
//                             'external_job_id' =>
//                                 $mapping
//                                     ->external_job_id,

//                             /*
//                              * Exact same status name.
//                              */

//                             'action' =>
//                                 $request->action,

//                             'status_changed_by_id' =>
//                                 (int) $approverWorkassistMapping
//                                     ->external_recruiter_id,

//                             ...(
//                                 $request->action ===
//                                 'Rejected'
//                                     ? [
//                                         'remark' =>
//                                             $request->remark,
//                                     ]
//                                     : []
//                             ),
//                         ]
//                     );

//             $workassistData =
//                 $workassistResponse
//                     ->json();

//             if (
//                 ! $workassistResponse
//                     ->successful()
//                 ||
//                 (int)
//                 (
//                     $workassistData[
//                         'status'
//                     ]
//                     ?? 0
//                 )
//                 !==
//                 200
//             ) {
//                 DB::rollBack();

//                 Log::error(
//                     'Workassist job status change failed.',
//                     [
//                         'ats_job_id' =>
//                             $job->id,

//                         'external_job_id' =>
//                             $mapping
//                                 ->external_job_id,

//                         'action' =>
//                             $request->action,

//                         'response' =>
//                             $workassistData,
//                     ]
//                 );

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Unable to update job status on Workassist.',
//                         [
//                             'job_id' =>
//                                 $job->id,

//                             'external_job_id' =>
//                                 $mapping
//                                     ->external_job_id,

//                             'action' =>
//                                 $request->action,

//                             'workassist_response' =>
//                                 $workassistData,
//                         ]
//                     ),
//                     422
//                 );
//             }
//         }



//         $auditChangedFields = [];

//         if (
//             (int) $auditOldStatusId !==
//             (int) $job->status_id
//         ) {
//             $auditChangedFields['status_id'] = [
//                 'old' => $auditOldStatusId,
//                 'new' => $job->status_id,
//             ];
//         }

//         if (
//             (int) $auditOldAdminStatusId !==
//             (int) $job->admin_status_id
//         ) {
//             $auditChangedFields['admin_status_id'] = [
//                 'old' => $auditOldAdminStatusId,
//                 'new' => $job->admin_status_id,
//             ];
//         }

//         if (
//             (int) $auditOldIsPublished !==
//             (int) $job->is_published
//         ) {
//             $auditChangedFields['is_published'] = [
//                 'old' => $auditOldIsPublished,
//                 'new' => $job->is_published,
//             ];
//         }

//         if (! empty($auditChangedFields)) {
//             AuditLogService::log(
//                 module: 'job_approvals',
//                 entityType: 'job_approval',
//                 entityId: $job->id,
//                 action: 'updated',
//                 actor: $user,
//                 data: [
//                     'approval' => [
//                         'job_id' => $job->id,
//                         'job_source' => $jobSource,
//                         'external_job_id' => $mapping
//                             ? $mapping->external_job_id
//                             : null,
//                         'action' => $request->action,
//                         'remark' => $request->action === 'Rejected'
//                             ? $request->remark
//                             : null,
//                     ],
//                     'changed_fields' => $auditChangedFields,
//                 ],
//                 organizationId: $user->organization_id ?? 1
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Commit
//         |--------------------------------------------------------------------------
//         */

//         DB::commit();

//         /*
//         |--------------------------------------------------------------------------
//         | Job Approval Notification
//         |--------------------------------------------------------------------------
//         */

//         $jobApprovalNotificationUserIds =
//             AtsJobInternalRecruiterResponsibility::query()
//                 ->where(
//                     'job_basic_detail_id',
//                     $job->id
//                 )
//                 ->where(
//                     'job_approval',
//                     true
//                 )
//                 ->pluck(
//                     'user_id'
//                 )
//                 ->filter()
//                 ->map(
//                     fn ($userId) =>
//                         (int) $userId
//                 );

//         $superAdminUserIds =
//             User::query()
//                 ->where(
//                     'organization_id',
//                     $user->organization_id
//                     ?? 1
//                 )
//                 ->role(
//                     'super-admin'
//                 )
//                 ->pluck(
//                     'id'
//                 )
//                 ->filter()
//                 ->map(
//                     fn ($userId) =>
//                         (int) $userId
//                 );

//         $jobApprovalNotificationUserIds =
//             $jobApprovalNotificationUserIds
//                 ->merge(
//                     $superAdminUserIds
//                 )
//                 ->push((int) $job->recruiter_id)
//                 ->filter(
//                     fn ($userId) =>
//                         (int) $userId > 0
//                         && (int) $userId
//                         !==
//                         (int) $user->id
//                 )
//                 ->unique()
//                 ->values()
//                 ->all();

//         if (
//             ! empty(
//                 $jobApprovalNotificationUserIds
//             )
//         ) {
//             AtsNotificationService::sendToUsers(
//                 userIds:
//                     $jobApprovalNotificationUserIds,

//                 module:
//                     'approvals',

//                 process:
//                     'job_approval',

//                 type:
//                     'job_status_changed',

//                 title:
//                     'Job Status Changed',

//                 message:
//                     'Job "' .
//                     $job->job_title .
//                     '" status has been changed to ' .
//                     $request->action .
//                     '.',

//                 entityType:
//                     'job',

//                 entityId:
//                     (int) $job->id,

//                 data: [
//                     'job_id' =>
//                         (int) $job->id,

//                     'ats_job_id' =>
//                         (int) $job->id,

//                     'workassist_job_id' =>
//                         $mapping
//                             ? (int) $mapping->external_job_id
//                             : null,

//                     'job_source' =>
//                         $jobSource,

//                     'job_title' =>
//                         $job->job_title,

//                     'action' =>
//                         $request->action,

//                     'status_id' =>
//                         (int) $job->status_id,

//                     'changed_by' => [
//                         'id' =>
//                             (int) $user->id,

//                         'name' =>
//                             trim(
//                                 ($user->first_name ?? '') .
//                                 ' ' .
//                                 ($user->last_name ?? '')
//                             ),

//                         'email' =>
//                             $user->email,
//                     ],

//                     'remark' =>
//                         $request->action === 'Rejected'
//                             ? $request->remark
//                             : null,
//                 ],

//                 redirectData: [
//                     'module' =>
//                         'approvals',

//                     'screen' =>
//                         'job_approval',

//                     'job_id' =>
//                         (int) $job->id,

//                     'ats_job_id' =>
//                         (int) $job->id,

//                     'workassist_job_id' =>
//                         $mapping
//                             ? (int) $mapping->external_job_id
//                             : null,

//                     'job_source' =>
//                         $jobSource,

//                     'tab' =>
//                         'job_approval',
//                 ],

//                 organizationId:
//                     $user->organization_id
//                     ?? 1,

//                 createdBy:
//                     (int) $user->id
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Load Fresh Status
//         |--------------------------------------------------------------------------
//         */

//         $job->load(
//             'status:id,name,short_code'
//         );

//         /*
//         |--------------------------------------------------------------------------
//         | Response
//         |--------------------------------------------------------------------------
//         */

//         return response()->json(
//             data_res(
//                 200,
//                 'Job status changed to ' .
//                 $request->action .
//                 ' successfully.',
//                 [
//                     'job_id' =>
//                         $job->id,

//                     'ats_job_id' =>
//                         $job->id,

//                     'workassist_job_id' =>
//                         $mapping
//                             ? $mapping
//                                 ->external_job_id
//                             : null,

//                     'job_source' =>
//                         $jobSource,

//                     'action' =>
//                         $request->action,

//                     'previous_status_id' =>
//                         $job->getOriginal(
//                             'status_id'
//                         ),

//                     'status' => [
//                         'id' =>
//                             $job->status_id,

//                         'name' =>
//                             $job->status
//                                 ? $job
//                                     ->status
//                                     ->name
//                                 : $request
//                                     ->action,

//                         'short_code' =>
//                             $job->status
//                                 ? $job
//                                     ->status
//                                     ->short_code
//                                 : null,
//                     ],

//                     'admin_status_id' =>
//                         $job
//                             ->admin_status_id,

//                     'is_published' =>
//                         $job
//                             ->is_published,

//                     'changed_by' => [
//                         'id' =>
//                             $user->id,

//                         'name' =>
//                             trim(
//                                 ($user->first_name ?? '') .
//                                 ' ' .
//                                 ($user->last_name ?? '')
//                             ),

//                         'email' =>
//                             $user->email,

//                         'is_super_admin' =>
//                             $isSuperAdmin,
//                     ],

//                     /*
//                     |--------------------------------------------------------------------------
//                     | Correct India Time
//                     |--------------------------------------------------------------------------
//                     */

//                     'changed_at' =>
//                         $changedAt,
//                 ]
//             ),
//             200
//         );

//     } catch (\Throwable $e) {
//         DB::rollBack();

//         Log::error(
//             'Job approval status change error: ' .
//             $e->getMessage(),
//             [
//                 'job_id' =>
//                     $jobId,

//                 'action' =>
//                     $request->action
//                     ?? null,

//                 'line' =>
//                     $e->getLine(),

//                 'file' =>
//                     $e->getFile(),
//             ]
//         );

//         return response()->json(
//             data_res(
//                 500,
//                 'Oops! Something went wrong. Please try again later.',
//                 [
//                     'error' =>
//                         $e->getMessage(),
//                 ]
//             ),
//             500
//         );
//     }
// }




// public function changeJobApprovalStatus(
//     Request $request,
//     $jobId
// ) {
//     DB::beginTransaction();

//     try {
//         $user = $request->user();

//         /*
//         |--------------------------------------------------------------------------
//         | Super Admin
//         |--------------------------------------------------------------------------
//         */

//         $isSuperAdmin =
//             (int) $user->id === 1
//             ||
//             $user->hasRole('super-admin');

//         $hasJobApprovalModulePermission =
//             $user->can('approvals.job_approval');

//         /*
//         |--------------------------------------------------------------------------
//         | Exact Job Status Mapping
//         |--------------------------------------------------------------------------
//         |
//         | These names are exactly same as ats_master_statuses.
//         |--------------------------------------------------------------------------
//         */

//         $statusMap = [
//             'Draft' => 24,
//             'Under Review' => 25,
//             'Active' => 26,
//             'Rejected' => 28,
//             'Inactive' => 29,
//             'Expired' => 30,
//             'Approved' => 31,
//             'Repost' => 32,
//         ];

//         /*
//         |--------------------------------------------------------------------------
//         | Validation
//         |--------------------------------------------------------------------------
//         */

//         $validator =
//             Validator::make(
//                 array_merge(
//                     $request->all(),
//                     [
//                         'job_id' =>
//                             $jobId,
//                     ]
//                 ),
//                 [
//                     'job_id' => [
//                         'required',
//                         'integer',
//                         'exists:ats_job_basic_details,id',
//                     ],

//                     'action' => [
//                         'required',
//                         'string',
//                         Rule::in(
//                             array_keys(
//                                 $statusMap
//                             )
//                         ),
//                     ],

//                     'remark' => [
//                         Rule::requiredIf(
//                             fn () =>
//                                 $request->action ===
//                                 'Rejected'
//                         ),
//                         'nullable',
//                         'string',
//                     ],
//                 ]
//             );

//         if ($validator->fails()) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     201,
//                     Config::get(
//                         'api_messages.invalid'
//                     ),
//                     $validator->errors()
//                 ),
//                 201
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Target Status
//         |--------------------------------------------------------------------------
//         */

//         $targetStatusId =
//             $statusMap[
//                 $request->action
//             ];

//         /*
//         |--------------------------------------------------------------------------
//         | Get ATS Job
//         |--------------------------------------------------------------------------
//         */

//         $job =
//             JobBasicDetail::query()
//                 ->with([
//                     'companyDetail',

//                     'visibilityUsers:id',

//                     'internalRecruiterResponsibilities',
//                 ])
//                 ->where(
//                     'id',
//                     $jobId
//                 )
//                 ->lockForUpdate()
//                 ->first();

//         if (! $job) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     404,
//                     'Job not found.',
//                     null
//                 ),
//                 404
//             );
//         }

//         $auditOldStatusId =
//             $job->status_id;

//         $auditOldAdminStatusId =
//             $job->admin_status_id;

//         $auditOldIsPublished =
//             $job->is_published;

//         // The row is locked above, so competing reviewers cannot claim it simultaneously.
//         if (! $isSuperAdmin) {
//             if ((int) $job->recruiter_id === (int) $user->id) {
//                 DB::rollBack();
//                 return response()->json(data_res(403, 'You cannot change approval status of a job created by you.', null), 403);
//             }

//             $hasJobApprovalPermission = $job->internalRecruiterResponsibilities->contains(
//                 fn ($responsibility) => (int) $responsibility->user_id === (int) $user->id
//                     && (bool) $responsibility->job_approval
//             );

//             if (! $hasJobApprovalPermission) {
//                 DB::rollBack();
//                 return response()->json(data_res(403, 'You do not have job approval permission for this job.', null), 403);
//             }

//             $reviewerId = (int) $job->status_changed_by_id;
//             $hasStarted = $reviewerId > 0 && $reviewerId !== (int) $job->recruiter_id;
//             if ($hasStarted && $reviewerId !== (int) $user->id) {
//                 DB::rollBack();
//                 return response()->json(data_res(403, 'Only the existing reviewer or Super Admin can change the approval status of this job.', null), 403);
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Same Status Check
//         |--------------------------------------------------------------------------
//         */

//         if (
//             (int) $job->status_id
//             ===
//             (int) $targetStatusId
//         ) {
//             DB::rollBack();

//             return response()->json(
//                 data_res(
//                     200,
//                     'Job is already in ' .
//                     $request->action .
//                     ' status.',
//                     [
//                         'job_id' =>
//                             $job->id,

//                         'current_status' => [
//                             'id' =>
//                                 $job->status_id,

//                             'name' =>
//                                 $request->action,
//                         ],
//                     ]
//                 ),
//                 200
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Resolve Job Source
//         |--------------------------------------------------------------------------
//         |
//         | Mapping exists:
//         | ats_posted_workassist_job
//         |
//         | Mapping absent:
//         | ats_jobs_only
//         |--------------------------------------------------------------------------
//         */

//         $mapping =
//             AtsJobMapping::query()
//                 ->where(
//                     'ats_job_id',
//                     $job->id
//                 )
//                 ->where(
//                     'external_platform',
//                     'workassist'
//                 )
//                 ->where(
//                     'sync_status',
//                     'published'
//                 )
//                 ->whereNotNull(
//                     'external_job_id'
//                 )
//                 ->first();

//         $jobSource =
//             $mapping
//                 ? 'ats_posted_workassist_job'
//                 : 'ats_jobs_only';

//         /*
//         |--------------------------------------------------------------------------
//         | Update ATS Job
//         |--------------------------------------------------------------------------
//         |
//         | status_id + admin_status_id always remain synchronized.
//         |--------------------------------------------------------------------------
//         */

//         $job->status_id =
//             $targetStatusId;

//         $job->admin_status_id =
//             (int) $targetStatusId === 26 ? 31 : (int) $targetStatusId;

//         $job->status_changed_by_id =
//             $user->id;

//         /*
//         |--------------------------------------------------------------------------
//         | Publish Flag
//         |--------------------------------------------------------------------------
//         |
//         | Active means live/published.
//         |
//         | Other status changes do not blindly force any old custom logic.
//         |--------------------------------------------------------------------------
//         */

//         if (
//             $request->action ===
//             'Active'
//         ) {
//             $job->is_published = 2;
//         }

//         if (
//             in_array(
//                 $request->action,
//                 [
//                     'Draft',
//                     'Under Review',
//                     'Rejected',
//                     'Inactive',
//                     'Expired',
//                 ],
//                 true
//             )
//         ) {
//             $job->is_published = 0;
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Status Change / Approval Time
//         |--------------------------------------------------------------------------
//         |
//         | Exact India current time.
//         |
//         | Example:
//         | Approve at 02:30 PM
//         | => 2026-08-29 14:30:00
//         |--------------------------------------------------------------------------
//         */

//         $changedAt =
//             Carbon::now(
//                 'Asia/Kolkata'
//             )->format(
//                 'Y-m-d H:i:s'
//             );

//         /*
//         |--------------------------------------------------------------------------
//         | Keep Existing Job Update Flow
//         |--------------------------------------------------------------------------
//         */

//         if ($request->action === 'Active') {
//             $job->approved_date = $changedAt;
//             $job->rejected_date = null;
//             $job->read_at_by_admin = $changedAt;
//         }

//         if ($request->action === 'Rejected') {
//             $job->admin_status_id = 28;
//             $job->approved_date = null;
//             $job->rejected_date = $changedAt;
//             $job->read_at_by_admin = $changedAt;
//         }

//         // Ensure approval/rejection dates are mutually exclusive for every target status.
//         if ((int) $job->status_id === 28) {
//             $job->approved_date = null;
//             $job->rejected_date = $job->rejected_date ?: $changedAt;
//         } else {
//             $job->approved_date = $job->approved_date ?: $changedAt;
//             $job->rejected_date = null;
//         }

//         $job->updated_at =
//             $changedAt;

//         $job->save();

//         if ($request->action === 'Rejected') {
//             \App\Models\JobChecklistRemark::updateOrCreate(
//                 ['ats_job_id' => $job->id],
//                 ['remark' => $request->remark]
//             );
//         }

//         if ($request->action === 'Active') {
//             \App\Models\JobChecklistRemark::where('ats_job_id', $job->id)->delete();
//         }

//         // Non-rejected statuses must not retain rejection remarks.
//         if ((int) $job->status_id !== 28 && $request->action !== 'Active') {
//             \App\Models\JobChecklistRemark::where('ats_job_id', $job->id)->delete();
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | ATS Posted Workassist Job
//         |--------------------------------------------------------------------------
//         |
//         | Update Workassist after saving ATS inside the transaction.
//         |
//         | If Workassist fails:
//         | ATS local changes will be rolled back.
//         |--------------------------------------------------------------------------
//         */

//         if ($mapping) {
//             $approverWorkassistMapping =
//                 AtsUserRecruiterMapping::query()
//                     ->where(
//                         'organization_id',
//                         $user->organization_id
//                     )
//                     ->where(
//                         'ats_user_id',
//                         $user->id
//                     )
//                     ->where(
//                         'external_platform',
//                         'workassist'
//                     )
//                     ->where(
//                         'is_active',
//                         true
//                     )
//                     ->whereNotNull(
//                         'external_recruiter_id'
//                     )
//                     ->first();

//             if (! $approverWorkassistMapping) {
//                 DB::rollBack();

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Workassist mapping not found for the approving user.',
//                         null
//                     ),
//                     422
//                 );
//             }

//             $workassistResponse =
//                 Http::connectTimeout(5)
//                     ->timeout(15)
//                     ->withHeaders([
//                         'authkey' =>
//                             env(
//                                 'WORKASSIST_ATS_AUTH_KEY',
//                                 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
//                             ),

//                         'Accept' =>
//                             'application/json',
//                     ])
//                     ->post(
//                         rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job/approval-status-change',
//                         [
//                             'external_job_id' =>
//                                 $mapping
//                                     ->external_job_id,

//                             /*
//                              * Exact same status name.
//                              */

//                             'action' =>
//                                 $request->action,

//                             'status_changed_by_id' =>
//                                 (int) $approverWorkassistMapping
//                                     ->external_recruiter_id,

//                             ...(
//                                 $request->action ===
//                                 'Rejected'
//                                     ? [
//                                         'remark' =>
//                                             $request->remark,
//                                     ]
//                                     : []
//                             ),
//                         ]
//                     );

//             $workassistData =
//                 $workassistResponse
//                     ->json();

//             if (
//                 ! $workassistResponse
//                     ->successful()
//                 ||
//                 (int)
//                 (
//                     $workassistData[
//                         'status'
//                     ]
//                     ?? 0
//                 )
//                 !==
//                 200
//             ) {
//                 DB::rollBack();

//                 Log::error(
//                     'Workassist job status change failed.',
//                     [
//                         'ats_job_id' =>
//                             $job->id,

//                         'external_job_id' =>
//                             $mapping
//                                 ->external_job_id,

//                         'action' =>
//                             $request->action,

//                         'response' =>
//                             $workassistData,
//                     ]
//                 );

//                 return response()->json(
//                     data_res(
//                         422,
//                         'Unable to update job status on Workassist.',
//                         [
//                             'job_id' =>
//                                 $job->id,

//                             'external_job_id' =>
//                                 $mapping
//                                     ->external_job_id,

//                             'action' =>
//                                 $request->action,

//                             'workassist_response' =>
//                                 $workassistData,
//                         ]
//                     ),
//                     422
//                 );
//             }
//         }



//         $auditChangedFields = [];

//         if (
//             (int) $auditOldStatusId !==
//             (int) $job->status_id
//         ) {
//             $auditChangedFields['status_id'] = [
//                 'old' => $auditOldStatusId,
//                 'new' => $job->status_id,
//             ];
//         }

//         if (
//             (int) $auditOldAdminStatusId !==
//             (int) $job->admin_status_id
//         ) {
//             $auditChangedFields['admin_status_id'] = [
//                 'old' => $auditOldAdminStatusId,
//                 'new' => $job->admin_status_id,
//             ];
//         }

//         if (
//             (int) $auditOldIsPublished !==
//             (int) $job->is_published
//         ) {
//             $auditChangedFields['is_published'] = [
//                 'old' => $auditOldIsPublished,
//                 'new' => $job->is_published,
//             ];
//         }

//         if (! empty($auditChangedFields)) {
//             AuditLogService::log(
//                 module: 'job_approvals',
//                 entityType: 'job_approval',
//                 entityId: $job->id,
//                 action: 'updated',
//                 actor: $user,
//                 data: [
//                     'approval' => [
//                         'job_id' => $job->id,
//                         'job_source' => $jobSource,
//                         'external_job_id' => $mapping
//                             ? $mapping->external_job_id
//                             : null,
//                         'action' => $request->action,
//                         'remark' => $request->action === 'Rejected'
//                             ? $request->remark
//                             : null,
//                     ],
//                     'changed_fields' => $auditChangedFields,
//                 ],
//                 organizationId: $user->organization_id ?? 1
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Commit
//         |--------------------------------------------------------------------------
//         */

//         DB::commit();

//         /*
//         |--------------------------------------------------------------------------
//         | Job Approval Notification
//         |--------------------------------------------------------------------------
//         */

//         $jobApprovalNotificationUserIds =
//             AtsJobInternalRecruiterResponsibility::query()
//                 ->where(
//                     'job_basic_detail_id',
//                     $job->id
//                 )
//                 ->where(
//                     'job_approval',
//                     true
//                 )
//                 ->pluck(
//                     'user_id'
//                 )
//                 ->filter()
//                 ->map(
//                     fn ($userId) =>
//                         (int) $userId
//                 );

//         $superAdminUserIds =
//             User::query()
//                 ->where(
//                     'organization_id',
//                     $user->organization_id
//                     ?? 1
//                 )
//                 ->role(
//                     'super-admin'
//                 )
//                 ->pluck(
//                     'id'
//                 )
//                 ->filter()
//                 ->map(
//                     fn ($userId) =>
//                         (int) $userId
//                 );

//         $jobApprovalNotificationUserIds =
//             $jobApprovalNotificationUserIds
//                 ->merge(
//                     $superAdminUserIds
//                 )
//                 ->filter(
//                     fn ($userId) =>
//                         (int) $userId
//                         !==
//                         (int) $user->id
//                 )
//                 ->unique()
//                 ->values()
//                 ->all();

//         if (
//             ! empty(
//                 $jobApprovalNotificationUserIds
//             )
//         ) {
//             AtsNotificationService::sendToUsers(
//                 userIds:
//                     $jobApprovalNotificationUserIds,

//                 module:
//                     'approvals',

//                 process:
//                     'job_approval',

//                 type:
//                     'job_status_changed',

//                 title:
//                     'Job Status Changed',

//                 message:
//                     'Job "' .
//                     $job->job_title .
//                     '" status has been changed to ' .
//                     $request->action .
//                     '.',

//                 entityType:
//                     'job',

//                 entityId:
//                     (int) $job->id,

//                 data: [
//                     'job_id' =>
//                         (int) $job->id,

//                     'ats_job_id' =>
//                         (int) $job->id,

//                     'workassist_job_id' =>
//                         $mapping
//                             ? (int) $mapping->external_job_id
//                             : null,

//                     'job_source' =>
//                         $jobSource,

//                     'job_title' =>
//                         $job->job_title,

//                     'action' =>
//                         $request->action,

//                     'status_id' =>
//                         (int) $job->status_id,

//                     'changed_by' => [
//                         'id' =>
//                             (int) $user->id,

//                         'name' =>
//                             trim(
//                                 ($user->first_name ?? '') .
//                                 ' ' .
//                                 ($user->last_name ?? '')
//                             ),

//                         'email' =>
//                             $user->email,
//                     ],

//                     'remark' =>
//                         $request->action === 'Rejected'
//                             ? $request->remark
//                             : null,
//                 ],

//                 redirectData: [
//                     'module' =>
//                         'approvals',

//                     'screen' =>
//                         'job_approval',

//                     'job_id' =>
//                         (int) $job->id,

//                     'ats_job_id' =>
//                         (int) $job->id,

//                     'workassist_job_id' =>
//                         $mapping
//                             ? (int) $mapping->external_job_id
//                             : null,

//                     'job_source' =>
//                         $jobSource,

//                     'tab' =>
//                         'job_approval',
//                 ],

//                 organizationId:
//                     $user->organization_id
//                     ?? 1,

//                 createdBy:
//                     (int) $user->id
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Load Fresh Status
//         |--------------------------------------------------------------------------
//         */

//         $job->load(
//             'status:id,name,short_code'
//         );

//         /*
//         |--------------------------------------------------------------------------
//         | Response
//         |--------------------------------------------------------------------------
//         */

//         return response()->json(
//             data_res(
//                 200,
//                 'Job status changed to ' .
//                 $request->action .
//                 ' successfully.',
//                 [
//                     'job_id' =>
//                         $job->id,

//                     'ats_job_id' =>
//                         $job->id,

//                     'workassist_job_id' =>
//                         $mapping
//                             ? $mapping
//                                 ->external_job_id
//                             : null,

//                     'job_source' =>
//                         $jobSource,

//                     'action' =>
//                         $request->action,

//                     'previous_status_id' =>
//                         $job->getOriginal(
//                             'status_id'
//                         ),

//                     'status' => [
//                         'id' =>
//                             $job->status_id,

//                         'name' =>
//                             $job->status
//                                 ? $job
//                                     ->status
//                                     ->name
//                                 : $request
//                                     ->action,

//                         'short_code' =>
//                             $job->status
//                                 ? $job
//                                     ->status
//                                     ->short_code
//                                 : null,
//                     ],

//                     'admin_status_id' =>
//                         $job
//                             ->admin_status_id,

//                     'is_published' =>
//                         $job
//                             ->is_published,

//                     'changed_by' => [
//                         'id' =>
//                             $user->id,

//                         'name' =>
//                             trim(
//                                 ($user->first_name ?? '') .
//                                 ' ' .
//                                 ($user->last_name ?? '')
//                             ),

//                         'email' =>
//                             $user->email,

//                         'is_super_admin' =>
//                             $isSuperAdmin,
//                     ],

//                     /*
//                     |--------------------------------------------------------------------------
//                     | Correct India Time
//                     |--------------------------------------------------------------------------
//                     */

//                     'changed_at' =>
//                         $changedAt,
//                 ]
//             ),
//             200
//         );

//     } catch (\Throwable $e) {
//         DB::rollBack();

//         Log::error(
//             'Job approval status change error: ' .
//             $e->getMessage(),
//             [
//                 'job_id' =>
//                     $jobId,

//                 'action' =>
//                     $request->action
//                     ?? null,

//                 'line' =>
//                     $e->getLine(),

//                 'file' =>
//                     $e->getFile(),
//             ]
//         );

//         return response()->json(
//             data_res(
//                 500,
//                 'Oops! Something went wrong. Please try again later.',
//                 [
//                     'error' =>
//                         $e->getMessage(),
//                 ]
//             ),
//             500
//         );
//     }
// }



}