<?php

namespace App\Http\Controllers\Api\Corphive;

use App\Http\Controllers\Controller;
use App\Models\AtsCommon\AtsUserCorphiveMapping;
use App\Models\Corphive\AtsCorphiveJob;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Models\User;
use App\Models\AtsCommon\AtsCorphiveUserSyncState;
use App\Services\AtsNotificationService;
use Illuminate\Support\Facades\DB;

class CorphiveJobIntegrationController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Create / Update Corphive Job
    |--------------------------------------------------------------------------
    |
    | id absent  = create
    | id present = update
    |
    | IMPORTANT:
    | ats_corphive_jobs.id is sent to Corphive as ats_job_id.
    |--------------------------------------------------------------------------
    */
    

public function bulkCheckAndMapCorphiveUsers(Request $request)
{
    try {
        /*
        |--------------------------------------------------------------------------
        | Logged In ATS User
        |--------------------------------------------------------------------------
        */

        $loggedInUser = $request->user();

        if (! $loggedInUser) {
            return response()->json(
                data_res(401, 'Unauthenticated.', null),
                401
            );
        }

        $organizationId = $loggedInUser->organization_id ?? 1;

        $search = trim((string) $request->get('search', ''));

        $sortBy = $request->get('sort_by', 'old_to_new');

        if (! in_array($sortBy, [
            'old_to_new',
            'new_to_old',
            'a_to_z',
            'z_to_a',
        ], true)) {
            $sortBy = 'old_to_new';
        }

        /*
        |--------------------------------------------------------------------------
        | Sync State
        |--------------------------------------------------------------------------
        */

        $syncState = AtsCorphiveUserSyncState::firstOrCreate(
            [
                'organization_id' => $organizationId,
            ],
            [
                'last_processed_user_id' => 0,
            ]
        );

        $lastProcessedUserId = (int) $syncState->last_processed_user_id;

        /*
        |--------------------------------------------------------------------------
        | Next 50 ATS Users
        |--------------------------------------------------------------------------
        */

        $atsUsers = User::query()
            ->where('organization_id', $organizationId)
            ->where('id', '>', $lastProcessedUserId)
            ->orderBy('id')
            ->limit(50)
            ->get();

        if ($atsUsers->isEmpty() && $lastProcessedUserId > 0) {
            $syncState->update([
                'last_processed_user_id' => 0,
            ]);

            $lastProcessedUserId = 0;

            $atsUsers = User::query()
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->limit(50)
                ->get();
        }

        /*
        |--------------------------------------------------------------------------
        | Mapped Users List
        |--------------------------------------------------------------------------
        */

        $getMappedUsersList = function () use ($organizationId) {

            $mappedUsers = AtsUserCorphiveMapping::query()
                ->with([
                    'atsUser:id,first_name,last_name,email,mobile_number',
                ])
                ->where('organization_id', $organizationId)
                ->where('is_active', 1)
                ->whereNotNull('corphive_user_id')
                ->orderBy('ats_user_id')
                ->get();

            $corphiveUsersByAtsUserId = collect();

            if ($mappedUsers->isNotEmpty()) {
                try {
                    $corphiveBaseUrl = rtrim(
                        (string) config('services.corphive.base_url'),
                        '/'
                    );

                    $corphiveAuthKey = config(
                        'services.corphive.auth_key'
                    );

                    if (
                        $corphiveBaseUrl !== ''
                        && ! empty($corphiveAuthKey)
                    ) {
                        $mappedUsersPayload = $mappedUsers
                            ->map(function ($mapping) {
                                return [
                                    'ats_user_id' => (int) $mapping->ats_user_id,
                                    'email' => $mapping->atsUser->email
                                        ?? $mapping->corphive_email,
                                    'mobile_number' => $mapping->atsUser->mobile_number
                                        ?? $mapping->corphive_mobile,
                                ];
                            })
                            ->values()
                            ->all();

                        $mappedUsersResponse = Http::connectTimeout(8)
                            ->timeout(30)
                            ->retry(1, 500)
                            ->withHeaders([
                                'authkey' => trim((string) $corphiveAuthKey),
                                'Accept' => 'application/json',
                                'Content-Type' => 'application/json',
                            ])
                            ->post(
                                $corphiveBaseUrl
                                    . '/api/ats/corphive/users/bulk-lookup',
                                [
                                    'users' => $mappedUsersPayload,
                                ]
                            );

                        $mappedUsersResponseData = $mappedUsersResponse->json();

                        if (
                            $mappedUsersResponse->successful()
                            && is_array($mappedUsersResponseData)
                            && (int) ($mappedUsersResponseData['status'] ?? 0) === 200
                        ) {
                            $corphiveUsersByAtsUserId = collect(
                                data_get(
                                    $mappedUsersResponseData,
                                    'data.users',
                                    []
                                )
                            )->keyBy(
                                fn ($item) => (int) (
                                    $item['ats_user_id'] ?? 0
                                )
                            );
                        }
                    }
                } catch (\Throwable $e) {
                    Log::error(
                        'Corphive mapped users details fetch error: '
                            . $e->getMessage(),
                        [
                            'organization_id' => $organizationId,
                        ]
                    );
                }
            }

            return $mappedUsers
                ->map(function ($mapping) use ($corphiveUsersByAtsUserId) {

                    $corphiveUser = $corphiveUsersByAtsUserId->get(
                        (int) $mapping->ats_user_id
                    );

                    return [
                        'ats_user_id' => (int) $mapping->ats_user_id,

                        'ats_user_name' => trim(
                            ($mapping->atsUser->first_name ?? '')
                                . ' '
                                . ($mapping->atsUser->last_name ?? '')
                        ),

                        'ats_user_email' => $mapping->atsUser->email ?? null,

                        'status' => 'mapped',

                        'mapping_id' => $mapping->id,

                        'corphive_user_id' => (int) $mapping->corphive_user_id,

                        'corphive_user' => [
                            'first_name' => $corphiveUser['first_name'] ?? null,
                            'last_name' => $corphiveUser['last_name'] ?? null,
                            'email' => $corphiveUser['email']
                                ?? $mapping->corphive_email,
                            'mobile_number' => $corphiveUser['mobile_number']
                                ?? $mapping->corphive_mobile,
                            'user_status' => $corphiveUser['user_status']
                                ?? null,
                        ],
                    ];
                })
                ->unique('ats_user_id')
                ->values();
        };

        /*
        |--------------------------------------------------------------------------
        | Search and Sorting
        |--------------------------------------------------------------------------
        */

        $applyUserFilters = function ($users) use ($search, $sortBy) {

            $users = collect($users)
                ->unique('ats_user_id')
                ->values();

            if ($search !== '') {
                $searchValue = mb_strtolower($search);

                $users = $users->filter(function ($user) use ($searchValue) {

                    $atsUserName = mb_strtolower(
                        (string) ($user['ats_user_name'] ?? '')
                    );

                    $atsUserEmail = mb_strtolower(
                        (string) ($user['ats_user_email'] ?? '')
                    );

                    $corphiveFirstName = mb_strtolower(
                        (string) data_get(
                            $user,
                            'corphive_user.first_name',
                            ''
                        )
                    );

                    $corphiveLastName = mb_strtolower(
                        (string) data_get(
                            $user,
                            'corphive_user.last_name',
                            ''
                        )
                    );

                    $corphiveEmail = mb_strtolower(
                        (string) data_get(
                            $user,
                            'corphive_user.email',
                            ''
                        )
                    );

                    $corphiveFullName = trim(
                        $corphiveFirstName . ' ' . $corphiveLastName
                    );

                    return str_contains($atsUserName, $searchValue)
                        || str_contains($atsUserEmail, $searchValue)
                        || str_contains($corphiveFullName, $searchValue)
                        || str_contains($corphiveEmail, $searchValue);
                });
            }

            switch ($sortBy) {
                case 'new_to_old':
                    $users = $users->sortByDesc(
                        fn ($user) => (int) (
                            $user['ats_user_id'] ?? 0
                        )
                    );
                    break;

                case 'a_to_z':
                    $users = $users->sortBy(
                        fn ($user) => mb_strtolower(
                            (string) ($user['ats_user_name'] ?? '')
                        )
                    );
                    break;

                case 'z_to_a':
                    $users = $users->sortByDesc(
                        fn ($user) => mb_strtolower(
                            (string) ($user['ats_user_name'] ?? '')
                        )
                    );
                    break;

                case 'old_to_new':
                default:
                    $users = $users->sortBy(
                        fn ($user) => (int) (
                            $user['ats_user_id'] ?? 0
                        )
                    );
                    break;
            }

            return $users
                ->unique('ats_user_id')
                ->values();
        };

        /*
        |--------------------------------------------------------------------------
        | Nothing Left
        |--------------------------------------------------------------------------
        */

        if ($atsUsers->isEmpty()) {

            $totalAtsUsers = User::query()
                ->where('organization_id', $organizationId)
                ->count();

            $mappedTotal = AtsUserCorphiveMapping::query()
                ->where('organization_id', $organizationId)
                ->where('is_active', 1)
                ->count();

            return response()->json(
                data_res(
                    200,
                    'All ATS users have already been checked for Corphive mapping.',
                    [
                        'processed_this_request' => 0,
                        'mapped_this_request' => 0,
                        'not_found_this_request' => 0,
                        'conflicts_this_request' => 0,
                        'remaining_unchecked' => 0,
                        'has_more' => false,

                        'summary' => [
                            'total_ats_users' => $totalAtsUsers,
                            'mapped' => $mappedTotal,
                        ],

                        'users' => $applyUserFilters(
                            $getMappedUsersList()
                        ),
                    ]
                ),
                200
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Payload For Corphive
        |--------------------------------------------------------------------------
        */

        $usersPayload = $atsUsers
            ->map(function ($atsUser) {

                $mobileNumber = $atsUser->mobile_number
                    ?? $atsUser->mobile
                    ?? null;

                return [
                    'ats_user_id' => (int) $atsUser->id,
                    'email' => $atsUser->email,
                    'mobile_number' => $mobileNumber,
                ];
            })
            ->values()
            ->all();

        /*
        |--------------------------------------------------------------------------
        | Corphive Config
        |--------------------------------------------------------------------------
        */

        $corphiveBaseUrl = rtrim(
            (string) config('services.corphive.base_url'),
            '/'
        );

        $corphiveAuthKey = config(
            'services.corphive.auth_key'
        );

        if (
            $corphiveBaseUrl === ''
            || empty($corphiveAuthKey)
        ) {
            return response()->json(
                data_res(
                    500,
                    'Corphive API configuration is missing.',
                    null
                ),
                500
            );
        }

        $lookupUrl = $corphiveBaseUrl
            . '/api/ats/corphive/users/bulk-lookup';

        /*
        |--------------------------------------------------------------------------
        | Corphive Request
        |--------------------------------------------------------------------------
        */

        $response = Http::connectTimeout(8)
            ->timeout(30)
            ->retry(1, 500)
            ->withHeaders([
                'authkey' => trim((string) $corphiveAuthKey),
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->post(
                $lookupUrl,
                [
                    'users' => $usersPayload,
                ]
            );

        $responseData = $response->json();

        /*
        |--------------------------------------------------------------------------
        | Corphive Failure
        |--------------------------------------------------------------------------
        */

        if (
            ! $response->successful()
            || ! is_array($responseData)
            || (int) ($responseData['status'] ?? 0) !== 200
        ) {
            Log::error(
                'Corphive bulk user lookup failed.',
                [
                    'organization_id' => $organizationId,
                    'url' => $lookupUrl,
                    'http_status' => $response->status(),
                    'response' => $response->body(),
                ]
            );

            return response()->json(
                data_res(
                    502,
                    'Unable to fetch users from Corphive.',
                    null
                ),
                502
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Corphive Response
        |--------------------------------------------------------------------------
        */

        $corphiveResults = collect(
            data_get(
                $responseData,
                'data.users',
                []
            )
        )->keyBy(
            fn ($item) => (int) (
                $item['ats_user_id'] ?? 0
            )
        );

        $mappedCount = 0;
        $notFoundCount = 0;
        $conflictCount = 0;

        $resultUsers = collect();

        /*
        |--------------------------------------------------------------------------
        | Process Results
        |--------------------------------------------------------------------------
        */

        DB::transaction(
            function () use (
                $atsUsers,
                $corphiveResults,
                $organizationId,
                $syncState,
                &$mappedCount,
                &$notFoundCount,
                &$conflictCount,
                &$resultUsers
            ) {
                foreach ($atsUsers as $atsUser) {

                    $atsUserId = (int) $atsUser->id;

                    $result = $corphiveResults->get($atsUserId);

                    /*
                    |--------------------------------------------------------------------------
                    | Not Found
                    |--------------------------------------------------------------------------
                    */

                    if (
                        ! $result
                        || ! ($result['found'] ?? false)
                    ) {
                        $notFoundCount++;

                        $resultUsers->push([
                            'ats_user_id' => $atsUserId,
                            'ats_user_name' => trim(
                                ($atsUser->first_name ?? '')
                                    . ' '
                                    . ($atsUser->last_name ?? '')
                            ),
                            'ats_user_email' => $atsUser->email,
                            'status' => 'not_found',
                            'mapping_id' => null,
                            'corphive_user_id' => null,
                        ]);

                        continue;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Corphive User Found
                    |--------------------------------------------------------------------------
                    */

                    $corphiveUserId = (int) (
                        $result['corphive_user_id'] ?? 0
                    );

                    if ($corphiveUserId <= 0) {
                        $notFoundCount++;

                        $resultUsers->push([
                            'ats_user_id' => $atsUserId,
                            'ats_user_name' => trim(
                                ($atsUser->first_name ?? '')
                                    . ' '
                                    . ($atsUser->last_name ?? '')
                            ),
                            'ats_user_email' => $atsUser->email,
                            'status' => 'not_found',
                            'mapping_id' => null,
                            'corphive_user_id' => null,
                        ]);

                        continue;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Duplicate / Conflict
                    |--------------------------------------------------------------------------
                    */

                    $alreadyMapped = AtsUserCorphiveMapping::query()
                        ->where(
                            'corphive_user_id',
                            $corphiveUserId
                        )
                        ->where(
                            'ats_user_id',
                            '!=',
                            $atsUserId
                        )
                        ->where('is_active', 1)
                        ->first();

                    if ($alreadyMapped) {
                        $conflictCount++;

                        $resultUsers->push([
                            'ats_user_id' => $atsUserId,
                            'ats_user_name' => trim(
                                ($atsUser->first_name ?? '')
                                    . ' '
                                    . ($atsUser->last_name ?? '')
                            ),
                            'ats_user_email' => $atsUser->email,
                            'status' => 'conflict',
                            'mapping_id' => null,
                            'matched_corphive_user_id' => $corphiveUserId,
                            'already_mapped_to_ats_user_id' =>
                                (int) $alreadyMapped->ats_user_id,
                        ]);

                        continue;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Matched User Only -> Save Mapping
                    |--------------------------------------------------------------------------
                    */

                    $mapping = AtsUserCorphiveMapping::updateOrCreate(
                        [
                            'organization_id' => $organizationId,
                            'ats_user_id' => $atsUserId,
                        ],
                        [
                            'corphive_user_id' => $corphiveUserId,
                            'corphive_email' => $result['email'] ?? null,
                            'corphive_mobile' =>
                                $result['mobile_number'] ?? null,
                            'lookup_status' => 'mapped',
                            'lookup_message' =>
                                'Corphive account mapped successfully.',
                            'last_checked_at' => now(),
                            'is_active' => 1,
                        ]
                    );

                    $mappedCount++;

                    $resultUsers->push([
                        'ats_user_id' => $atsUserId,

                        'ats_user_name' => trim(
                            ($atsUser->first_name ?? '')
                                . ' '
                                . ($atsUser->last_name ?? '')
                        ),

                        'ats_user_email' => $atsUser->email,

                        'status' => 'mapped',

                        'mapping_id' => $mapping->id,

                        'corphive_user_id' => $corphiveUserId,

                        'corphive_user' => [
                            'first_name' => $result['first_name'] ?? null,
                            'last_name' => $result['last_name'] ?? null,
                            'email' => $result['email'] ?? null,
                            'mobile_number' =>
                                $result['mobile_number'] ?? null,
                            'user_status' =>
                                $result['user_status'] ?? null,
                        ],
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Update Cursor After Successfully Processing Entire Batch
                |--------------------------------------------------------------------------
                */

                $lastUser = $atsUsers->last();

                $syncState->update([
                    'last_processed_user_id' => (int) $lastUser->id,
                ]);
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Remaining Users
        |--------------------------------------------------------------------------
        */

        $lastProcessedUserId = (int) $syncState
            ->fresh()
            ->last_processed_user_id;

        $remainingUnchecked = User::query()
            ->where('organization_id', $organizationId)
            ->where('id', '>', $lastProcessedUserId)
            ->count();

        /*
        |--------------------------------------------------------------------------
        | Summary
        |--------------------------------------------------------------------------
        */

        $totalAtsUsers = User::query()
            ->where('organization_id', $organizationId)
            ->count();

        $mappedTotal = AtsUserCorphiveMapping::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', 1)
            ->count();

        /*
        |--------------------------------------------------------------------------
        | Final Response
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'Corphive user mapping check completed.',
                [
                    'processed_this_request' => $atsUsers->count(),
                    'mapped_this_request' => $mappedCount,
                    'not_found_this_request' => $notFoundCount,
                    'conflicts_this_request' => $conflictCount,
                    'remaining_unchecked' => $remainingUnchecked,
                    'has_more' => $remainingUnchecked > 0,

                    'summary' => [
                        'total_ats_users' => $totalAtsUsers,
                        'mapped' => $mappedTotal,
                        'last_processed_user_id' => $lastProcessedUserId,
                        'remaining_unchecked' => $remainingUnchecked,
                    ],

                    'users' => $applyUserFilters(
                        $getMappedUsersList()
                            ->concat($resultUsers)
                            ->reverse()
                            ->unique('ats_user_id')
                            ->reverse()
                            ->values()
                    ),
                ]
            ),
            200
        );

    } catch (Exception $e) {

        Log::error(
            'Corphive bulk user mapping error: '
                . $e->getMessage(),
            [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]
        );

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


    public function save(Request $request)
    {
        try {

            /*
            |--------------------------------------------------------------------------
            | Logged In ATS User
            |--------------------------------------------------------------------------
            */

            $loggedInUser = $request->user();

            if (! $loggedInUser) {
                return response()->json(
                    data_res(
                        401,
                        'Unauthenticated.',
                        null
                    ),
                    401
                );
            }

            $organizationId =
                $loggedInUser->organization_id
                ?? 1;

            /*
            |--------------------------------------------------------------------------
            | Validation
            |--------------------------------------------------------------------------
            |
            | We do NOT use exists validation for Corphive master IDs here,
            | because those IDs belong to Corphive DB.
            |
            | Corphive API will validate actual existence.
            |--------------------------------------------------------------------------
            */

            $validator = Validator::make(
                $request->all(),
                [
                    'id' => [
                        'nullable',
                        'integer',
                    ],

                    'job_title' => [
                        'required',
                        'string',
                        'max:255',
                    ],

                    'job_description' => [
                        'required',
                    ],

                    'min_ctc' => [
                        'nullable',
                        'numeric',
                        'min:25',
                    ],

                    'max_ctc' => [
                        'nullable',
                        'numeric',
                        'gt:min_ctc',
                    ],

                    'job_experience' => [
                        'nullable',
                        'string',
                        'max:255',
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Keep Corphive Existing Key Exactly Same
                    |--------------------------------------------------------------------------
                    |
                    | Corphive controller currently uses job_qalification
                    | spelling, so ATS must send same key.
                    |--------------------------------------------------------------------------
                    */

                    'job_qalification' => [
                        'nullable',
                        'string',
                        'max:255',
                    ],

                    'job_type_id' => [
                        'required',
                        'integer',
                    ],

                    'job_company_id' => [
                        'required',
                        'integer',
                    ],

                    'job_category_id' => [
                        'required',
                        'integer',
                    ],

                    'job_country_id' => [
                        'required',
                        'integer',
                    ],

                    'job_state_id' => [
                        'required',
                        'integer',
                    ],

                    'job_city_id' => [
                        'required',
                        'integer',
                    ],

                    'skills' => [
                        'required',
                        'array',
                        'min:1',
                    ],

                    'skills.*' => [
                        'required',
                        'integer',
                    ],

                    'job_note' => [
                        'nullable',
                        'string',
                    ],

                    'job_meta_title' => [
                        'nullable',
                        'string',
                        'max:255',
                    ],

                    'job_meta_description' => [
                        'nullable',
                        'string',
                    ],

                    'job_meta_keywords' => [
                        'nullable',
                        'string',
                    ],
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
            | ATS User Must Be Mapped With Corphive
            |--------------------------------------------------------------------------
            */

            $userMapping =
                AtsUserCorphiveMapping::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'ats_user_id',
                        $loggedInUser->id
                    )
                    ->where(
                        'is_active',
                        1
                    )
                    ->whereNotNull(
                        'corphive_user_id'
                    )
                    ->first();

            if (! $userMapping) {
                return response()->json(
                    data_res(
                        403,
                        'Your ATS account is not mapped with Corphive.',
                        null
                    ),
                    403
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Create Or Update?
            |--------------------------------------------------------------------------
            */

            $isUpdate =
                $request->filled('id');

            $corphiveJob =
                null;

            $createdNewShadowJob =
                false;

            /*
            |--------------------------------------------------------------------------
            | UPDATE
            |--------------------------------------------------------------------------
            */

            if ($isUpdate) {

                $corphiveJob =
                    AtsCorphiveJob::query()
                        ->where(
                            'organization_id',
                            $organizationId
                        )
                        ->where(
                            'id',
                            $request->id
                        )
                        ->first();

                if (! $corphiveJob) {
                    return response()->json(
                        data_res(
                            404,
                            'Corphive job not found.',
                            null
                        ),
                        404
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Do not allow ATS recruiter mapping mismatch
                |--------------------------------------------------------------------------
                */

                if (
                    (int) $corphiveJob->ats_user_id
                    !==
                    (int) $loggedInUser->id
                ) {
                    return response()->json(
                        data_res(
                            403,
                            'You are not allowed to update this Corphive job.',
                            null
                        ),
                        403
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | CREATE ATS Corphive Shadow Row First
            |--------------------------------------------------------------------------
            |
            | We need its ID because Corphive requires ats_job_id.
            |--------------------------------------------------------------------------
            */

            if (! $corphiveJob) {

                $corphiveJob =
                    AtsCorphiveJob::create([
                        'organization_id' =>
                            $organizationId,

                        'ats_user_id' =>
                            $loggedInUser->id,

                        'corphive_user_id' =>
                            $userMapping->corphive_user_id,

                        'corphive_job_id' =>
                            null,

                        'job_title' =>
                            $request->job_title,

                        'corphive_status' =>
                            0,

                        'sync_status' =>
                            'pending',

                        'last_sync_error' =>
                            null,

                        'last_synced_at' =>
                            null,

                        'job_payload' =>
                            $this->jobPayload(
                                $request
                            ),
                    ]);

                $createdNewShadowJob =
                    true;
            }

            /*
            |--------------------------------------------------------------------------
            | Corphive Configuration
            |--------------------------------------------------------------------------
            */

            $baseUrl =
                rtrim(
                    (string) config(
                        'services.corphive.base_url'
                    ),
                    '/'
                );

            $authKey =
                config(
                    'services.corphive.auth_key'
                );

            if (
                $baseUrl === ''
                ||
                empty($authKey)
            ) {

                if ($createdNewShadowJob) {
                    $corphiveJob->delete();
                }

                return response()->json(
                    data_res(
                        500,
                        'Corphive API configuration is missing.',
                        null
                    ),
                    500
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Exact Corphive Payload
            |--------------------------------------------------------------------------
            */

            $payload =
                $this->jobPayload(
                    $request
                );

            /*
            |--------------------------------------------------------------------------
            | THIS is Corphive ats_job_id
            |--------------------------------------------------------------------------
            |
            | It points to:
            |
            | ats_corphive_jobs.id
            |
            | NOT:
            |
            | ats_job_basic_details.id
            |--------------------------------------------------------------------------
            */

            $payload['ats_job_id'] =
                (int) $corphiveJob->id;

            /*
            |--------------------------------------------------------------------------
            | Call Corphive Save API
            |--------------------------------------------------------------------------
            */

            $response =
                Http::connectTimeout(8)
                    ->timeout(30)
                    ->retry(
                        1,
                        500
                    )
                    ->withHeaders([
                        'authkey' =>
                            trim(
                                (string) $authKey
                            ),

                        'Accept' =>
                            'application/json',

                        'Content-Type' =>
                            'application/json',
                    ])
                    ->post(
                        $baseUrl
                        . '/api/ats/corphive/job-save',
                        $payload
                    );

            $responseData =
                $response->json();

            /*
            |--------------------------------------------------------------------------
            | Corphive Failure
            |--------------------------------------------------------------------------
            */

            if (
                ! $response->successful()
                ||
                ! is_array(
                    $responseData
                )
                ||
                (int) (
                    $responseData['status']
                    ?? 0
                ) !== 200
            ) {

                $errorMessage =
                    is_array($responseData)
                        ? (
                            $responseData['message']
                            ?? 'Unable to save job on Corphive.'
                        )
                        : 'Unable to save job on Corphive.';

                /*
                |--------------------------------------------------------------------------
                | New shadow record should not remain if remote create failed
                |--------------------------------------------------------------------------
                */

                if ($createdNewShadowJob) {

                    $corphiveJob->delete();

                } else {

                    $corphiveJob->update([
                        'sync_status' =>
                            'failed',

                        'last_sync_error' =>
                            $errorMessage,
                    ]);
                }

                Log::error(
                    'ATS -> Corphive Job Save Failed.',
                    [
                        'ats_corphive_job_id' =>
                            $corphiveJob->id,

                        'http_status' =>
                            $response->status(),

                        'response' =>
                            $response->body(),
                    ]
                );

                return response()->json(
                    data_res(
                        $response->status() === 422
                            ? 422
                            : 502,
                        $errorMessage,
                        is_array($responseData)
                            ? (
                                $responseData['data']
                                ?? null
                            )
                            : null
                    ),
                    $response->status() === 422
                        ? 422
                        : 502
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Corphive Success Data
            |--------------------------------------------------------------------------
            */

            $corphiveData =
                $responseData['data']
                ?? [];

            $corphiveJobId =
                $corphiveData[
                    'corphive_job_id'
                ]
                ?? null;

            $jobStatus =
                (int) (
                    $corphiveData[
                        'job_status'
                    ]
                    ?? $corphiveJob->corphive_status
                    ?? 0
                );

            /*
            |--------------------------------------------------------------------------
            | Update ATS Shadow
            |--------------------------------------------------------------------------
            */

            $corphiveJob->update([
                'corphive_job_id' =>
                    $corphiveJobId,

                'job_title' =>
                    $request->job_title,

                'corphive_status' =>
                    $jobStatus,

                'sync_status' =>
                    'synced',

                'last_sync_error' =>
                    null,

                'last_synced_at' =>
                    now(),

                'job_payload' =>
                    $this->jobPayload(
                        $request
                    ),
            ]);

            /*
            |--------------------------------------------------------------------------
            | Corphive Job Notification
            |--------------------------------------------------------------------------
            */

            $corphiveNotificationUserIds =
                $this->corphiveSuperAdminNotificationUserIds(
                    $organizationId,
                    (int) $loggedInUser->id
                );

            if (! empty($corphiveNotificationUserIds)) {
                AtsNotificationService::sendToUsers(
                    userIds:
                        $corphiveNotificationUserIds,

                    module:
                        'corphive_jobs',

                    process:
                        $isUpdate
                            ? 'corphive_job_updated'
                            : 'corphive_job_created',

                    type:
                        $isUpdate
                            ? 'corphive_job_updated'
                            : 'corphive_job_created',

                    title:
                        $isUpdate
                            ? 'Corphive Job Updated'
                            : 'Corphive Job Created',

                    message:
                        $isUpdate
                            ? 'Corphive job "' .
                                $corphiveJob->job_title .
                                '" has been updated.'
                            : 'Corphive job "' .
                                $corphiveJob->job_title .
                                '" has been created.',

                    entityType:
                        'corphive_job',

                    entityId:
                        (int) $corphiveJob->id,

                    data: [
                        'id' =>
                            (int) $corphiveJob->id,

                        'ats_job_id' =>
                            (int) $corphiveJob->id,

                        'corphive_job_id' =>
                            $corphiveJob->corphive_job_id
                                ? (int) $corphiveJob->corphive_job_id
                                : null,

                        'job_title' =>
                            $corphiveJob->job_title,

                        'corphive_status' =>
                            (int) $corphiveJob->corphive_status,

                        'sync_status' =>
                            $corphiveJob->sync_status,

                        'ats_user_id' =>
                            (int) $corphiveJob->ats_user_id,
                    ],

                    redirectData: [
                        'module' =>
                            'corphive_jobs',

                        'screen' =>
                            'corphive_job_preview',

                        'id' =>
                            (int) $corphiveJob->id,

                        'ats_job_id' =>
                            (int) $corphiveJob->id,

                        'corphive_job_id' =>
                            $corphiveJob->corphive_job_id
                                ? (int) $corphiveJob->corphive_job_id
                                : null,

                        'job_source' =>
                            'ats_posted_corphive_job',
                    ],

                    organizationId:
                        $organizationId,

                    createdBy:
                        (int) $loggedInUser->id
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Response
            |--------------------------------------------------------------------------
            */

            return response()->json(
                data_res(
                    200,
                    $isUpdate
                        ? 'Corphive job updated successfully.'
                        : 'Corphive job created successfully.',
                    [
                        'id' =>
                            $corphiveJob->id,

                        'ats_job_id' =>
                            $corphiveJob->id,

                        'corphive_job_id' =>
                            $corphiveJob
                                ->corphive_job_id,

                        'job_title' =>
                            $corphiveJob
                                ->job_title,

                        'corphive_status' =>
                            $corphiveJob
                                ->corphive_status,

                        'status_name' =>
                            (int) $corphiveJob
                                ->corphive_status === 1
                                ? 'Active'
                                : 'Inactive',

                        'sync_status' =>
                            $corphiveJob
                                ->sync_status,

                        'corphive_response' =>
                            $corphiveData,
                    ]
                ),
                200
            );

        } catch (Exception $e) {

            Log::error(
                'ATS Corphive Job Save Error: '
                . $e->getMessage(),
                [
                    'line' =>
                        $e->getLine(),

                    'file' =>
                        $e->getFile(),

                    'id' =>
                        $request->id
                        ?? null,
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


    /*
    |--------------------------------------------------------------------------
    | Corphive Jobs Listing
    |--------------------------------------------------------------------------
    */

public function index(Request $request)
{
    try {

        /*
        |--------------------------------------------------------------------------
        | Logged In ATS User
        |--------------------------------------------------------------------------
        |
        | Frontend se sirf ATS Sanctum Bearer token aayega.
        | Corphive authkey frontend se nahi mangni hai.
        |--------------------------------------------------------------------------
        */

        $loggedInUser = $request->user();

        if (! $loggedInUser) {
            return response()->json(
                data_res(
                    401,
                    'Unauthenticated.',
                    null
                ),
                401
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        */

        $validator = Validator::make(
            $request->all(),
            [
                'search' => [
                    'nullable',
                    'string',
                    'max:255',
                ],

                'status' => [
                    'nullable',
                    'integer',
                    'in:0,1',
                ],

                'job_source' => [
                    'nullable',
                    'string',
                    'in:all,corphive_job,ats_posted_corphive_job',
                ],

                'job_type_id' => [
                    'nullable',
                    'integer',
                ],

                'job_company_id' => [
                    'nullable',
                    'integer',
                ],

                'job_category_id' => [
                    'nullable',
                    'integer',
                ],

                'country_id' => [
                    'nullable',
                    'integer',
                ],

                'state_id' => [
                    'nullable',
                    'integer',
                ],

                'city_id' => [
                    'nullable',
                    'integer',
                ],

                'skill_id' => [
                    'nullable',
                    'integer',
                ],

                'sort_by' => [
                    'nullable',
                    'string',
                    'in:recently_added,oldest_added,a_to_z,z_to_a',
                ],

                'per_page' => [
                    'nullable',
                    'integer',
                    'min:1',
                    'max:100',
                ],

                'page' => [
                    'nullable',
                    'integer',
                    'min:1',
                ],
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
        | Corphive Configuration
        |--------------------------------------------------------------------------
        */

        $baseUrl = rtrim(
            (string) config(
                'services.corphive.base_url'
            ),
            '/'
        );

        $authKey = config(
            'services.corphive.auth_key'
        );

        if ($baseUrl === '') {
            return response()->json(
                data_res(
                    500,
                    'Corphive API URL configuration is missing.',
                    null
                ),
                500
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Auth Key Is Required Only For Corphive Jobs API
        |--------------------------------------------------------------------------
        */

        if (empty($authKey)) {
            return response()->json(
                data_res(
                    500,
                    'Corphive authentication key is missing.',
                    null
                ),
                500
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Prepare Job Filters
        |--------------------------------------------------------------------------
        |
        | ATS does not filter local table.
        |
        | All filters are passed to Corphive jobs API.
        |--------------------------------------------------------------------------
        */

        $jobQuery = [];

        $allowedFilters = [
            'search',
            'status',
            'job_source',
            'job_type_id',
            'job_company_id',
            'job_category_id',
            'country_id',
            'state_id',
            'city_id',
            'skill_id',
            'sort_by',
            'per_page',
            'page',
        ];

        foreach ($allowedFilters as $filter) {

            if (
                $request->has($filter)
                &&
                $request->input($filter) !== ''
                &&
                $request->input($filter) !== null
            ) {

                $jobQuery[$filter] =
                    $request->input($filter);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Corphive ALL Jobs API
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | authkey IS SENT here.
        |
        | Frontend Bearer token is NOT forwarded.
        |--------------------------------------------------------------------------
        */

        $jobsUrl =
            $baseUrl
            . '/api/ats/corphive/jobs';

        $jobsResponse =
            Http::connectTimeout(8)
                ->timeout(30)
                ->withHeaders([
                    'authkey' =>
                        trim(
                            (string) $authKey
                        ),

                    'Accept' =>
                        'application/json',
                ])
                ->get(
                    $jobsUrl,
                    $jobQuery
                );

        $jobsResponseData =
            $jobsResponse->json();

        /*
        |--------------------------------------------------------------------------
        | Corphive Jobs HTTP Failure
        |--------------------------------------------------------------------------
        */

        if (! $jobsResponse->successful()) {

            Log::error(
                'ATS Corphive All Jobs HTTP Error.',
                [
                    'url' =>
                        $jobsUrl,

                    'http_status' =>
                        $jobsResponse->status(),

                    'query' =>
                        $jobQuery,

                    'response' =>
                        $jobsResponse->body(),
                ]
            );

            return response()->json(
                data_res(
                    502,
                    is_array($jobsResponseData)
                        ? (
                            $jobsResponseData['message']
                            ?? 'Unable to fetch Corphive jobs.'
                        )
                        : 'Unable to fetch Corphive jobs.',
                    [
                        'corphive_http_status' =>
                            $jobsResponse->status(),

                        /*
                        |--------------------------------------------------------------------------
                        | Keep while testing.
                        |--------------------------------------------------------------------------
                        */

                        'corphive_response' =>
                            $jobsResponseData,
                    ]
                ),
                502
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Corphive Jobs Response
        |--------------------------------------------------------------------------
        */

        if (
            ! is_array($jobsResponseData)
            ||
            (int) (
                $jobsResponseData['status']
                ?? 0
            ) !== 200
        ) {

            Log::error(
                'ATS Corphive All Jobs Invalid Response.',
                [
                    'url' =>
                        $jobsUrl,

                    'response' =>
                        $jobsResponse->body(),
                ]
            );

            return response()->json(
                data_res(
                    502,
                    is_array($jobsResponseData)
                        ? (
                            $jobsResponseData['message']
                            ?? 'Invalid response received from Corphive.'
                        )
                        : 'Invalid response received from Corphive.',
                    is_array($jobsResponseData)
                        ? (
                            $jobsResponseData['data']
                            ?? null
                        )
                        : null
                ),
                502
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Corphive Jobs Data
        |--------------------------------------------------------------------------
        |
        | ALL jobs come from Corphive.
        |--------------------------------------------------------------------------
        */

        $remoteData =
            $jobsResponseData['data']
            ?? [];

        /*
        |--------------------------------------------------------------------------
        | Default Master Data
        |--------------------------------------------------------------------------
        */

        $masterData = [
            'companies' => [],
            'categories' => [],
            'job_types' => [],
            'skills' => [],
            'countries' => [],
            'states' => [],
            'cities' => [],
        ];

        /*
        |--------------------------------------------------------------------------
        | Master Query
        |--------------------------------------------------------------------------
        |
        | Existing Corphive master API:
        |
        | country_id => states
        | state_id   => cities
        |--------------------------------------------------------------------------
        */

        $masterQuery = [];

        if ($request->filled('country_id')) {

            $masterQuery['country_id'] =
                (int) $request->country_id;
        }

        if ($request->filled('state_id')) {

            $masterQuery['state_id'] =
                (int) $request->state_id;
        }

        /*
        |--------------------------------------------------------------------------
        | Corphive Master API
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | NO authkey
        | NO Authorization Bearer token
        |
        | Simple GET request only.
        |--------------------------------------------------------------------------
        */

        try {

            $masterUrl =
                $baseUrl
                . '/api/ats/corphive/job-masters';

            $masterResponse =
                Http::connectTimeout(8)
                    ->timeout(30)
                    ->acceptJson()
                    ->get(
                        $masterUrl,
                        $masterQuery
                    );

            $masterResponseData =
                $masterResponse->json();

            if (
                $masterResponse->successful()
                &&
                is_array($masterResponseData)
                &&
                (int) (
                    $masterResponseData['status']
                    ?? 0
                ) === 200
            ) {

                $masterData =
                    $masterResponseData['data']
                    ?? $masterData;

            } else {

                /*
                |--------------------------------------------------------------------------
                | Master failure must NOT stop jobs listing.
                |--------------------------------------------------------------------------
                */

                Log::warning(
                    'ATS Corphive Job Master Data API Failed.',
                    [
                        'url' =>
                            $masterUrl,

                        'http_status' =>
                            $masterResponse->status(),

                        'query' =>
                            $masterQuery,

                        'response' =>
                            $masterResponse->body(),
                    ]
                );
            }

        } catch (\Throwable $masterException) {

            /*
            |--------------------------------------------------------------------------
            | Master failure must NOT stop jobs listing.
            |--------------------------------------------------------------------------
            */

            Log::warning(
                'ATS Corphive Job Master Data Error: '
                . $masterException->getMessage(),
                [
                    'line' =>
                        $masterException->getLine(),

                    'file' =>
                        $masterException->getFile(),
                ]
            );
        }

        /*
        |--------------------------------------------------------------------------
        | ATS Listing Filter Masters
        |--------------------------------------------------------------------------
        */

        $masterData['statuses'] = [
            [
                'id' => 1,
                'name' => 'Active',
            ],
            [
                'id' => 0,
                'name' => 'Inactive',
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | Job Source
        |--------------------------------------------------------------------------
        |
        | Corphive response itself decides:
        |
        | ats_job_id != NULL
        | => ATS Posted
        |
        | ats_job_id == NULL
        | => Corphive Posted
        |--------------------------------------------------------------------------
        */

        $masterData['job_sources'] = [
            [
                'id' =>
                    'all',

                'name' =>
                    'All Jobs',
            ],

            [
                'id' =>
                    'ats_posted_corphive_job',

                'name' =>
                    'ATS Posted',
            ],

            [
                'id' =>
                    'corphive_job',

                'name' =>
                    'Corphive Posted',
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | Sort Master
        |--------------------------------------------------------------------------
        */

        $masterData['sort_options'] = [
            [
                'id' =>
                    'recently_added',

                'name' =>
                    'Recently Added',
            ],

            [
                'id' =>
                    'oldest_added',

                'name' =>
                    'Oldest Added',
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
        | Final ATS Response
        |--------------------------------------------------------------------------
        |
        | No local ATS Corphive job query.
        |
        | jobs = Corphive jobs API
        | masters = Corphive master API
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'Corphive jobs fetched successfully.',
                [
                    /*
                    |--------------------------------------------------------------------------
                    | Global Corphive Summary
                    |--------------------------------------------------------------------------
                    */

                    'summary' =>
                        $remoteData['summary']
                        ?? [
                            'total_jobs' =>
                                0,

                            'active_jobs' =>
                                0,

                            'inactive_jobs' =>
                                0,

                            'ats_posted_jobs' =>
                                0,

                            'corphive_posted_jobs' =>
                                0,
                        ],

                    /*
                    |--------------------------------------------------------------------------
                    | Corphive Jobs Pagination
                    |--------------------------------------------------------------------------
                    */

                    'jobs' =>
                        $remoteData['jobs']
                        ?? [],

                    /*
                    |--------------------------------------------------------------------------
                    | Corphive Master Data
                    |--------------------------------------------------------------------------
                    */

                    'master_data' =>
                        $masterData,
                ]
            ),
            200
        );

    } catch (Exception $e) {

        Log::error(
            'ATS Corphive Job Listing Error: '
            . $e->getMessage(),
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
                null
            ),
            500
        );
    }
}



    /*
    |--------------------------------------------------------------------------
    | Corphive Job Approval Listing
    |--------------------------------------------------------------------------
    |
    | Only Corphive jobs posted from ATS are listed here.
    | Source: ats_corphive_jobs local shadow table.
    |
    | Existing create/update/list/show/status/delete flows are unchanged.
    |--------------------------------------------------------------------------
    */

    public function approvalList(Request $request)
    {
        try {

            /*
            |--------------------------------------------------------------------------
            | Logged In ATS User
            |--------------------------------------------------------------------------
            */

            $loggedInUser = $request->user();

            if (! $loggedInUser) {
                return response()->json(
                    data_res(
                        401,
                        'Unauthenticated.',
                        null
                    ),
                    401
                );
            }

            $organizationId =
                $loggedInUser->organization_id
                ?? 1;

            /*
            |--------------------------------------------------------------------------
            | Validation
            |--------------------------------------------------------------------------
            */

            $validator = Validator::make(
                $request->all(),
                [
                    'search' => [
                        'nullable',
                        'string',
                        'max:255',
                    ],

                    'status' => [
                        'nullable',
                        'integer',
                        'in:0,1',
                    ],

                    'sync_status' => [
                        'nullable',
                        'string',
                        'in:pending,synced,failed',
                    ],

                    'recruiter_id' => [
                        'nullable',
                        'integer',
                        'exists:users,id',
                    ],

                    'job_type_id' => [
                        'nullable',
                        'integer',
                    ],

                    'job_company_id' => [
                        'nullable',
                        'integer',
                    ],

                    'job_category_id' => [
                        'nullable',
                        'integer',
                    ],

                    'country_id' => [
                        'nullable',
                        'integer',
                    ],

                    'state_id' => [
                        'nullable',
                        'integer',
                    ],

                    'city_id' => [
                        'nullable',
                        'integer',
                    ],

                    'from_date' => [
                        'nullable',
                        'date',
                    ],

                    'to_date' => [
                        'nullable',
                        'date',
                        'after_or_equal:from_date',
                    ],

                    'sort_by' => [
                        'nullable',
                        'string',
                        'in:recently_added,oldest_added,a_to_z,z_to_a',
                    ],

                    'per_page' => [
                        'nullable',
                        'integer',
                        'min:1',
                        'max:100',
                    ],

                    'page' => [
                        'nullable',
                        'integer',
                        'min:1',
                    ],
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
            | Visible ATS Recruiters
            |--------------------------------------------------------------------------
            */

            $visibleUserIds =
                method_exists(
                    $loggedInUser,
                    'visibleUserIds'
                )
                    ? $loggedInUser->visibleUserIds()
                    : [$loggedInUser->id];

            $visibleUserIds =
                collect($visibleUserIds)
                    ->map(
                        fn ($userId) =>
                            (int) $userId
                    )
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

            /*
            |--------------------------------------------------------------------------
            | ATS Posted Corphive Jobs Query
            |--------------------------------------------------------------------------
            |
            | Every row in ats_corphive_jobs is created by ATS before sending the job
            | to Corphive. Therefore this table itself is the ATS-posted source.
            |--------------------------------------------------------------------------
            */

            $query =
                AtsCorphiveJob::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->whereIn(
                        'ats_user_id',
                        ! empty($visibleUserIds)
                            ? $visibleUserIds
                            : [-1]
                    );

            /*
            |--------------------------------------------------------------------------
            | Filters
            |--------------------------------------------------------------------------
            */

            if ($request->filled('search')) {
                $search = trim(
                    (string) $request->search
                );

                $query->where(
                    function ($searchQuery) use ($search) {
                        $searchQuery
                            ->where(
                                'job_title',
                                'like',
                                '%' . $search . '%'
                            )
                            ->orWhere(
                                'id',
                                $search
                            )
                            ->orWhere(
                                'corphive_job_id',
                                $search
                            );
                    }
                );
            }

            if ($request->filled('status')) {
                $query->where(
                    'corphive_status',
                    (int) $request->status
                );
            }

            if ($request->filled('sync_status')) {
                $query->where(
                    'sync_status',
                    $request->sync_status
                );
            }

            if ($request->filled('recruiter_id')) {
                $query->where(
                    'ats_user_id',
                    (int) $request->recruiter_id
                );
            }

            if ($request->filled('job_type_id')) {
                $query->where(
                    'job_payload->job_type_id',
                    (int) $request->job_type_id
                );
            }

            if ($request->filled('job_company_id')) {
                $query->where(
                    'job_payload->job_company_id',
                    (int) $request->job_company_id
                );
            }

            if ($request->filled('job_category_id')) {
                $query->where(
                    'job_payload->job_category_id',
                    (int) $request->job_category_id
                );
            }

            if ($request->filled('country_id')) {
                $query->where(
                    'job_payload->job_country_id',
                    (int) $request->country_id
                );
            }

            if ($request->filled('state_id')) {
                $query->where(
                    'job_payload->job_state_id',
                    (int) $request->state_id
                );
            }

            if ($request->filled('city_id')) {
                $query->where(
                    'job_payload->job_city_id',
                    (int) $request->city_id
                );
            }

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
            | Filtered Counts
            |--------------------------------------------------------------------------
            |
            | Counts are calculated from the same filtered query used by the listing.
            |--------------------------------------------------------------------------
            */

            $summary = [
                'total_jobs' =>
                    (int) (clone $query)->count(),

                'active_jobs' =>
                    (int) (clone $query)
                        ->where(
                            'corphive_status',
                            1
                        )
                        ->count(),

                'inactive_jobs' =>
                    (int) (clone $query)
                        ->where(
                            'corphive_status',
                            0
                        )
                        ->count(),

                'synced_jobs' =>
                    (int) (clone $query)
                        ->where(
                            'sync_status',
                            'synced'
                        )
                        ->count(),

                'pending_jobs' =>
                    (int) (clone $query)
                        ->where(
                            'sync_status',
                            'pending'
                        )
                        ->count(),

                'failed_jobs' =>
                    (int) (clone $query)
                        ->where(
                            'sync_status',
                            'failed'
                        )
                        ->count(),
            ];

            /*
            |--------------------------------------------------------------------------
            | Sorting
            |--------------------------------------------------------------------------
            */

            $sortBy =
                $request->sort_by
                ?? 'recently_added';

            switch ($sortBy) {
                case 'oldest_added':
                    $query
                        ->orderBy('created_at', 'asc')
                        ->orderBy('id', 'asc');
                    break;

                case 'a_to_z':
                    $query
                        ->orderBy('job_title', 'asc')
                        ->orderBy('id', 'desc');
                    break;

                case 'z_to_a':
                    $query
                        ->orderBy('job_title', 'desc')
                        ->orderBy('id', 'desc');
                    break;

                case 'recently_added':
                default:
                    $query
                        ->orderBy('created_at', 'desc')
                        ->orderBy('id', 'desc');
                    break;
            }

            /*
            |--------------------------------------------------------------------------
            | Pagination
            |--------------------------------------------------------------------------
            */

            $perPage =
                (int) $request->get(
                    'per_page',
                    10
                );

            $jobs =
                $query->paginate(
                    $perPage
                );

            /*
            |--------------------------------------------------------------------------
            | Recruiter Data
            |--------------------------------------------------------------------------
            */

            $recruiterIds =
                $jobs
                    ->getCollection()
                    ->pluck('ats_user_id')
                    ->filter()
                    ->map(
                        fn ($userId) =>
                            (int) $userId
                    )
                    ->unique()
                    ->values();

            $recruitersById =
                User::query()
                    ->select(
                        'id',
                        'first_name',
                        'last_name',
                        'email',
                        'mobile_country_code',
                        'mobile_number',
                        'status'
                    )
                    ->whereIn(
                        'id',
                        $recruiterIds->all()
                    )
                    ->get()
                    ->keyBy('id');

            $jobs
                ->getCollection()
                ->transform(
                    function ($job) use ($recruitersById) {

                        $payload =
                            is_array($job->job_payload)
                                ? $job->job_payload
                                : (
                                    is_string($job->job_payload)
                                        ? (
                                            json_decode(
                                                $job->job_payload,
                                                true
                                            )
                                            ?: []
                                        )
                                        : []
                                );

                        $recruiter =
                            $recruitersById[
                                (int) $job->ats_user_id
                            ]
                            ?? null;

                        return [
                            'id' =>
                                (int) $job->id,

                            'ats_job_id' =>
                                (int) $job->id,

                            'corphive_job_id' =>
                                $job->corphive_job_id
                                    ? (int) $job->corphive_job_id
                                    : null,

                            'job_title' =>
                                $job->job_title,

                            'job_source' =>
                                'ats_posted_corphive_job',

                            'recruiter' =>
                                $recruiter
                                    ? [
                                        'id' =>
                                            (int) $recruiter->id,

                                        'name' =>
                                            trim(
                                                ($recruiter->first_name ?? '')
                                                . ' '
                                                . ($recruiter->last_name ?? '')
                                            ),

                                        'email' =>
                                            $recruiter->email,

                                        'mobile_number' =>
                                            trim(
                                                ($recruiter->mobile_country_code ?? '')
                                                . ' '
                                                . ($recruiter->mobile_number ?? '')
                                            ),

                                        'status' =>
                                            $recruiter->status,
                                    ]
                                    : null,

                            'job_type_id' =>
                                isset($payload['job_type_id'])
                                    ? (int) $payload['job_type_id']
                                    : null,

                            'job_company_id' =>
                                isset($payload['job_company_id'])
                                    ? (int) $payload['job_company_id']
                                    : null,

                            'job_category_id' =>
                                isset($payload['job_category_id'])
                                    ? (int) $payload['job_category_id']
                                    : null,

                            'country_id' =>
                                isset($payload['job_country_id'])
                                    ? (int) $payload['job_country_id']
                                    : null,

                            'state_id' =>
                                isset($payload['job_state_id'])
                                    ? (int) $payload['job_state_id']
                                    : null,

                            'city_id' =>
                                isset($payload['job_city_id'])
                                    ? (int) $payload['job_city_id']
                                    : null,

                            'corphive_status' =>
                                (int) $job->corphive_status,

                            'status_name' =>
                                (int) $job->corphive_status === 1
                                    ? 'Active'
                                    : 'Inactive',

                            'sync_status' =>
                                $job->sync_status,

                            'last_sync_error' =>
                                $job->last_sync_error,

                            'last_synced_at' =>
                                $job->last_synced_at,

                            'created_at' =>
                                $job->created_at,

                            'updated_at' =>
                                $job->updated_at,
                        ];
                    }
                );

            /*
            |--------------------------------------------------------------------------
            | Filter Master Data
            |--------------------------------------------------------------------------
            */

            $recruiterMaster =
                User::query()
                    ->select(
                        'id',
                        'first_name',
                        'last_name',
                        'email'
                    )
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->whereIn(
                        'id',
                        ! empty($visibleUserIds)
                            ? $visibleUserIds
                            : [-1]
                    )
                    ->whereIn(
                        'id',
                        AtsCorphiveJob::query()
                            ->where(
                                'organization_id',
                                $organizationId
                            )
                            ->pluck(
                                'ats_user_id'
                            )
                            ->filter()
                            ->unique()
                            ->values()
                            ->all()
                    )
                    ->orderBy('first_name')
                    ->orderBy('last_name')
                    ->get()
                    ->map(
                        function ($recruiter) {
                            return [
                                'id' =>
                                    (int) $recruiter->id,

                                'name' =>
                                    trim(
                                        ($recruiter->first_name ?? '')
                                        . ' '
                                        . ($recruiter->last_name ?? '')
                                    ),

                                'email' =>
                                    $recruiter->email,
                            ];
                        }
                    )
                    ->values();

            $masterData = [
                'statuses' => [
                    [
                        'id' => 1,
                        'name' => 'Active',
                    ],
                    [
                        'id' => 0,
                        'name' => 'Inactive',
                    ],
                ],

                'sync_statuses' => [
                    [
                        'id' => 'synced',
                        'name' => 'Synced',
                    ],
                    [
                        'id' => 'pending',
                        'name' => 'Pending',
                    ],
                    [
                        'id' => 'failed',
                        'name' => 'Failed',
                    ],
                ],

                'recruiters' =>
                    $recruiterMaster,

                'sort_options' => [
                    [
                        'id' => 'recently_added',
                        'name' => 'Recently Added',
                    ],
                    [
                        'id' => 'oldest_added',
                        'name' => 'Oldest Added',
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
            ];

            return response()->json(
                data_res(
                    200,
                    'Corphive ATS posted job approval list fetched successfully.',
                    [
                        'summary' =>
                            $summary,

                        'jobs' =>
                            $jobs,

                        'master_data' =>
                            $masterData,
                    ]
                ),
                200
            );

        } catch (Exception $e) {

            Log::error(
                'ATS Corphive Job Approval Listing Error: '
                . $e->getMessage(),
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
                    null
                ),
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Single Corphive Job Details / Prefill
    |--------------------------------------------------------------------------
    |
    | {id} = ats_corphive_jobs.id
    |--------------------------------------------------------------------------
    */

  public function show(
    Request $request,
    int $id
) {
    try {

        /*
        |--------------------------------------------------------------------------
        | ATS Sanctum User
        |--------------------------------------------------------------------------
        */

        $loggedInUser =
            $request->user();

        if (! $loggedInUser) {
            return response()->json(
                data_res(
                    401,
                    'Unauthenticated.',
                    null
                ),
                401
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Corphive Configuration
        |--------------------------------------------------------------------------
        */

        $baseUrl =
            rtrim(
                (string) config(
                    'services.corphive.base_url'
                ),
                '/'
            );

        $authKey =
            config(
                'services.corphive.auth_key'
            );

        if (
            $baseUrl === ''
            ||
            empty($authKey)
        ) {

            return response()->json(
                data_res(
                    500,
                    'Corphive API configuration is missing.',
                    null
                ),
                500
            );
        }

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT
        |--------------------------------------------------------------------------
        |
        | $id is actual Corphive jobs.id
        |
        | Do NOT:
        |
        | - query ats_corphive_jobs
        | - convert to ats_job_id
        | - check local mapping
        |
        |--------------------------------------------------------------------------
        */

        $response =
            Http::connectTimeout(8)
                ->timeout(30)
                ->withHeaders([
                    'authkey' =>
                        trim(
                            (string) $authKey
                        ),

                    'Accept' =>
                        'application/json',
                ])
                ->get(
                    $baseUrl
                    . '/api/ats/corphive/job/'
                    . (int) $id
                );

        $responseData =
            $response->json();

        /*
        |--------------------------------------------------------------------------
        | Corphive Error
        |--------------------------------------------------------------------------
        */

        if (
            ! $response->successful()
            ||
            ! is_array(
                $responseData
            )
            ||
            (int) (
                $responseData['status']
                ?? 0
            ) !== 200
        ) {

            Log::error(
                'ATS Corphive Job Details Fetch Error.',
                [
                    'corphive_job_id' =>
                        $id,

                    'url' =>
                        $baseUrl
                        . '/api/ats/corphive/job/'
                        . (int) $id,

                    'http_status' =>
                        $response->status(),

                    'response' =>
                        $response->body(),
                ]
            );

            $httpCode =
                $response->status() === 404
                    ? 404
                    : 502;

            return response()->json(
                data_res(
                    $httpCode,

                    is_array($responseData)
                        ? (
                            $responseData['message']
                            ?? 'Unable to fetch Corphive job details.'
                        )
                        : 'Unable to fetch Corphive job details.',

                    is_array($responseData)
                        ? (
                            $responseData['data']
                            ?? null
                        )
                        : null
                ),
                $httpCode
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Success
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'Corphive job details fetched successfully.',
                $responseData['data']
                ?? null
            ),
            200
        );

    } catch (\Throwable $e) {

        Log::error(
            'ATS Corphive Job Details Error: '
            . $e->getMessage(),
            [
                'corphive_job_id' =>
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
                null
            ),
            500
        );
    }
}


    /*
    |--------------------------------------------------------------------------
    | Change Corphive Job Status
    |--------------------------------------------------------------------------
    |
    | 0 = Inactive
    | 1 = Active
    |--------------------------------------------------------------------------
    */

 /*
|--------------------------------------------------------------------------
| Change Corphive Job Status
|--------------------------------------------------------------------------
|
| Payload:
|
| id
| job_status
|--------------------------------------------------------------------------
*/

public function changeStatus(Request $request)
{
    try {

        /*
        |--------------------------------------------------------------------------
        | ATS Sanctum User
        |--------------------------------------------------------------------------
        */

        $loggedInUser =
            $request->user();

        if (! $loggedInUser) {

            return response()->json(
                data_res(
                    401,
                    'Unauthenticated.',
                    null
                ),
                401
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        */

        $validator =
            Validator::make(
                $request->all(),
                [
                    'id' => [
                        'required',
                        'integer',
                    ],

                    'job_status' => [
                        'required',
                        'integer',
                        'in:0,1',
                    ],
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
        | Corphive Config
        |--------------------------------------------------------------------------
        */

        $baseUrl =
            rtrim(
                (string) config(
                    'services.corphive.base_url'
                ),
                '/'
            );

        $authKey =
            config(
                'services.corphive.auth_key'
            );

        if (
            $baseUrl === ''
            ||
            empty($authKey)
        ) {

            return response()->json(
                data_res(
                    500,
                    'Corphive API configuration is missing.',
                    null
                ),
                500
            );
        }

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT
        |--------------------------------------------------------------------------
        |
        | id = actual Corphive jobs.id
        |
        | No ATS local lookup.
        | No ats_job_id lookup.
        |--------------------------------------------------------------------------
        */

        $payload = [
            'corphive_job_id' =>
                (int) $request->id,

            'job_status' =>
                (int) $request->job_status,
        ];

        /*
        |--------------------------------------------------------------------------
        | Call Corphive Status API
        |--------------------------------------------------------------------------
        */

        $response =
            Http::connectTimeout(8)
                ->timeout(30)
                ->withHeaders([
                    'authkey' =>
                        trim(
                            (string) $authKey
                        ),

                    'Accept' =>
                        'application/json',

                    'Content-Type' =>
                        'application/json',
                ])
                ->post(
                    $baseUrl
                    . '/api/ats/corphive/job-status',
                    $payload
                );

        $responseData =
            $response->json();

        /*
        |--------------------------------------------------------------------------
        | Error
        |--------------------------------------------------------------------------
        */

        if (
            ! $response->successful()
            ||
            ! is_array(
                $responseData
            )
            ||
            (int) (
                $responseData['status']
                ?? 0
            ) !== 200
        ) {

            Log::error(
                'ATS Corphive Job Status Error.',
                [
                    'corphive_job_id' =>
                        $request->id,

                    'http_status' =>
                        $response->status(),

                    'response' =>
                        $response->body(),
                ]
            );

            $httpCode =
                $response->status() === 404
                    ? 404
                    : (
                        $response->status() === 422
                            ? 422
                            : 502
                    );

            return response()->json(
                data_res(
                    $httpCode,

                    is_array($responseData)
                        ? (
                            $responseData['message']
                            ?? 'Unable to change Corphive job status.'
                        )
                        : 'Unable to change Corphive job status.',

                    is_array($responseData)
                        ? (
                            $responseData['data']
                            ?? null
                        )
                        : null
                ),
                $httpCode
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Corphive Job Status Notification
        |--------------------------------------------------------------------------
        */

        $organizationId =
            $loggedInUser->organization_id
            ?? 1;

        $corphiveNotificationUserIds =
            $this->corphiveSuperAdminNotificationUserIds(
                $organizationId,
                (int) $loggedInUser->id
            );

        if (! empty($corphiveNotificationUserIds)) {
            AtsNotificationService::sendToUsers(
                userIds:
                    $corphiveNotificationUserIds,

                module:
                    'corphive_jobs',

                process:
                    'corphive_job_status_updated',

                type:
                    'corphive_job_status_updated',

                title:
                    'Corphive Job Status Updated',

                message:
                    'Corphive job status has been updated to ' .
                    (
                        (int) $request->job_status === 1
                            ? 'Active'
                            : 'Inactive'
                    ) .
                    '.',

                entityType:
                    'corphive_job',

                entityId:
                    (int) $request->id,

                data: [
                    'corphive_job_id' =>
                        (int) $request->id,

                    'job_status' =>
                        (int) $request->job_status,

                    'status_name' =>
                        (int) $request->job_status === 1
                            ? 'Active'
                            : 'Inactive',
                ],

                redirectData: [
                    'module' =>
                        'corphive_jobs',

                    'screen' =>
                        'corphive_job_preview',

                    'corphive_job_id' =>
                        (int) $request->id,

                    'job_source' =>
                        'corphive_job',
                ],

                organizationId:
                    $organizationId,

                createdBy:
                    (int) $loggedInUser->id
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Success
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                $responseData['message']
                ?? 'Corphive job status changed successfully.',

                $responseData['data']
                ?? null
            ),
            200
        );

    } catch (\Throwable $e) {

        Log::error(
            'ATS Corphive Job Status Error: '
            . $e->getMessage(),
            [
                'corphive_job_id' =>
                    $request->id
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
                null
            ),
            500
        );
    }
}
/*
|--------------------------------------------------------------------------
| Delete Corphive Job
|--------------------------------------------------------------------------
|
| Payload:
|
| id
|--------------------------------------------------------------------------
|
| First Corphive remote job delete hogi.
| Remote success ke baad ATS local shadow job delete hogi.
|--------------------------------------------------------------------------
*/

public function destroy(Request $request)
{
    try {

        /*
        |--------------------------------------------------------------------------
        | ATS Sanctum User
        |--------------------------------------------------------------------------
        */

        $loggedInUser =
            $request->user();

        if (! $loggedInUser) {

            return response()->json(
                data_res(
                    401,
                    'Unauthenticated.',
                    null
                ),
                401
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        */

        $validator =
            Validator::make(
                $request->all(),
                [
                    'id' => [
                        'required',
                        'integer',
                    ],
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
        | Config
        |--------------------------------------------------------------------------
        */

        $baseUrl =
            rtrim(
                (string) config(
                    'services.corphive.base_url'
                ),
                '/'
            );

        $authKey =
            config(
                'services.corphive.auth_key'
            );

        if (
            $baseUrl === ''
            ||
            empty($authKey)
        ) {

            return response()->json(
                data_res(
                    500,
                    'Corphive API configuration is missing.',
                    null
                ),
                500
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Delete Actual Corphive Job
        |--------------------------------------------------------------------------
        |
        | No local ATS lookup.
        |--------------------------------------------------------------------------
        */

        $response =
            Http::connectTimeout(8)
                ->timeout(30)
                ->withHeaders([
                    'authkey' =>
                        trim(
                            (string) $authKey
                        ),

                    'Accept' =>
                        'application/json',

                    'Content-Type' =>
                        'application/json',
                ])
                ->delete(
                    $baseUrl
                    . '/api/ats/corphive/job-delete',
                    [
                        'corphive_job_id' =>
                            (int) $request->id,
                    ]
                );

        $responseData =
            $response->json();

        /*
        |--------------------------------------------------------------------------
        | Failure
        |--------------------------------------------------------------------------
        */

        if (
            ! $response->successful()
            ||
            ! is_array(
                $responseData
            )
            ||
            (int) (
                $responseData['status']
                ?? 0
            ) !== 200
        ) {

            Log::error(
                'ATS Corphive Job Delete Error.',
                [
                    'corphive_job_id' =>
                        $request->id,

                    'http_status' =>
                        $response->status(),

                    'response' =>
                        $response->body(),
                ]
            );

            $httpCode =
                $response->status() === 404
                    ? 404
                    : (
                        $response->status() === 422
                            ? 422
                            : 502
                    );

            return response()->json(
                data_res(
                    $httpCode,

                    is_array($responseData)
                        ? (
                            $responseData['message']
                            ?? 'Unable to delete Corphive job.'
                        )
                        : 'Unable to delete Corphive job.',

                    is_array($responseData)
                        ? (
                            $responseData['data']
                            ?? null
                        )
                        : null
                ),
                $httpCode
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Corphive Job Delete Notification
        |--------------------------------------------------------------------------
        */

        $organizationId =
            $loggedInUser->organization_id
            ?? 1;

        $corphiveNotificationUserIds =
            $this->corphiveSuperAdminNotificationUserIds(
                $organizationId,
                (int) $loggedInUser->id
            );

        if (! empty($corphiveNotificationUserIds)) {
            AtsNotificationService::sendToUsers(
                userIds:
                    $corphiveNotificationUserIds,

                module:
                    'corphive_jobs',

                process:
                    'corphive_job_deleted',

                type:
                    'corphive_job_deleted',

                title:
                    'Corphive Job Deleted',

                message:
                    'Corphive job has been deleted.',

                entityType:
                    'corphive_job',

                entityId:
                    (int) $request->id,

                data: [
                    'corphive_job_id' =>
                        (int) $request->id,
                ],

                redirectData: [
                    'module' =>
                        'corphive_jobs',

                    'screen' =>
                        'corphive_job_list',

                    'job_source' =>
                        'corphive_job',
                ],

                organizationId:
                    $organizationId,

                createdBy:
                    (int) $loggedInUser->id
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Success
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                $responseData['message']
                ?? 'Corphive job deleted successfully.',

                $responseData['data']
                ?? null
            ),
            200
        );

    } catch (\Throwable $e) {

        Log::error(
            'ATS Corphive Job Delete Error: '
            . $e->getMessage(),
            [
                'corphive_job_id' =>
                    $request->id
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
                null
            ),
            500
        );
    }
}

    /*
    |--------------------------------------------------------------------------
    | Corphive Job Payload
    |--------------------------------------------------------------------------
    |
    | Keep keys exactly same as Corphive existing save API.
    |--------------------------------------------------------------------------
    */

    private function jobPayload(
        Request $request
    ): array {
        return [
            'job_title' =>
                $request->job_title,

            'job_description' =>
                $request->job_description,

            'min_ctc' =>
                $request->min_ctc,

            'max_ctc' =>
                $request->max_ctc,

            'job_experience' =>
                $request->job_experience,

            /*
            |--------------------------------------------------------------------------
            | Existing Corphive spelling retained intentionally.
            |--------------------------------------------------------------------------
            */

            'job_qalification' =>
                $request->job_qalification,

            'job_type_id' =>
                (int) $request->job_type_id,

            'job_company_id' =>
                (int) $request->job_company_id,

            'job_category_id' =>
                (int) $request->job_category_id,

            'job_country_id' =>
                (int) $request->job_country_id,

            'job_state_id' =>
                (int) $request->job_state_id,

            'job_city_id' =>
                (int) $request->job_city_id,

            'skills' =>
                array_values(
                    array_map(
                        'intval',
                        $request->skills
                        ?? []
                    )
                ),

            'job_note' =>
                $request->job_note,

            'job_meta_title' =>
                $request->job_meta_title,

            'job_meta_description' =>
                $request->job_meta_description,

            'job_meta_keywords' =>
                $request->job_meta_keywords,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Corphive Notification Recipients
    |--------------------------------------------------------------------------
    */

    private function corphiveSuperAdminNotificationUserIds(
        int $organizationId,
        ?int $excludeUserId = null
    ): array {
        return User::query()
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