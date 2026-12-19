<?php

namespace App\Http\Controllers\Api\Mis;

use App\Http\Controllers\Controller;
use App\Services\Mis\AtsDailyMisService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class AtsMisController extends Controller
{
    public function dailyPreview(
        Request $request,
        AtsDailyMisService $misService
    ) {
        try {

            /*
            |--------------------------------------------------------------------------
            | Logged In User
            |--------------------------------------------------------------------------
            */

            $user =
                $request->user();

            if (! $user) {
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
            | Super Admin Only
            |--------------------------------------------------------------------------
            */

            $isSuperAdmin =
                (int) $user->id === 1
                ||
                (
                    method_exists(
                        $user,
                        'hasRole'
                    )
                    &&
                    $user->hasRole(
                        'super-admin'
                    )
                );

            if (! $isSuperAdmin) {
                return response()->json(
                    data_res(
                        403,
                        'You are not authorized to view ATS MIS reports.',
                        null
                    ),
                    403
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
                        'date' => [
                            'nullable',
                            'date_format:Y-m-d',
                        ],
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
            | Organization
            |--------------------------------------------------------------------------
            */

            $organizationId =
                $user->organization_id
                ?? 1;

            /*
            |--------------------------------------------------------------------------
            | Generate Preview
            |--------------------------------------------------------------------------
            |
            | No report row is stored.
            | No email is sent.
            |
            |--------------------------------------------------------------------------
            */

            $mis =
                $misService->generate(
                    organizationId:
                        (int) $organizationId,

                    reportDate:
                        $request->filled(
                            'date'
                        )
                            ? $request->date
                            : null
                );

            /*
            |--------------------------------------------------------------------------
            | Response
            |--------------------------------------------------------------------------
            */

            return response()->json(
                data_res(
                    200,
                    'Daily ATS MIS generated successfully.',
                    $mis
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'ATS daily MIS preview error: ' .
                $e->getMessage(),
                [
                    'user_id' =>
                        $request->user()->id
                        ?? null,

                    'organization_id' =>
                        $request->user()->organization_id
                        ?? null,

                    'date' =>
                        $request->date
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
}
