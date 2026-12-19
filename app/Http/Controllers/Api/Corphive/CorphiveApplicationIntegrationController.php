<?php

namespace App\Http\Controllers\Api\Corphive;

use App\Http\Controllers\Controller;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class CorphiveApplicationIntegrationController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Corphive Applications Listing
    |--------------------------------------------------------------------------
    */

public function index(Request $request)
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
                    'corphive_job_id' => [
                        'nullable',
                        'integer',
                    ],

                    'ats_job_id' => [
                        'nullable',
                        'integer',
                    ],

                    'job_source' => [
                        'nullable',
                        'string',
                        'in:all,corphive_job,ats_posted_corphive_job',
                    ],

                    'search' => [
                        'nullable',
                        'string',
                        'max:255',
                    ],

                    'application_status' => [
                        'nullable',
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
                        'in:recently_applied,oldest_applied,a_to_z,z_to_a',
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
        | Filters
        |--------------------------------------------------------------------------
        */

        $query = [];

        $allowedFilters = [
            'corphive_job_id',
            'ats_job_id',
            'job_source',
            'search',
            'application_status',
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

                $query[$filter] =
                    $request->input($filter);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | ATS -> Corphive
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
                    . '/api/ats/corphive/applications',
                    $query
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
            ! is_array($responseData)
            ||
            (int) (
                $responseData['status']
                ?? 0
            ) !== 200
        ) {

            Log::error(
                'ATS Corphive Applications API Error.',
                [
                    'http_status' =>
                        $response->status(),

                    'response' =>
                        $response->body(),
                ]
            );

            $httpCode =
                $response->status() === 422
                    ? 422
                    : (
                        $response->status() === 404
                            ? 404
                            : 502
                    );

            return response()->json(
                data_res(
                    $httpCode,

                    is_array($responseData)
                        ? (
                            $responseData['message']
                            ?? 'Unable to fetch Corphive applications.'
                        )
                        : 'Unable to fetch Corphive applications.',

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
        | Existing Response
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'Corphive applications fetched successfully.',
                $responseData['data']
                ?? []
            ),
            200
        );

    } catch (Exception $e) {

        Log::error(
            'ATS Corphive Application Listing Error: '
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
    | Corphive Applicant Details
    |--------------------------------------------------------------------------
    */

    public function show(Request $request)
    {
        try {

            /*
            |--------------------------------------------------------------------------
            | ATS Sanctum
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
                        'application_id' => [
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
            | ATS -> Corphive Details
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
                        . '/api/ats/corphive/application-details',
                        [
                            'application_id' =>
                                (int) $request->application_id,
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
                    'ATS Corphive Applicant Details API Error.',
                    [
                        'application_id' =>
                            $request->application_id,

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
                                ?? 'Unable to fetch Corphive applicant details.'
                            )
                            : 'Unable to fetch Corphive applicant details.',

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
            | Response
            |--------------------------------------------------------------------------
            */

            return response()->json(
                data_res(
                    200,
                    'Corphive applicant details fetched successfully.',
                    $responseData['data']
                    ?? []
                ),
                200
            );

        } catch (Exception $e) {

            Log::error(
                'ATS Corphive Applicant Details Error: '
                . $e->getMessage(),
                [
                    'application_id' =>
                        $request->application_id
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
}