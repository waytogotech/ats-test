<?php

namespace App\Http\Controllers\Api\Offer;

use App\Http\Controllers\Controller;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Job\JobBasicDetail;
use App\Models\Offer\AtsOffer;
use App\Models\Offer\AtsOfferAttachment;
use App\Models\Offer\AtsOfferCompensationComponent;
use App\Models\Offer\AtsOfferLetterTemplate;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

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
                'search' =>
                    'nullable|string|max:255',

                'status' =>
                    'nullable|in:draft,sent',

                /*
                |--------------------------------------------------------------------------
                | Support both result & results
                |--------------------------------------------------------------------------
                */

                'result' =>
                    'nullable|in:pending,accepted,declined,withdrawn,expired',

                'results' =>
                    'nullable|in:pending,accepted,declined,withdrawn,expired',

                'pipeline_id' =>
                    'nullable|integer',

                /*
                |--------------------------------------------------------------------------
                | Actual Listing Filters
                |--------------------------------------------------------------------------
                */

                'job' =>
                    'nullable|string|max:255',

                'location' =>
                    'nullable|string|max:255',

                'owner_id' =>
                    'nullable|integer',

                'from_date' =>
                    'nullable|date',

                'to_date' =>
                    'nullable|date|after_or_equal:from_date',

                /*
                |--------------------------------------------------------------------------
                | Master Data Searches
                |--------------------------------------------------------------------------
                */

                'job_search' =>
                    'nullable|string|max:255',

                'location_search' =>
                    'nullable|string|max:255',

                'owner_search' =>
                    'nullable|string|max:255',

                'pipeline_search' =>
                    'nullable|string|max:255',

                /*
                |--------------------------------------------------------------------------
                | Sorting + Pagination
                |--------------------------------------------------------------------------
                */

                'sort_by' =>
                    'nullable|in:new_to_old,old_to_new,a_to_z,z_to_a',

                'page' =>
                    'nullable|integer|min:1',

                'per_page' =>
                    'nullable|integer|min:1|max:100',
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

        $query =
            AtsOffer::query()
                ->with([
                    'pipelineMapping.candidate.professionalDetail',
                    'pipelineMapping.job',
                    'pipelineMapping.pipeline',

                    'offerLetterTemplate:id,name',

                    'creator:id,first_name,last_name,email,mobile_number',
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
                $request->status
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
                    function ($offer)
                    use (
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
                                    'workassist_' .
                                    $mapping->external_candidate_id;

                            } else {

                                $candidateCacheKey =
                                    'ats_' .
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
                                    'workassist_' .
                                    $mapping->external_job_id;

                            } else {

                                $jobCacheKey =
                                    'ats_' .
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
                                'id' =>
                                    $offer
                                        ->creator
                                        ->id,

                                'name' =>
                                    $ownerName !== ''
                                        ? $ownerName
                                        : null,

                                'email' =>
                                    $offer
                                        ->creator
                                        ->email,

                                'mobile_number' =>
                                    $offer
                                        ->creator
                                        ->mobile_number,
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
                                'id' =>
                                    $mapping
                                        ->pipeline
                                        ->id,

                                'name' =>
                                    $mapping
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
                                'date' =>
                                    $expiryDate
                                        ->format('Y-m-d'),

                                'days_remaining' =>
                                    $daysRemaining,

                                'is_expired' =>
                                    $daysRemaining < 0,
                            ];
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | Offer Display ID
                        |--------------------------------------------------------------------------
                        */

                        $offerDisplayId =
                            'OFF-' .
                            str_pad(
                                $offer->id,
                                4,
                                '0',
                                STR_PAD_LEFT
                            );

                        return [

                            'id' =>
                                $offer->id,

                            'offer_id' =>
                                $offerDisplayId,

                            'offer_title' =>
                                $job['job_title']
                                ?? null,

                            /*
                            |--------------------------------------------------------------------------
                            | Candidate
                            |--------------------------------------------------------------------------
                            */

                            'candidate' => [
                                'name' =>
                                    $candidate['name']
                                    ?? null,

                                'email' =>
                                    $candidate['email']
                                    ?? null,

                                'mobile_number' =>
                                    $candidate['mobile_number']
                                    ?? null,

                                'profile_image' =>
                                    $candidate['profile_image']
                                    ?? null,
                            ],

                            /*
                            |--------------------------------------------------------------------------
                            | Job
                            |--------------------------------------------------------------------------
                            */

                            'job' => [
                                'job_title' =>
                                    $job['job_title']
                                    ?? null,

                                'requisition_id' =>
                                    $job['requisition_id']
                                    ?? null,

                                'location' =>
                                    $finalLocation,

                                'department' =>
                                    $finalDepartment,
                            ],

                            /*
                            |--------------------------------------------------------------------------
                            | Pipeline
                            |--------------------------------------------------------------------------
                            */

                            'pipeline' =>
                                $pipeline,

                            /*
                            |--------------------------------------------------------------------------
                            | Status / Result
                            |--------------------------------------------------------------------------
                            */

                            'status' =>
                                $offer->status,

                            'result' =>
                                $offer->result,

                            /*
                            |--------------------------------------------------------------------------
                            | CTC
                            |--------------------------------------------------------------------------
                            */

                            'offered_ctc' => [
                                'currency' =>
                                    $offer->currency,

                                'annual_ctc' =>
                                    $offer->annual_ctc,

                                'monthly_ctc' =>
                                    $offer->monthly_ctc,

                                'payment_frequency' =>
                                    $offer->payment_frequency,
                            ],

                            /*
                            |--------------------------------------------------------------------------
                            | Dates
                            |--------------------------------------------------------------------------
                            */

                            'offered_on' =>
                                $offer
                                    ->created_at
                                    ?->format('Y-m-d'),

                            'employment_start_date' =>
                                $offer
                                    ->employment_start_date
                                    ?->format('Y-m-d'),

                            'expiry' =>
                                $expiry,

                            /*
                            |--------------------------------------------------------------------------
                            | Owner
                            |--------------------------------------------------------------------------
                            */

                            'offer_owner' =>
                                $owner,

                            /*
                            |--------------------------------------------------------------------------
                            | Basic Details
                            |--------------------------------------------------------------------------
                            */

                            'basic_details' => [
                                'legal_entity' =>
                                    $offer->legal_entity,

                                'employment_type' =>
                                    $offer->employment_type,

                                'work_location' =>
                                    $offer->work_location,

                                'work_model' =>
                                    $offer->work_model,

                                'probation_period' =>
                                    $offer->probation_period,

                                'notice_period_days' =>
                                    $offer->notice_period_days,

                                'reporting_manager_name' =>
                                    $offer
                                        ->reporting_manager_name,

                                'cost_center' =>
                                    $offer->cost_center,

                                'department' =>
                                    $offer->department,
                            ],

                            /*
                            |--------------------------------------------------------------------------
                            | Template
                            |--------------------------------------------------------------------------
                            */

                            'offer_letter_template' =>
                                $offer->offerLetterTemplate
                                    ? [
                                        'id' =>
                                            $offer
                                                ->offerLetterTemplate
                                                ->id,

                                        'name' =>
                                            $offer
                                                ->offerLetterTemplate
                                                ->name,
                                    ]
                                    : null,

                            /*
                            |--------------------------------------------------------------------------
                            | Internal Fields
                            |--------------------------------------------------------------------------
                            */

                            '_created_at' =>
                                $offer->created_at,

                            '_candidate_name' =>
                                mb_strtolower(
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

        $jobsMaster =
            $masterBase
                ->map(
                    function ($row) {

                        return [
                            'job_title' =>
                                $row['job']['job_title']
                                ?? null,

                            'requisition_id' =>
                                $row['job']['requisition_id']
                                ?? null,
                        ];
                    }
                )
                ->filter(
                    fn ($job) =>
                        ! empty(
                            $job['job_title']
                        )
                )
                ->unique(
                    fn ($job) =>
                        mb_strtolower(
                            trim(
                                (string)
                                $job['job_title']
                            )
                        )
                )
                ->sortBy(
                    fn ($job) =>
                        mb_strtolower(
                            (string) (
                                $job['job_title']
                                ?? ''
                            )
                        )
                )
                ->values();

        /*
        |--------------------------------------------------------------------------
        | Locations Master
        |--------------------------------------------------------------------------
        */

        $locationsMaster =
            $masterBase
                ->map(
                    function ($row) {

                        return
                            $row['job']['location']
                            ??
                            $row[
                                'basic_details'
                            ][
                                'work_location'
                            ]
                            ??
                            null;
                    }
                )
                ->filter()
                ->map(
                    fn ($location) =>
                        trim(
                            (string) $location
                        )
                )
                ->filter()
                ->unique(
                    fn ($location) =>
                        mb_strtolower(
                            $location
                        )
                )
                ->sort(
                    SORT_NATURAL |
                    SORT_FLAG_CASE
                )
                ->values();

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
                    fn ($owner) =>
                        ! empty(
                            $owner['id']
                        )
                )
                ->unique('id')
                ->sortBy(
                    fn ($owner) =>
                        mb_strtolower(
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
                    fn ($pipeline) =>
                        ! empty(
                            $pipeline['id']
                        )
                )
                ->unique('id')
                ->sortBy(
                    fn ($pipeline) =>
                        mb_strtolower(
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
                        function ($job)
                        use ($jobSearchLower) {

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
                        function ($location)
                        use ($locationSearchLower) {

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
                        function ($owner)
                        use ($ownerSearchLower) {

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
                        function ($pipeline)
                        use ($pipelineSearchLower) {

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
                        function ($row)
                        use ($searchLower) {

                            $searchableValues = [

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
                                $searchableValues
                                as $value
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
                        function ($row)
                        use ($jobFilterLower) {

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
                        function ($row)
                        use ($locationFilterLower) {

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
            new \Illuminate\Pagination\LengthAwarePaginator(
                $currentPageItems,
                $total,
                $perPage,
                $page,
                [
                    'path' =>
                        $request->url(),

                    'query' =>
                        $request->query(),
                ]
            );

        /*
        |--------------------------------------------------------------------------
        | Summary
        |--------------------------------------------------------------------------
        */

        $summaryBase =
            AtsOffer::query();

        $summary = [

            'total_offers' =>
                (clone $summaryBase)
                    ->count(),

            'draft' =>
                (clone $summaryBase)
                    ->where(
                        'status',
                        'draft'
                    )
                    ->count(),

            'sent' =>
                (clone $summaryBase)
                    ->where(
                        'status',
                        'sent'
                    )
                    ->count(),

            'accepted' =>
                (clone $summaryBase)
                    ->where(
                        'result',
                        'accepted'
                    )
                    ->count(),

            'declined' =>
                (clone $summaryBase)
                    ->where(
                        'result',
                        'declined'
                    )
                    ->count(),

            'withdrawn' =>
                (clone $summaryBase)
                    ->where(
                        'result',
                        'withdrawn'
                    )
                    ->count(),

            'expired' =>
                (clone $summaryBase)
                    ->where(
                        'result',
                        'expired'
                    )
                    ->count(),
        ];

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
                    'summary' =>
                        $summary,

                    'master_data' => [

                        'status' => [
                            'draft',
                            'sent',
                        ],

                        'results' => [
                            'pending',
                            'accepted',
                            'declined',
                            'withdrawn',
                            'expired',
                        ],

                        'jobs' =>
                            $jobsMaster,

                        'locations' =>
                            $locationsMaster,

                        'owners' =>
                            $ownersMaster,

                        'pipelines' =>
                            $pipelinesMaster,

                        'sort_options' => [

                            [
                                'value' =>
                                    'new_to_old',

                                'label' =>
                                    'Newest to Oldest',
                            ],

                            [
                                'value' =>
                                    'old_to_new',

                                'label' =>
                                    'Oldest to Newest',
                            ],

                            [
                                'value' =>
                                    'a_to_z',

                                'label' =>
                                    'Candidate A to Z',
                            ],

                            [
                                'value' =>
                                    'z_to_a',

                                'label' =>
                                    'Candidate Z to A',
                            ],
                        ],
                    ],

                    'offers' =>
                        $paginator->items(),

                    'pagination' => [

                        'current_page' =>
                            $paginator
                                ->currentPage(),

                        'per_page' =>
                            $paginator
                                ->perPage(),

                        'total' =>
                            $paginator
                                ->total(),

                        'last_page' =>
                            $paginator
                                ->lastPage(),

                        'from' =>
                            $paginator
                                ->firstItem(),

                        'to' =>
                            $paginator
                                ->lastItem(),

                        'next_page_url' =>
                            $paginator
                                ->nextPageUrl(),

                        'prev_page_url' =>
                            $paginator
                                ->previousPageUrl(),
                    ],
                ]
            ),
            200
        );

    } catch (\Throwable $e) {

        Log::error(
            'Offer listing error: ' .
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
                'Oops! Something went wrong. Please try again later.',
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
    public function createContext(Request $request, $mappingId)
    {
        try {
            $mapping = CandidatePipelineMapping::with([
                'candidate',
                'candidate.professionalDetail',
                'job',
            ])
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
                        'candidate' =>
                            $this->resolveCandidateContext($mapping),

                        'job' =>
                            $this->resolveJobContext($mapping),
                    ]
                ),
                200
            );

        } catch (Exception $e) {
            Log::error(
                'Offer context error: ' . $e->getMessage()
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
    public function save(Request $request)
    {
        $this->normalizeComponents($request);
        $this->normalizeRemoveAttachmentIds($request);

        $validator = Validator::make(
            $request->all(),
            [
                'offer_id' =>
                    'nullable|integer|exists:ats_offers,id',

                'candidate_pipeline_mapping_id' =>
                    'required_without:offer_id|nullable|integer|exists:ats_candidate_pipeline_mappings,id',

                'legal_entity' =>
                    'nullable|string|max:255',

                'employment_type' =>
                    'required|in:full_time,part_time,contract,internship,consultant,temporary,other',

                'work_location' =>
                    'required|string|max:500',

                'work_model' =>
                    'nullable|in:onsite,hybrid,remote',

                'employment_start_date' =>
                    'required|date',

                'probation_period' =>
                    'nullable|string|max:100',

                'notice_period_days' =>
                    'nullable|integer|min:0|max:3650',

                'offer_expiry_date' =>
                    'required|date',

                'reporting_manager_name' =>
                    'nullable|string|max:255',

                'cost_center' =>
                    'nullable|string|max:255',

                'department' =>
                    'nullable|string|max:255',

                'currency' =>
                    'required|string|max:10',

                'annual_ctc' =>
                    'required|numeric|min:0|max:999999999999.99',

                'monthly_ctc' =>
                    'required|numeric|min:0|max:999999999999.99',

                'payment_frequency' =>
                    'required|in:monthly,weekly,bi_weekly,quarterly,annual,other',

                'components' =>
                    'required|array|min:1',

                'components.*.component_name' =>
                    'required|string|max:255',

                'components.*.annual_amount' =>
                    'required|numeric|min:0|max:999999999999.99',

                'components.*.monthly_amount' =>
                    'required|numeric|min:0|max:999999999999.99',

                'components.*.is_taxable' =>
                    'required|boolean',

                'offer_letter_template_id' =>
                    'required|integer|exists:ats_offer_letter_templates,id',

                'attachments' =>
                    'nullable|array',

                'attachments.*' =>
                    'file|mimes:pdf,doc,docx|max:10240',

                'remove_attachment_ids' =>
                    'nullable|array',

                'remove_attachment_ids.*' =>
                    'integer',

                'send_mode' =>
                    'required|in:email_to_candidate,share_offer_link,download_offer',

                'email_to' =>
                    'required_if:send_mode,email_to_candidate|nullable|email|max:255',

                'email_subject' =>
                    'required_if:send_mode,email_to_candidate|nullable|string|max:255',

                'email_message' =>
                    'required_if:send_mode,email_to_candidate|nullable|string|max:5000',

                'action' =>
                    'nullable|in:save_draft,send_offer',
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
                    ->lockForUpdate()
                    ->first()
                : new AtsOffer();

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

            $offer->email_subject =
                $request->send_mode ===
                'email_to_candidate'
                    ? $request->email_subject
                    : null;

            $offer->email_message =
                $request->send_mode ===
                'email_to_candidate'
                    ? $request->email_message
                    : null;

            $offer->status =
                $request->input(
                    'action',
                    'save_draft'
                ) === 'send_offer'
                    ? 'sent'
                    : 'draft';

            if (! $offer->result) {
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
                $request->components
                as $component
            ) {
                AtsOfferCompensationComponent::create([
                    'offer_id' =>
                        $offer->id,

                    'component_name' =>
                        trim(
                            $component[
                                'component_name'
                            ]
                        ),

                    'annual_amount' =>
                        $component[
                            'annual_amount'
                        ],

                    'monthly_amount' =>
                        $component[
                            'monthly_amount'
                        ],

                    'is_taxable' =>
                        (bool)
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
        $request->file('attachments')
        as $file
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
                'offers/' .
                $offer->id .
                '/attachments',
                'public'
            );

        AtsOfferAttachment::create([
            'offer_id' =>
                $offer->id,

            'file_name' =>
                $originalName,

            'file_path' =>
                $path,

            'file_type' =>
                $file->getClientMimeType(),

            'file_size' =>
                $file->getSize(),
        ]);
    }
}

            DB::commit();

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

        } catch (Exception $e) {
            DB::rollBack();

            Log::error(
                'Offer save error: ' .
                $e->getMessage(),
                [
                    'line' =>
                        $e->getLine(),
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

    /*
    |--------------------------------------------------------------------------
    | Single Offer GET
    |--------------------------------------------------------------------------
    */
    public function show(Request $request, $id)
    {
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

        return response()->json(
            data_res(
                200,
                'Offer fetched successfully.',
                $this->formatOffer($offer->id)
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
        $validator = Validator::make(
            $request->all(),
            [
                'status' =>
                    'required|in:draft,sent',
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

            $offer->status = $request->status;
            $offer->save();

            return response()->json(
                data_res(
                    200,
                    'Offer status updated successfully.',
                    $this->formatOffer($offer->id)
                ),
                200
            );

        } catch (\Throwable $e) {
            Log::error(
                'Offer status update error: ' . $e->getMessage(),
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
                'result' =>
                    'required|in:pending,accepted,declined,withdrawn,expired',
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

            $offer->result = $request->result;
            $offer->save();

            return response()->json(
                data_res(
                    200,
                    'Offer result updated successfully.',
                    $this->formatOffer($offer->id)
                ),
                200
            );

        } catch (\Throwable $e) {
            Log::error(
                'Offer result update error: ' . $e->getMessage(),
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
            $offer = AtsOffer::with('attachments')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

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

            foreach (
                $offer->attachments
                as $attachment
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

            DB::commit();

            return response()->json(
                data_res(
                    200,
                    'Offer deleted successfully.',
                    null
                ),
                200
            );

        } catch (Exception $e) {
            DB::rollBack();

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

        $offer = AtsOffer::with([
            'pipelineMapping.candidate.professionalDetail',
            'pipelineMapping.job',
            'compensationComponents',
            'attachments',
            'offerLetterTemplate',

            'creator:id,first_name,last_name,email,mobile_number',
        ])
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

        $letterPreview =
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
                            'id' =>
                                $component->id,

                            'component_name' =>
                                $component
                                    ->component_name,

                            'annual_amount' =>
                                $component
                                    ->annual_amount,

                            'monthly_amount' =>
                                $component
                                    ->monthly_amount,

                            'is_taxable' =>
                                (bool)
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
                            'id' =>
                                $attachment->id,

                            'file_name' =>
                                $attachment
                                    ->file_name,

                            'file_url' =>
                                $attachment
                                    ->file_path
                                    ? asset(
                                        'storage/' .
                                        $attachment
                                            ->file_path
                                    )
                                    : null,

                            'file_type' =>
                                $attachment
                                    ->file_type,

                            'file_size' =>
                                $attachment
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
                'id' =>
                    $offer->creator->id,

                'first_name' =>
                    $offer->creator->first_name,

                'last_name' =>
                    $offer->creator->last_name,

                'full_name' =>
                    $creatorFullName !== ''
                        ? $creatorFullName
                        : null,

                'email' =>
                    $offer->creator->email,

                'mobile_number' =>
                    $offer->creator
                        ->mobile_number,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'Offer preview fetched successfully.',
                [
                    'offer_id' =>
                        $offer->id,

                    /*
                    |--------------------------------------------------------------------------
                    | Candidate
                    |--------------------------------------------------------------------------
                    */

                    'candidate' => [
                        'name' =>
                            $candidate['name']
                            ?? null,

                        'email' =>
                            $candidate['email']
                            ?? null,

                        'mobile_number' =>
                            $candidate['mobile_number']
                            ?? null,
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Job
                    |--------------------------------------------------------------------------
                    */

                    'job' => [
                        'job_title' =>
                            $job['job_title']
                            ?? null,

                        'department' =>
                            $job['department']
                            ?? null,

                        'requisition_id' =>
                            $job['requisition_id']
                            ?? null,

                        'location' =>
                            $job['location']
                            ?? null,
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Complete Saved Offer Information
                    |--------------------------------------------------------------------------
                    */

                    'offer_details' => [
                        'id' =>
                            $offer->id,

                        'candidate_pipeline_mapping_id' =>
                            $offer
                                ->candidate_pipeline_mapping_id,

                        /*
                        |--------------------------------------------------------------------------
                        | Created By
                        |--------------------------------------------------------------------------
                        */

                        'created_by' =>
                            $offer->created_by,

                        'creator' =>
                            $creator,

                        /*
                        |--------------------------------------------------------------------------
                        | Employment Details
                        |--------------------------------------------------------------------------
                        */

                        'legal_entity' =>
                            $offer->legal_entity,

                        'employment_type' =>
                            $offer->employment_type,

                        'work_location' =>
                            $offer->work_location,

                        'work_model' =>
                            $offer->work_model,

                        'employment_start_date' =>
                            $offer
                                ->employment_start_date
                                ?->format('Y-m-d'),

                        'probation_period' =>
                            $offer->probation_period,

                        'notice_period_days' =>
                            $offer
                                ->notice_period_days,

                        'offer_expiry_date' =>
                            $offer
                                ->offer_expiry_date
                                ?->format('Y-m-d'),

                        /*
                        |--------------------------------------------------------------------------
                        | Reporting & Organization
                        |--------------------------------------------------------------------------
                        */

                        'reporting_manager_name' =>
                            $offer
                                ->reporting_manager_name,

                        'cost_center' =>
                            $offer->cost_center,

                        'department' =>
                            $offer->department,

                        /*
                        |--------------------------------------------------------------------------
                        | Compensation
                        |--------------------------------------------------------------------------
                        */

                        'currency' =>
                            $offer->currency,

                        'annual_ctc' =>
                            $offer->annual_ctc,

                        'monthly_ctc' =>
                            $offer->monthly_ctc,

                        'payment_frequency' =>
                            $offer
                                ->payment_frequency,

                        /*
                        |--------------------------------------------------------------------------
                        | Offer Letter
                        |--------------------------------------------------------------------------
                        */

                        'offer_letter_template_id' =>
                            $offer
                                ->offer_letter_template_id,

                        /*
                        |--------------------------------------------------------------------------
                        | Delivery
                        |--------------------------------------------------------------------------
                        */

                        'send_mode' =>
                            $offer->send_mode,

                        'email_to' =>
                            $offer->email_to,

                        'email_subject' =>
                            $offer->email_subject,

                        'email_message' =>
                            $offer->email_message,

                        /*
                        |--------------------------------------------------------------------------
                        | Status
                        |--------------------------------------------------------------------------
                        */

                        'status' =>
                            $offer->status,

                        'result' =>
                            $offer->result,

                        'created_at' =>
                            $offer->created_at,

                        'updated_at' =>
                            $offer->updated_at,
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Offer Letter Template
                    |--------------------------------------------------------------------------
                    */

                    'offer_letter_template' =>
                        $offer->offerLetterTemplate
                            ? [
                                'id' =>
                                    $offer
                                        ->offerLetterTemplate
                                        ->id,

                                'name' =>
                                    $offer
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
                        'candidate_name' =>
                            $candidateName,

                        'job_title' =>
                            $jobTitle,

                        'annual_ctc' =>
                            $offer->annual_ctc,

                        'start_date' =>
                            $offer
                                ->employment_start_date
                                ?->format('Y-m-d'),

                        'reporting_manager' =>
                            $offer
                                ->reporting_manager_name,

                        'work_location' =>
                            $offer
                                ->work_location,
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Generated Letter Preview
                    |--------------------------------------------------------------------------
                    */

                    'letter_preview' =>
                        $letterPreview,

                    /*
                    |--------------------------------------------------------------------------
                    | Compensation Components
                    |--------------------------------------------------------------------------
                    */

                    'compensation_components' =>
                        $compensationComponents,

                    /*
                    |--------------------------------------------------------------------------
                    | Attachments
                    |--------------------------------------------------------------------------
                    */

                    'attachments' =>
                        $attachments,
                ]
            ),
            200
        );

    } catch (\Throwable $e) {

        Log::error(
            'Offer preview error: ' .
            $e->getMessage(),
            [
                'offer_id' =>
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
                'Oops! Something went wrong. Please try again later.',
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

    public function storeTemplate(Request $request)
    {
        $validator = Validator::make(
            $request->all(),
            [
                'name' =>
                    'required|string|max:255',

                'content' =>
                    'required|string',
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
                'name' =>
                    $request->name,

                'content' =>
                    $request->content,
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
                'name' =>
                    'required|string|max:255',

                'content' =>
                    'required|string',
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
            'name' =>
                $request->name,

            'content' =>
                $request->content,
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
            'id' =>
                $offer->id,

            'candidate_pipeline_mapping_id' =>
                $offer
                    ->candidate_pipeline_mapping_id,

            'created_by' =>
                $offer->created_by,

            'candidate' =>
                $candidate,

            'job' =>
                $job,

            'legal_entity' =>
                $offer->legal_entity,

            'employment_type' =>
                $offer->employment_type,

            'work_location' =>
                $offer->work_location,

            'work_model' =>
                $offer->work_model,

            'employment_start_date' =>
                optional(
                    $offer->employment_start_date
                )->format('Y-m-d'),

            'probation_period' =>
                $offer->probation_period,

            'notice_period_days' =>
                $offer->notice_period_days,

            'offer_expiry_date' =>
                optional(
                    $offer->offer_expiry_date
                )->format('Y-m-d'),

            'reporting_manager_name' =>
                $offer
                    ->reporting_manager_name,

            'cost_center' =>
                $offer->cost_center,

            'department' =>
                $offer->department,

            'currency' =>
                $offer->currency,

            'annual_ctc' =>
                $offer->annual_ctc,

            'monthly_ctc' =>
                $offer->monthly_ctc,

            'payment_frequency' =>
                $offer
                    ->payment_frequency,

            'compensation_components' =>
                $offer
                    ->compensationComponents
                    ->map(
                        fn ($item) => [
                            'id' =>
                                $item->id,

                            'component_name' =>
                                $item
                                    ->component_name,

                            'annual_amount' =>
                                $item
                                    ->annual_amount,

                            'monthly_amount' =>
                                $item
                                    ->monthly_amount,

                            'is_taxable' =>
                                (bool)
                                $item
                                    ->is_taxable,
                        ]
                    )
                    ->values(),

            'offer_letter_template' => [
                'id' =>
                    $offer
                        ->offerLetterTemplate?->id,

                'name' =>
                    $offer
                        ->offerLetterTemplate?->name,

                'content' =>
                    $offer
                        ->offerLetterTemplate?->content,
            ],

            'attachments' =>
                $offer
                    ->attachments
                    ->map(
                        fn ($item) => [
                            'id' =>
                                $item->id,

                            'file_name' =>
                                $item->file_name,

                            'file_url' =>
                                asset(
                                    'storage/' .
                                    $item->file_path
                                ),

                            'file_type' =>
                                $item->file_type,

                            'file_size' =>
                                $item->file_size,
                        ]
                    )
                    ->values(),

            'send_mode' =>
                $offer->send_mode,

            'email_to' =>
                $offer->email_to,

            'email_subject' =>
                $offer->email_subject,

            'email_message' =>
                $offer->email_message,

            'status' =>
                $offer->status,

            'result' =>
                $offer->result,
        ];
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
                    'components' =>
                        $decoded,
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
                    'remove_attachment_ids' =>
                        $decoded,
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
                'name' =>
                    $mapping
                        ->candidate?->full_name,

                'email' =>
                    $mapping
                        ->candidate?->email,

                'mobile_number' =>
                    trim(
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
                        'authkey' =>
                            env(
                                'WORKASSIST_ATS_AUTH_KEY'
                            ),

                        'Accept' =>
                            'application/json',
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
                'name' =>
                    data_get(
                        $candidate,
                        'full_name'
                    ),

                'email' =>
                    data_get(
                        $candidate,
                        'email'
                    ),

                'mobile_number' =>
                    trim(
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
                'job_title' =>
                    $job?->job_title,

                'department' =>
                    null,

                'requisition_id' =>
                    $job?->slug,

                'location' =>
                    collect(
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
                        'authkey' =>
                            env(
                                'WORKASSIST_ATS_AUTH_KEY'
                            ),

                        'Accept' =>
                            'application/json',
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
                        function ($item)
                        use ($mapping) {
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
                'job_title' =>
                    data_get(
                        $job,
                        'job_title'
                    ),

                'department' =>
                    data_get(
                        $job,
                        'department'
                    ),

                'requisition_id' =>
                    data_get(
                        $job,
                        'slug'
                    ),

                'location' =>
                    $this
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
            ]
            as $value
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
}
