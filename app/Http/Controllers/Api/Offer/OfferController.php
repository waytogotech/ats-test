<?php

namespace App\Http\Controllers\Api\Offer;

use App\Http\Controllers\Controller;
use App\Mail\AtsOfferLetterMail;
use App\Models\Approval\AtsEmailApproval;
use App\Models\Candidates\AtsCandidateActivity;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Services\UserAvatarService;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\Job\JobBasicDetail;
use App\Models\Offer\AtsOffer;
use App\Models\Offer\AtsOfferAttachment;
use App\Models\Offer\AtsOfferCompensationComponent;
use App\Services\CandidateApplicationService;
use App\Models\Offer\AtsOfferLetterTemplate;
use App\Models\Pipeline\JobPipelineMapping;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use App\Services\AtsNotificationService;
use App\Services\AuditLogService;
use App\Services\CandidateActivityLogger;
use App\Services\Pipeline\CandidateRecruitmentStatusService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OfferController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Create Offer Context
    |--------------------------------------------------------------------------
    |
    | Candidate/job information UI me show hogi, ats_offers table me duplicate
    | store nahi hogi.
    |
    */

    public function index(Request $request)
    {
        try {

            /*
            |--------------------------------------------------------------------------
            | Validation
            |--------------------------------------------------------------------------
            */

            $validator = Validator::make(
                $request->all(),
                [
                    'search' => 'nullable|string|max:255',
                    'company_id' => 'nullable|integer|min:1',
                    'job_id' => 'nullable|integer|min:1',

                    'status' => 'nullable|in:draft,sent,in_progress,completed',

                    /*
                    |--------------------------------------------------------------------------
                    | Support both result & results
                    |--------------------------------------------------------------------------
                    */

                    'result' => 'nullable|in:pending,accepted,declined,withdrawn,expired',

                    'results' => 'nullable|in:pending,accepted,declined,withdrawn,expired',

                    'pipeline_id' => 'nullable|integer',

                    /*
                    |--------------------------------------------------------------------------
                    | Actual Listing Filters
                    |--------------------------------------------------------------------------
                    */

                    'job' => 'nullable|string|max:255',

                    'location' => 'nullable|string|max:255',

                    'owner_id' => 'nullable|integer',

                    'from_date' => 'nullable|date',

                    'to_date' => 'nullable|date|after_or_equal:from_date',

                    /*
                    |--------------------------------------------------------------------------
                    | Master Data Searches
                    |--------------------------------------------------------------------------
                    */

                    'job_search' => 'nullable|string|max:255',

                    'location_search' => 'nullable|string|max:255',

                    'owner_search' => 'nullable|string|max:255',

                    'pipeline_search' => 'nullable|string|max:255',

                    /*
                    |--------------------------------------------------------------------------
                    | Sorting + Pagination
                    |--------------------------------------------------------------------------
                    */

                    'sort_by' => 'nullable|in:new_to_old,old_to_new,a_to_z,z_to_a',

                    'page' => 'nullable|integer|min:1',

                    'per_page' => 'nullable|integer|min:1|max:100',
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
            | Request Values
            |--------------------------------------------------------------------------
            */

            $search =
                trim(
                    (string) $request->get(
                        'search',
                        ''
                    )
                );

            $jobFilter =
                trim(
                    (string) $request->get(
                        'job',
                        ''
                    )
                );

            $locationFilter =
                trim(
                    (string) $request->get(
                        'location',
                        ''
                    )
                );

            $jobSearch =
                trim(
                    (string) $request->get(
                        'job_search',
                        ''
                    )
                );

            $locationSearch =
                trim(
                    (string) $request->get(
                        'location_search',
                        ''
                    )
                );

            $ownerSearch =
                trim(
                    (string) $request->get(
                        'owner_search',
                        ''
                    )
                );

            $pipelineSearch =
                trim(
                    (string) $request->get(
                        'pipeline_search',
                        ''
                    )
                );

            /*
            |--------------------------------------------------------------------------
            | Result Filter
            |--------------------------------------------------------------------------
            |
            | Frontend currently sends:
            |
            | results=accepted
            |
            | But result=accepted will also work.
            |
            */

            $resultFilter =
                $request->filled('result')
                    ? $request->result
                    : (
                        $request->filled('results')
                            ? $request->results
                            : null
                    );

            $sortBy =
                $request->get(
                    'sort_by',
                    'new_to_old'
                );

            $page =
                max(
                    1,
                    (int) $request->get(
                        'page',
                        1
                    )
                );

            $perPage =
                max(
                    1,
                    min(
                        100,
                        (int) $request->get(
                            'per_page',
                            10
                        )
                    )
                );

            /*
            |--------------------------------------------------------------------------
            | Base Query
            |--------------------------------------------------------------------------
            */

        $query = $this->applyOfferVisibility(
    AtsOffer::query(),
    $request->user()
)
                    ->with([
                        'pipelineMapping.candidate.professionalDetail',
                        'pipelineMapping.job.companyDetail.company',
                        'pipelineMapping.job.jobLocation',
                        'pipelineMapping.pipeline',

                        'offerLetterTemplate:id,name',

                        'creator:id,first_name,last_name,email,mobile_number,avatar',
                    ]);

            /*
            |--------------------------------------------------------------------------
            | Status Filter
            |--------------------------------------------------------------------------
            |
            | Only:
            | draft
            | sent
            |
            */

            if ($request->filled('status')) {

                $query->where(
                    'status',
                    $request->status === 'sent' ? 'in_progress' : $request->status
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Result Filter
            |--------------------------------------------------------------------------
            |
            | pending
            | accepted
            | declined
            | withdrawn
            | expired
            |
            */

            if ($resultFilter !== null) {

                $query->where(
                    'result',
                    $resultFilter
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Pipeline Filter
            |--------------------------------------------------------------------------
            */

            if ($request->filled('pipeline_id')) {

                $query->whereHas(
                    'pipelineMapping',
                    function ($q) use ($request) {

                        $q->where(
                            'pipeline_id',
                            $request->pipeline_id
                        );
                    }
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Owner Filter
            |--------------------------------------------------------------------------
            */

            if ($request->filled('owner_id')) {

                $query->where(
                    'created_by',
                    $request->owner_id
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Date Range
            |--------------------------------------------------------------------------
            */

            if ($request->filled('from_date')) {

                $query->whereDate(
                    'created_at',
                    '>=',
                    $request->from_date
                );
            }

            if ($request->filled('to_date')) {

                $query->whereDate(
                    'created_at',
                    '<=',
                    $request->to_date
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Fetch Base Offers Once
            |--------------------------------------------------------------------------
            */

            $offers =
                $query->get();

            /*
            |--------------------------------------------------------------------------
            | Request Level Resolver Cache
            |--------------------------------------------------------------------------
            */

            $candidateContextCache = [];
            $jobContextCache = [];

            /*
            |--------------------------------------------------------------------------
            | Resolve Offer Rows Once
            |--------------------------------------------------------------------------
            */

            $resolvedOffers =
                $offers
                    ->map(
                        function ($offer) use (
                            &$candidateContextCache,
                            &$jobContextCache
                        ) {

                            $mapping =
                                $offer->pipelineMapping;

                            /*
                            |--------------------------------------------------------------------------
                            | Candidate Cache Key
                            |--------------------------------------------------------------------------
                            */

                            $candidateCacheKey = null;

                            if ($mapping) {

                                if (
                                    $mapping->candidate_source ===
                                    'workassist_candidate'
                                ) {

                                    $candidateCacheKey =
                                        'workassist_'.
                                        $mapping->external_candidate_id;

                                } else {

                                    $candidateCacheKey =
                                        'ats_'.
                                        $mapping->candidate_id;
                                }
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Candidate Context
                            |--------------------------------------------------------------------------
                            */

                            if (
                                $candidateCacheKey
                                &&
                                array_key_exists(
                                    $candidateCacheKey,
                                    $candidateContextCache
                                )
                            ) {

                                $candidate =
                                    $candidateContextCache[
                                        $candidateCacheKey
                                    ];

                            } else {

                                $candidate =
                                    $this->resolveCandidateContext(
                                        $mapping
                                    );

                                if ($candidateCacheKey) {

                                    $candidateContextCache[
                                        $candidateCacheKey
                                    ] = $candidate;
                                }
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Job Cache Key
                            |--------------------------------------------------------------------------
                            */

                            $jobCacheKey = null;

                            if ($mapping) {

                                if (
                                    $mapping->job_source ===
                                    'workassist_job'
                                ) {

                                    $jobCacheKey =
                                        'workassist_'.
                                        $mapping->external_job_id;

                                } else {

                                    $jobCacheKey =
                                        'ats_'.
                                        $mapping->job_id;
                                }
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Job Context
                            |--------------------------------------------------------------------------
                            */

                            if (
                                $jobCacheKey
                                &&
                                array_key_exists(
                                    $jobCacheKey,
                                    $jobContextCache
                                )
                            ) {

                                $job =
                                    $jobContextCache[
                                        $jobCacheKey
                                    ];

                            } else {

                                $job =
                                    $this->resolveJobContext(
                                        $mapping
                                    );

                                if ($jobCacheKey) {

                                    $jobContextCache[
                                        $jobCacheKey
                                    ] = $job;
                                }
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Offer Owner
                            |--------------------------------------------------------------------------
                            */

                            $owner = null;

                            if ($offer->creator) {

                                $ownerName =
                                    trim(
                                        (
                                            $offer
                                                ->creator
                                                ->first_name
                                            ?? ''
                                        )
                                        .
                                        ' '
                                        .
                                        (
                                            $offer
                                                ->creator
                                                ->last_name
                                            ?? ''
                                        )
                                    );

                                $owner = [
                                    'id' => $offer
                                        ->creator
                                        ->id,

                                    'name' => $ownerName !== ''
                                            ? $ownerName
                                            : null,

                                    'email' => $offer
                                        ->creator
                                        ->email,

                                    'mobile_number' => $offer
                                        ->creator
                                        ->mobile_number,
                                        'profile_image' => app(UserAvatarService::class)
    ->cachedAvatarUrl($offer->creator),
                                ];
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Pipeline
                            |--------------------------------------------------------------------------
                            */

                            $pipeline = null;

                            if (
                                $mapping
                                &&
                                $mapping->pipeline
                            ) {

                                $pipeline = [
                                    'id' => $mapping
                                        ->pipeline
                                        ->id,

                                    'name' => $mapping
                                        ->pipeline
                                        ->name,
                                ];
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Location / Department
                            |--------------------------------------------------------------------------
                            */

                            $finalLocation =
                                $job['location']
                                ??
                                $offer->work_location;

                            $finalDepartment =
                                $job['department']
                                ??
                                $offer->department;

                            /*
                            |--------------------------------------------------------------------------
                            | Expiry
                            |--------------------------------------------------------------------------
                            */

                            $expiry = null;

                            if ($offer->offer_expiry_date) {

                                $expiryDate =
                                    $offer
                                        ->offer_expiry_date
                                        ->copy()
                                        ->startOfDay();

                                $today =
                                    now()
                                        ->startOfDay();

                                $daysRemaining =
                                    $today->diffInDays(
                                        $expiryDate,
                                        false
                                    );

                                $expiry = [
                                    'date' => $expiryDate
                                        ->format('Y-m-d'),

                                    'days_remaining' => $daysRemaining,

                                    'is_expired' => $daysRemaining < 0,
                                ];
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Offer Display ID
                            |--------------------------------------------------------------------------
                            */

                            $offerDisplayId =
                                'OFF-'.
                                str_pad(
                                    $offer->id,
                                    4,
                                    '0',
                                    STR_PAD_LEFT
                                );

                            return [

                                'id' => $offer->id,

                                'offer_id' => $offerDisplayId,

                                'offer_title' => $job['job_title']
                                    ?? null,

                                /*
                                |--------------------------------------------------------------------------
                                | Candidate
                                |--------------------------------------------------------------------------
                                */

                                'candidate' => [
                                    'id' => $mapping?->candidate_id ?? $mapping?->external_candidate_id,
                                    'name' => $candidate['name']
                                        ?? null,

                                    'email' => $candidate['email']
                                        ?? null,

                                    'mobile_number' => $candidate['mobile_number']
                                        ?? null,

                                    'profile_image' => $candidate['profile_image']
                                        ?? null,
                                ],

                                /*
                                |--------------------------------------------------------------------------
                                | Job
                                |--------------------------------------------------------------------------
                                */

                                'job' => [
                                    'id' => $mapping?->job_id ?? $mapping?->external_job_id,
                                    'job_id' => $mapping?->job_id,
                                    'external_job_id' => $mapping?->external_job_id,
                                    'job_source' => $mapping?->job_source,
                                    'company_id' => $mapping?->job?->companyDetail?->company_id,
                                    'company_name' => $mapping?->job?->companyDetail?->company?->company_name,
                                    'locations' => collect($mapping?->job?->jobLocation ?? [])->pluck('city_name')->filter()->unique()->values()->all(),
                                    'job_title' => $job['job_title']
                                        ?? null,

                                    'requisition_id' => $job['requisition_id']
                                        ?? null,

                                    'location' => $finalLocation,

                                    'department' => $finalDepartment,
                                ],

                                /*
                                |--------------------------------------------------------------------------
                                | Pipeline
                                |--------------------------------------------------------------------------
                                */

                                'pipeline' => $pipeline,

                                /*
                                |--------------------------------------------------------------------------
                                | Status / Result
                                |--------------------------------------------------------------------------
                                */

                                'status' => $offer->status,

                                'result' => $offer->result,

                                /*
                                |--------------------------------------------------------------------------
                                | CTC
                                |--------------------------------------------------------------------------
                                */

                                'offered_ctc' => [
                                    'currency' => $offer->currency,

                                    'annual_ctc' => $offer->annual_ctc,

                                    'monthly_ctc' => $offer->monthly_ctc,

                                    'payment_frequency' => $offer->payment_frequency,
                                ],

                                /*
                                |--------------------------------------------------------------------------
                                | Dates
                                |--------------------------------------------------------------------------
                                */

                                'offered_on' => $offer
                                    ->created_at
                                    ?->format('Y-m-d'),

                                'employment_start_date' => $offer
                                    ->employment_start_date
                                    ?->format('Y-m-d'),

                                'expiry' => $expiry,

                                /*
                                |--------------------------------------------------------------------------
                                | Owner
                                |--------------------------------------------------------------------------
                                */

                                'offer_owner' => $owner,

                                /*
                                |--------------------------------------------------------------------------
                                | Basic Details
                                |--------------------------------------------------------------------------
                                */

                                'basic_details' => [
                                    'legal_entity' => $offer->legal_entity,

                                    'employment_type' => $offer->employment_type,

                                    'work_location' => $offer->work_location,

                                    'work_model' => $offer->work_model,

                                    'probation_period' => $offer->probation_period,

                                    'notice_period_days' => $offer->notice_period_days,

                                    'reporting_manager_name' => $offer
                                        ->reporting_manager_name,

                                    'cost_center' => $offer->cost_center,

                                    'department' => $offer->department,
                                ],

                                /*
                                |--------------------------------------------------------------------------
                                | Template
                                |--------------------------------------------------------------------------
                                */

                                'offer_letter_template' => $offer->offerLetterTemplate
                                        ? [
                                            'id' => $offer
                                                ->offerLetterTemplate
                                                ->id,

                                            'name' => $offer
                                                ->offerLetterTemplate
                                                ->name,
                                        ]
                                        : null,

                                /*
                                |--------------------------------------------------------------------------
                                | Internal Fields
                                |--------------------------------------------------------------------------
                                */

                                '_created_at' => $offer->created_at,

                                '_candidate_name' => mb_strtolower(
                                    trim(
                                        (string) (
                                            $candidate['name']
                                            ?? ''
                                        )
                                    )
                                ),
                            ];
                        }
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Master Data Base
            |--------------------------------------------------------------------------
            */

            $masterBase =
                $resolvedOffers;

            /*
            |--------------------------------------------------------------------------
            | Jobs Master
            |--------------------------------------------------------------------------
            */

            $allJobs = $masterBase->pluck('job')->filter(fn ($job) => ! empty($job['id']))
                ->unique(fn ($job) => $job['job_source'].'|'.$job['id'])->values();
            $companiesMaster = $allJobs->filter(fn ($job) => ! empty($job['company_id']))
                ->unique('company_id')->map(fn ($job) => ['id' => $job['company_id'], 'name' => $job['company_name']])->sortBy('name')->values();
            $companyJobs = $allJobs;
            if ($request->filled('company_id')) {
                $companyJobs = $companyJobs->filter(fn ($job) => (int) $job['company_id'] === (int) $request->company_id);
            }
            $locationsMaster = $companyJobs->flatMap(fn ($job) => $job['locations'] ?: array_map('trim', explode(',', (string) $job['location'])))
                ->filter()->unique(fn ($name) => mb_strtolower(trim($name)))->sort()->values();
            $jobsMaster = $companyJobs->filter(function ($job) use ($locationFilter) {
                return $locationFilter === '' || collect($job['locations'] ?: array_map('trim', explode(',', (string) $job['location'])))
                    ->contains(fn ($name) => mb_strtolower(trim($name)) === mb_strtolower($locationFilter));
            })->map(fn ($job) => array_merge($job, ['name' => $job['job_title']]))->sortBy('job_title')->values();

            /*
            |--------------------------------------------------------------------------
            | Owners Master
            |--------------------------------------------------------------------------
            */

            $ownersMaster =
                $masterBase
                    ->pluck(
                        'offer_owner'
                    )
                    ->filter(
                        fn ($owner) => ! empty(
                            $owner['id']
                        )
                    )
                    ->unique('id')
                    ->sortBy(
                        fn ($owner) => mb_strtolower(
                            (string) (
                                $owner['name']
                                ?? ''
                            )
                        )
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Pipelines Master
            |--------------------------------------------------------------------------
            */

            $pipelinesMaster =
                $masterBase
                    ->pluck(
                        'pipeline'
                    )
                    ->filter(
                        fn ($pipeline) => ! empty(
                            $pipeline['id']
                        )
                    )
                    ->unique('id')
                    ->sortBy(
                        fn ($pipeline) => mb_strtolower(
                            (string) (
                                $pipeline['name']
                                ?? ''
                            )
                        )
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Job Master Search
            |--------------------------------------------------------------------------
            */

            if ($jobSearch !== '') {

                $jobSearchLower =
                    mb_strtolower(
                        $jobSearch
                    );

                $jobsMaster =
                    $jobsMaster
                        ->filter(
                            function ($job) use ($jobSearchLower) {

                                $jobTitle =
                                    mb_strtolower(
                                        (string) (
                                            $job['job_title']
                                            ?? ''
                                        )
                                    );

                                $requisitionId =
                                    mb_strtolower(
                                        (string) (
                                            $job['requisition_id']
                                            ?? ''
                                        )
                                    );

                                return
                                    str_contains(
                                        $jobTitle,
                                        $jobSearchLower
                                    )
                                    ||
                                    str_contains(
                                        $requisitionId,
                                        $jobSearchLower
                                    );
                            }
                        )
                        ->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Location Master Search
            |--------------------------------------------------------------------------
            */

            if ($locationSearch !== '') {

                $locationSearchLower =
                    mb_strtolower(
                        $locationSearch
                    );

                $locationsMaster =
                    $locationsMaster
                        ->filter(
                            function ($location) use ($locationSearchLower) {

                                return
                                    str_contains(
                                        mb_strtolower(
                                            trim(
                                                (string)
                                                $location
                                            )
                                        ),
                                        $locationSearchLower
                                    );
                            }
                        )
                        ->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Owner Master Search
            |--------------------------------------------------------------------------
            */

            if ($ownerSearch !== '') {

                $ownerSearchLower =
                    mb_strtolower(
                        $ownerSearch
                    );

                $ownersMaster =
                    $ownersMaster
                        ->filter(
                            function ($owner) use ($ownerSearchLower) {
                                if (
    preg_match('/^[0-9]{10}$/D', $ownerSearchLower)
    && (string) ($owner['mobile_number'] ?? '') === $ownerSearchLower
) {
    return true;
}

                                $name =
                                    mb_strtolower(
                                        (string) (
                                            $owner['name']
                                            ?? ''
                                        )
                                    );

                                $email =
                                    mb_strtolower(
                                        (string) (
                                            $owner['email']
                                            ?? ''
                                        )
                                    );

                                return
                                    str_contains(
                                        $name,
                                        $ownerSearchLower
                                    )
                                    ||
                                    str_contains(
                                        $email,
                                        $ownerSearchLower
                                    );
                            }
                        )
                        ->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Pipeline Master Search
            |--------------------------------------------------------------------------
            */

            if ($pipelineSearch !== '') {

                $pipelineSearchLower =
                    mb_strtolower(
                        $pipelineSearch
                    );

                $pipelinesMaster =
                    $pipelinesMaster
                        ->filter(
                            function ($pipeline) use ($pipelineSearchLower) {

                                return
                                    str_contains(
                                        mb_strtolower(
                                            (string) (
                                                $pipeline['name']
                                                ?? ''
                                            )
                                        ),
                                        $pipelineSearchLower
                                    );
                            }
                        )
                        ->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Listing Search
            |--------------------------------------------------------------------------
            */

            if ($search !== '') {

                $searchLower =
                    mb_strtolower(
                        $search
                    );

                $resolvedOffers =
                    $resolvedOffers
                        ->filter(
                            function ($row) use ($searchLower) {
                                $mobileNumber = trim(
    (string) ($row['candidate']['mobile_number'] ?? '')
);

if (preg_match('/^[0-9]{10}$/D', $searchLower)) {
    $mobileParts = preg_split('/\s+/', $mobileNumber);

    if (end($mobileParts) === $searchLower) {
        return true;
    }
}

                                $searchableValues = [
                                    $row['job']['company_name'] ?? '',
                                    $row['job']['id'] ?? '',
                                    $row['candidate']['id'] ?? '',
                                    $row['job']['location'] ?? '',

                                    $row['offer_id']
                                    ?? '',

                                    $row['offer_title']
                                    ?? '',

                                    $row[
                                        'candidate'
                                    ][
                                        'name'
                                    ]
                                    ?? '',

                                    $row[
                                        'candidate'
                                    ][
                                        'email'
                                    ]
                                    ?? '',

                                    $row[
                                        'job'
                                    ][
                                        'job_title'
                                    ]
                                    ?? '',

                                    $row[
                                        'job'
                                    ][
                                        'requisition_id'
                                    ]
                                    ?? '',
                                ];

                                foreach (
                                    $searchableValues as $value
                                ) {

                                    if (
                                        str_contains(
                                            mb_strtolower(
                                                (string)
                                                $value
                                            ),
                                            $searchLower
                                        )
                                    ) {
                                        return true;
                                    }
                                }

                                return false;
                            }
                        )
                        ->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Job Listing Filter
            |--------------------------------------------------------------------------
            */

            if ($jobFilter !== '') {

                $jobFilterLower =
                    mb_strtolower(
                        $jobFilter
                    );

                $resolvedOffers =
                    $resolvedOffers
                        ->filter(
                            function ($row) use ($jobFilterLower) {

                                $jobTitle =
                                    mb_strtolower(
                                        (string) (
                                            $row[
                                                'job'
                                            ][
                                                'job_title'
                                            ]
                                            ?? ''
                                        )
                                    );

                                return
                                    str_contains(
                                        $jobTitle,
                                        $jobFilterLower
                                    );
                            }
                        )
                        ->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Location Listing Filter
            |--------------------------------------------------------------------------
            */

            if ($locationFilter !== '') {

                $locationFilterLower =
                    mb_strtolower(
                        $locationFilter
                    );

                $resolvedOffers =
                    $resolvedOffers
                        ->filter(
                            function ($row) use ($locationFilterLower) {

                                $location =
                                    $row[
                                        'job'
                                    ][
                                        'location'
                                    ]
                                    ??
                                    $row[
                                        'basic_details'
                                    ][
                                        'work_location'
                                    ]
                                    ??
                                    '';

                                return
                                    str_contains(
                                        mb_strtolower(
                                            (string)
                                            $location
                                        ),
                                        $locationFilterLower
                                    );
                            }
                        )
                        ->values();
            }

            /*
            |--------------------------------------------------------------------------
            | Sorting
            |--------------------------------------------------------------------------
            */

            if ($request->filled('company_id')) {
                $resolvedOffers = $resolvedOffers->filter(fn ($row) => (int) $row['job']['company_id'] === (int) $request->company_id)->values();
            }
            if ($request->filled('job_id')) {
                $resolvedOffers = $resolvedOffers->filter(fn ($row) => (int) $row['job']['id'] === (int) $request->job_id)->values();
            }

            switch ($sortBy) {

                case 'old_to_new':

                    $resolvedOffers =
                        $resolvedOffers
                            ->sortBy(
                                '_created_at'
                            )
                            ->values();

                    break;

                case 'a_to_z':

                    $resolvedOffers =
                        $resolvedOffers
                            ->sortBy(
                                '_candidate_name'
                            )
                            ->values();

                    break;

                case 'z_to_a':

                    $resolvedOffers =
                        $resolvedOffers
                            ->sortByDesc(
                                '_candidate_name'
                            )
                            ->values();

                    break;

                case 'new_to_old':

                default:

                    $resolvedOffers =
                        $resolvedOffers
                            ->sortByDesc(
                                '_created_at'
                            )
                            ->values();

                    break;
            }

            /*
            |--------------------------------------------------------------------------
            | Remove Internal Fields
            |--------------------------------------------------------------------------
            */

            $resolvedOffers =
                $resolvedOffers
                    ->map(
                        function ($row) {

                            unset(
                                $row['_created_at'],
                                $row['_candidate_name']
                            );

                            return $row;
                        }
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Pagination
            |--------------------------------------------------------------------------
            */

            $total =
                $resolvedOffers->count();

            $lastPage =
                max(
                    1,
                    (int) ceil(
                        $total /
                        $perPage
                    )
                );

            if ($page > $lastPage) {

                $page =
                    $lastPage;
            }

            $offset =
                ($page - 1)
                *
                $perPage;

            $currentPageItems =
                $resolvedOffers
                    ->slice(
                        $offset,
                        $perPage
                    )
                    ->values();

            $paginator =
                new LengthAwarePaginator(
                    $currentPageItems,
                    $total,
                    $perPage,
                    $page,
                    [
                        'path' => $request->url(),

                        'query' => $request->query(),
                    ]
                );

            /*
            |--------------------------------------------------------------------------
            | Summary
            |--------------------------------------------------------------------------
            */

            $summary = ['total_offers' => $resolvedOffers->count()];
            foreach (['draft', 'in_progress', 'completed'] as $status) {
                $summary[$status] = $resolvedOffers->where('status', $status)->count();
            }
            $summary['sent'] = $summary['in_progress'];
            foreach (['pending', 'accepted', 'declined', 'withdrawn', 'expired'] as $result) {
                $summary[$result] = $resolvedOffers->where('result', $result)->count();
            }

            /*
            |--------------------------------------------------------------------------
            | Response
            |--------------------------------------------------------------------------
            */

            return response()->json(
                data_res(
                    200,
                    'Offers fetched successfully.',
                    [
                        'summary' => $summary,

                        'master_data' => [
                            'companies' => $companiesMaster,

                            'status' => [
                                'draft',
                                'in_progress',
                                'completed',
                            ],

                            'results' => [
                                'pending',
                                'accepted',
                                'declined',
                                'withdrawn',
                                'expired',
                            ],

                            'jobs' => $jobsMaster,

                            'locations' => $locationsMaster,

                            'owners' => $ownersMaster,

                            'pipelines' => $pipelinesMaster,

                            'sort_options' => [

                                [
                                    'value' => 'new_to_old',

                                    'label' => 'Newest to Oldest',
                                ],

                                [
                                    'value' => 'old_to_new',

                                    'label' => 'Oldest to Newest',
                                ],

                                [
                                    'value' => 'a_to_z',

                                    'label' => 'Candidate A to Z',
                                ],

                                [
                                    'value' => 'z_to_a',

                                    'label' => 'Candidate Z to A',
                                ],
                            ],
                        ],

                        'offers' => $paginator->items(),

                        'pagination' => [

                            'current_page' => $paginator
                                ->currentPage(),

                            'per_page' => $paginator
                                ->perPage(),

                            'total' => $paginator
                                ->total(),

                            'last_page' => $paginator
                                ->lastPage(),

                            'from' => $paginator
                                ->firstItem(),

                            'to' => $paginator
                                ->lastItem(),

                            'next_page_url' => $paginator
                                ->nextPageUrl(),

                            'prev_page_url' => $paginator
                                ->previousPageUrl(),
                        ],
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'Offer listing error: '.
                $e->getMessage(),
                [
                    'line' => $e->getLine(),

                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    'Oops! Something went wrong. Please try again later.',
                    [
                        'error' => $e->getMessage(),

                        'line' => $e->getLine(),
                    ]
                ),
                500
            );
        }
    }

    public function createContext(Request $request, $mappingId)
    {
        try {
           $mapping = $this->applyOfferMappingVisibility(
    CandidatePipelineMapping::with([
        'candidate',
        'candidate.professionalDetail',
        'job',
    ]),
    $request->user()
)
    ->where('id', $mappingId)
    ->where('status', 'active')
    ->first();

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

            return response()->json(
                data_res(
                    200,
                    'Offer context fetched successfully.',
                    [
                        'candidate' => $this->resolveCandidateContext($mapping),

                        'job' => $this->resolveJobContext($mapping),
                    ]
                ),
                200
            );

        } catch (Exception $e) {
            Log::error(
                'Offer context error: '.$e->getMessage()
            );

            return response()->json(
                data_res(
                    500,
                    'Oops! Something went wrong. Please try again later.',
                    [
                        'error' => $e->getMessage(),
                    ]
                ),
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Single Save / Update API
    |--------------------------------------------------------------------------
    |
    | offer_id missing => create
    | offer_id present => update
    |
    | Same request stores:
    | 1. Employment details
    | 2. Reporting & organization
    | 3. Compensation
    | 4. Offer letter template
    | 5. Attachments
    | 6. Delivery method
    |
    */
    private function validateCandidateOfferEligibility(
        CandidatePipelineMapping $mapping
    ): PipelineStage {

        if ($mapping->is_process_completed) {
            throw ValidationException::withMessages([
                'recruitment_status' => 'This recruitment process is already completed.',
            ]);
        }

        $currentStage = $mapping->pipelineStage;

        if (
            ! $currentStage
            || $currentStage->status !== 'active'
            || (int) $currentStage->pipeline_id !==
                (int) $mapping->pipeline_id
        ) {
            throw ValidationException::withMessages([
                'pipeline_stage_id' => 'Candidate pipeline stage is invalid or inactive.',
            ]);
        }

        /*
         * Resolve active offer stage dynamically.
         */
        $currentOffer = AtsOffer::query()
            ->where('candidate_pipeline_mapping_id', $mapping->id)
            ->where('pipeline_stage_id', $currentStage->id)
            ->orderByDesc('id')
            ->first();

        $currentOfferAccepted = $currentOffer
            && $currentOffer->status === 'completed'
            && $currentOffer->result === 'accepted';

        $offerStage = $currentStage->is_offer_stage && ! $currentOfferAccepted
            ? $currentStage
            : $mapping->pipeline
                ->stages()
                ->where('status', 'active')
                ->where('is_offer_stage', true)
                ->where('sort_order', '>', $currentStage->sort_order)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->first();

        if (! $offerStage) {
            throw ValidationException::withMessages([
                'pipeline_stage_id' => 'No active offer stage is configured after the current stage.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Common Process Stage Validation
        |--------------------------------------------------------------------------
        */

        $processStages = $mapping->pipeline
            ->stages()
            ->where('status', 'active')
            ->where('sort_order', '<', $offerStage->sort_order)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        foreach ($processStages as $processStage) {

            // Preserve optional process stages that were never started.
            if (! $processStage->is_required
                && (int) $processStage->id !== (int) $currentStage->id) {
                $hasEmailApproval = AtsEmailApproval::query()
                    ->where('candidate_pipeline_mapping_id', $mapping->id)
                    ->where('pipeline_id', $mapping->pipeline_id)
                    ->where('pipeline_stage_id', $processStage->id)
                    ->exists();
                $hasInterview = $mapping->interviews()
                    ->where('pipeline_id', $mapping->pipeline_id)
                    ->where('pipeline_stage_id', $processStage->id)
                    ->exists();
                $hasOffer = $mapping->offers()
                    ->where('pipeline_stage_id', $processStage->id)
                    ->exists();

                if (! $hasEmailApproval && ! $hasInterview && ! $hasOffer) {
                    continue;
                }
            }

            $requirements =
                CandidateRecruitmentStatusService::getStageRequirements(
                    $mapping,
                    $processStage
                );

            if (! $requirements['is_allowed']) {

                throw ValidationException::withMessages([
                    'pipeline_stage_id' => 'Complete the stage before creating or sending an offer: '
                        .$processStage->name.'. '
                        .implode(' ', $requirements['errors']),
                ]);
            }
        }

        /*
         * Prevent skipping intermediate required stages.
         */
        $visitedStageIds = AtsCandidateActivity::query()
            ->where('candidate_pipeline_mapping_id', $mapping->id)
            ->whereNotNull('to_stage_id')
            ->pluck('to_stage_id')
            ->map(fn ($id) => (int) $id)
            ->push((int) $currentStage->id)
            ->unique();

        $missingRequiredStage = $mapping->pipeline
            ->stages()
            ->where('status', 'active')
            ->where('is_required', true)
            ->whereNotIn('id', $visitedStageIds->all())
            ->where('sort_order', '>', $currentStage->sort_order)
            ->where('sort_order', '<', $offerStage->sort_order)
            ->orderBy('sort_order')
            ->first();

        if ($missingRequiredStage) {
            throw ValidationException::withMessages([
                'pipeline_stage_id' => 'Complete the required stage before creating an offer: '
                    .$missingRequiredStage->name,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Find Final Interview Stage Before Offer
        |--------------------------------------------------------------------------
        */

        $interviewStages = $mapping->pipeline
            ->stages()
            ->where('status', 'active')
            ->where(function ($query) {
                $query->where('requires_interview_schedule', true)
                    ->orWhere('requires_interview_completion', true);
            })
            ->where('sort_order', '<', $offerStage->sort_order)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($interviewStages->isEmpty()) {
            throw ValidationException::withMessages([
                'interview' => 'No interview stage is configured before the offer stage.',
            ]);
        }

        $finalInterview = null;

        foreach ($interviewStages as $interviewStage) {

            $interview = $mapping->interviews()
                ->where('pipeline_id', $mapping->pipeline_id)
                ->where('pipeline_stage_id', $interviewStage->id)
                ->orderByDesc('id')
                ->first();

            if (! $interview && ! $interviewStage->is_required
                && (int) $interviewStage->id !== (int) $currentStage->id) {
                continue;
            }

            if (
                ! $interview
                || $interview->status !== 'completed'
                || ! in_array(
                    $interview->result,
                    ['selected', 'next_round'],
                    true
                )
            ) {
                throw ValidationException::withMessages([
                    'interview' => 'Complete the interview stage before creating or sending an offer: '
                        .$interviewStage->name,
                ]);
            }

            $finalInterview = $interview;
        }

        if (! $finalInterview || $finalInterview->result !== 'selected') {
            throw ValidationException::withMessages([
                'interview' => 'Candidate must be selected in the final interview before creating or sending an offer.',
            ]);
        }

        return $offerStage;
    }

    public function save(Request $request)
    {
        $this->normalizeComponents($request);
        $this->normalizeRemoveAttachmentIds($request);

        $validator = Validator::make(
            $request->all(),
            [
                'offer_id' => 'nullable|integer|exists:ats_offers,id',

                'candidate_pipeline_mapping_id' => 'required_without:offer_id|nullable|integer|exists:ats_candidate_pipeline_mappings,id',

                'legal_entity' => 'nullable|string|max:255',

                'employment_type' => 'required|in:full_time,part_time,contract,internship,consultant,temporary,other',

                'work_location' => 'required|string|max:500',

                'work_model' => 'nullable|in:onsite,hybrid,remote',

                'employment_start_date' => 'required|date',

                'probation_period' => 'nullable|string|max:100',

                'notice_period_days' => 'nullable|integer|min:0|max:3650',

                'offer_expiry_date' => 'required|date',

                'reporting_manager_name' => 'nullable|string|max:255',

                'cost_center' => 'nullable|string|max:255',

                'department' => 'nullable|string|max:255',

                'currency' => 'required|string|max:10',

                'annual_ctc' => 'required|numeric|min:0|max:999999999999.99',

                'monthly_ctc' => 'required|numeric|min:0|max:999999999999.99',

                'payment_frequency' => 'required|in:monthly,weekly,bi_weekly,quarterly,annual,other',

                'components' => 'required|array|min:1',

                'components.*.component_name' => 'required|string|max:255',

                'components.*.annual_amount' => 'required|numeric|min:0|max:999999999999.99',

                'components.*.monthly_amount' => 'required|numeric|min:0|max:999999999999.99',

                'components.*.is_taxable' => 'required|boolean',

                'offer_letter_template_id' => 'required|integer|exists:ats_offer_letter_templates,id',

                'attachments' => 'nullable|array',

                'attachments.*' => 'file|mimes:pdf,doc,docx|max:10240',

                'remove_attachment_ids' => 'nullable|array',

                'remove_attachment_ids.*' => 'integer',

                'send_mode' => 'required|in:email_to_candidate,share_offer_link,download_offer',

                'email_to' => 'nullable|email|max:255',

                'email_subject' => 'required_if:send_mode,email_to_candidate|nullable|string|max:255',

                'email_message' => 'required_if:send_mode,email_to_candidate|nullable|string|max:5000',

                'action' => 'nullable|in:save_draft,send_offer',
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

        DB::beginTransaction();

        try {
            $offer = $request->offer_id
                ? AtsOffer::query()
                    ->where('id', $request->offer_id)
                    ->first()
                : new AtsOffer;

            if (! $offer) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        404,
                        'Offer not found.',
                        null
                    ),
                    404
                );
            }

            $auditUser = $request->user();
            $auditWasExisting = $offer->exists;
            $auditOldOffer = $auditWasExisting
                ? $this->getOfferAuditSnapshot($offer->id)
                : [];

            $auditOwnerUserId = $auditWasExisting
                ? (int) ($offer->created_by ?? 0)
                : (int) ($auditUser?->id ?? auth()->id() ?? 0);

            $auditIsSuperAdmin =
                $auditUser
                && method_exists($auditUser, 'hasRole')
                && $auditUser->hasRole('super-admin');

            $auditEditedOnBehalfOf =
                $auditWasExisting
                && $auditIsSuperAdmin
                && $auditOwnerUserId > 0
                && $auditOwnerUserId !== (int) ($auditUser?->id ?? 0);

            if (! $offer->exists) {
                $mapping = CandidatePipelineMapping::query()
                    ->where(
                        'id',
                        $request->candidate_pipeline_mapping_id
                    )
                    ->where(
                        'status',
                        'active'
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

                $offer->candidate_pipeline_mapping_id =
                    $mapping->id;

                $offer->created_by =
                    $request->user()?->id
                    ?? auth()->id();
            }
            /*
            |--------------------------------------------------------------------------
            | Candidate Offer Eligibility
            |--------------------------------------------------------------------------
            */

            $offerEligibilityMapping = CandidatePipelineMapping::query()
                ->with([
                    'pipeline',
                    'pipelineStage',
                ])
                ->whereKey($offer->candidate_pipeline_mapping_id)
                ->where('status', 'active')
                ->whereHas('pipeline', function ($query) use ($auditUser) {
                    $query->where(
                        'organization_id',
                        $auditUser->organization_id ?? 1
                    );
                })
                ->lockForUpdate()
                ->first();

            if (! $offerEligibilityMapping) {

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

            try {

                $offerStage = $this->validateCandidateOfferEligibility(
                    $offerEligibilityMapping
                );

            } catch (ValidationException $e) {

                DB::rollBack();

                return response()->json(
                    data_res(
                        422,
                        $e->getMessage(),
                        $e->errors()
                    ),
                    422
                );
            }
            if ($offer->exists) {

                $offer = AtsOffer::whereKey($offer->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $auditOldOffer = $this->getOfferAuditSnapshot($offer->id);

                if (
                    $offer->result === 'accepted'
                    || (int) $offer->pipeline_stage_id !== (int) $offerStage->id
                    || (int) $offerEligibilityMapping->pipeline_stage_id !== (int) $offerStage->id
                ) {
                    throw ValidationException::withMessages([
                        'offer_id' => 'Offer is locked or belongs to another stage.',
                    ]);
                }

            } elseif (
                AtsOffer::where(
                    'candidate_pipeline_mapping_id',
                    $offerEligibilityMapping->id
                )
                    ->where('pipeline_stage_id', $offerStage->id)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'offer_id' => 'Offer already exists. Use the existing offer ID.',
                ]);
            }

            $offer->pipeline_stage_id = $offerStage->id;
            $offer->legal_entity =
                $request->legal_entity;

            $offer->employment_type =
                $request->employment_type;

            $offer->work_location =
                $request->work_location;

            $offer->work_model =
                $request->work_model;

            $offer->employment_start_date =
                $request->employment_start_date;

            $offer->probation_period =
                $request->probation_period;

            $offer->notice_period_days =
                $request->notice_period_days;

            $offer->offer_expiry_date =
                $request->offer_expiry_date;

            $offer->reporting_manager_name =
                $request->reporting_manager_name;

            $offer->cost_center =
                $request->cost_center;

            $offer->department =
                $request->department;

            $offer->currency =
                strtoupper($request->currency);

            $offer->annual_ctc =
                $request->annual_ctc;

            $offer->monthly_ctc =
                $request->monthly_ctc;

            $offer->payment_frequency =
                $request->payment_frequency;

            $offer->offer_letter_template_id =
                $request->offer_letter_template_id;

            $offer->send_mode =
                $request->send_mode;

            $offer->email_to =
                $request->send_mode ===
                'email_to_candidate'
                    ? $request->email_to
                    : null;

            $offer->email_to = null;

            $offer->email_subject = $request->email_subject;

            $offer->email_message =
                $request->send_mode ===
                'email_to_candidate'
                    ? $request->email_message
                    : null;

            $sending = false;

            /*
            |--------------------------------------------------------------------------
            | Prevent direct offer sending from Save API
            |--------------------------------------------------------------------------
            */

            if ($request->input('action', 'save_draft') === 'send_offer') {
                throw ValidationException::withMessages([
                    'action' => 'Please use the Send Offer button to send the offer to the candidate.',
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Save new offer or revise an unsuccessful offer
            |--------------------------------------------------------------------------
            */

            if ($offer->exists) {

                $canRevise =
                    $offer->status === 'draft'
                    ||
                    (
                        $offer->status === 'completed'
                        &&
                        in_array(
                            $offer->result,
                            ['declined', 'withdrawn', 'expired'],
                            true
                        )
                    );

                if (! $canRevise) {
                    throw ValidationException::withMessages([
                        'action' => 'This offer cannot be modified in its current status.',
                    ]);
                }

            } else {

                $offer->status = 'draft';
                $offer->result = 'pending';

            }

            $offer->save();
            /*
            |--------------------------------------------------------------------------
            | Compensation - complete snapshot replace
            |--------------------------------------------------------------------------
            */
            AtsOfferCompensationComponent::query()
                ->where(
                    'offer_id',
                    $offer->id
                )
                ->delete();

            foreach (
                $request->components as $component
            ) {
                AtsOfferCompensationComponent::create([
                    'offer_id' => $offer->id,

                    'component_name' => trim(
                        $component[
                            'component_name'
                        ]
                    ),

                    'annual_amount' => $component[
                            'annual_amount'
                        ],

                    'monthly_amount' => $component[
                            'monthly_amount'
                        ],

                    'is_taxable' => (bool)
                        $component[
                            'is_taxable'
                        ],
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Remove selected attachments
            |--------------------------------------------------------------------------
            */
            $removeAttachmentIds =
                $request->input(
                    'remove_attachment_ids',
                    []
                );

            if (! empty($removeAttachmentIds)) {
                $attachments =
                    AtsOfferAttachment::query()
                        ->where(
                            'offer_id',
                            $offer->id
                        )
                        ->whereIn(
                            'id',
                            $removeAttachmentIds
                        )
                        ->get();

                foreach ($attachments as $attachment) {
                    if (
                        $attachment->file_path
                        &&
                        Storage::disk('public')
                            ->exists(
                                $attachment->file_path
                            )
                    ) {
                        Storage::disk('public')
                            ->delete(
                                $attachment->file_path
                            );
                    }

                    $attachment->delete();
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Add new attachments
            |--------------------------------------------------------------------------
            */
            if ($request->hasFile('attachments')) {
                foreach (
                    $request->file('attachments') as $file
                ) {
                    $originalName =
                        $file->getClientOriginalName();

                    $alreadyExists =
                        AtsOfferAttachment::query()
                            ->where(
                                'offer_id',
                                $offer->id
                            )
                            ->where(
                                'file_name',
                                $originalName
                            )
                            ->exists();

                    if ($alreadyExists) {
                        continue;
                    }

                    $path =
                        $file->store(
                            'offers/'.
                            $offer->id.
                            '/attachments',
                            'public'
                        );

                    AtsOfferAttachment::create([
                        'offer_id' => $offer->id,

                        'file_name' => $originalName,

                        'file_path' => $path,

                        'file_type' => $file->getClientMimeType(),

                        'file_size' => $file->getSize(),
                    ]);
                }
            }

            $offer->offer_letter_content = $this->renderOfferLetter($offer->fresh());
            $offer->save();
            $auditNewOffer =
                $this->getOfferAuditSnapshot(
                    $offer->id
                );

            if ($auditUser) {
                if (! $auditWasExisting) {
                    AuditLogService::log(
                        module: 'offers',
                        entityType: 'offer',
                        entityId: $offer->id,
                        action: 'created',
                        actor: $auditUser,
                        data: [
                            'offer' => $auditNewOffer,
                            'owner_user_id' => (int) ($offer->created_by ?? $auditUser->id),
                            'edited_on_behalf_of' => false,
                        ],
                        organizationId: $auditUser->organization_id ?? 1
                    );
                } else {
                    $auditChangedFields =
                        $this->getOfferAuditChangedFields(
                            $auditOldOffer,
                            $auditNewOffer
                        );

                    if (! empty($auditChangedFields)) {
                        AuditLogService::log(
                            module: 'offers',
                            entityType: 'offer',
                            entityId: $offer->id,
                            action: 'updated',
                            actor: $auditUser,
                            data: [
                                'offer' => $auditNewOffer,
                                'changed_fields' => $auditChangedFields,
                                'owner_user_id' => $auditOwnerUserId,
                                'edited_on_behalf_of' => $auditEditedOnBehalfOf,
                            ],
                            organizationId: $auditUser->organization_id ?? 1
                        );
                    }
                }
            }
            /*
|--------------------------------------------------------------------------
| Automatically move candidate to Offer stage
|--------------------------------------------------------------------------
*/

            if (
                $offer->wasRecentlyCreated
                && (int) $offerEligibilityMapping->pipeline_stage_id
                    !== (int) $offerStage->id
            ) {
                $fromStage = $offerEligibilityMapping->pipelineStage;

                             $offerEligibilityMapping->update([
                    'pipeline_stage_id' => $offerStage->id,
                    'stage' => $offerStage->slug,
                    'status' => 'active',
                ]);

                $offerEligibilityMapping->refresh();

                // Synchronize application with offer stage.
                app(CandidateApplicationService::class)->sync(
                    $offerEligibilityMapping
                );

                $movementData = [
                    'offer_id' => (int) $offer->id,

                    'from_stage_id' => (int) $fromStage->id,
                    'from_stage_name' => $fromStage->name,

                    'to_stage_id' => (int) $offerStage->id,
                    'to_stage_name' => $offerStage->name,

                    'automatic_movement' => true,
                    'movement_reason' => 'offer_created',
                ];

                CandidateActivityLogger::log(
                    $offerEligibilityMapping,
                    'stage_moved',
                    'Moved to '.$offerStage->name,
                    'Candidate automatically moved after offer creation.',
                    [
                        'actor_id' => $auditUser?->id,

                        'pipeline_stage_id' => $offerStage->id,

                        'from_stage_id' => $fromStage->id,

                        'to_stage_id' => $offerStage->id,

                        'subject_type' => 'offer',

                        'subject_id' => $offer->id,

                        'metadata' => $movementData,
                    ]
                );

                AuditLogService::log(
                    module: 'candidate_pipeline_mappings',
                    entityType: 'candidate_pipeline_mapping',
                    entityId: (int) $offerEligibilityMapping->id,
                    action: 'stage_moved',
                    actor: $auditUser,
                    data: $movementData,
                    organizationId: (int) $offerEligibilityMapping->pipeline->organization_id
                );
            }
            CandidateRecruitmentStatusService::syncFromOffer(
                $offer,
                $auditUser
            );

            DB::commit();

            $offerNotificationMapping =
                CandidatePipelineMapping::query()
                    ->where(
                        'id',
                        $offer->candidate_pipeline_mapping_id
                    )
                    ->first();

            if ($offerNotificationMapping) {
                $offerNotificationUserIds =
                    $this->jobFlowNotificationUserIds(
                        $offerNotificationMapping,
                        $auditUser?->organization_id ?? 1,
                        $auditUser?->id
                    );

                if (
                    (
                        ! $auditWasExisting
                        ||
                        ! empty(
                            $auditChangedFields
                            ?? []
                        )
                    )
                    &&
                    ! empty($offerNotificationUserIds)
                ) {
                    AtsNotificationService::sendToUsers(
                        userIds: $offerNotificationUserIds,
                        module: 'offers',
                        process: $auditWasExisting ? 'offer_updated' : 'offer_created',
                        type: $auditWasExisting ? 'offer_updated' : 'offer_created',
                        title: $auditWasExisting ? 'Offer Updated' : 'Offer Created',
                        message: $auditWasExisting ? 'Candidate offer has been updated.' : 'Candidate offer has been created.',
                        entityType: 'offer',
                        entityId: (int) $offer->id,
                        data: [
                            'offer_id' => (int) $offer->id,
                            'candidate_pipeline_mapping_id' => (int) $offerNotificationMapping->id,
                            'pipeline_id' => (int) $offerNotificationMapping->pipeline_id,
                            'pipeline_stage_id' => (int) $offerNotificationMapping->pipeline_stage_id,
                            'job_id' => $offerNotificationMapping->job_id ? (int) $offerNotificationMapping->job_id : null,
                            'external_job_id' => $offerNotificationMapping->external_job_id ? (int) $offerNotificationMapping->external_job_id : null,
                            'job_source' => $offerNotificationMapping->job_source,
                            'status' => $offer->status,
                            'result' => $offer->result,
                            'changed_fields' => $auditWasExisting ? ($auditChangedFields ?? []) : null,
                        ],
                        redirectData: [
                            'module' => 'offers',
                            'screen' => 'offer_details',
                            'offer_id' => (int) $offer->id,
                            'candidate_pipeline_mapping_id' => (int) $offerNotificationMapping->id,
                            'pipeline_id' => (int) $offerNotificationMapping->pipeline_id,
                            'pipeline_stage_id' => (int) $offerNotificationMapping->pipeline_stage_id,
                            'job_id' => $offerNotificationMapping->job_id ? (int) $offerNotificationMapping->job_id : null,
                            'external_job_id' => $offerNotificationMapping->external_job_id ? (int) $offerNotificationMapping->external_job_id : null,
                            'job_source' => $offerNotificationMapping->job_source,
                        ],
                        organizationId: $auditUser?->organization_id ?? 1,
                        createdBy: $auditUser?->id
                    );
                }
            }

            return response()->json(
                data_res(
                    200,
                    $offer->wasRecentlyCreated
                        ? 'Offer saved successfully.'
                        : 'Offer updated successfully.',
                    $this->formatOffer($offer->id)
                ),
                200
            );

        } catch (ValidationException $e) {

            DB::rollBack();

            return response()->json(
                data_res(
                    422,
                    $e->getMessage(),
                    $e->errors()
                ),
                422
            );

        } catch (Exception $e) {
            DB::rollBack();

            Log::error(
                'Offer save error: '.
                $e->getMessage(),
                [
                    'line' => $e->getLine(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    'Oops! Something went wrong. Please try again later.',
                    [
                        'error' => $e->getMessage(),
                    ]
                ),
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Single Offer GET
    |--------------------------------------------------------------------------
    */
    public function show(Request $request, $id)
    {
       $offer = $this->applyOfferVisibility(
    AtsOffer::query(),
    $request->user()
)
    ->where('id', $id)
    ->first();
        if (! $offer) {
            return response()->json(
                data_res(
                    404,
                    'Offer not found.',
                    null
                ),
                404
            );
        }

        $offerData =
            $this->formatOffer($offer->id);

        $offerData['audit_log'] = null;

        if (
            $request->user()
            && method_exists($request->user(), 'hasRole')
            && $request->user()->hasRole('super-admin')
        ) {
            $offerData['audit_log'] =
                AuditLogService::getEntityLog(
                    organizationId: $request->user()->organization_id ?? 1,
                    module: 'offers',
                    entityType: 'offer',
                    entityId: $offer->id
                );
        }

        return response()->json(
            data_res(
                200,
                'Offer fetched successfully.',
                $offerData
            ),
            200
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Update Offer Status
    |--------------------------------------------------------------------------
    */
    public function updateStatus(Request $request, $id)
    {
        /*
|--------------------------------------------------------------------------
| Prevent manual offer sent status
|--------------------------------------------------------------------------
*/

        if (in_array(
            $request->input('status'),
            ['sent', 'in_progress'],
            true
        )) {
            return response()->json(
                data_res(
                    422,
                    'Please use the Send Offer button. Offer status will be updated automatically after successful email sending.',
                    [
                        'status' => [
                            'Manual offer sending is not allowed.',
                        ],
                    ]
                ),
                422
            );
        }

        return $this->processOfferStatus($request, $id, false);
    }

    public function sendOffer(Request $request, $id)
    {
        $request->merge(['status' => 'in_progress']);

        return $this->processOfferStatus($request, $id, true);
    }

    private function processOfferStatus(Request $request, $id, bool $sendEmail)
    {
        $validator = Validator::make(
            $request->all(),
            [
                'status' => 'required|in:draft,sent,in_progress',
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

        try {
            $offer = AtsOffer::query()
                ->where('id', $id)
                ->first();

            if (! $offer) {
                return response()->json(
                    data_res(
                        404,
                        'Offer not found.',
                        null
                    ),
                    404
                );
            }

            $auditUser = $request->user();
            $auditOldOffer =
                $this->getOfferAuditSnapshot(
                    $offer->id
                );

            $auditOwnerUserId =
                (int) ($offer->created_by ?? 0);

            $auditIsSuperAdmin =
                $auditUser
                && method_exists($auditUser, 'hasRole')
                && $auditUser->hasRole('super-admin');

            DB::transaction(function () use (
                $offer,
                $request,
                $auditUser,
                $sendEmail
            ) {

                $mapping = CandidatePipelineMapping::query()
                    ->with(['pipeline', 'pipelineStage'])
                    ->whereKey($offer->candidate_pipeline_mapping_id)
                    ->where('status', 'active')
                    ->whereHas('pipeline', function ($query) use ($auditUser) {
                        $query->where(
                            'organization_id',
                            $auditUser->organization_id ?? 1
                        );
                    })
                    ->lockForUpdate()
                    ->firstOrFail();

                $offer->refresh();

                if ($mapping->is_process_completed) {
                    throw ValidationException::withMessages([
                        'recruitment_status' => 'This recruitment process is already completed.',
                    ]);
                }

                if ($offer->result === 'accepted' || (int) $offer->pipeline_stage_id !== (int) $mapping->pipeline_stage_id) {
                    throw ValidationException::withMessages(['status' => 'Offer is locked or belongs to another stage.']);
                }
                if ($request->status === 'draft' && $offer->status !== 'draft') {
                    throw ValidationException::withMessages(['status' => 'A sent offer cannot be moved to draft.']);
                }
                if ($request->status !== 'draft') {
                    $this->validateCandidateOfferEligibility($mapping);
                    if (! $sendEmail || ! ($offer->status === 'draft' ||
                        ($offer->status === 'completed' && in_array($offer->result, ['declined', 'withdrawn', 'expired'], true)) ||
                        ($offer->status === 'in_progress' && ! $offer->email_sent_at))) {
                        throw ValidationException::withMessages(['status' => 'This offer cannot be sent again.']);
                    }
                    $candidateContext = $this->resolveCandidateContext($mapping);
                    $candidateEmail = trim((string) ($candidateContext['email'] ?? ''));
                    // $candidateEmail = 'alok.kumar@workassist.in'; // TEST ONLY
                    $candidateName = $candidateContext['name'] ?? 'Candidate';
                    if (! filter_var($candidateEmail, FILTER_VALIDATE_EMAIL)) {
                        throw ValidationException::withMessages(['email' => 'Candidate email is invalid.']);
                    }
                    $offer->offer_letter_content = $this->renderOfferLetter($offer);
                    $offer->load('attachments');
                    // $sentMessage = Mail::mailer('smtp')->to($candidateEmail)->send(new AtsOfferLetterMail($offer, $candidateName));
                    // if (! $sentMessage) {
                    //     throw ValidationException::withMessages(['email' => 'Offer email could not be sent.']);
                    // }
                    $offer->email_to = $candidateEmail;
                    $offer->email_sent_at = now();
                    $offer->send_mode = 'email_to_candidate';
                    $offer->sent_at = $offer->sent_at ?? now();
                    $offer->last_sent_at = now();
                    $offer->send_count = (int) $offer->send_count + 1;
                    $offer->result = 'pending';
                    $offer->completed_at = null;
                    $offer->decision_by = null;
                    $offer->decision_at = null;
                    $offer->decision_note = null;
                    $offer->offer_letter_content = $this->renderOfferLetter($offer);
                }
                $offer->status = $request->status === 'draft' ? 'draft' : 'in_progress';
                $offer->save();

                CandidateRecruitmentStatusService::syncFromOffer(
                    $offer,
                    $auditUser
                );
            });

            $auditNewOffer =
                $this->getOfferAuditSnapshot(
                    $offer->id
                );

            $auditChangedFields =
                $this->getOfferAuditChangedFields(
                    $auditOldOffer,
                    $auditNewOffer
                );

            if (
                $auditUser
                && ! empty($auditChangedFields)
            ) {
                AuditLogService::log(
                    module: 'offers',
                    entityType: 'offer',
                    entityId: $offer->id,
                    action: 'status_updated',
                    actor: $auditUser,
                    data: [
                        'offer' => $auditNewOffer,
                        'changed_fields' => $auditChangedFields,
                        'owner_user_id' => $auditOwnerUserId,
                        'edited_on_behalf_of' => $auditIsSuperAdmin
                            && $auditOwnerUserId > 0
                            && $auditOwnerUserId !==
                                (int) $auditUser->id,
                    ],
                    organizationId: $auditUser->organization_id ?? 1
                );
            }

            $offerNotificationMapping =
                CandidatePipelineMapping::query()
                    ->where(
                        'id',
                        $offer->candidate_pipeline_mapping_id
                    )
                    ->first();

            if (
                $offerNotificationMapping
                &&
                ! empty($auditChangedFields)
            ) {
                $offerNotificationUserIds =
                    $this->jobFlowNotificationUserIds(
                        $offerNotificationMapping,
                        $auditUser?->organization_id ?? 1,
                        $auditUser?->id
                    );

                if (! empty($offerNotificationUserIds)) {
                    AtsNotificationService::sendToUsers(
                        userIds: $offerNotificationUserIds,
                        module: 'offers',
                        process: 'offer_status_updated',
                        type: 'offer_status_updated',
                        title: 'Offer Status Updated',
                        message: 'Candidate offer status has been updated to '.$offer->status.'.',
                        entityType: 'offer',
                        entityId: (int) $offer->id,
                        data: [
                            'offer_id' => (int) $offer->id,
                            'candidate_pipeline_mapping_id' => (int) $offerNotificationMapping->id,
                            'pipeline_id' => (int) $offerNotificationMapping->pipeline_id,
                            'pipeline_stage_id' => (int) $offerNotificationMapping->pipeline_stage_id,
                            'job_id' => $offerNotificationMapping->job_id ? (int) $offerNotificationMapping->job_id : null,
                            'external_job_id' => $offerNotificationMapping->external_job_id ? (int) $offerNotificationMapping->external_job_id : null,
                            'job_source' => $offerNotificationMapping->job_source,
                            'status' => $offer->status,
                        ],
                        redirectData: [
                            'module' => 'offers',
                            'screen' => 'offer_details',
                            'offer_id' => (int) $offer->id,
                            'candidate_pipeline_mapping_id' => (int) $offerNotificationMapping->id,
                            'pipeline_id' => (int) $offerNotificationMapping->pipeline_id,
                            'pipeline_stage_id' => (int) $offerNotificationMapping->pipeline_stage_id,
                            'job_id' => $offerNotificationMapping->job_id ? (int) $offerNotificationMapping->job_id : null,
                            'external_job_id' => $offerNotificationMapping->external_job_id ? (int) $offerNotificationMapping->external_job_id : null,
                            'job_source' => $offerNotificationMapping->job_source,
                        ],
                        organizationId: $auditUser?->organization_id ?? 1,
                        createdBy: $auditUser?->id
                    );
                }
            }

            return response()->json(
                data_res(
                    200,
                    'Offer status updated successfully.',
                    $this->formatOffer($offer->id)
                ),
                200
            );
        } catch (ValidationException $e) {

            return response()->json(
                data_res(
                    422,
                    $e->getMessage(),
                    $e->errors()
                ),
                422
            );

        } catch (\Throwable $e) {
            Log::error(
                'Offer status update error: '.$e->getMessage(),
                [
                    'offer_id' => $id,
                    'line' => $e->getLine(),
                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    'Oops! Something went wrong. Please try again later.',
                    [
                        'error' => $e->getMessage(),
                        'line' => $e->getLine(),
                    ]
                ),
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Update Offer Result
    |--------------------------------------------------------------------------
    */
    public function updateResult(Request $request, $id)
    {
        $validator = Validator::make(
            $request->all(),
            [
                'result' => 'required|in:accepted,declined,withdrawn,expired',
                'decision_note' => 'required_if:result,declined,withdrawn|nullable|string|max:5000',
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

        try {
            $offer = AtsOffer::query()
                ->where('id', $id)
                ->first();

            if (! $offer) {
                return response()->json(
                    data_res(
                        404,
                        'Offer not found.',
                        null
                    ),
                    404
                );
            }

            $auditUser = $request->user();
            $auditOldOffer =
                $this->getOfferAuditSnapshot(
                    $offer->id
                );

            $auditOwnerUserId =
                (int) ($offer->created_by ?? 0);

            $auditIsSuperAdmin =
                $auditUser
                && method_exists($auditUser, 'hasRole')
                && $auditUser->hasRole('super-admin');

            DB::transaction(function () use ($offer, $request, $auditUser) {

                $mapping = CandidatePipelineMapping::query()
                    ->whereKey($offer->candidate_pipeline_mapping_id)
                    ->where('status', 'active')
                    ->whereHas('pipeline', function ($query) use ($auditUser) {
                        $query->where(
                            'organization_id',
                            $auditUser->organization_id ?? 1
                        );
                    })
                    ->lockForUpdate()
                    ->firstOrFail();

                $offer->refresh();

                if ($mapping->is_process_completed) {
                    throw ValidationException::withMessages([
                        'recruitment_status' => 'This recruitment process is already completed.',
                    ]);
                }

                if (! $offer->email_sent_at || $offer->status !== 'in_progress' || $offer->result !== 'pending' || (int) $offer->pipeline_stage_id !== (int) $mapping->pipeline_stage_id) {
                    throw ValidationException::withMessages(['result' => 'Only an active sent offer can receive a result.']);
                }
                $offer->status = 'completed';
                $offer->result = $request->result;
                $offer->completed_at = now();
                $offer->decision_at = now();
                $offer->decision_by = $auditUser->id;
                $offer->decision_note = $request->decision_note;
                $offer->save();

                CandidateRecruitmentStatusService::syncFromOffer(
                    $offer,
                    $auditUser
                );
            });
            $auditNewOffer =
                $this->getOfferAuditSnapshot(
                    $offer->id
                );

            $auditChangedFields =
                $this->getOfferAuditChangedFields(
                    $auditOldOffer,
                    $auditNewOffer
                );

            if (
                $auditUser
                && ! empty($auditChangedFields)
            ) {
                AuditLogService::log(
                    module: 'offers',
                    entityType: 'offer',
                    entityId: $offer->id,
                    action: 'result_updated',
                    actor: $auditUser,
                    data: [
                        'offer' => $auditNewOffer,
                        'changed_fields' => $auditChangedFields,
                        'owner_user_id' => $auditOwnerUserId,
                        'edited_on_behalf_of' => $auditIsSuperAdmin
                            && $auditOwnerUserId > 0
                            && $auditOwnerUserId !==
                                (int) $auditUser->id,
                    ],
                    organizationId: $auditUser->organization_id ?? 1
                );
            }

            $offerNotificationMapping =
                CandidatePipelineMapping::query()
                    ->where(
                        'id',
                        $offer->candidate_pipeline_mapping_id
                    )
                    ->first();

            if (
                $offerNotificationMapping
                &&
                ! empty($auditChangedFields)
            ) {
                $offerNotificationUserIds =
                    $this->jobFlowNotificationUserIds(
                        $offerNotificationMapping,
                        $auditUser?->organization_id ?? 1,
                        $auditUser?->id
                    );

                if (! empty($offerNotificationUserIds)) {
                    AtsNotificationService::sendToUsers(
                        userIds: $offerNotificationUserIds,
                        module: 'offers',
                        process: 'offer_result_updated',
                        type: 'offer_result_updated',
                        title: 'Offer Result Updated',
                        message: 'Candidate offer result has been updated to '.$offer->result.'.',
                        entityType: 'offer',
                        entityId: (int) $offer->id,
                        data: [
                            'offer_id' => (int) $offer->id,
                            'candidate_pipeline_mapping_id' => (int) $offerNotificationMapping->id,
                            'pipeline_id' => (int) $offerNotificationMapping->pipeline_id,
                            'pipeline_stage_id' => (int) $offerNotificationMapping->pipeline_stage_id,
                            'job_id' => $offerNotificationMapping->job_id ? (int) $offerNotificationMapping->job_id : null,
                            'external_job_id' => $offerNotificationMapping->external_job_id ? (int) $offerNotificationMapping->external_job_id : null,
                            'job_source' => $offerNotificationMapping->job_source,
                            'result' => $offer->result,
                        ],
                        redirectData: [
                            'module' => 'offers',
                            'screen' => 'offer_details',
                            'offer_id' => (int) $offer->id,
                            'candidate_pipeline_mapping_id' => (int) $offerNotificationMapping->id,
                            'pipeline_id' => (int) $offerNotificationMapping->pipeline_id,
                            'pipeline_stage_id' => (int) $offerNotificationMapping->pipeline_stage_id,
                            'job_id' => $offerNotificationMapping->job_id ? (int) $offerNotificationMapping->job_id : null,
                            'external_job_id' => $offerNotificationMapping->external_job_id ? (int) $offerNotificationMapping->external_job_id : null,
                            'job_source' => $offerNotificationMapping->job_source,
                        ],
                        organizationId: $auditUser?->organization_id ?? 1,
                        createdBy: $auditUser?->id
                    );
                }
            }

            return response()->json(
                data_res(
                    200,
                    'Offer result updated successfully.',
                    $this->formatOffer($offer->id)
                ),
                200
            );
        } catch (ValidationException $e) {

            return response()->json(
                data_res(
                    422,
                    $e->getMessage(),
                    $e->errors()
                ),
                422
            );

        } catch (\Throwable $e) {
            Log::error(
                'Offer result update error: '.$e->getMessage(),
                [
                    'offer_id' => $id,
                    'line' => $e->getLine(),
                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    'Oops! Something went wrong. Please try again later.',
                    [
                        'error' => $e->getMessage(),
                        'line' => $e->getLine(),
                    ]
                ),
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Offer Delete
    |--------------------------------------------------------------------------
    |
    | Compensation/attachments rows DB foreign key cascade se delete hongi.
    | Attachment physical files yahan remove ki ja rahi hain.
    |
    */
    public function destroy(Request $request, $id)
    {
        DB::beginTransaction();

        try {
            $auditUser = $request->user();
            $existingOffer = AtsOffer::find($id);
            $mapping = $existingOffer
                ? CandidatePipelineMapping::query()
                    ->whereKey($existingOffer->candidate_pipeline_mapping_id)
                    ->whereHas('pipeline', function ($query) use ($auditUser) {
                        $query->where('organization_id', $auditUser->organization_id ?? 1);
                    })
                    ->lockForUpdate()
                    ->first()
                : null;

            $offer = AtsOffer::with('attachments')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if (! $offer || ! $mapping || (int) $offer->candidate_pipeline_mapping_id !== (int) $mapping->id) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        404,
                        'Offer not found.',
                        null
                    ),
                    404
                );
            }

            if ($mapping->is_process_completed) {
                throw ValidationException::withMessages([
                    'recruitment_status' => 'This recruitment process is already completed.',
                ]);
            }

            if ($offer->status !== 'draft') {
                throw ValidationException::withMessages(['offer_id' => 'Only draft offers can be deleted.']);
            }
            $wasLatestOffer = (int) $mapping->offers()->orderByDesc('id')->value('id') === (int) $offer->id;

            $auditDeletedOffer =
                $this->getOfferAuditSnapshot(
                    $offer->id
                );

            $offerNotificationMapping =
                CandidatePipelineMapping::query()
                    ->where(
                        'id',
                        $offer->candidate_pipeline_mapping_id
                    )
                    ->first();

            $offerNotificationUserIds =
                $offerNotificationMapping
                    ? $this->jobFlowNotificationUserIds(
                        $offerNotificationMapping,
                        $request->user()?->organization_id ?? 1,
                        $request->user()?->id
                    )
                    : [];

            $auditOwnerUserId =
                (int) ($offer->created_by ?? 0);

            $auditIsSuperAdmin =
                $auditUser
                && method_exists($auditUser, 'hasRole')
                && $auditUser->hasRole('super-admin');

            foreach (
                $offer->attachments as $attachment
            ) {
                if (
                    $attachment->file_path
                    &&
                    Storage::disk('public')
                        ->exists(
                            $attachment->file_path
                        )
                ) {
                    Storage::disk('public')
                        ->delete(
                            $attachment->file_path
                        );
                }
            }

            $offer->delete();

            if ($wasLatestOffer) {
                $previousOffer = $mapping->offers()->orderByDesc('id')->first();

                if ($previousOffer) {
                    CandidateRecruitmentStatusService::syncFromOffer($previousOffer, $auditUser);
                } elseif (str_starts_with((string) $mapping->recruitment_status, 'offer_')) {
                    $interview = $mapping->interviews()->orderByDesc('id')->first();
                    $status = 'in_progress';

                    if ($interview) {
                        $status = match ($interview->status) {
                            'scheduled', 'rescheduled' => 'interview_scheduled',
                            'in_progress' => 'interview_in_progress',
                            'cancelled' => 'interview_cancelled',
                            'no_show' => 'interview_no_show',
                            'completed' => match ($interview->result) {
                                'selected' => 'selected',
                                'rejected' => 'not_selected',
                                'next_round' => 'next_round',
                                'on_hold' => 'on_hold',
                                default => 'in_progress',
                            },
                            default => 'in_progress',
                        };
                    }

                    CandidateRecruitmentStatusService::updateStatus(
                        $mapping, $status, $auditUser,
                        $interview?->decision_note, 'offer', (int) $id
                    );
                }
            }

            if ($auditUser) {
                AuditLogService::log(
                    module: 'offers',
                    entityType: 'offer',
                    entityId: $id,
                    action: 'deleted',
                    actor: $auditUser,
                    data: [
                        'offer' => $auditDeletedOffer,
                        'owner_user_id' => $auditOwnerUserId,
                        'edited_on_behalf_of' => $auditIsSuperAdmin
                            && $auditOwnerUserId > 0
                            && $auditOwnerUserId !==
                                (int) $auditUser->id,
                    ],
                    organizationId: $auditUser->organization_id ?? 1
                );
            }

            DB::commit();

            if (! empty($offerNotificationUserIds)) {
                AtsNotificationService::sendToUsers(
                    userIds: $offerNotificationUserIds,
                    module: 'offers',
                    process: 'offer_deleted',
                    type: 'offer_deleted',
                    title: 'Offer Deleted',
                    message: 'Candidate offer has been deleted.',
                    entityType: 'offer',
                    entityId: (int) $id,
                    data: [
                        'offer_id' => (int) $id,
                        'candidate_pipeline_mapping_id' => $offerNotificationMapping ? (int) $offerNotificationMapping->id : null,
                        'pipeline_id' => $offerNotificationMapping ? (int) $offerNotificationMapping->pipeline_id : null,
                        'pipeline_stage_id' => $offerNotificationMapping ? (int) $offerNotificationMapping->pipeline_stage_id : null,
                        'job_id' => $offerNotificationMapping?->job_id ? (int) $offerNotificationMapping->job_id : null,
                        'external_job_id' => $offerNotificationMapping?->external_job_id ? (int) $offerNotificationMapping->external_job_id : null,
                        'job_source' => $offerNotificationMapping?->job_source,
                    ],
                    redirectData: [
                        'module' => 'offers',
                        'screen' => 'offer_list',
                        'pipeline_id' => $offerNotificationMapping ? (int) $offerNotificationMapping->pipeline_id : null,
                        'job_id' => $offerNotificationMapping?->job_id ? (int) $offerNotificationMapping->job_id : null,
                        'external_job_id' => $offerNotificationMapping?->external_job_id ? (int) $offerNotificationMapping->external_job_id : null,
                        'job_source' => $offerNotificationMapping?->job_source,
                    ],
                    organizationId: $request->user()?->organization_id ?? 1,
                    createdBy: $request->user()?->id
                );
            }

            return response()->json(
                data_res(
                    200,
                    'Offer deleted successfully.',
                    null
                ),
                200
            );

        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json(
                data_res(422, $e->getMessage(), $e->errors()),
                422
            );
        } catch (Exception $e) {
            DB::rollBack();

            return response()->json(
                data_res(
                    500,
                    'Oops! Something went wrong. Please try again later.',
                    [
                        'error' => $e->getMessage(),
                    ]
                ),
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Offer Letter Templates
    |--------------------------------------------------------------------------
    */
    public function templates()
    {
        return response()->json(
            data_res(
                200,
                'Offer letter templates fetched successfully.',
                AtsOfferLetterTemplate::query()
                    ->orderBy('name')
                    ->get()
            ),
            200
        );
    }

    public function preview(Request $request, $id)
    {
        try {

            /*
            |--------------------------------------------------------------------------
            | Offer
            |--------------------------------------------------------------------------
            */

           $offer = $this->applyOfferVisibility(
    AtsOffer::with([
        'pipelineMapping.candidate.professionalDetail',
        'pipelineMapping.job',
        'compensationComponents',
        'attachments',
        'offerLetterTemplate',

        'creator:id,first_name,last_name,email,mobile_number,avatar',
    ]),
    $request->user()
)
    ->where('id', $id)
    ->first();

            if (! $offer) {
                return response()->json(
                    data_res(
                        404,
                        'Offer not found.',
                        null
                    ),
                    404
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Candidate + Job Context
            |--------------------------------------------------------------------------
            */

            $candidate =
                $this->resolveCandidateContext(
                    $offer->pipelineMapping
                );

            $job =
                $this->resolveJobContext(
                    $offer->pipelineMapping
                );

            /*
            |--------------------------------------------------------------------------
            | Template Content
            |--------------------------------------------------------------------------
            */

            $templateContent =
                $offer->offerLetterTemplate?->content
                ?? '';

            /*
            |--------------------------------------------------------------------------
            | Letter Variables
            |--------------------------------------------------------------------------
            */

            $candidateName =
                $candidate['name']
                ?? null;

            $jobTitle =
                $job['job_title']
                ?? null;

            $formattedAnnualCtc =
                $offer->annual_ctc !== null
                    ? number_format(
                        (float) $offer->annual_ctc,
                        2
                    )
                    : '';

            $formattedStartDate =
                $offer->employment_start_date
                    ? $offer
                        ->employment_start_date
                        ->format('F d, Y')
                    : '';

            /*
            |--------------------------------------------------------------------------
            | Replace Template Variables
            |--------------------------------------------------------------------------
            */

            $letterPreview = $offer->offer_letter_content ?? $this->renderOfferLetter($offer);
            $legacyLetterPreview =
                str_replace(
                    [
                        '{{ candidate_name }}',
                        '{{candidate_name}}',

                        '{{ job_title }}',
                        '{{job_title}}',

                        '{{ annual_ctc }}',
                        '{{annual_ctc}}',

                        '{{ start_date }}',
                        '{{start_date}}',

                        '{{ reporting_manager }}',
                        '{{reporting_manager}}',

                        '{{ work_location }}',
                        '{{work_location}}',
                    ],
                    [
                        $candidateName
                        ?? '',

                        $candidateName
                        ?? '',

                        $jobTitle
                        ?? '',

                        $jobTitle
                        ?? '',

                        $formattedAnnualCtc,

                        $formattedAnnualCtc,

                        $formattedStartDate,

                        $formattedStartDate,

                        $offer->reporting_manager_name
                        ?? '',

                        $offer->reporting_manager_name
                        ?? '',

                        $offer->work_location
                        ?? '',

                        $offer->work_location
                        ?? '',
                    ],
                    $templateContent
                );

            /*
            |--------------------------------------------------------------------------
            | Compensation
            |--------------------------------------------------------------------------
            */

            $compensationComponents =
                $offer
                    ->compensationComponents
                    ->map(
                        function ($component) {
                            return [
                                'id' => $component->id,

                                'component_name' => $component
                                    ->component_name,

                                'annual_amount' => $component
                                    ->annual_amount,

                                'monthly_amount' => $component
                                    ->monthly_amount,

                                'is_taxable' => (bool)
                                    $component
                                        ->is_taxable,
                            ];
                        }
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Attachments
            |--------------------------------------------------------------------------
            */

            $attachments =
                $offer
                    ->attachments
                    ->map(
                        function ($attachment) {
                            return [
                                'id' => $attachment->id,

                                'file_name' => $attachment
                                    ->file_name,

                                'file_url' => $attachment
                                    ->file_path
                                    ? asset(
                                        'storage/'.
                                        $attachment
                                            ->file_path
                                    )
                                        : null,

                                'file_type' => $attachment
                                    ->file_type,

                                'file_size' => $attachment
                                    ->file_size,
                            ];
                        }
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Creator
            |--------------------------------------------------------------------------
            */

            $creator = null;

            if ($offer->creator) {

                $creatorFullName =
                    trim(
                        (
                            $offer->creator
                                ->first_name
                            ?? ''
                        )
                        .
                        ' '
                        .
                        (
                            $offer->creator
                                ->last_name
                            ?? ''
                        )
                    );

                $creator = [
                    'id' => $offer->creator->id,

                    'first_name' => $offer->creator->first_name,

                    'last_name' => $offer->creator->last_name,

                    'full_name' => $creatorFullName !== ''
                            ? $creatorFullName
                            : null,

                    'email' => $offer->creator->email,

                    'mobile_number' => $offer->creator
                        ->mobile_number,
                        'profile_image' => app(UserAvatarService::class)
    ->cachedAvatarUrl($offer->creator),
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Response
            |--------------------------------------------------------------------------
            */

            $auditLog = null;

            if (
                $request->user()
                && method_exists($request->user(), 'hasRole')
                && $request->user()->hasRole('super-admin')
            ) {
                $auditLog =
                    AuditLogService::getEntityLog(
                        organizationId: $request->user()->organization_id ?? 1,
                        module: 'offers',
                        entityType: 'offer',
                        entityId: $offer->id
                    );
            }

            return response()->json(
                data_res(
                    200,
                    'Offer preview fetched successfully.',
                    [
                        'offer_id' => $offer->id,

                        /*
                        |--------------------------------------------------------------------------
                        | Candidate
                        |--------------------------------------------------------------------------
                        */

                        'candidate' => [
                            'name' => $candidate['name']
                                ?? null,

                            'email' => $candidate['email']
                                ?? null,

                            'mobile_number' => $candidate['mobile_number']
                                ?? null,
                        ],

                        /*
                        |--------------------------------------------------------------------------
                        | Job
                        |--------------------------------------------------------------------------
                        */

                        'job' => [
                            'job_title' => $job['job_title']
                                ?? null,

                            'department' => $job['department']
                                ?? null,

                            'requisition_id' => $job['requisition_id']
                                ?? null,

                            'location' => $job['location']
                                ?? null,
                        ],

                        /*
                        |--------------------------------------------------------------------------
                        | Complete Saved Offer Information
                        |--------------------------------------------------------------------------
                        */

                        'offer_details' => [
                            'id' => $offer->id,

                            'candidate_pipeline_mapping_id' => $offer
                                ->candidate_pipeline_mapping_id,

                            /*
                            |--------------------------------------------------------------------------
                            | Created By
                            |--------------------------------------------------------------------------
                            */

                            'created_by' => $offer->created_by,

                            'creator' => $creator,

                            /*
                            |--------------------------------------------------------------------------
                            | Employment Details
                            |--------------------------------------------------------------------------
                            */

                            'legal_entity' => $offer->legal_entity,

                            'employment_type' => $offer->employment_type,

                            'work_location' => $offer->work_location,

                            'work_model' => $offer->work_model,

                            'employment_start_date' => $offer
                                ->employment_start_date
                                ?->format('Y-m-d'),

                            'probation_period' => $offer->probation_period,

                            'notice_period_days' => $offer
                                ->notice_period_days,

                            'offer_expiry_date' => $offer
                                ->offer_expiry_date
                                ?->format('Y-m-d'),

                            /*
                            |--------------------------------------------------------------------------
                            | Reporting & Organization
                            |--------------------------------------------------------------------------
                            */

                            'reporting_manager_name' => $offer
                                ->reporting_manager_name,

                            'cost_center' => $offer->cost_center,

                            'department' => $offer->department,

                            /*
                            |--------------------------------------------------------------------------
                            | Compensation
                            |--------------------------------------------------------------------------
                            */

                            'currency' => $offer->currency,

                            'annual_ctc' => $offer->annual_ctc,

                            'monthly_ctc' => $offer->monthly_ctc,

                            'payment_frequency' => $offer
                                ->payment_frequency,

                            /*
                            |--------------------------------------------------------------------------
                            | Offer Letter
                            |--------------------------------------------------------------------------
                            */

                            'offer_letter_template_id' => $offer
                                ->offer_letter_template_id,

                            /*
                            |--------------------------------------------------------------------------
                            | Delivery
                            |--------------------------------------------------------------------------
                            */

                            'send_mode' => $offer->send_mode,

                            'email_to' => $offer->email_to,

                            'email_subject' => $offer->email_subject,

                            'email_message' => $offer->email_message,

                            /*
                            |--------------------------------------------------------------------------
                            | Status
                            |--------------------------------------------------------------------------
                            */

                            'status' => $offer->status,

                            'result' => $offer->result,

                            'created_at' => $offer->created_at,

                            'updated_at' => $offer->updated_at,
                        ],

                        /*
                        |--------------------------------------------------------------------------
                        | Offer Letter Template
                        |--------------------------------------------------------------------------
                        */

                        'offer_letter_template' => $offer->offerLetterTemplate
                                ? [
                                    'id' => $offer
                                        ->offerLetterTemplate
                                        ->id,

                                    'name' => $offer
                                        ->offerLetterTemplate
                                        ->name,
                                ]
                                : null,

                        /*
                        |--------------------------------------------------------------------------
                        | Letter Variables
                        |--------------------------------------------------------------------------
                        */

                        'letter_variables' => [
                            'candidate_name' => $candidateName,

                            'job_title' => $jobTitle,

                            'annual_ctc' => $offer->annual_ctc,

                            'start_date' => $offer
                                ->employment_start_date
                                ?->format('Y-m-d'),

                            'reporting_manager' => $offer
                                ->reporting_manager_name,

                            'work_location' => $offer
                                ->work_location,
                        ],

                        /*
                        |--------------------------------------------------------------------------
                        | Generated Letter Preview
                        |--------------------------------------------------------------------------
                        */

                        'letter_preview' => $letterPreview,

                        /*
                        |--------------------------------------------------------------------------
                        | Compensation Components
                        |--------------------------------------------------------------------------
                        */

                        'compensation_components' => $compensationComponents,

                        /*
                        |--------------------------------------------------------------------------
                        | Attachments
                        |--------------------------------------------------------------------------
                        */

                        'attachments' => $attachments,

                        'audit_log' => $auditLog,
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'Offer preview error: '.
                $e->getMessage(),
                [
                    'offer_id' => $id,

                    'line' => $e->getLine(),

                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    'Oops! Something went wrong. Please try again later.',
                    [
                        'error' => $e->getMessage(),

                        'line' => $e->getLine(),
                    ]
                ),
                500
            );
        }
    }

    public function storeTemplate(Request $request)
    {
        $validator = Validator::make(
            $request->all(),
            [
                'name' => 'required|string|max:255',

                'content' => 'required|string',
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

        $template =
            AtsOfferLetterTemplate::create([
                'name' => $request->name,

                'content' => $request->content,
            ]);

        return response()->json(
            data_res(
                200,
                'Offer letter template saved successfully.',
                $template
            ),
            200
        );
    }

    public function updateTemplate(
        Request $request,
        $id
    ) {
        $template =
            AtsOfferLetterTemplate::query()
                ->where('id', $id)
                ->first();

        if (! $template) {
            return response()->json(
                data_res(
                    404,
                    'Offer letter template not found.',
                    null
                ),
                404
            );
        }

        $validator = Validator::make(
            $request->all(),
            [
                'name' => 'required|string|max:255',

                'content' => 'required|string',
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

        $template->update([
            'name' => $request->name,

            'content' => $request->content,
        ]);

        return response()->json(
            data_res(
                200,
                'Offer letter template updated successfully.',
                $template->fresh()
            ),
            200
        );
    }

    public function deleteTemplate($id)
    {
        $template =
            AtsOfferLetterTemplate::query()
                ->where('id', $id)
                ->first();

        if (! $template) {
            return response()->json(
                data_res(
                    404,
                    'Offer letter template not found.',
                    null
                ),
                404
            );
        }

        $template->delete();

        return response()->json(
            data_res(
                200,
                'Offer letter template deleted successfully.',
                null
            ),
            200
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Response Formatter
    |--------------------------------------------------------------------------
    */
    private function renderOfferLetter(AtsOffer $offer): string
    {
        $offer->loadMissing(['pipelineMapping', 'offerLetterTemplate', 'compensationComponents']);
        $candidate = $this->resolveCandidateContext($offer->pipelineMapping);
        $job = $this->resolveJobContext($offer->pipelineMapping);
        $values = [
            'candidate_name' => $candidate['name'] ?? '',
            'job_title' => $job['job_title'] ?? '',
            'company_name' => $offer->legal_entity ?? '',
            'start_date' => optional($offer->employment_start_date)->format('F d, Y'),
            'reporting_manager' => $offer->reporting_manager_name,
        ];
        foreach (['legal_entity', 'employment_type', 'work_location', 'reporting_manager_name', 'currency', 'annual_ctc', 'monthly_ctc'] as $field) {
            $values[$field] = $offer->$field;
        }
        foreach (['employment_start_date', 'offer_expiry_date'] as $field) {
            $values[$field] = optional($offer->$field)->format('Y-m-d');
        }
        $components = '<ul>';
        foreach ($offer->compensationComponents as $component) {
            $components .= '<li>'.e($component->component_name).': '.e($offer->currency).' '.e($component->annual_amount).' annually</li>';
        }
        $components .= '</ul>';

        return preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', function ($match) use ($values, $components) {
            if ($match[1] === 'compensation_components') {
                return $components;
            }

            return array_key_exists($match[1], $values) ? e((string) $values[$match[1]]) : $match[0];
        }, $offer->offerLetterTemplate?->content ?? '');
    }

    private function formatOffer($offerId): ?array
    {
        $offer = AtsOffer::with([
            'pipelineMapping.candidate.professionalDetail',
            'pipelineMapping.job',
            'compensationComponents',
            'attachments',
            'offerLetterTemplate',
        ])->find($offerId);

        if (! $offer) {
            return null;
        }

        $candidate =
            $this->resolveCandidateContext(
                $offer->pipelineMapping
            );

        $job =
            $this->resolveJobContext(
                $offer->pipelineMapping
            );

        return [
            'pipeline_stage_id' => $offer->pipeline_stage_id,
            'sent_at' => $offer->sent_at,
            'last_sent_at' => $offer->last_sent_at,
            'email_sent_at' => $offer->email_sent_at,
            'send_count' => $offer->send_count,
            'completed_at' => $offer->completed_at,
            'decision_by' => $offer->decision_by,
            'decision_at' => $offer->decision_at,
            'decision_note' => $offer->decision_note,
            'offer_letter_content' => $offer->offer_letter_content,

            'id' => $offer->id,

            'candidate_pipeline_mapping_id' => $offer
                ->candidate_pipeline_mapping_id,

            'created_by' => $offer->created_by,

            'candidate' => $candidate,

            'job' => $job,

            'legal_entity' => $offer->legal_entity,

            'employment_type' => $offer->employment_type,

            'work_location' => $offer->work_location,

            'work_model' => $offer->work_model,

            'employment_start_date' => optional(
                $offer->employment_start_date
            )->format('Y-m-d'),

            'probation_period' => $offer->probation_period,

            'notice_period_days' => $offer->notice_period_days,

            'offer_expiry_date' => optional(
                $offer->offer_expiry_date
            )->format('Y-m-d'),

            'reporting_manager_name' => $offer
                ->reporting_manager_name,

            'cost_center' => $offer->cost_center,

            'department' => $offer->department,

            'currency' => $offer->currency,

            'annual_ctc' => $offer->annual_ctc,

            'monthly_ctc' => $offer->monthly_ctc,

            'payment_frequency' => $offer
                ->payment_frequency,

            'compensation_components' => $offer
                ->compensationComponents
                ->map(
                    fn ($item) => [
                        'id' => $item->id,

                        'component_name' => $item
                            ->component_name,

                        'annual_amount' => $item
                            ->annual_amount,

                        'monthly_amount' => $item
                            ->monthly_amount,

                        'is_taxable' => (bool)
                            $item
                                ->is_taxable,
                    ]
                )
                ->values(),

            'offer_letter_template' => [
                'id' => $offer
                    ->offerLetterTemplate?->id,

                'name' => $offer
                    ->offerLetterTemplate?->name,

                'content' => $offer
                    ->offerLetterTemplate?->content,
            ],

            'attachments' => $offer
                ->attachments
                ->map(
                    fn ($item) => [
                        'id' => $item->id,

                        'file_name' => $item->file_name,

                        'file_url' => asset(
                            'storage/'.
                            $item->file_path
                        ),

                        'file_type' => $item->file_type,

                        'file_size' => $item->file_size,
                    ]
                )
                ->values(),

            'send_mode' => $offer->send_mode,

            'email_to' => $offer->email_to,

            'email_subject' => $offer->email_subject,

            'email_message' => $offer->email_message,

            'status' => $offer->status,

            'result' => $offer->result,

            'stage_action' => $this->getOfferStageAction($offer),
        ];
    }

    private function getOfferStageAction(AtsOffer $offer): array
    {
        $mapping = $offer->pipelineMapping;
        $user = request()->user();
        $decision = [
            'can_move' => false,
            'can_skip' => false,
            'can_continue' => false,
            'can_move_to_next_stage' => false,
            'action_required' => 'movement_blocked',
            'message' => 'Offer movement eligibility is unavailable.',
        ];

        if (! $mapping || ! $user) {
            return array_merge($decision, ['is_process_completed' => false]);
        }

        $mapping->loadMissing(['pipeline', 'pipelineStage']);
        if (! $mapping->pipeline || (int) $mapping->pipeline->organization_id !== (int) ($user->organization_id ?? 1)) {
            return array_merge($decision, ['is_process_completed' => false]);
        }

        $current = (int) $mapping->pipeline_id === (int) $offer->pipeline_id
            && (int) $mapping->pipeline_stage_id === (int) $offer->pipeline_stage_id;
        $latestId = $current ? AtsOffer::query()
            ->where('candidate_pipeline_mapping_id', $mapping->id)
            ->where('pipeline_id', $mapping->pipeline_id)
            ->where('pipeline_stage_id', $mapping->pipeline_stage_id)
            ->latest('id')->value('id') : null;

        if ($current && (int) $latestId === (int) $offer->id) {
            if ($offer->status === 'in_progress' && $offer->email_sent_at && $offer->result === 'pending') {
                $decision['can_continue'] = true;
                $decision['action_required'] = 'complete_offer';
                $decision['message'] = 'Record the candidate offer decision.';
            } elseif ($offer->status === 'draft'
                || ($offer->status === 'completed' && in_array($offer->result, ['declined', 'withdrawn', 'expired'], true))
                || ($offer->status === 'in_progress' && ! $offer->email_sent_at)) {
                $decision['action_required'] = 'send_offer';
                $decision['message'] = 'Check offer eligibility before sending.';
                try {
                    $this->validateCandidateOfferEligibility($mapping);
                    $candidate = $this->resolveCandidateContext($mapping);
                    $decision['can_continue'] = (bool) filter_var(trim((string) ($candidate['email'] ?? '')), FILTER_VALIDATE_EMAIL);
                } catch (ValidationException $e) {
                    $decision['message'] = collect($e->errors())->flatten()->first() ?? $decision['message'];
                }
            }
        } else {
            $decision['action_required'] = 'check_move_candidate';
            $decision['message'] = 'Refresh the pipeline board and check the current candidate stage.';
        }

        return CandidateRecruitmentStatusService::getStageAction($mapping, null, $decision);
    }

    private function getOfferAuditSnapshot($offerId): array
    {
        $offer = AtsOffer::with([
            'compensationComponents',
            'attachments',
            'offerLetterTemplate',
        ])->find($offerId);

        if (! $offer) {
            return [
                'pipeline_stage_id' => $offer->pipeline_stage_id,
                'sent_at' => $offer->sent_at,
                'last_sent_at' => $offer->last_sent_at,
                'send_count' => $offer->send_count,
                'completed_at' => $offer->completed_at,
                'decision_by' => $offer->decision_by,
                'decision_at' => $offer->decision_at,
                'decision_note' => $offer->decision_note,
                'offer_letter_content' => $offer->offer_letter_content,
            ];
        }

        return [
            'id' => $offer->id,
            'candidate_pipeline_mapping_id' => $offer->candidate_pipeline_mapping_id,
            'created_by' => $offer->created_by,
            'legal_entity' => $offer->legal_entity,
            'employment_type' => $offer->employment_type,
            'work_location' => $offer->work_location,
            'work_model' => $offer->work_model,
            'employment_start_date' => optional($offer->employment_start_date)
                ->format('Y-m-d'),
            'probation_period' => $offer->probation_period,
            'notice_period_days' => $offer->notice_period_days,
            'offer_expiry_date' => optional($offer->offer_expiry_date)
                ->format('Y-m-d'),
            'reporting_manager_name' => $offer->reporting_manager_name,
            'cost_center' => $offer->cost_center,
            'department' => $offer->department,
            'currency' => $offer->currency,
            'annual_ctc' => $offer->annual_ctc,
            'monthly_ctc' => $offer->monthly_ctc,
            'payment_frequency' => $offer->payment_frequency,
            'offer_letter_template_id' => $offer->offer_letter_template_id,
            'send_mode' => $offer->send_mode,
            'email_to' => $offer->email_to,
            'email_subject' => $offer->email_subject,
            'email_message' => $offer->email_message,
            'status' => $offer->status,
            'result' => $offer->result,
            'compensation_components' => $offer->compensationComponents
                ->map(
                    fn ($item) => [
                        'component_name' => $item->component_name,
                        'annual_amount' => $item->annual_amount,
                        'monthly_amount' => $item->monthly_amount,
                        'is_taxable' => (bool) $item->is_taxable,
                    ]
                )
                ->sortBy('component_name')
                ->values()
                ->toArray(),
            'attachments' => $offer->attachments
                ->map(
                    fn ($item) => [
                        'file_name' => $item->file_name,
                        'file_type' => $item->file_type,
                        'file_size' => $item->file_size,
                    ]
                )
                ->sortBy('file_name')
                ->values()
                ->toArray(),
        ];
    }

    private function getOfferAuditChangedFields(
        array $oldData,
        array $newData
    ): array {
        $changedFields = [];

        $fields = array_unique(
            array_merge(
                array_keys($oldData),
                array_keys($newData)
            )
        );

        foreach ($fields as $field) {
            $oldValue = $oldData[$field] ?? null;
            $newValue = $newData[$field] ?? null;

            if ($oldValue !== $newValue) {
                $changedFields[$field] = [
                    'old' => $oldValue,
                    'new' => $newValue,
                ];
            }
        }

        return $changedFields;
    }

    private function normalizeComponents(
        Request $request
    ): void {
        $components =
            $request->input('components');

        if (is_string($components)) {
            $decoded =
                json_decode(
                    $components,
                    true
                );

            if (
                json_last_error() ===
                JSON_ERROR_NONE
            ) {
                $request->merge([
                    'components' => $decoded,
                ]);
            }
        }
    }

    private function normalizeRemoveAttachmentIds(
        Request $request
    ): void {
        $ids =
            $request->input(
                'remove_attachment_ids'
            );

        if (is_string($ids)) {
            $decoded =
                json_decode(
                    $ids,
                    true
                );

            if (
                json_last_error() ===
                JSON_ERROR_NONE
            ) {
                $request->merge([
                    'remove_attachment_ids' => $decoded,
                ]);
            }
        }
    }

    private function resolveCandidateContext(
        ?CandidatePipelineMapping $mapping
    ): array {
        if (! $mapping) {
            return [];
        }

        if (
            $mapping->candidate_source ===
            'ats_candidate'
        ) {
            return [
                'name' => $mapping
                    ->candidate?->full_name,

                'email' => $mapping
                    ->candidate?->email,

                'mobile_number' => trim(
                    ($mapping
                        ->candidate
                        ?->mobile_country_code
                        ?? '')
                    .
                    ' '
                    .
                    ($mapping
                        ->candidate
                        ?->mobile_number
                        ?? '')
                ),
            ];
        }

        try {
            $response =
                Http::connectTimeout(5)
                    ->timeout(15)
                    ->withHeaders([
                        'authkey' => env(
                            'WORKASSIST_ATS_AUTH_KEY'
                        ),

                        'Accept' => 'application/json',
                    ])
                    ->post(
                        rtrim(
                            env(
                                'WORKASSIST_API_URL',
                                'https://dev-api.workassist.tech'
                            ),
                            '/'
                        )
                        .
                        '/api/v1/ats/job-seekers-details',
                        [
                            'job_seeker_ids' => [
                                $mapping
                                    ->external_candidate_id,
                            ],
                        ]
                    );

            $candidate =
                collect(
                    $response->json(
                        'data',
                        []
                    )
                )->firstWhere(
                    'id',
                    $mapping
                        ->external_candidate_id
                );

            return [
                'name' => data_get(
                    $candidate,
                    'full_name'
                ),

                'email' => data_get(
                    $candidate,
                    'email'
                ),

                'mobile_number' => trim(
                    (
                        data_get(
                            $candidate,
                            'country_code'
                        )
                        ??
                        data_get(
                            $candidate,
                            'mobile_country_code'
                        )
                        ??
                        ''
                    )
                    .
                    ' '
                    .
                    (
                        data_get(
                            $candidate,
                            'mobile_number'
                        )
                        ??
                        ''
                    )
                ),
            ];

        } catch (Exception $e) {
            return [
                'name' => null,
                'email' => null,
                'mobile_number' => null,
            ];
        }
    }

    private function resolveJobContext(
        ?CandidatePipelineMapping $mapping
    ): array {
        if (! $mapping) {
            return [];
        }

        if (
            $mapping->job_source !==
            'workassist_job'
        ) {
            $job = $mapping->job;

            if ($job) {
                $job->loadMissing(
                    'jobLocation'
                );
            }

            return [
                'job_title' => $job?->job_title,

                'department' => null,

                'requisition_id' => $job?->slug,

                'location' => collect(
                    $job?->jobLocation
                    ?? []
                )
                    ->pluck(
                        'city_name'
                    )
                    ->filter()
                    ->unique()
                    ->implode(', '),
            ];
        }

        try {
            $response =
                Http::connectTimeout(5)
                    ->timeout(15)
                    ->withHeaders([
                        'authkey' => env(
                            'WORKASSIST_ATS_AUTH_KEY'
                        ),

                        'Accept' => 'application/json',
                    ])
                    ->post(
                        rtrim(
                            env(
                                'WORKASSIST_API_URL',
                                'https://dev-api.workassist.tech'
                            ),
                            '/'
                        )
                        .
                        '/api/v1/ats/recruiter/jobs',
                        [
                            'external_job_ids' => [
                                (int)
                                $mapping
                                    ->external_job_id,
                            ],

                            'per_page' => 1,
                            'page' => 1,
                        ]
                    );

            $jobs =
                data_get(
                    $response->json(),
                    'data.jobs.data',
                    []
                );

            $job =
                collect($jobs)
                    ->first(
                        function ($item) use ($mapping) {
                            return (int) (
                                $item[
                                    'external_job_id'
                                ]
                                ??
                                $item[
                                    'workassist_job_id'
                                ]
                                ??
                                $item['id']
                                ??
                                0
                            )
                            ===
                            (int)
                            $mapping
                                ->external_job_id;
                        }
                    );

            return [
                'job_title' => data_get(
                    $job,
                    'job_title'
                ),

                'department' => data_get(
                    $job,
                    'department'
                ),

                'requisition_id' => data_get(
                    $job,
                    'slug'
                ),

                'location' => $this
                    ->extractJobLocation(
                        $job
                    ),
            ];

        } catch (Exception $e) {
            return [
                'job_title' => null,
                'department' => null,
                'requisition_id' => null,
                'location' => null,
            ];
        }
    }

    private function extractJobLocation(
        mixed $job
    ): ?string {
        foreach (
            [
                data_get(
                    $job,
                    'location'
                ),

                data_get(
                    $job,
                    'locations'
                ),

                data_get(
                    $job,
                    'job_location'
                ),
            ] as $value
        ) {
            if (
                is_string($value)
                &&
                trim($value) !== ''
            ) {
                return trim($value);
            }

            if (is_array($value)) {
                $location =
                    collect($value)
                        ->map(
                            function ($item) {
                                if (
                                    is_string(
                                        $item
                                    )
                                ) {
                                    return trim(
                                        $item
                                    );
                                }

                                if (
                                    is_array(
                                        $item
                                    )
                                ) {
                                    return
                                        $item[
                                            'city_name'
                                        ]
                                        ??
                                        $item[
                                            'name'
                                        ]
                                        ??
                                        $item[
                                            'location'
                                        ]
                                        ??
                                        null;
                                }

                                return null;
                            }
                        )
                        ->filter()
                        ->unique()
                        ->implode(', ');

                if ($location !== '') {
                    return $location;
                }
            }
        }

        return null;
    }
private function applyOfferMappingVisibility($query, ?User $user)
{
    if (! $user || ! $user->organization_id) {
        return $query->whereRaw('1 = 0');
    }

    $organizationId = (int) $user->organization_id;
    $userId = (int) $user->id;

    $query->whereHas('pipeline', function ($pipelineQuery) use ($organizationId) {
        $pipelineQuery->where('organization_id', $organizationId);
    });

    if (! $user->hasRole('super-admin')) {

        $query->where(function ($visibilityQuery) use ($userId, $organizationId) {

            // Own ATS jobs.
            $visibilityQuery->where(function ($ownJobQuery) use ($userId) {

                $ownJobQuery->whereIn('job_source', [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ])->whereHas('job', function ($jobQuery) use ($userId) {
                    $jobQuery->where('recruiter_id', $userId);
                });

            })

            // CVs sourced by the logged-in user.
            ->orWhereHas(
                'atsApplication',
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

private function applyOfferVisibility($query, ?User $user)
{
    return $query->whereHas(
        'pipelineMapping',
        function ($mappingQuery) use ($user) {
            $this->applyOfferMappingVisibility(
                $mappingQuery,
                $user
            );
        }
    );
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
