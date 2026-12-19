<?php

namespace App\Http\Controllers\Api\Candidates;

use App\Http\Controllers\Controller;
use App\Imports\CandidatesImport;
use App\Jobs\ExportCandidatesJob;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidateFileProcess;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Candidates\CandidateProfessionalDetail;
use App\Models\Candidates\CandidateResume;
use App\Models\Candidates\CandidateSkill;
use App\Models\Candidates\CandidateTag;
use App\Models\Job\JobBasicDetail;
use App\Models\Pipeline\Pipeline;
use App\Models\Pipeline\PipelineStage;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class CandidateController extends Controller
{
    private function visibleUserIds($user): array
    {
        return method_exists($user, 'visibleUserIds') ? $user->visibleUserIds() : [$user->id];
    }


    // Import and Export candidates
private function normalizedCandidateExportFilters(Request $request): array
{
    $filters = collect($request->all())
        ->except([
            'page',
            'per_page',
            'export_limit',
        ])
        ->reject(function ($value) {
            return is_null($value) || $value === '';
        })
        ->toArray();

    /*
    |--------------------------------------------------------------------------
    | Normalize selected candidate IDs
    |--------------------------------------------------------------------------
    */
    if (! empty($filters['candidate_ids'])) {
        $filters['candidate_ids'] = collect($filters['candidate_ids'])
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();
    }

    /*
    |--------------------------------------------------------------------------
    | Stable default sorting
    |--------------------------------------------------------------------------
    */
    if (empty($filters['sort_by'])) {
        $filters['sort_by'] = 'oldest_added';
    }

    ksort($filters);

    return $filters;
}

/*
|--------------------------------------------------------------------------
| Replace exportCandidates() with this complete method
|--------------------------------------------------------------------------
*/
public function importCandidates(Request $request)
{
    try {
        $validator = Validator::make($request->all(), [
            'file' => [
                'required',
                'file',
                'mimes:xlsx,xls,csv',
                'max:20480',
            ],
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

        if (! $request->hasFile('file')) {
            return response()->json(
                data_res(
                    201,
                    'Candidate import file is required.',
                    [
                        'file' => [
                            'The file field is required.',
                        ],
                    ]
                ),
                201
            );
        }

        $user = $request->user();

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

        $organizationId = $user->organization_id ?? 1;
        $file = $request->file('file');

        if (! $file->isValid()) {
            return response()->json(
                data_res(
                    201,
                    'Uploaded candidate import file is invalid.',
                    [
                        'file' => [
                            'The uploaded file could not be processed.',
                        ],
                    ]
                ),
                201
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Generate SHA-256 hash for duplicate file protection
        |--------------------------------------------------------------------------
        */
        $fileHash = hash_file(
            'sha256',
            $file->getRealPath()
        );

        if (! $fileHash) {
            return response()->json(
                data_res(
                    500,
                    'Unable to generate import file hash.',
                    null
                ),
                500
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Prevent same file from being imported again
        |--------------------------------------------------------------------------
        */
        $existingProcess = CandidateFileProcess::query()
            ->where('organization_id', $organizationId)
            ->where('created_by', $user->id)
            ->where('type', 'import')
            ->where('file_hash', $fileHash)
            ->first();

        if ($existingProcess) {
            return response()->json(
                data_res(
                    201,
                    'This candidate import file has already been uploaded.',
                    [
                        'process_id' => $existingProcess->id,
                        'status' => $existingProcess->status,
                        'file_name' => $existingProcess->original_file_name,
                        'total_rows' => $existingProcess->total_rows,
                        'processed_rows' => $existingProcess->processed_rows,
                        'success_rows' => $existingProcess->success_rows,
                        'failed_rows' => $existingProcess->failed_rows,
                    ]
                ),
                201
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Store uploaded file
        |--------------------------------------------------------------------------
        */
        $storedPath = $file->store(
            'candidate-imports/' . $organizationId,
            'local'
        );

        if (! $storedPath) {
            return response()->json(
                data_res(
                    500,
                    'Unable to store candidate import file.',
                    null
                ),
                500
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Create import process
        |--------------------------------------------------------------------------
        */
        $process = CandidateFileProcess::create([
            'organization_id' => $organizationId,
            'created_by' => $user->id,

            'type' => 'import',
            'status' => 'pending',

            'original_file_name' => $file->getClientOriginalName(),
            'file_hash' => $fileHash,
            'filter_hash' => null,

            'stored_file_path' => $storedPath,
            'output_file_path' => null,

            'total_rows' => 0,
            'processed_rows' => 0,
            'success_rows' => 0,
            'failed_rows' => 0,

            'requested_rows' => 0,
            'start_offset' => 0,
            'end_offset' => 0,

            'filters' => null,
            'errors' => null,
            'failure_message' => null,

            'started_at' => null,
            'completed_at' => null,
        ]);

        /*
        |--------------------------------------------------------------------------
        | Queue candidate import
        |--------------------------------------------------------------------------
        */
        Excel::queueImport(
            new CandidatesImport(
                $process->id,
                $user->id,
                $organizationId
            ),
            $storedPath,
            'local'
        )->allOnQueue('candidate-imports');

        return response()->json(
            data_res(
                202,
                'Candidate import started successfully.',
                [
                    'process_id' => $process->id,
                    'status' => $process->status,
                    'file_name' => $process->original_file_name,
                ]
            ),
            202
        );

    } catch (\Illuminate\Database\QueryException $e) {
        /*
        | Duplicate file protection in case two identical requests arrive
        | simultaneously and database unique index blocks the second request.
        */
        if (
            str_contains(
                strtolower($e->getMessage()),
                'ats_candidate_file_process_file_hash_unique'
            ) ||
            str_contains(
                strtolower($e->getMessage()),
                'duplicate entry'
            )
        ) {
            $user = $request->user();
            $file = $request->file('file');

            $fileHash = $file && $file->isValid()
                ? hash_file('sha256', $file->getRealPath())
                : null;

            $existingProcess = $fileHash
                ? CandidateFileProcess::query()
                    ->where(
                        'organization_id',
                        $user->organization_id ?? 1
                    )
                    ->where('created_by', $user->id)
                    ->where('type', 'import')
                    ->where('file_hash', $fileHash)
                    ->first()
                : null;

            return response()->json(
                data_res(
                    201,
                    'This candidate import file has already been uploaded.',
                    $existingProcess ? [
                        'process_id' => $existingProcess->id,
                        'status' => $existingProcess->status,
                        'file_name' => $existingProcess->original_file_name,
                    ] : null
                ),
                201
            );
        }

        Log::error('Candidate import database error: ' . $e->getMessage(), [
            'line' => $e->getLine(),
            'file' => $e->getFile(),
        ]);

        return response()->json(
            data_res(
                500,
                Config::get('api_messages.went_wrong'),
                null
            ),
            500
        );

    } catch (\Throwable $e) {
        Log::error('Candidate import start error: ' . $e->getMessage(), [
            'line' => $e->getLine(),
            'file' => $e->getFile(),
            'trace' => $e->getTraceAsString(),
        ]);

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

public function exportCandidates(Request $request)
{
    $maxRowsPerExport = 5000;
    $defaultRowsPerExport = 5000;
    $maxRowsPerUserPerDay = 200000;

    try {
        $validator = Validator::make($request->all(), [
            /*
            |--------------------------------------------------------------------------
            | Export controls
            |--------------------------------------------------------------------------
            */
            'export_limit' => [
                'nullable',
                'integer',
                'min:1',
                'max:' . $maxRowsPerExport,
            ],

            'candidate_ids' => [
                'nullable',
                'array',
                'min:1',
                'max:' . $maxRowsPerExport,
            ],

            'candidate_ids.*' => [
                'required',
                'integer',
                'min:1',
                'distinct',
            ],

            /*
            |--------------------------------------------------------------------------
            | Existing candidate filters
            |--------------------------------------------------------------------------
            */
            'search' => 'nullable|string',
            'status' => 'nullable|string|in:active,inactive,draft',
            'location' => 'nullable|string',
            'experience' => 'nullable|string|in:fresher,experienced',
            'experience_year' => 'nullable|integer|min:0|max:30',
            'experience_month' => 'nullable|integer|min:0|max:11',

            'sort_by' => [
                'nullable',
                'in:recently_added,oldest_added,new_to_old,old_to_new,a_to_z,z_to_a',
            ],

            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date',
            'email' => 'nullable|string',

            'name' => 'nullable|string|max:150',
            'gender' => 'nullable|string|max:100',
            'nationality' => 'nullable|string|max:100',
            'marital_status' => 'nullable|string|max:100',

            'industry' => 'nullable|string|max:255',
            'industry_id' => 'nullable',

            'functional_area' => 'nullable|string|max:255',
            'functional_area_id' => 'nullable',

            'work_mode' => 'nullable|string|max:100',
            'notice_period' => 'nullable|string|max:100',

            'current_ctc_min' => 'nullable|numeric|min:0',
            'current_ctc_max' => 'nullable|numeric|min:0',
            'expected_ctc_min' => 'nullable|numeric|min:0',
            'expected_ctc_max' => 'nullable|numeric|min:0',

            'source' => 'nullable|string|max:100',
            'added_by' => 'nullable',
            'owner' => 'nullable',

            'updated_from_date' => 'nullable|date',
            'updated_to_date' => 'nullable|date',

            'candidate_source' => [
                'nullable',
                'string',
                'in:all,ats_candidate,workassist_candidate,ats_registered,workassist_registered',
            ],

            'job_source' => [
                'nullable',
                'string',
                'in:all,ats_jobs_only,ats_posted_workassist_job,workassist_job',
            ],

            'job_id' => 'nullable|numeric',
            'pipeline_id' => 'nullable|numeric',
            'pipeline_stage_id' => 'nullable|numeric',
            'stage_id' => 'nullable|numeric',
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
        | Normalize selected IDs
        |--------------------------------------------------------------------------
        */
        $selectedCandidateIds = collect(
            $request->input('candidate_ids', [])
        )
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $hasSelectedCandidates = $selectedCandidateIds->isNotEmpty();

        $candidateSource = $this->normalizeCandidateSource(
            $request->input('candidate_source', 'all')
        );

        /*
        |--------------------------------------------------------------------------
        | Selected IDs require a definite platform
        |--------------------------------------------------------------------------
        | ATS and Workassist can have the same numeric ID.
        */
        if (
            $hasSelectedCandidates &&
            ! in_array(
                $candidateSource,
                [
                    'ats_candidate',
                    'workassist_candidate',
                ],
                true
            )
        ) {
            return response()->json(
                data_res(
                    201,
                    'Candidate source is required when exporting selected candidate IDs.',
                    [
                        'candidate_source' => [
                            'Use ats_candidate or workassist_candidate when candidate_ids are provided.',
                        ],
                    ]
                ),
                201
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Optional ATS selected-ID ownership validation
        |--------------------------------------------------------------------------
        */
        $organizationId = $user->organization_id ?? 1;
        $visibleUserIds = $this->visibleUserIds($user);

        if (
            $hasSelectedCandidates &&
            $candidateSource === 'ats_candidate'
        ) {
            $accessibleCandidateIds = Candidate::query()
                ->where('organization_id', $organizationId)
                ->whereIn('created_by', $visibleUserIds)
                ->whereIn('id', $selectedCandidateIds->all())
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values();

            $invalidCandidateIds = $selectedCandidateIds
                ->diff($accessibleCandidateIds)
                ->values();

            if ($invalidCandidateIds->isNotEmpty()) {
                return response()->json(
                    data_res(
                        201,
                        'Some selected ATS candidates were not found or are not accessible.',
                        [
                            'invalid_candidate_ids' =>
                                $invalidCandidateIds->all(),
                        ]
                    ),
                    201
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Requested export size
        |--------------------------------------------------------------------------
        */
        $clientRequestedLimit = (int) $request->input(
            'export_limit',
            $defaultRowsPerExport
        );

        $clientRequestedLimit = max(
            1,
            min(
                $clientRequestedLimit,
                $maxRowsPerExport
            )
        );

        /*
        | If IDs are selected, export cannot exceed selected ID count.
        */
        $requestedRowsBeforeDailyQuota = $hasSelectedCandidates
            ? min(
                $clientRequestedLimit,
                $selectedCandidateIds->count()
            )
            : $clientRequestedLimit;

        /*
        |--------------------------------------------------------------------------
        | Build normalized filters
        |--------------------------------------------------------------------------
        */
        $filters = $this->normalizedCandidateExportFilters(
            $request
        );

        if ($hasSelectedCandidates) {
            $filters['candidate_ids'] =
                $selectedCandidateIds->all();

            $filters['candidate_source'] =
                $candidateSource;
        }

        ksort($filters);

        $filterHash = hash(
            'sha256',
            json_encode(
                $filters,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            )
        );

        $result = DB::transaction(function () use (
            $user,
            $organizationId,
            $filters,
            $filterHash,
            $requestedRowsBeforeDailyQuota,
            $maxRowsPerUserPerDay,
            $hasSelectedCandidates
        ) {
            /*
            |--------------------------------------------------------------------------
            | Prevent simultaneous export requests
            |--------------------------------------------------------------------------
            */
            DB::table('users')
                ->where('id', $user->id)
                ->lockForUpdate()
                ->first();

            /*
            |--------------------------------------------------------------------------
            | Only one pending/processing export per user
            |--------------------------------------------------------------------------
            */
            $runningExport = CandidateFileProcess::query()
                ->where('organization_id', $organizationId)
                ->where('created_by', $user->id)
                ->where('type', 'export')
                ->whereIn('status', [
                    'pending',
                    'processing',
                ])
                ->latest('id')
                ->first();

            if ($runningExport) {
                return [
                    'running_export' => true,
                    'running_process' => $runningExport,
                    'quota_error' => false,
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Daily export quota
            |--------------------------------------------------------------------------
            */
            $usedOrReservedToday = (int) CandidateFileProcess::query()
                ->where('organization_id', $organizationId)
                ->where('created_by', $user->id)
                ->where('type', 'export')
                ->whereIn('status', [
                    'pending',
                    'processing',
                    'completed',
                    'completed_with_errors',
                ])
                ->whereBetween('created_at', [
                    now()->startOfDay(),
                    now()->endOfDay(),
                ])
                ->sum('requested_rows');

            $remainingToday = max(
                $maxRowsPerUserPerDay -
                $usedOrReservedToday,
                0
            );

            if ($remainingToday <= 0) {
                return [
                    'running_export' => false,
                    'quota_error' => true,
                    'used_or_reserved_today' =>
                        $usedOrReservedToday,
                    'remaining_today' => 0,
                ];
            }

            $requestedRows = min(
                $requestedRowsBeforeDailyQuota,
                $remainingToday
            );

            /*
            |--------------------------------------------------------------------------
            | Offset handling
            |--------------------------------------------------------------------------
            | Selected IDs always start from offset 0.
            |
            | Normal filtered export continues after the previous completed
            | export for the same normalized filters.
            */
            if ($hasSelectedCandidates) {
                $startOffset = 0;
            } else {
                $startOffset = (int) CandidateFileProcess::query()
                    ->where('organization_id', $organizationId)
                    ->where('created_by', $user->id)
                    ->where('type', 'export')
                    ->whereIn('status', [
                        'completed',
                        'completed_with_errors',
                    ])
                    ->where('filter_hash', $filterHash)
                    ->max('end_offset');
            }

            $plannedEndOffset =
                $startOffset + $requestedRows;

            $fileProcess = CandidateFileProcess::create([
                'organization_id' => $organizationId,
                'created_by' => $user->id,

                'type' => 'export',
                'status' => 'pending',

                'original_file_name' => null,
                'file_hash' => null,
                'filter_hash' => $filterHash,

                'stored_file_path' => null,
                'output_file_path' => null,

                'total_rows' => 0,
                'processed_rows' => 0,
                'success_rows' => 0,
                'failed_rows' => 0,

                'requested_rows' => $requestedRows,
                'start_offset' => $startOffset,
                'end_offset' => $plannedEndOffset,

                'filters' => $filters,
                'errors' => null,
                'failure_message' => null,

                'started_at' => null,
                'completed_at' => null,
            ]);

            return [
                'running_export' => false,
                'quota_error' => false,
                'process' => $fileProcess,

                'used_or_reserved_today' =>
                    $usedOrReservedToday +
                    $requestedRows,

                'remaining_today' => max(
                    $remainingToday -
                    $requestedRows,
                    0
                ),
            ];
        });

        /*
        |--------------------------------------------------------------------------
        | Previous export still running
        |--------------------------------------------------------------------------
        */
        if ($result['running_export'] ?? false) {
            /** @var CandidateFileProcess $runningExport */
            $runningExport =
                $result['running_process'];

            $message = $runningExport->status === 'pending'
                ? 'Your previous export is waiting in queue. Please wait for some time.'
                : 'Your previous export is processing. Please wait for completion.';

            $progress = $runningExport->requested_rows > 0
                ? min(
                    round(
                        (
                            $runningExport->processed_rows /
                            $runningExport->requested_rows
                        ) * 100,
                        2
                    ),
                    100
                )
                : 0;

            return response()->json(
                data_res(
                    202,
                    'Your previous candidate export is still in progress.',
                    [
                        'process_id' => $runningExport->id,
                        'status' => $runningExport->status,
                        'message' => $message,

                        'maximum_rows_requested' =>
                            $runningExport->requested_rows,

                        'start_offset' =>
                            $runningExport->start_offset,

                        'planned_end_offset' =>
                            $runningExport->end_offset,

                        'processed_rows' =>
                            $runningExport->processed_rows,

                        'success_rows' =>
                            $runningExport->success_rows,

                        'failed_rows' =>
                            $runningExport->failed_rows,

                        'progress_percentage' => $progress,
                        'filters' =>
                            $runningExport->filters,
                    ]
                ),
                202
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Daily limit reached
        |--------------------------------------------------------------------------
        */
        if ($result['quota_error'] ?? false) {
            return response()->json(
                data_res(
                    429,
                    'Daily candidate export limit reached.',
                    [
                        'daily_limit' =>
                            $maxRowsPerUserPerDay,

                        'exported_or_reserved_today' =>
                            $result['used_or_reserved_today'],

                        'remaining_today' => 0,

                        'next_reset_at' => now()
                            ->addDay()
                            ->startOfDay()
                            ->toDateTimeString(),
                    ]
                ),
                429
            );
        }

        /** @var CandidateFileProcess $fileProcess */
        $fileProcess = $result['process'];

        /*
        |--------------------------------------------------------------------------
        | Selected candidate export safety
        |--------------------------------------------------------------------------
        | Persist the exact selected IDs and force offset zero so the queue job
        | exports only the requested candidates in the same payload order.
        */
        if ($hasSelectedCandidates) {
            $filters['candidate_ids'] = $selectedCandidateIds
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();

            $filters['candidate_source'] = $candidateSource;

            ksort($filters);

            $selectedRows = min(
                count($filters['candidate_ids']),
                (int) $fileProcess->requested_rows
            );

            $fileProcess->update([
                'filters' => $filters,
                'start_offset' => 0,
                'end_offset' => $selectedRows,
                'requested_rows' => $selectedRows,
            ]);

            $fileProcess->refresh();
        }

        /*
        |--------------------------------------------------------------------------
        | Dispatch export job
        |--------------------------------------------------------------------------
        */
        ExportCandidatesJob::dispatch(
            $fileProcess->id,
            $organizationId,
            $visibleUserIds,
            $filters,
            $fileProcess->requested_rows,
            $fileProcess->start_offset
        )->onQueue('candidate-exports');

        return response()->json(
            data_res(
                202,
                'Candidate export started successfully.',
                [
                    'process_id' => $fileProcess->id,
                    'status' => $fileProcess->status,

                    'message' =>
                        'Export is waiting in queue. Please wait for some time.',

                    'export_mode' => $hasSelectedCandidates
                        ? 'selected_candidates'
                        : 'filtered_candidates',

                    'selected_candidate_count' =>
                        $hasSelectedCandidates
                            ? $selectedCandidateIds->count()
                            : 0,

                    'maximum_rows_this_export' =>
                        $fileProcess->requested_rows,

                    'start_offset' =>
                        $fileProcess->start_offset,

                    'planned_end_offset' =>
                        $fileProcess->end_offset,

                    'daily_limit' =>
                        $maxRowsPerUserPerDay,

                    'exported_or_reserved_today' =>
                        $result['used_or_reserved_today'],

                    'remaining_today' =>
                        $result['remaining_today'],

                    'filters' => $filters,
                ]
            ),
            202
        );

    } catch (Exception $e) {
        Log::error(
            'Candidate export start error: ' .
            $e->getMessage(),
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

/*
|--------------------------------------------------------------------------
| Replace candidateFileProcessStatus() with this method
|--------------------------------------------------------------------------
*/

public function candidateFileProcessStatus(Request $request, $processId)
{
    try {
        $user = $request->user();

        $process = CandidateFileProcess::query()
            ->where(
                'organization_id',
                $user->organization_id ?? 1
            )
            ->where('created_by', $user->id)
            ->find($processId);

        if (! $process) {
            return response()->json(
                data_res(
                    404,
                    'Candidate file process not found.',
                    null
                ),
                404
            );
        }

        $downloadUrl = null;

        if (
            $process->type === 'export' &&
            in_array(
                $process->status,
                ['completed', 'completed_with_errors'],
                true
            ) &&
            $process->output_file_path &&
            Storage::disk('local')->exists(
                $process->output_file_path
            )
        ) {
            $downloadUrl = route(
                'candidates.file-process.download',
                ['processId' => $process->id]
            );
        }

        $progressPercentage = $process->requested_rows > 0
            ? min(
                round(
                    (
                        $process->processed_rows /
                        $process->requested_rows
                    ) * 100,
                    2
                ),
                100
            )
            : 0;

        if (
            in_array(
                $process->status,
                ['completed', 'completed_with_errors'],
                true
            )
        ) {
            $progressPercentage = 100;
        }

        return response()->json(
            data_res(
                200,
                'Candidate file process fetched successfully.',
                [
                    'id' => $process->id,
                    'type' => $process->type,
                    'status' => $process->status,

                    'maximum_rows_requested' =>
                        $process->requested_rows,
                    'start_offset' => $process->start_offset,
                    'end_offset' => $process->end_offset,

                    'total_rows' => $process->total_rows,
                    'processed_rows' => $process->processed_rows,
                    'success_rows' => $process->success_rows,
                    'failed_rows' => $process->failed_rows,
                    'progress_percentage' => $progressPercentage,

                    'filters' => $process->filters,
                    'filter_hash' => $process->filter_hash,

                    'errors' => $process->errors,
                    'failure_message' => $process->failure_message,
                    'download_url' => $downloadUrl,

                    'started_at' => $process->started_at,
                    'completed_at' => $process->completed_at,
                ]
            ),
            200
        );

    } catch (Exception $e) {
        Log::error(
            'Candidate file process status error: ' .
            $e->getMessage()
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

/*
|--------------------------------------------------------------------------
| Keep or use this download method
|--------------------------------------------------------------------------
*/

public function downloadCandidateExport(Request $request, $processId)
{
    try {
        $user = $request->user();

        $process = CandidateFileProcess::query()
            ->where(
                'organization_id',
                $user->organization_id ?? 1
            )
            ->where('created_by', $user->id)
            ->where('type', 'export')
            ->whereIn('status', [
                'completed',
                'completed_with_errors',
            ])
            ->find($processId);

        if (
            ! $process ||
            ! $process->output_file_path ||
            ! Storage::disk('local')->exists(
                $process->output_file_path
            )
        ) {
            return response()->json(
                data_res(
                    404,
                    'Candidate export file not found.',
                    null
                ),
                404
            );
        }

        return Storage::disk('local')->download(
            $process->output_file_path,
            'candidates-export-' .
                $process->start_offset .
                '-to-' .
                $process->end_offset .
                '.csv',
            [
                'Content-Type' =>
                    'text/csv; charset=UTF-8',
            ]
        );

    } catch (Exception $e) {
        Log::error(
            'Candidate export download error: ' .
            $e->getMessage()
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
    // 

    private function normalizeCandidateSource(?string $candidateSource): string
    {
        if (empty($candidateSource)) {
            return 'all';
        }

        if ($candidateSource === 'ats_registered') {
            return 'ats_candidate';
        }

        if ($candidateSource === 'workassist_registered') {
            return 'workassist_candidate';
        }

        return $candidateSource;
    }

    private function normalizeMappingCandidateSource(?string $candidateSource): string
    {
        $candidateSource = $this->normalizeCandidateSource($candidateSource);

        if ($candidateSource === 'workassist_candidate') {
            return 'workassist_candidate';
        }

        return 'ats_candidate';
    }

    private function candidateSourceValuesForQuery(string $candidateSource): array
    {
        if ($candidateSource === 'ats_candidate') {
            return ['ats_candidate', 'ats_registered'];
        }

        if ($candidateSource === 'workassist_candidate') {
            return ['workassist_candidate', 'workassist_registered'];
        }

        return ['ats_candidate', 'ats_registered', 'workassist_candidate', 'workassist_registered'];
    }

    private function notUpdated($value)
    {
        if (is_null($value)) {
            return 'Not Updated';
        }

        if (is_string($value) && trim($value) === '') {
            return 'Not Updated';
        }

        return $value;
    }

    private function listStageDefault(): array
    {
        return [
            'id' => null,
            'name' => 'No Stage Found',
            'short_code' => 'no_stage_found',
        ];
    }

    private function listingOwner($id, $name, $email = null): array
    {
        return [
            'id' => $id,
            'name' => $this->notUpdated($name),
            'email' => $email,
        ];
    }


    

private function candidateRelations(): array
{
    return [
        'professionalDetail',
        'previousExperiences',
        'skills',
        'tags',
        'resumes',
        'pipelineMappings.job:id,job_title,slug',
        'pipelineMappings.pipeline:id,name,description,is_default,status',
        'pipelineMappings.pipeline.activeStages:id,pipeline_id,name,slug,sort_order,is_required,status',
        'pipelineMappings.pipelineStage:id,pipeline_id,name,slug,sort_order,is_required,status',
        'creator:id,first_name,last_name,email',
    ];
}


private function candidateMasterCacheKey($user, array $visibleUserIds): string
{
    $visibleUserIds = collect($visibleUserIds)
        ->map(fn ($id) => (int) $id)
        ->sort()
        ->values()
        ->implode(',');

    return 'ats:candidate-index-master-data:v4:' . md5(implode('|', [
        (int) ($user->organization_id ?? 1),
    ]));
}

private function forgetCandidateMasterCache($user): void
{
    Cache::forget(
        $this->candidateMasterCacheKey($user, $this->visibleUserIds($user))
    );
}

// public function index(Request $request)
// {
//     try {
//         $user = $request->user();
//         $visibleUserIds = $this->visibleUserIds($user);
//         $isSuperAdmin = (int) $user->id === 1 || $user->hasRole('super-admin');

//         $validator = Validator::make($request->all(), [
//             'search' => 'nullable|string',
//             'status' => 'nullable|string|in:active,inactive,draft',
//             'location' => 'nullable|string',
//             'experience' => 'nullable|string|in:fresher,experienced',
//             'experience_year' => 'nullable|integer|min:0|max:30',
//             'experience_month' => 'nullable|integer|min:0|max:11',
//             'sort_by' => 'nullable|in:recently_added,oldest_added,new_to_old,old_to_new,a_to_z,z_to_a',
//             'per_page' => 'nullable|numeric|min:1',
//             'page' => 'nullable|numeric|min:1',
//             'from_date' => 'nullable|date',
//             'to_date' => 'nullable|date',
//             'email' => 'nullable|string',

//             'name' => 'nullable|string|max:150',
//             'gender' => 'nullable|string|max:100',
//             'nationality' => 'nullable|string|max:100',
//             'marital_status' => 'nullable|string|max:100',
//             'industry' => 'nullable|string|max:255',
//             'industry_id' => 'nullable',
//             'functional_area' => 'nullable|string|max:255',
//             'functional_area_id' => 'nullable',
//             'work_mode' => 'nullable|string|max:100',
//             'notice_period' => 'nullable|string|max:100',
//             'current_ctc_min' => 'nullable|numeric|min:0',
//             'current_ctc_max' => 'nullable|numeric|min:0',
//             'expected_ctc_min' => 'nullable|numeric|min:0',
//             'expected_ctc_max' => 'nullable|numeric|min:0',
//             'source' => 'nullable|string|max:100',
//             'added_by' => 'nullable',
//             'owner' => 'nullable',
//             'updated_from_date' => 'nullable|date',
//             'updated_to_date' => 'nullable|date',

//             'candidate_source' => 'nullable|string|in:all,ats_all,ats_candidate,workassist_candidate,ats_registered,workassist_registered',
//             'job_source' => 'nullable|string|in:all,ats_jobs_only,ats_posted_workassist_job,workassist_job',
//             'job_id' => 'nullable|numeric',
//             'pipeline_id' => 'nullable|numeric',
//             'pipeline_stage_id' => 'nullable|numeric',
//             'stage_id' => 'nullable|numeric',
//         ]);

//         if ($validator->fails()) {
//             return response()->json(
//                 data_res(
//                     201,
//                     Config::get('api_messages.invalid'),
//                     $validator->errors()
//                 ),
//                 201
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Pagination
//         |--------------------------------------------------------------------------
//         */

//         $perPage = max(
//             1,
//             min(
//                 (int) $request->get(
//                     'per_page',
//                     10
//                 ),
//                 100
//             )
//         );

//         $page = max(
//             (int) $request->get(
//                 'page',
//                 1
//             ),
//             1
//         );

//         $candidateSource =
//             $this->normalizeCandidateSource(
//                 $request->candidate_source
//                 ??
//                 'all'
//             );

//         if ($candidateSource === 'ats_all') {
//             $candidateSource = 'ats_candidate';
//         }

//         $jobSource =
//             $request->job_source
//             ??
//             'all';

//         $pipelineStageId =
//             $request->pipeline_stage_id
//             ??
//             $request->stage_id;

//         $includeAtsCandidates =
//             in_array(
//                 $candidateSource,
//                 [
//                     'all',
//                     'ats_candidate',
//                 ],
//                 true
//             )
//             &&
//             in_array(
//                 $jobSource,
//                 [
//                     'all',
//                     'ats_jobs_only',
//                     'ats_posted_workassist_job',
//                 ],
//                 true
//             );

//         $includeWorkassistCandidates =
//             in_array(
//                 $candidateSource,
//                 [
//                     'all',
//                     'workassist_candidate',
//                 ],
//                 true
//             )
//             &&
//             in_array(
//                 $jobSource,
//                 [
//                     'all',
//                     'workassist_job',
//                     'ats_posted_workassist_job',
//                 ],
//                 true
//             );

//         /*
//         |--------------------------------------------------------------------------
//         | Restrict candidate source using source/owner filters
//         |--------------------------------------------------------------------------
//         */

//         if ($request->filled('source')) {

//             if (
//                 strcasecmp(
//                     trim(
//                         (string)
//                         $request->source
//                     ),
//                     'Workassist'
//                 ) === 0
//             ) {
//                 $includeAtsCandidates =
//                     false;

//             } else {

//                 $includeWorkassistCandidates =
//                     false;
//             }
//         }

//         foreach (
//             [
//                 'added_by',
//                 'owner',
//             ]
//             as $ownerFilter
//         ) {
//             if (
//                 ! $request->filled(
//                     $ownerFilter
//                 )
//             ) {
//                 continue;
//             }

//             $ownerValue =
//                 trim(
//                     (string)
//                     $request->get(
//                         $ownerFilter
//                     )
//                 );

//             if (
//                 strcasecmp(
//                     $ownerValue,
//                     'workassist'
//                 ) === 0
//             ) {
//                 $includeAtsCandidates =
//                     false;

//             } else {

//                 $includeWorkassistCandidates =
//                     false;
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | ATS Candidate Query
//         |--------------------------------------------------------------------------
//         */

//         $atsQuery =
//             Candidate::with(
//                 $this->candidateRelations()
//             )
//             ->when(! $isSuperAdmin, function ($query) use ($user) {
//                 $query->where('organization_id', $user->organization_id ?? 1)
//                     ->where('created_by', $user->id);
//             });

//         if (
//             ! $includeAtsCandidates
//         ) {
//             $atsQuery->whereRaw(
//                 '1 = 0'
//             );
//         }

//         $this->applyAtsCandidateFilters(
//             $atsQuery,
//             $request
//         );

//         $this->applyAtsPipelineFilters(
//             $atsQuery,
//             $request,
//             $jobSource,
//             $pipelineStageId
//         );

//         $atsCountQuery =
//             clone $atsQuery;

//         /*
//         |--------------------------------------------------------------------------
//         | ATS Dashboard Count Optimization
//         |--------------------------------------------------------------------------
//         |
//         | Response unchanged.
//         | Existing values remain the same.
//         |--------------------------------------------------------------------------
//         */

//         $atsDashboardCachePayload =
//             collect($request->all())
//                 ->except([
//                     'page',
//                     'per_page',
//                     'sort_by',
//                 ])
//                 ->sortKeys()
//                 ->toArray();

//         $atsDashboardCacheKey =
//             'ats:candidate-dashboard:v3:'
//             .
//             md5(
//                 json_encode([
//                     'organization_id' =>
//                         (int) (
//                             $user->organization_id
//                             ??
//                             1
//                         ),

//                     'login_user_id' => (int) $user->id,
//                     'is_super_admin' => $isSuperAdmin,
//                     'visible_user_ids' =>
//                         collect(
//                             $visibleUserIds
//                         )
//                             ->map(
//                                 fn ($id) =>
//                                     (int) $id
//                             )
//                             ->sort()
//                             ->values()
//                             ->toArray(),

//                     'filters' =>
//                         $atsDashboardCachePayload,
//                 ])
//             );

//         $atsDashboard =
//             Cache::remember(
//                 $atsDashboardCacheKey,
//                 now()->addSeconds(60),
//                 function () use (
//                     $atsCountQuery
//                 ) {
//                     $row =
//                         (clone $atsCountQuery)
//                             ->reorder()
//                             ->toBase()
//                             ->selectRaw(
//                                 "
//                                 COUNT(*) AS total_candidates,
//                                 SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_candidates,
//                                 SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) AS inactive_candidates,
//                                 SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_candidates,
//                                 SUM(CASE WHEN DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) AS new_candidates
//                                 "
//                             )
//                             ->first();

//                     return [
//                         'total_candidates' =>
//                             (int) (
//                                 $row
//                                     ->total_candidates
//                                 ??
//                                 0
//                             ),

//                         'active_candidates' =>
//                             (int) (
//                                 $row
//                                     ->active_candidates
//                                 ??
//                                 0
//                             ),

//                         'inactive_candidates' =>
//                             (int) (
//                                 $row
//                                     ->inactive_candidates
//                                 ??
//                                 0
//                             ),

//                         'draft_candidates' =>
//                             (int) (
//                                 $row
//                                     ->draft_candidates
//                                 ??
//                                 0
//                             ),

//                         'new_candidates' =>
//                             (int) (
//                                 $row
//                                     ->new_candidates
//                                 ??
//                                 0
//                             ),
//                     ];
//                 }
//             );

//         $atsTotal =
//             $atsDashboard[
//                 'total_candidates'
//             ]
//             ??
//             0;

//         $atsActive =
//             $atsDashboard[
//                 'active_candidates'
//             ]
//             ??
//             0;

//         $atsInactive =
//             $atsDashboard[
//                 'inactive_candidates'
//             ]
//             ??
//             0;

//         $atsDraft =
//             $atsDashboard[
//                 'draft_candidates'
//             ]
//             ??
//             0;

//         $atsNew =
//             $atsDashboard[
//                 'new_candidates'
//             ]
//             ??
//             0;

//         $this->applyAtsCandidateSorting(
//             $atsQuery,
//             $request
//         );

//         /*
//         |--------------------------------------------------------------------------
//         | Combined Pagination Initialization
//         |--------------------------------------------------------------------------
//         */

//         $atsCandidates =
//             collect();

//         $workassistCandidates =
//             collect();

//         $workassistTotal = 0;

//         $workassistDashboard = [
//             'active_candidates' => 0,
//             'new_candidates' => 0,
//             'inactive_candidates' => 0,
//             'draft_candidates' => 0,
//         ];

//         $globalOffset =
//             ($page - 1)
//             *
//             $perPage;

//         $atsOffset = 0;
//         $atsLimit = 0;
//         $workassistOffset = 0;

//         /*
//         |--------------------------------------------------------------------------
//         | Calculate Source-wise Limits And Offsets
//         |--------------------------------------------------------------------------
//         */

//         if (
//             $includeAtsCandidates
//             &&
//             $includeWorkassistCandidates
//         ) {

//             $atsBaseLimit =
//                 (int)
//                 ceil(
//                     $perPage / 2
//                 );

//             $previousAtsCount =
//                 min(
//                     $atsTotal,
//                     ($page - 1)
//                     *
//                     $atsBaseLimit
//                 );

//             $previousWorkassistCount =
//                 max(
//                     $globalOffset
//                     -
//                     $previousAtsCount,
//                     0
//                 );

//             $atsOffset =
//                 $previousAtsCount;

//             $atsRemaining =
//                 max(
//                     $atsTotal
//                     -
//                     $atsOffset,
//                     0
//                 );

//             $atsLimit =
//                 min(
//                     $atsBaseLimit,
//                     $atsRemaining
//                 );

//             $workassistOffset =
//                 $previousWorkassistCount;

//         } elseif (
//             $includeAtsCandidates
//         ) {

//             $atsOffset =
//                 $globalOffset;

//             $atsLimit =
//                 $perPage;

//         } elseif (
//             $includeWorkassistCandidates
//         ) {

//             $workassistOffset =
//                 $globalOffset;
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Fetch ONLY Required ATS Candidates
//         |--------------------------------------------------------------------------
//         */

//         if (
//             $includeAtsCandidates
//             &&
//             $atsLimit > 0
//         ) {

//             $atsCandidates =
//                 (clone $atsQuery)
//                     ->skip(
//                         $atsOffset
//                     )
//                     ->take(
//                         $atsLimit
//                     )
//                     ->get()
//                     ->map(
//                         function (
//                             $candidate
//                         ) use (
//                             $user,
//                             $request,
//                             $jobSource,
//                             $pipelineStageId
//                         ) {

//                             return $this
//                                 ->formatAtsCandidateListItem(
//                                     $candidate,
//                                     $user,
//                                     $request,
//                                     $jobSource,
//                                     $pipelineStageId
//                                 );
//                         }
//                     );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Fetch ONLY Required Workassist Candidates
//         |--------------------------------------------------------------------------
//         */

//         $workassistLimit =
//             $perPage
//             -
//             $atsCandidates
//                 ->count();

//         if (
//             $includeWorkassistCandidates
//             &&
//             $workassistLimit > 0
//         ) {

//             $workassistResult =
//                 $this->fetchWorkassistCandidates(
//                     $request,
//                     $workassistLimit,
//                     $workassistOffset,
//                     $jobSource,
//                     $pipelineStageId
//                 );

//             $workassistTotal =
//                 (int) (
//                     $workassistResult[
//                         'total'
//                     ]
//                     ??
//                     0
//                 );

//             $workassistDashboard =
//                 array_merge(
//                     $workassistDashboard,
//                     $workassistResult[
//                         'dashboard'
//                     ]
//                     ??
//                     []
//                 );

//             $workassistCandidates =
//                 collect(
//                     $workassistResult[
//                         'candidates'
//                     ]
//                     ??
//                     []
//                 );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | When Workassist Is Excluded
//         |--------------------------------------------------------------------------
//         */

//         if (
//             ! $includeWorkassistCandidates
//         ) {
//             $workassistTotal = 0;
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Merge Candidates
//         |--------------------------------------------------------------------------
//         */

//         $mergedCandidates =
//             $atsCandidates
//                 ->merge(
//                     $workassistCandidates
//                 )
//                 ->unique(
//                     function (
//                         $candidate
//                     ) {
//                         return (
//                             $candidate[
//                                 'candidate_source'
//                             ]
//                             ??
//                             'unknown'
//                         )
//                         .
//                         '_'
//                         .
//                         (
//                             $candidate[
//                                 'id'
//                             ]
//                             ??
//                             uniqid()
//                         );
//                     }
//                 )
//                 ->take(
//                     $perPage
//                 )
//                 ->values();

//         $totalCandidates =
//             $atsTotal
//             +
//             $workassistTotal;

//         /*
//         |--------------------------------------------------------------------------
//         | Laravel Paginator
//         |--------------------------------------------------------------------------
//         */

//         $paginatedCandidates =
//             new LengthAwarePaginator(
//                 $mergedCandidates,
//                 $totalCandidates,
//                 $perPage,
//                 $page,
//                 [
//                     'path' =>
//                         $request->url(),

//                     'query' =>
//                         $request->query(),
//                 ]
//             );

//         /*
//         |--------------------------------------------------------------------------
//         | Current Page Location Data
//         |--------------------------------------------------------------------------
//         */

//         $locationMasterData =
//             $mergedCandidates
//                 ->pluck(
//                     'location'
//                 )
//                 ->filter()
//                 ->reject(
//                     fn ($location) =>
//                         $location
//                         ===
//                         'Not Updated'
//                 )
//                 ->unique()
//                 ->map(
//                     fn ($location) => [
//                         'id' =>
//                             $location,

//                         'name' =>
//                             $location,
//                     ]
//                 )
//                 ->values()
//                 ->toArray();

//         /*
//         |--------------------------------------------------------------------------
//         | Dashboard
//         |--------------------------------------------------------------------------
//         */

//         $dashboard = [
//             'total_candidates' =>
//                 $totalCandidates,

//             'ats_registered' =>
//                 $atsTotal,

//             'workassist_registered' =>
//                 $workassistTotal,

//             'active_candidates' =>
//                 $atsActive
//                 +
//                 (int) (
//                     $workassistDashboard[
//                         'active_candidates'
//                     ]
//                     ??
//                     0
//                 ),

//             'new_candidates' =>
//                 $atsNew
//                 +
//                 (int) (
//                     $workassistDashboard[
//                         'new_candidates'
//                     ]
//                     ??
//                     0
//                 ),

//             'inactive_candidates' =>
//                 $atsInactive
//                 +
//                 (int) (
//                     $workassistDashboard[
//                         'inactive_candidates'
//                     ]
//                     ??
//                     0
//                 ),

//             'draft_candidates' =>
//                 $atsDraft
//                 +
//                 (int) (
//                     $workassistDashboard[
//                         'draft_candidates'
//                     ]
//                     ??
//                     0
//                 ),
//         ];

//         /*
//         |--------------------------------------------------------------------------
//         | Cached Constant Master Data
//         |--------------------------------------------------------------------------
//         */

//         $masterCacheKey =
//             $this->candidateMasterCacheKey(
//                 $user,
//                 $visibleUserIds
//             );

//         $masterData =
//             Cache::remember(
//                 $masterCacheKey,
//                 now()->addHours(6),
//                 fn () =>
//                     $this
//                         ->candidateListMasterData(
//                             $user,
//                             $visibleUserIds,
//                             $request,
//                             [],
//                             'all',
//                             'all',
//                             null,
//                             collect()
//                         )
//             );

//         /*
//         |--------------------------------------------------------------------------
//         | RESPONSE EXACTLY SAME
//         |--------------------------------------------------------------------------
//         */

//         return response()->json(
//             data_res(
//                 200,
//                 'Candidates fetched successfully',
//                 [
//                     'dashboard' =>
//                         $dashboard,

//                     'master_data' =>
//                         $masterData,

//                     'candidates' =>
//                         $paginatedCandidates,
//                 ]
//             ),
//             200
//         );

//     } catch (Exception $e) {

//         Log::error(
//             'Candidate list error: '
//             .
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
//                 null
//             ),
//             500
//         );
//     }
// }

public function index(Request $request)
{
    try {
        $user = $request->user();
        $visibleUserIds = $this->visibleUserIds($user);
        $isSuperAdmin = (int) $user->id === 1 || $user->hasRole('super-admin');

        $validator = Validator::make($request->all(), [
            'search' => 'nullable|string',
            'status' => 'nullable|string|in:active,inactive,draft',
            'location' => 'nullable|string',
            'experience' => 'nullable|string|in:fresher,experienced',
            'experience_year' => 'nullable|integer|min:0|max:30',
            'experience_month' => 'nullable|integer|min:0|max:11',
            'sort_by' => 'nullable|in:recently_added,oldest_added,new_to_old,old_to_new,a_to_z,z_to_a',
            'per_page' => 'nullable|numeric|min:1',
            'page' => 'nullable|numeric|min:1',
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date',
            'email' => 'nullable|string',

            'name' => 'nullable|string|max:150',
            'gender' => 'nullable|string|max:100',
            'nationality' => 'nullable|string|max:100',
            'marital_status' => 'nullable|string|max:100',
            'industry' => 'nullable|string|max:255',
            'industry_id' => 'nullable',
            'functional_area' => 'nullable|string|max:255',
            'functional_area_id' => 'nullable',
            'work_mode' => 'nullable|string|max:100',
            'notice_period' => 'nullable|string|max:100',
            'current_ctc_min' => 'nullable|numeric|min:0',
            'current_ctc_max' => 'nullable|numeric|min:0',
            'expected_ctc_min' => 'nullable|numeric|min:0',
            'expected_ctc_max' => 'nullable|numeric|min:0',
            'source' => 'nullable|string|max:100',
            'added_by' => 'nullable',
            'owner' => 'nullable',
            'updated_from_date' => 'nullable|date',
            'updated_to_date' => 'nullable|date',

            'candidate_source' => 'nullable|string|in:all,ats_all,ats_candidate,workassist_candidate,ats_registered,workassist_registered',
            'job_source' => 'nullable|string|in:all,ats_jobs_only,ats_posted_workassist_job,workassist_job',
            'job_id' => 'nullable|numeric',
            'pipeline_id' => 'nullable|numeric',
            'pipeline_stage_id' => 'nullable|numeric',
            'stage_id' => 'nullable|numeric',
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

        /*
        |--------------------------------------------------------------------------
        | Pagination
        |--------------------------------------------------------------------------
        */

        $perPage = max(
            1,
            min(
                (int) $request->get(
                    'per_page',
                    10
                ),
                100
            )
        );

        $page = max(
            (int) $request->get(
                'page',
                1
            ),
            1
        );

        $candidateSource =
            $this->normalizeCandidateSource(
                $request->candidate_source
                ??
                'all'
            );

        if ($candidateSource === 'ats_all') {
            $candidateSource = 'ats_candidate';
        }
        $search = trim((string) $request->input('search', ''));

$isCandidateIdSearch = ctype_digit($search)
    && strlen($search) < 10;

if ($isCandidateIdSearch) {
    $candidateSource = 'ats_candidate';
}

        $jobSource =
            $request->job_source
            ??
            'all';

        $pipelineStageId =
            $request->pipeline_stage_id
            ??
            $request->stage_id;

        $includeAtsCandidates =
            in_array(
                $candidateSource,
                [
                    'all',
                    'ats_candidate',
                ],
                true
            )
            &&
            in_array(
                $jobSource,
                [
                    'all',
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ],
                true
            );

        $includeWorkassistCandidates =
            in_array(
                $candidateSource,
                [
                    'all',
                    'workassist_candidate',
                ],
                true
            )
            &&
            in_array(
                $jobSource,
                [
                    'all',
                    'workassist_job',
                    'ats_posted_workassist_job',
                ],
                true
            );

        /*
        |--------------------------------------------------------------------------
        | Restrict candidate source using source/owner filters
        |--------------------------------------------------------------------------
        */

        if ($request->filled('source')) {

            if (
                strcasecmp(
                    trim(
                        (string)
                        $request->source
                    ),
                    'Workassist'
                ) === 0
            ) {
                $includeAtsCandidates =
                    false;

            } else {

                $includeWorkassistCandidates =
                    false;
            }
        }

        foreach (
            [
                'added_by',
                'owner',
            ]
            as $ownerFilter
        ) {
            if (
                ! $request->filled(
                    $ownerFilter
                )
            ) {
                continue;
            }

            $ownerValue =
                trim(
                    (string)
                    $request->get(
                        $ownerFilter
                    )
                );

            if (
                strcasecmp(
                    $ownerValue,
                    'workassist'
                ) === 0
            ) {
                $includeAtsCandidates =
                    false;

            } else {

                $includeWorkassistCandidates =
                    false;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | ATS Candidate Query
        |--------------------------------------------------------------------------
        */

        $atsQuery =
            Candidate::with(
                $this->candidateRelations()
            )
            ->when(! $isSuperAdmin, function ($query) use ($user, $request) {
                $query->where('organization_id', $user->organization_id ?? 1)
                    ->when(! $request->filled('search') || trim((string) $request->search) === '', function ($query) use ($user) {
                        $query->where('created_by', $user->id);
                    });
            });

        if (
            ! $includeAtsCandidates
        ) {
            $atsQuery->whereRaw(
                '1 = 0'
            );
        }

       if ($isCandidateIdSearch) {
    $atsQuery->where('ats_candidates.id', $search);

    $filterRequest = clone $request;
    $filterRequest->merge(['search' => null]);

    $this->applyAtsCandidateFilters(
        $atsQuery,
        $filterRequest
    );
} else {
    $this->applyAtsCandidateFilters(
        $atsQuery,
        $request
    );
}

        $this->applyAtsPipelineFilters(
            $atsQuery,
            $request,
            $jobSource,
            $pipelineStageId
        );

        $atsCountQuery =
            clone $atsQuery;

        /*
        |--------------------------------------------------------------------------
        | ATS Dashboard Count Optimization
        |--------------------------------------------------------------------------
        |
        | Response unchanged.
        | Existing values remain the same.
        |--------------------------------------------------------------------------
        */

        $atsDashboardCachePayload =
            collect($request->all())
                ->except([
                    'page',
                    'per_page',
                    'sort_by',
                ])
                ->sortKeys()
                ->toArray();

        $atsDashboardCacheKey =
            'ats:candidate-dashboard:v4:'
            .
            md5(
                json_encode([
                    'organization_id' =>
                        (int) (
                            $user->organization_id
                            ??
                            1
                        ),

                    'login_user_id' => (int) $user->id,
                    'is_super_admin' => $isSuperAdmin,
                    'visible_user_ids' =>
                        collect(
                            $visibleUserIds
                        )
                            ->map(
                                fn ($id) =>
                                    (int) $id
                            )
                            ->sort()
                            ->values()
                            ->toArray(),

                    'filters' =>
                        $atsDashboardCachePayload,
                ])
            );

        $atsDashboard =
            Cache::remember(
                $atsDashboardCacheKey,
                now()->addSeconds(60),
                function () use (
                    $atsCountQuery
                ) {
                    $row =
                        (clone $atsCountQuery)
                            ->reorder()
                            ->toBase()
                            ->selectRaw(
                                "
                                COUNT(*) AS total_candidates,
                                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_candidates,
                                SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) AS inactive_candidates,
                                SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_candidates,
                                SUM(CASE WHEN DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) AS new_candidates
                                "
                            )
                            ->first();

                    return [
                        'total_candidates' =>
                            (int) (
                                $row
                                    ->total_candidates
                                ??
                                0
                            ),

                        'active_candidates' =>
                            (int) (
                                $row
                                    ->active_candidates
                                ??
                                0
                            ),

                        'inactive_candidates' =>
                            (int) (
                                $row
                                    ->inactive_candidates
                                ??
                                0
                            ),

                        'draft_candidates' =>
                            (int) (
                                $row
                                    ->draft_candidates
                                ??
                                0
                            ),

                        'new_candidates' =>
                            (int) (
                                $row
                                    ->new_candidates
                                ??
                                0
                            ),
                    ];
                }
            );

        $atsTotal =
            $atsDashboard[
                'total_candidates'
            ]
            ??
            0;

        $atsActive =
            $atsDashboard[
                'active_candidates'
            ]
            ??
            0;

        $atsInactive =
            $atsDashboard[
                'inactive_candidates'
            ]
            ??
            0;

        $atsDraft =
            $atsDashboard[
                'draft_candidates'
            ]
            ??
            0;

        $atsNew =
            $atsDashboard[
                'new_candidates'
            ]
            ??
            0;

        $this->applyAtsCandidateSorting(
            $atsQuery,
            $request
        );

        /*
        |--------------------------------------------------------------------------
        | Combined Pagination Initialization
        |--------------------------------------------------------------------------
        */

        $atsCandidates =
            collect();

        $workassistCandidates =
            collect();

        $workassistTotal = 0;

        $workassistDashboard = [
            'active_candidates' => 0,
            'new_candidates' => 0,
            'inactive_candidates' => 0,
            'draft_candidates' => 0,
        ];

        $globalOffset =
            ($page - 1)
            *
            $perPage;

        $atsOffset = 0;
        $atsLimit = 0;
        $workassistOffset = 0;

        /*
        |--------------------------------------------------------------------------
        | Calculate Source-wise Limits And Offsets
        |--------------------------------------------------------------------------
        */

        if (
            $includeAtsCandidates
            &&
            $includeWorkassistCandidates
        ) {

            $atsBaseLimit =
                (int)
                ceil(
                    $perPage / 2
                );

            $previousAtsCount =
                min(
                    $atsTotal,
                    ($page - 1)
                    *
                    $atsBaseLimit
                );

            $previousWorkassistCount =
                max(
                    $globalOffset
                    -
                    $previousAtsCount,
                    0
                );

            $atsOffset =
                $previousAtsCount;

            $atsRemaining =
                max(
                    $atsTotal
                    -
                    $atsOffset,
                    0
                );

            $atsLimit =
                min(
                    $atsBaseLimit,
                    $atsRemaining
                );

            $workassistOffset =
                $previousWorkassistCount;

        } elseif (
            $includeAtsCandidates
        ) {

            $atsOffset =
                $globalOffset;

            $atsLimit =
                $perPage;

        } elseif (
            $includeWorkassistCandidates
        ) {

            $workassistOffset =
                $globalOffset;
        }

        /*
        |--------------------------------------------------------------------------
        | Fetch ONLY Required ATS Candidates
        |--------------------------------------------------------------------------
        */

        if (
            $includeAtsCandidates
            &&
            $atsLimit > 0
        ) {

            $atsCandidates =
                (clone $atsQuery)
                    ->skip(
                        $atsOffset
                    )
                    ->take(
                        $atsLimit
                    )
                    ->get()
                    ->map(
                        function (
                            $candidate
                        ) use (
                            $user,
                            $request,
                            $jobSource,
                            $pipelineStageId
                        ) {

                            return $this
                                ->formatAtsCandidateListItem(
                                    $candidate,
                                    $user,
                                    $request,
                                    $jobSource,
                                    $pipelineStageId
                                );
                        }
                    );
        }

        /*
        |--------------------------------------------------------------------------
        | Fetch ONLY Required Workassist Candidates
        |--------------------------------------------------------------------------
        */

        $workassistLimit =
            $perPage
            -
            $atsCandidates
                ->count();

        if (
            $includeWorkassistCandidates
            &&
            $workassistLimit > 0
        ) {

            $workassistResult =
                $this->fetchWorkassistCandidates(
                    $request,
                    $workassistLimit,
                    $workassistOffset,
                    $jobSource,
                    $pipelineStageId
                );

            $workassistTotal =
                (int) (
                    $workassistResult[
                        'total'
                    ]
                    ??
                    0
                );

            $workassistDashboard =
                array_merge(
                    $workassistDashboard,
                    $workassistResult[
                        'dashboard'
                    ]
                    ??
                    []
                );

            $workassistCandidates =
                collect(
                    $workassistResult[
                        'candidates'
                    ]
                    ??
                    []
                );
        }

        /*
        |--------------------------------------------------------------------------
        | When Workassist Is Excluded
        |--------------------------------------------------------------------------
        */

        if (
            ! $includeWorkassistCandidates
        ) {
            $workassistTotal = 0;
        }

        /*
        |--------------------------------------------------------------------------
        | Merge Candidates
        |--------------------------------------------------------------------------
        */

        $mergedCandidates =
            $atsCandidates
                ->merge(
                    $workassistCandidates
                )
                ->unique(
                    function (
                        $candidate
                    ) {
                        return (
                            $candidate[
                                'candidate_source'
                            ]
                            ??
                            'unknown'
                        )
                        .
                        '_'
                        .
                        (
                            $candidate[
                                'id'
                            ]
                            ??
                            uniqid()
                        );
                    }
                )
                ->take(
                    $perPage
                )
                ->values();

        $totalCandidates =
            $atsTotal
            +
            $workassistTotal;

        /*
        |--------------------------------------------------------------------------
        | Laravel Paginator
        |--------------------------------------------------------------------------
        */

        $paginatedCandidates =
            new LengthAwarePaginator(
                $mergedCandidates,
                $totalCandidates,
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
        | Current Page Location Data
        |--------------------------------------------------------------------------
        */

        $locationMasterData =
            $mergedCandidates
                ->pluck(
                    'location'
                )
                ->filter()
                ->reject(
                    fn ($location) =>
                        $location
                        ===
                        'Not Updated'
                )
                ->unique()
                ->map(
                    fn ($location) => [
                        'id' =>
                            $location,

                        'name' =>
                            $location,
                    ]
                )
                ->values()
                ->toArray();

        /*
        |--------------------------------------------------------------------------
        | Dashboard
        |--------------------------------------------------------------------------
        */

        $dashboard = [
            'total_candidates' =>
                $totalCandidates,

            'ats_registered' =>
                $atsTotal,

            'workassist_registered' =>
                $workassistTotal,

            'active_candidates' =>
                $atsActive
                +
                (int) (
                    $workassistDashboard[
                        'active_candidates'
                    ]
                    ??
                    0
                ),

            'new_candidates' =>
                $atsNew
                +
                (int) (
                    $workassistDashboard[
                        'new_candidates'
                    ]
                    ??
                    0
                ),

            'inactive_candidates' =>
                $atsInactive
                +
                (int) (
                    $workassistDashboard[
                        'inactive_candidates'
                    ]
                    ??
                    0
                ),

            'draft_candidates' =>
                $atsDraft
                +
                (int) (
                    $workassistDashboard[
                        'draft_candidates'
                    ]
                    ??
                    0
                ),
        ];

        /*
        |--------------------------------------------------------------------------
        | Cached Constant Master Data
        |--------------------------------------------------------------------------
        */

        $masterCacheKey =
            $this->candidateMasterCacheKey(
                $user,
                $visibleUserIds
            );

        $masterData =
            Cache::remember(
                $masterCacheKey,
                now()->addHours(6),
                fn () =>
                    $this
                        ->candidateListMasterData(
                            $user,
                            $visibleUserIds,
                            $request,
                            [],
                            'all',
                            'all',
                            null,
                            collect()
                        )
            );

        /*
        |--------------------------------------------------------------------------
        | RESPONSE EXACTLY SAME
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'Candidates fetched successfully',
                [
                    'dashboard' =>
                        $dashboard,

                    'master_data' =>
                        $masterData,

                    'candidates' =>
                        $paginatedCandidates,
                ]
            ),
            200
        );

    } catch (Exception $e) {

        Log::error(
            'Candidate list error: '
            .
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
                null
            ),
            500
        );
    }
}




private function fetchWorkassistCandidates(
    Request $request,
    int $perPage,
    int $offset,
    string $jobSource,
    $pipelineStageId
): array {
    $default = [
        'candidates' => collect(),
        'total' => 0,
        'dashboard' => [
            'active_candidates' => 0,
            'new_candidates' => 0,
            'inactive_candidates' => 0,
            'draft_candidates' => 0,
        ],
    ];

    try {
        /*
        |--------------------------------------------------------------------------
        | Never Request More Than Current Required Page Size
        |--------------------------------------------------------------------------
        */

        $perPage = max(
            1,
            min(
                $perPage,
                100
            )
        );

        $offset = max(
            $offset,
            0
        );

        $payload =
            $this->workassistCandidatePayload(
                $request,
                $perPage,
                $offset,
                $jobSource,
                $pipelineStageId
            );

        $url =
            rtrim(
                env(
                    'WORKASSIST_API_URL'
                ),
                '/'
            )
            .
            '/api/v1/ats/job-seekers';

        /*
        |--------------------------------------------------------------------------
        | Short-lived API Cache
        |--------------------------------------------------------------------------
        |
        | Same page + same filters for 30 seconds will not hit Workassist again.
        |
        */

        $cacheKey =
            'ats:workassist:candidates:v2:'
            .
            md5(
                json_encode(
                    $payload,
                    JSON_UNESCAPED_UNICODE
                    |
                    JSON_UNESCAPED_SLASHES
                )
            );

        $json =
            Cache::remember(
                $cacheKey,
                now()->addSeconds(30),
                function () use (
                    $url,
                    $payload
                ) {

                    $response =
                        Http::timeout(30)
                            ->connectTimeout(8)
                            ->retry(
                                1,
                                500
                            )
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
                                $url,
                                $payload
                            );

                    Log::info(
                        'Workassist candidate API response debug',
                        [
                            'url' =>
                                $url,

                            'status' =>
                                $response
                                    ->status(),

                            'payload' =>
                                $payload,

                            'body_sample' =>
                                substr(
                                    $response
                                        ->body(),
                                    0,
                                    2000
                                ),
                        ]
                    );

                    if (
                        ! $response
                            ->successful()
                    ) {
                        return null;
                    }

                    return $response
                        ->json();
                }
            );

        if (
            ! is_array($json)
        ) {
            return $default;
        }

        /*
        |--------------------------------------------------------------------------
        | Support Existing Response Paths
        |--------------------------------------------------------------------------
        */

        $data =
            data_get(
                $json,
                'data.job_seekers.data'
            );

        if (
            is_null($data)
        ) {
            $data =
                data_get(
                    $json,
                    'data.candidates.data'
                );
        }

        if (
            is_null($data)
        ) {
            $data =
                data_get(
                    $json,
                    'data.data'
                );
        }

        if (
            is_null($data)
        ) {
            $data =
                data_get(
                    $json,
                    'data.job_seekers'
                );
        }

        if (
            is_null($data)
        ) {
            $data =
                data_get(
                    $json,
                    'data'
                );
        }

        if (
            ! is_array($data)
        ) {
            $data = [];
        }

        /*
        |--------------------------------------------------------------------------
        | If Data Is Paginator Object
        |--------------------------------------------------------------------------
        */

        if (
            isset($data['data'])
            &&
            is_array(
                $data['data']
            )
        ) {
            $data =
                $data['data'];
        }

        /*
        |--------------------------------------------------------------------------
        | Total
        |--------------------------------------------------------------------------
        */

        $total =
            data_get(
                $json,
                'data.job_seekers.total'
            );

        if (
            is_null($total)
        ) {
            $total =
                data_get(
                    $json,
                    'data.candidates.total'
                );
        }

        if (
            is_null($total)
        ) {
            $total =
                data_get(
                    $json,
                    'data.total'
                );
        }

        if (
            is_null($total)
        ) {
            $total =
                count($data);
        }

        /*
        |--------------------------------------------------------------------------
        | Format ONLY Current Page Records
        |--------------------------------------------------------------------------
        */

        $items =
            collect($data)
                ->filter(
                    fn ($candidate) =>
                        is_array(
                            $candidate
                        )
                )
                ->map(
                    fn ($candidate) =>
                        $this
                            ->formatWorkassistCandidateListItem(
                                $candidate
                            )
                )
                ->values();

        return [
            'candidates' =>
                $items,

            'total' =>
                (int) $total,

            'dashboard' => [
                'active_candidates' =>
                    (int)
                    data_get(
                        $json,
                        'data.dashboard.active_candidates',
                        0
                    ),

                'new_candidates' =>
                    (int)
                    data_get(
                        $json,
                        'data.dashboard.new_candidates',
                        0
                    ),

                'inactive_candidates' =>
                    (int)
                    data_get(
                        $json,
                        'data.dashboard.inactive_candidates',
                        0
                    ),

                'draft_candidates' =>
                    (int)
                    data_get(
                        $json,
                        'data.dashboard.draft_candidates',
                        0
                    ),
            ],
        ];

    } catch (Exception $e) {

        Log::error(
            'Workassist candidate list API error: '
            .
            $e->getMessage(),
            [
                'line' =>
                    $e->getLine(),

                'file' =>
                    $e->getFile(),
            ]
        );

        return $default;
    }
}
private function workassistCandidatePayload(Request $request, int $perPage, int $offset, string $jobSource, $pipelineStageId): array
{
    $workassistSortBy = $request->sort_by;

    if ($workassistSortBy === 'new_to_old') {
        $workassistSortBy = 'recently_added';
    }

    if ($workassistSortBy === 'old_to_new') {
        $workassistSortBy = 'oldest_added';
    }

    /*
    |--------------------------------------------------------------------------
    | IMPORTANT:
    | Do not send source / added_by / owner / candidate_source to Workassist API.
    | Those are ATS-side UI values and can make WA return 0.
    |--------------------------------------------------------------------------
    */
    $payload = [
        'search' => $request->search,
        'name' => $request->name,
        'status' => $request->status,
        'location' => $request->location,
        'gender' => $request->gender,
        'nationality' => $request->nationality,
        'marital_status' => $request->marital_status,
        'industry' => $request->industry,
        'industry_id' => $request->industry_id,
        'functional_area' => $request->functional_area,
        'functional_area_id' => $request->functional_area_id,
        'work_mode' => $request->work_mode,
        'experience' => $request->experience,
        'experience_year' => $request->experience_year,
        'experience_month' => $request->experience_month,
        'notice_period' => $request->notice_period,
        'current_ctc_min' => $request->current_ctc_min,
        'current_ctc_max' => $request->current_ctc_max,
        'expected_ctc_min' => $request->expected_ctc_min,
        'expected_ctc_max' => $request->expected_ctc_max,
        'sort_by' => $workassistSortBy ?: 'recently_added',
        'from_date' => $request->from_date,
        'to_date' => $request->to_date,
        'updated_from_date' => $request->updated_from_date,
        'updated_to_date' => $request->updated_to_date,
        'email' => $request->email,
        'per_page' => $perPage,
        'offset' => $offset,
        'page' => (int) floor($offset / max($perPage, 1)) + 1,
    ];

    if ($jobSource !== 'all') {
        $payload['job_source'] = $jobSource;
    }

    if ($request->filled('job_id')) {
        $payload['job_id'] = $request->job_id;
    }

    if ($request->filled('pipeline_id')) {
        $payload['pipeline_id'] = $request->pipeline_id;
    }

    if (! empty($pipelineStageId)) {
        $payload['pipeline_stage_id'] = $pipelineStageId;
        $payload['stage_id'] = $pipelineStageId;
    }

    return collect($payload)
        ->reject(fn ($value) => is_null($value) || $value === '' || $value === 'all')
        ->toArray();
}

private function normalizeCandidateValue($value)
{
    if (is_null($value) || $value === '') {
        return null;
    }

    if (is_array($value)) {
        return $value['name'] ?? $value['city_name'] ?? null;
    }

    if (is_object($value)) {
        return $value->name ?? $value->city_name ?? null;
    }

    return $value;
}


private function workassistEntityName($value): ?string
{
    if (is_null($value) || $value === '') {
        return null;
    }

    if (is_string($value) || is_numeric($value)) {
        return (string) $value;
    }

    if (is_array($value)) {
        return $value['name']
            ?? $value['city_name']
            ?? $value['title']
            ?? $value['company_name']
            ?? $value['profile_summary']
            ?? null;
    }

    if (is_object($value)) {
        return $value->name
            ?? $value->city_name
            ?? $value->title
            ?? $value->company_name
            ?? $value->profile_summary
            ?? null;
    }

    return null;
}

private function workassistFirstRelation(array $candidate, string $key)
{
    $value = data_get($candidate, $key);

    if (is_array($value) && array_key_exists(0, $value)) {
        return $value[0] ?? null;
    }

    return $value;
}

private function workassistFileName(?string $path): ?string
{
    if (empty($path)) {
        return null;
    }

    $filenameWithTimestamp = basename($path);
    $parts = explode('**', $filenameWithTimestamp);

    return end($parts) ?: $filenameWithTimestamp;
}

private function workassistMappedStatus($statusId): string
{
    $statusMap = [
        1 => 'active',
        2 => 'inactive',
        3 => 'inactive',
        4 => 'inactive',
        5 => 'inactive',
        6 => 'inactive',
        7 => 'draft',
        8 => 'draft',
        9 => 'inactive',
    ];

    return $statusMap[(int) $statusId] ?? 'inactive';
}

private function workassistMonthNumber($value): int
{
    if (is_numeric($value)) {
        return (int) $value;
    }

    $months = [
        'jan' => 1, 'january' => 1,
        'feb' => 2, 'february' => 2,
        'mar' => 3, 'march' => 3,
        'apr' => 4, 'april' => 4,
        'may' => 5,
        'jun' => 6, 'june' => 6,
        'jul' => 7, 'july' => 7,
        'aug' => 8, 'august' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9,
        'oct' => 10, 'october' => 10,
        'nov' => 11, 'november' => 11,
        'dec' => 12, 'december' => 12,
    ];

    return $months[strtolower(trim((string) $value))] ?? 1;
}

private function workassistExperienceFromRelations(array $candidate): string
{
    $employment = collect(data_get($candidate, 'employment', []));
    $totalMonths = 0;

    foreach ($employment as $item) {
        $fromMonth = $this->workassistMonthNumber($this->workassistEntityName(data_get($item, 'working_since_month')) ?? data_get($item, 'working_since_month_id', 1));
        $fromYear = (int) ($this->workassistEntityName(data_get($item, 'working_since_year')) ?? data_get($item, 'working_since_year_id', 0));

        $toMonth = data_get($item, 'is_currently_working')
            ? now()->month
            : $this->workassistMonthNumber($this->workassistEntityName(data_get($item, 'working_to_month')) ?? data_get($item, 'working_to_month_id', now()->month));

        $toYear = data_get($item, 'is_currently_working')
            ? now()->year
            : (int) ($this->workassistEntityName(data_get($item, 'working_to_year')) ?? data_get($item, 'working_to_year_id', now()->year));

        if ($fromYear > 0 && $toYear > 0) {
            $months = (($toYear - $fromYear) * 12) + ($toMonth - $fromMonth);

            if ($months >= 0) {
                $totalMonths += ($months + 1);
            }
        }
    }

    if ($totalMonths > 0) {
        $years = intdiv($totalMonths, 12);
        $months = $totalMonths % 12;

        return trim($years . ' Years' . ($months > 0 ? ' ' . $months . ' Months' : ''));
    }

    $workExperience = strtolower((string) data_get($candidate, 'work_experience', ''));

    if ($workExperience === 'fresher' || $workExperience === '0') {
        return 'Fresher';
    }

    if ($workExperience === 'experienced' || $workExperience === '1') {
        return 'Not Updated';
    }

    return $this->normalizeCandidateValue(data_get($candidate, 'experience')) ?: 'Not Updated';
}



private function formatWorkassistCandidateListItem(array $candidate): array
{
    $candidate = $this->enrichWorkassistCandidateWithAtsPipeline($candidate);

    $personal = data_get($candidate, 'personal_details') ?? data_get($candidate, 'personalDetails') ?? [];
    $professional = data_get($candidate, 'professional_details') ?? data_get($candidate, 'professionalDetails') ?? [];
    $preferredJobs = collect(data_get($candidate, 'preferred_jobs') ?? data_get($candidate, 'preferredJobs') ?? []);
    $preferredJob = $preferredJobs->first() ?? [];
    $employment = collect(data_get($candidate, 'employment', []));
    $currentEmployment = $employment->firstWhere('is_currently_working', 1) ?? $employment->first() ?? [];

    $firstName = data_get($candidate, 'first_name');
    $middleName = data_get($candidate, 'middle_name');
    $lastName = data_get($candidate, 'last_name');

    $fullName = trim(($firstName ?? '') . ' ' . ($middleName ?? '') . ' ' . ($lastName ?? ''));

    if ($fullName === '') {
        $fullName = data_get($candidate, 'full_name') ?? data_get($candidate, 'name');
    }

    $profileImage = data_get($candidate, 'profile_image.profile_image')
        ?? data_get($candidate, 'profileImage.profile_image')
        ?? data_get($candidate, 'profile_image')
        ?? null;

    if (is_array($profileImage)) {
        $profileImage = data_get($profileImage, 'profile_image');
    }

    $location = $this->workassistEntityName(data_get($personal, 'city'))
        ?? $this->workassistEntityName(data_get($personal, 'current_location'))
        ?? $this->normalizeCandidateValue(data_get($candidate, 'location'));

    $workMode = $this->workassistEntityName(data_get($professional, 'work_mode'))
        ?? $this->normalizeCandidateValue(data_get($candidate, 'work_mode'));

    $skills = collect(data_get($professional, 'skills') ?? data_get($candidate, 'skills') ?? [])
        ->map(fn ($skill) => $this->workassistEntityName($skill))
        ->filter()
        ->unique()
        ->values()
        ->toArray();

    $jobRoles = collect(data_get($preferredJob, 'job_roles') ?? data_get($preferredJob, 'jobRoles') ?? [])
        ->map(fn ($role) => $this->workassistEntityName($role))
        ->filter()
        ->unique()
        ->values()
        ->toArray();

    $currentJobTitle = $this->workassistEntityName(data_get($currentEmployment, 'job_role'))
        ?? $this->workassistEntityName(data_get($currentEmployment, 'jobRole'))
        ?? ($jobRoles[0] ?? null)
        ?? $this->normalizeCandidateValue(data_get($candidate, 'current_job_title'));

    $currentCompany = $this->workassistEntityName(data_get($currentEmployment, 'company'))
        ?? $this->normalizeCandidateValue(data_get($candidate, 'current_company'));

    $noticePeriod = $this->workassistEntityName(data_get($professional, 'joining_availability'))
        ?? $this->normalizeCandidateValue(data_get($candidate, 'notice_period'));

    $currentCtcRaw = data_get($professional, 'current_ctc') ?? data_get($candidate, 'current_ctc_raw');
    $expectedCtcRaw = data_get($preferredJob, 'expected_ctc') ?? data_get($candidate, 'expected_ctc_raw');

    $stage = data_get($candidate, 'stage') ?: $this->listStageDefault();

    $ownerName = data_get($candidate, 'owner.name') ?? data_get($candidate, 'created_by.name') ?? 'Workassist';
    $ownerId = data_get($candidate, 'owner.id') ?? data_get($candidate, 'created_by.id');
    $ownerEmail = data_get($candidate, 'owner.email') ?? data_get($candidate, 'created_by.email');

    return [
        'id' => data_get($candidate, 'id'),
        'candidate_source' => 'workassist_candidate',
        'is_ats_registered' => false,
        'is_workassist_registered' => true,

        'name' => $this->notUpdated($fullName),
        'email' => $this->notUpdated(data_get($candidate, 'email')),
        'mobile_number' => $this->notUpdated(trim((data_get($candidate, 'country_code') ?? '') . ' ' . (data_get($candidate, 'mobile_number') ?? ''))),
        'profile_image' => $profileImage,

        'current_job_title' => $this->notUpdated($currentJobTitle),
        'current_company' => $this->notUpdated($currentCompany),

        'experience' => $this->notUpdated($this->workassistExperienceFromRelations($candidate)),

        'location' => $this->notUpdated($location),
        'work_mode' => $this->notUpdated($workMode),

        'skills' => $skills,

        'current_ctc' => $this->notUpdated(data_get($candidate, 'current_ctc') ?? $this->formatCtcForListing($currentCtcRaw, 'INR', 'LPA')),
        'expected_ctc' => $this->notUpdated(data_get($candidate, 'expected_ctc') ?? $this->formatCtcForListing($expectedCtcRaw, 'INR', 'LPA')),
        'notice_period' => $this->notUpdated($noticePeriod),

        'source' => 'Workassist',

        'job_source' => data_get($candidate, 'job_source'),
        'job_id' => data_get($candidate, 'job_id'),
        'external_job_id' => data_get($candidate, 'external_job_id'),

        'is_pipeline_aligned' => (bool) data_get($candidate, 'is_pipeline_aligned', false),
        'mapping_id' => data_get($candidate, 'pipeline_details.mapping_id'),
        'pipeline_details' => data_get($candidate, 'pipeline_details'),
        'aligned_job' => data_get($candidate, 'aligned_job'),

        'stage' => $stage,

        'owner' => $this->listingOwner($ownerId, $ownerName, $ownerEmail),

        'updated_at' => data_get($candidate, 'updated_at'),
    ];
}


private function enrichWorkassistCandidateWithAtsPipeline(array $candidate): array
{
    $candidateId = $candidate['id'] ?? null;

    if (! $candidateId) {
        return $candidate;
    }

    $mapping = CandidatePipelineMapping::with([
            'job:id,job_title,slug',
            'pipeline:id,name,description,is_default,status',
            'pipeline.activeStages:id,pipeline_id,name,slug,sort_order,is_required,status',
            'pipelineStage:id,pipeline_id,name,slug,sort_order,is_required,status',
        ])
        ->where('external_candidate_id', $candidateId)
        ->whereIn('candidate_source', ['workassist_candidate', 'workassist_registered'])
        ->where('status', 'active')
        ->latest('id')
        ->first();

    if (! $mapping) {
        $candidate['job_source'] = null;
        $candidate['job_id'] = null;
        $candidate['external_job_id'] = null;
        $candidate['job'] = [];
        $candidate['is_pipeline_aligned'] = false;
        $candidate['pipeline_details'] = null;
        $candidate['aligned_job'] = null;
        $candidate['stage'] = [
            'id' => null,
            'name' => 'No Stage Found',
            'short_code' => 'no_stage_found',
        ];

        return $candidate;
    }

    $candidate['job_source'] = $mapping->job_source;
    $candidate['job_id'] = $mapping->job_id;
    $candidate['external_job_id'] = $mapping->external_job_id;

    $candidate['job'] = [[
        'mapping_id' => $mapping->id,
        'job_id' => $mapping->job_id,
        'external_job_id' => $mapping->external_job_id,
        'job_source' => $mapping->job_source,
        'job_title' => $mapping->job?->job_title,
        'pipeline_id' => $mapping->pipeline_id,
        'pipeline_name' => $mapping->pipeline?->name,
        'pipeline_stage_id' => $mapping->pipeline_stage_id,
        'stage' => $mapping->pipelineStage?->name ?? $mapping->stage,
        'stage_short_code' => $mapping->pipelineStage?->slug,
    ]];

    $candidate['is_pipeline_aligned'] = true;

    $candidate['pipeline_details'] = $mapping->pipeline ? [
        'mapping_id' => $mapping->id,
        'pipeline_id' => $mapping->pipeline->id,
        'pipeline_name' => $mapping->pipeline->name,
        'pipeline_description' => $mapping->pipeline->description,
        'pipeline_status' => $mapping->pipeline->status,
        'is_default' => (bool) $mapping->pipeline->is_default,
        'stages_count' => $mapping->pipeline->activeStages ? $mapping->pipeline->activeStages->count() : 0,
    ] : null;

    $candidate['aligned_job'] = [
        'job_id' => $mapping->job_id,
        'external_job_id' => $mapping->external_job_id,
        'job_source' => $mapping->job_source,
        'job_title' => $mapping->job?->job_title,
        'job_slug' => $mapping->job?->slug,
    ];

    $candidate['stage'] = [
        'id' => $mapping->pipelineStage?->id,
        'name' => $mapping->pipelineStage?->name ?? 'No Stage Found',
        'short_code' => $mapping->pipelineStage?->slug ?? 'no_stage_found',
    ];

    return $candidate;
}

private function candidateListMasterData(
    $user,
    array $visibleUserIds,
    Request $request,
    array $locationMasterData,
    string $jobSource,
    string $candidateSource,
    $pipelineStageId,
    $listingCandidates = null
 ): array {
    /*
    |--------------------------------------------------------------------------
    | Constant master data
    |--------------------------------------------------------------------------
    | Master values are intentionally generated without applying listing
    | filters, pagination, candidate_source, job_source, pipeline or stage.
    | Therefore the master_data object remains unchanged when a filter is used.
    */
    $makeMaster = function ($items) {
        return collect($items)
            ->map(fn ($value) => $this->normalizeCandidateValue($value))
            ->filter(function ($value) {
                if (is_null($value)) {
                    return false;
                }

                $value = trim((string) $value);

                return $value !== ''
                    && strcasecmp($value, 'Not Updated') !== 0
                    && strcasecmp($value, 'Other') !== 0;
            })
            ->map(fn ($value) => trim((string) $value))
            ->unique(fn ($value) => mb_strtolower($value))
            ->sort(fn ($first, $second) => strcasecmp($first, $second))
            ->map(fn ($value) => [
                'id' => $value,
                'name' => $value,
            ])
            ->values()
            ->toArray();
    };

    /* ATS masters: always use the complete visible ATS candidate dataset. */
    $atsMasterCandidates = Candidate::with([
            'professionalDetail',
            'skills',
            'creator:id,first_name,last_name,email',
        ])
        ->where('organization_id', $user->organization_id ?? 1)
        ->get();

    $atsLocations = $atsMasterCandidates->pluck('current_location');
    $atsGender = $atsMasterCandidates->pluck('gender');
    $atsNationality = Schema::hasColumn('ats_candidates', 'nationality')
        ? $atsMasterCandidates->pluck('nationality')
        : collect();
    $atsMaritalStatus = Schema::hasColumn('ats_candidates', 'marital_status')
        ? $atsMasterCandidates->pluck('marital_status')
        : collect();
    $atsWorkMode = Schema::hasColumn('ats_candidates', 'work_mode')
        ? $atsMasterCandidates->pluck('work_mode')
        : collect();
    $atsNoticePeriod = $atsMasterCandidates->pluck('notice_period');

    $atsSkills = $atsMasterCandidates
        ->flatMap(fn ($candidate) => $candidate->skills?->pluck('skill_name') ?? collect())
        ->filter();

    $atsJobRoles = $atsMasterCandidates
        ->pluck('professionalDetail.current_job_title')
        ->filter();

    $atsIndustry = $atsMasterCandidates
        ->pluck('professionalDetail.industry')
        ->filter();

    $atsFunctionalArea = $atsMasterCandidates
        ->pluck('professionalDetail.functional_area')
        ->filter();

    /*
    | Workassist masters come from a separate unfiltered endpoint. The endpoint
    | should cache its result because it scans the complete Workassist dataset.
    */
    $workassistMaster = [
        'locations' => [],
        'gender' => [],
        'nationality' => [],
        'marital_status' => [],
        'industry' => [],
        'functional_area' => [],
        'work_mode' => [],
        'notice_period' => [],
        'skills' => [],
        'job_roles' => [],
        'current_ctc_values' => [],
        'expected_ctc_values' => [],
    ];

    try {
        $masterUrl = rtrim(env('WORKASSIST_API_URL'), '/')
            . '/api/v1/ats/job-seekers/master-data';

        $masterResponse = Http::timeout(60)
            ->connectTimeout(8)
            ->retry(1, 500)
            ->withHeaders([
                'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
                'Accept' => 'application/json',
            ])
            ->post($masterUrl);

        if ($masterResponse->successful()) {
            $remoteMaster = data_get($masterResponse->json(), 'data.master_data', []);

            if (is_array($remoteMaster)) {
                $workassistMaster = array_merge($workassistMaster, $remoteMaster);
            }
        } else {
            Log::warning('Workassist candidate master data API failed.', [
                'url' => $masterUrl,
                'status' => $masterResponse->status(),
                'body_sample' => substr($masterResponse->body(), 0, 1000),
            ]);
        }
    } catch (Exception $e) {
        Log::warning('Workassist candidate master data API error: ' . $e->getMessage());
    }

    $remoteValues = function (string $key) use ($workassistMaster) {
        return collect($workassistMaster[$key] ?? [])->map(function ($value) {
            if (is_array($value)) {
                return $value['name'] ?? $value['id'] ?? null;
            }

            return $value;
        });
    };

    $atsUsers = $atsMasterCandidates
        ->pluck('creator')
        ->filter()
        ->unique('id')
        ->map(fn ($creator) => [
            'id' => $creator->id,
            'name' => trim(($creator->first_name ?? '') . ' ' . ($creator->last_name ?? '')),
            'email' => $creator->email,
        ])
        ->filter(fn ($owner) => ! empty($owner['name']))
        ->values();

    $addedBy = $atsUsers
        ->push([
            'id' => 'workassist',
            'name' => 'Workassist',
            'email' => null,
        ])
        ->unique(fn ($owner) => ($owner['id'] ?? 'null') . '_' . mb_strtolower((string) ($owner['name'] ?? '')))
        ->values()
        ->toArray();

    /* Pipelines and stages are also constant and are not restricted by filters. */
    $pipelines = Pipeline::with([
            'activeStages:id,pipeline_id,name,slug,sort_order,is_required,status',
        ])
        ->where('organization_id', $user->organization_id ?? 1)
        ->where('status', 'active')
        ->orderByDesc('is_default')
        ->orderBy('name')
        ->get()
        ->map(fn ($pipeline) => [
            'id' => $pipeline->id,
            'name' => $pipeline->name,
            'status' => $pipeline->status,
            'stages' => $pipeline->activeStages
                ? $pipeline->activeStages->map(fn ($stage) => [
                    'id' => $stage->id,
                    'name' => $stage->name,
                    'short_code' => $stage->slug,
                ])->values()->toArray()
                : [],
        ])
        ->values()
        ->toArray();

    $stages = collect($pipelines)
        ->pluck('stages')
        ->flatten(1)
        ->unique('id')
        ->values()
        ->toArray();

    $currentCtcValues = $atsMasterCandidates
        ->pluck('current_ctc')
        ->merge($workassistMaster['current_ctc_values'] ?? [])
        ->filter(fn ($value) => is_numeric($value))
        ->map(fn ($value) => (float) $value)
        ->values();

    $expectedCtcValues = $atsMasterCandidates
        ->pluck('professionalDetail.expected_ctc')
        ->merge($workassistMaster['expected_ctc_values'] ?? [])
        ->filter(fn ($value) => is_numeric($value))
        ->map(fn ($value) => (float) $value)
        ->values();

    $ctcRange = [];

    if ($currentCtcValues->isNotEmpty()) {
        $ctcRange['current_ctc_min'] = $currentCtcValues->min();
        $ctcRange['current_ctc_max'] = $currentCtcValues->max();
    }

    if ($expectedCtcValues->isNotEmpty()) {
        $ctcRange['expected_ctc_min'] = $expectedCtcValues->min();
        $ctcRange['expected_ctc_max'] = $expectedCtcValues->max();
    }

    $masterData = [
        'sort_by' => [
            ['id' => 'new_to_old', 'name' => 'New to Old'],
            ['id' => 'old_to_new', 'name' => 'Old to New'],
            ['id' => 'a_to_z', 'name' => 'A to Z'],
            ['id' => 'z_to_a', 'name' => 'Z to A'],
        ],
        'candidate_source' => [
            ['id' => 'all', 'name' => 'All Candidates'],
            ['id' => 'ats_candidate', 'name' => 'ATS Candidates'],
            ['id' => 'workassist_candidate', 'name' => 'Workassist Candidates'],
        ],
        'job_source' => [
            ['id' => 'all', 'name' => 'All Jobs'],
            ['id' => 'workassist_job', 'name' => 'Workassist Jobs'],
            ['id' => 'ats_posted_workassist_job', 'name' => 'ATS Posted Workassist Jobs'],
            ['id' => 'ats_jobs_only', 'name' => 'ATS Jobs Only'],
        ],
        'locations' => $makeMaster($atsLocations->merge($remoteValues('locations'))),
        'gender' => $makeMaster($atsGender->merge($remoteValues('gender'))),
        'nationality' => $makeMaster($atsNationality->merge($remoteValues('nationality'))),
        'marital_status' => $makeMaster($atsMaritalStatus->merge($remoteValues('marital_status'))),
        'industry' => $makeMaster($atsIndustry->merge($remoteValues('industry'))),
        'functional_area' => $makeMaster($atsFunctionalArea->merge($remoteValues('functional_area'))),
        'work_mode' => $makeMaster($atsWorkMode->merge($remoteValues('work_mode'))),
        'skills' => $makeMaster($atsSkills->merge($remoteValues('skills'))),
        'job_roles' => $makeMaster($atsJobRoles->merge($remoteValues('job_roles'))),
        'experience' => [
            ['id' => 'fresher', 'name' => 'Fresher'],
            ['id' => 'experienced', 'name' => 'Experienced'],
        ],
        'experience_years' => collect(range(0, 30))->map(fn ($year) => [
            'id' => $year,
            'name' => $year . ' Year' . ($year == 1 ? '' : 's'),
        ])->values()->toArray(),
        'experience_months' => collect(range(0, 11))->map(fn ($month) => [
            'id' => $month,
            'name' => $month . ' Month' . ($month == 1 ? '' : 's'),
        ])->values()->toArray(),
        'notice_period' => $makeMaster($atsNoticePeriod->merge($remoteValues('notice_period'))),
        'added_by' => $addedBy,
        'owner' => $addedBy,
        'pipelines' => $pipelines,
        'stages' => $stages,
        'status' => [
            ['id' => 'active', 'name' => 'Active'],
            ['id' => 'inactive', 'name' => 'Inactive'],
            ['id' => 'draft', 'name' => 'Draft'],
        ],
    ];

    if (! empty($ctcRange)) {
        $masterData['ctc_range'] = $ctcRange;
    }

    return $masterData;
}



private function applyAtsCandidateFilters($query, Request $request): void
{
    if ($request->filled('search')) {
        $search = trim($request->search);

        $query->where(function ($q) use ($search) {
            $q->where('full_name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('mobile_number', 'like', "%{$search}%")
                ->orWhere('current_location', 'like', "%{$search}%")
                ->orWhereHas('professionalDetail', function ($p) use ($search) {
                    $p->where('current_job_title', 'like', "%{$search}%")
                        ->orWhere('current_company', 'like', "%{$search}%")
                        ->orWhere('highest_education', 'like', "%{$search}%");
                })
                ->orWhereHas('skills', fn ($s) => $s->where('skill_name', 'like', "%{$search}%"))
                ->orWhereHas('tags', fn ($t) => $t->where('tag_name', 'like', "%{$search}%"));
        });
    }

    if ($request->filled('name')) {
        $query->where('full_name', 'like', '%' . trim($request->name) . '%');
    }

    if ($request->filled('location')) {
        $query->where('current_location', 'like', '%' . trim($request->location) . '%');
    }

    if ($request->filled('gender')) {
        $query->where('gender', $request->gender);
    }

    foreach (['nationality', 'marital_status', 'work_mode'] as $column) {
        if ($request->filled($column) && Schema::hasColumn('ats_candidates', $column)) {
            $query->where($column, $request->get($column));
        }
    }

    if ($request->filled('industry_id') && Schema::hasColumn('ats_candidate_professional_details', 'industry_id')) {
        $query->whereHas('professionalDetail', fn ($p) => $p->where('industry_id', $request->industry_id));
    }

    if ($request->filled('industry') && Schema::hasColumn('ats_candidate_professional_details', 'industry')) {
        $query->whereHas('professionalDetail', fn ($p) => $p->where('industry', 'like', '%' . trim($request->industry) . '%'));
    }

    if ($request->filled('functional_area_id') && Schema::hasColumn('ats_candidate_professional_details', 'functional_area_id')) {
        $query->whereHas('professionalDetail', fn ($p) => $p->where('functional_area_id', $request->functional_area_id));
    }

    if ($request->filled('functional_area') && Schema::hasColumn('ats_candidate_professional_details', 'functional_area')) {
        $query->whereHas('professionalDetail', fn ($p) => $p->where('functional_area', 'like', '%' . trim($request->functional_area) . '%'));
    }

    if ($request->filled('experience')) {
        if ($request->experience === 'fresher') {
            $query->where(function ($q) {
                $q->where('current_job_status', 'Fresher')
                    ->orWhere('current_job_status', 'fresher')
                    ->orWhereHas('professionalDetail', function ($p) {
                        $p->whereNull('total_experience')
                            ->orWhere('total_experience', 0)
                            ->orWhere('total_experience', '0')
                            ->orWhere('total_experience', '0 Years');
                    });
            });
        }

        if ($request->experience === 'experienced') {
            $query->where(function ($q) {
                $q->where('current_job_status', 'Experienced')
                    ->orWhere('current_job_status', 'experienced')
                    ->orWhereHas('professionalDetail', function ($p) {
                        $p->whereRaw("CAST(REPLACE(REPLACE(REPLACE(total_experience, ' Years', ''), ' Year', ''), ' Months', '') AS DECIMAL(10,2)) > 0");
                    });
            });
        }
    }

    if ($request->filled('experience_year') || $request->filled('experience_month')) {
        $year = (int) $request->get('experience_year', 0);
        $month = (int) $request->get('experience_month', 0);
        $requiredYears = $year + ($month / 12);

        if ($requiredYears > 0) {
            $query->whereHas('professionalDetail', function ($q) use ($requiredYears) {
                $q->whereRaw("CAST(REPLACE(REPLACE(REPLACE(total_experience, ' Years', ''), ' Year', ''), ' Months', '') AS DECIMAL(10,2)) >= ?", [$requiredYears]);
            });
        }
    }

    if ($request->filled('notice_period')) {
        $query->where('notice_period', 'like', '%' . trim($request->notice_period) . '%');
    }

    if ($request->filled('current_ctc_min')) {
        $query->where('current_ctc', '>=', $request->current_ctc_min);
    }

    if ($request->filled('current_ctc_max')) {
        $query->where('current_ctc', '<=', $request->current_ctc_max);
    }

    if ($request->filled('expected_ctc_min')) {
        $query->whereHas('professionalDetail', fn ($p) => $p->where('expected_ctc', '>=', $request->expected_ctc_min));
    }

    if ($request->filled('expected_ctc_max')) {
        $query->whereHas('professionalDetail', fn ($p) => $p->where('expected_ctc', '<=', $request->expected_ctc_max));
    }

    if ($request->filled('source')) {
        $query->where('source', $request->source);
    }

    if ($request->filled('added_by')) {
        $query->where('created_by', $request->added_by);
    }

    if ($request->filled('owner')) {
        $query->where('created_by', $request->owner);
    }

    if ($request->filled('status')) {
        $query->where('status', $request->status);
    }

    if ($request->filled('email')) {
        $query->where('email', 'like', '%' . trim($request->email) . '%');
    }

    if ($request->filled('from_date')) {
        $query->whereDate('created_at', '>=', $request->from_date);
    }

    if ($request->filled('to_date')) {
        $query->whereDate('created_at', '<=', $request->to_date);
    }

    if ($request->filled('updated_from_date')) {
        $query->whereDate('updated_at', '>=', $request->updated_from_date);
    }

    if ($request->filled('updated_to_date')) {
        $query->whereDate('updated_at', '<=', $request->updated_to_date);
    }
}

private function applyAtsPipelineFilters($query, Request $request, string $jobSource, $pipelineStageId): void
{
    if (
        $jobSource !== 'all' ||
        $request->filled('job_id') ||
        $request->filled('pipeline_id') ||
        ! empty($pipelineStageId)
    ) {
        $query->whereHas('pipelineMappings', function ($q) use ($request, $jobSource, $pipelineStageId) {
            $q->where('status', 'active')
                ->whereIn('candidate_source', ['ats_candidate', 'ats_registered'])
                ->when($jobSource !== 'all', fn ($sub) => $sub->where('job_source', $jobSource))
                ->when($request->filled('job_id'), function ($sub) use ($request, $jobSource) {
                    $sub->where(function ($jobFilter) use ($request, $jobSource) {
                        if ($jobSource === 'workassist_job') {
                            $jobFilter->where('external_job_id', $request->job_id);
                        } elseif ($jobSource === 'all') {
                            $jobFilter->where('job_id', $request->job_id)
                                ->orWhere('external_job_id', $request->job_id);
                        } else {
                            $jobFilter->where('job_id', $request->job_id);
                        }
                    });
                })
                ->when($request->filled('pipeline_id'), fn ($sub) => $sub->where('pipeline_id', $request->pipeline_id))
                ->when(! empty($pipelineStageId), fn ($sub) => $sub->where('pipeline_stage_id', $pipelineStageId));
        });
    }
}

private function applyAtsCandidateSorting($query, Request $request): void
{
    $sortBy = $request->sort_by;

    if ($sortBy === 'recently_added') {
        $sortBy = 'new_to_old';
    }

    if ($sortBy === 'oldest_added') {
        $sortBy = 'old_to_new';
    }

    switch ($sortBy) {
        case 'old_to_new':
            $query->orderBy('id', 'asc');
            break;

        case 'a_to_z':
            $query->orderBy('full_name', 'asc');
            break;

        case 'z_to_a':
            $query->orderBy('full_name', 'desc');
            break;

        case 'new_to_old':
        default:
            $query->orderByDesc('updated_at')->orderByDesc('id');
            break;
    }
}



private function formatWorkassistExperienceForListing($jobSeeker): string
{
    $totalMonths = 0;

    $monthNumber = function ($value) {
        if (is_numeric($value)) {
            return (int) $value;
        }

        $months = [
            'jan' => 1, 'january' => 1,
            'feb' => 2, 'february' => 2,
            'mar' => 3, 'march' => 3,
            'apr' => 4, 'april' => 4,
            'may' => 5,
            'jun' => 6, 'june' => 6,
            'jul' => 7, 'july' => 7,
            'aug' => 8, 'august' => 8,
            'sep' => 9, 'sept' => 9, 'september' => 9,
            'oct' => 10, 'october' => 10,
            'nov' => 11, 'november' => 11,
            'dec' => 12, 'december' => 12,
        ];

        return $months[strtolower(trim((string) $value))] ?? 1;
    };

    foreach ($jobSeeker->employment ?? [] as $employment) {
        $fromMonth = $monthNumber($employment->workingSinceMonth->name ?? 1);
        $fromYear = (int) ($employment->workingSinceYear->name ?? 0);

        $toMonth = $employment->is_currently_working
            ? now()->month
            : $monthNumber($employment->workingToMonth->name ?? now()->month);

        $toYear = $employment->is_currently_working
            ? now()->year
            : (int) ($employment->workingToYear->name ?? now()->year);

        if ($fromYear > 0 && $toYear > 0) {
            $months = (($toYear - $fromYear) * 12) + ($toMonth - $fromMonth);
            if ($months >= 0) {
                $totalMonths += ($months + 1);
            }
        }
    }

    if ($totalMonths > 0) {
        $years = intdiv($totalMonths, 12);
        $months = $totalMonths % 12;

        $experience = $years . ' Years';
        if ($months > 0) {
            $experience .= ' ' . $months . ' Months';
        }

        return $experience;
    }

    return $jobSeeker->work_experience === 'Fresher' ? 'Fresher' : 'Not Updated';
}


private function formatCtcForListing($amount, $currency = 'INR', $unit = 'LPA'): ?string
{
    if ($amount === null || $amount === '') {
        return null;
    }

    $amount = rtrim(rtrim(number_format((float) $amount, 2, '.', ''), '0'), '.');

    $symbol = match (strtoupper((string) ($currency ?: 'INR'))) {
        'INR' => '₹',
        'USD' => '$',
        'EUR' => '€',
        default => strtoupper((string) $currency) . ' ',
    };

    return trim($symbol . $amount . ' ' . ($unit ?: 'LPA'));
}

private function atsPipelineFlagAndDetails($pipelineMapping): array
{
    $pipeline = $pipelineMapping?->pipeline;
    $stage = $pipelineMapping?->pipelineStage;

    return [
        'is_pipeline_aligned' => (bool) $pipelineMapping,
        'pipeline_details' => $pipeline ? [
            'mapping_id' => $pipelineMapping->id,
            'pipeline_id' => $pipeline->id,
            'pipeline_name' => $pipeline->name,
            'pipeline_status' => $pipeline->status,
            'stages_count' => $pipeline->activeStages ? $pipeline->activeStages->count() : 0,
        ] : null,
        'stage' => [
            'id' => $stage?->id,
            'name' => $stage?->name ?? 'No Stage Found',
            'short_code' => $stage?->slug ?? 'no_stage_found',
        ],
    ];
}

/*
|--------------------------------------------------------------------------
| ATS SIDE: update only listing formatter and merge de-dupe
|--------------------------------------------------------------------------
| In ATS controller keep only one experience key for ATS candidates also.
*/
private function formatAtsCandidateListItem($candidate, $user, Request $request, string $jobSource, $pipelineStageId): array
{
    $experience = $candidate->professionalDetail?->total_experience;

    $experienceText = $experience
        ? (str_contains((string) $experience, 'Year') ? $experience : $experience . ' Years')
        : ($candidate->current_job_status === 'Fresher' ? 'Fresher' : 'Not Updated');

    $pipelineMapping = $candidate->pipelineMappings
        ->whereIn('candidate_source', ['ats_candidate', 'ats_registered'])
        ->when($jobSource !== 'all', fn ($items) => $items->where('job_source', $jobSource))
        ->when($request->filled('job_id'), function ($items) use ($request, $jobSource) {
            if ($jobSource === 'workassist_job') {
                return $items->where('external_job_id', (int) $request->job_id);
            }

            if ($jobSource === 'all') {
                return $items->filter(fn ($item) =>
                    (int) $item->job_id === (int) $request->job_id ||
                    (int) $item->external_job_id === (int) $request->job_id
                );
            }

            return $items->where('job_id', (int) $request->job_id);
        })
        ->when($request->filled('pipeline_id'), fn ($items) => $items->where('pipeline_id', (int) $request->pipeline_id))
        ->when(! empty($pipelineStageId), fn ($items) => $items->where('pipeline_stage_id', (int) $pipelineStageId))
        ->where('status', 'active')
        ->first();

    $stage = $pipelineMapping ? [
        'id' => $pipelineMapping->pipelineStage?->id,
        'name' => $pipelineMapping->pipelineStage?->name ?? $pipelineMapping->stage ?? 'No Stage Found',
        'short_code' => $pipelineMapping->pipelineStage?->slug ?? 'no_stage_found',
    ] : $this->listStageDefault();

    $pipelineDetails = $pipelineMapping?->pipeline ? [
        'mapping_id' => $pipelineMapping->id,
        'pipeline_id' => $pipelineMapping->pipeline->id,
        'pipeline_name' => $pipelineMapping->pipeline->name,
        'pipeline_description' => $pipelineMapping->pipeline->description,
        'pipeline_status' => $pipelineMapping->pipeline->status,
        'is_default' => (bool) $pipelineMapping->pipeline->is_default,
        'stages_count' => $pipelineMapping->pipeline->activeStages
            ? $pipelineMapping->pipeline->activeStages->count()
            : 0,
    ] : null;

    $alignedJob = $pipelineMapping ? [
        'job_id' => $pipelineMapping->job_id,
        'external_job_id' => $pipelineMapping->external_job_id,
        'job_source' => $pipelineMapping->job_source,
        'job_title' => $pipelineMapping->job?->job_title,
        'job_slug' => $pipelineMapping->job?->slug,
    ] : null;

    $ownerName = trim(($candidate->creator?->first_name ?? '') . ' ' . ($candidate->creator?->last_name ?? ''));

    return [
        'id' => $candidate->id,
        'candidate_source' => 'ats_candidate',
        'is_ats_registered' => true,
        'is_workassist_registered' => false,

        'name' => $this->notUpdated($candidate->full_name),
        'email' => $this->notUpdated($candidate->email),
        'mobile_number' => $this->notUpdated(trim(($candidate->mobile_country_code ?? '') . ' ' . ($candidate->mobile_number ?? ''))),
        'profile_image' => null,

        'current_job_title' => $this->notUpdated($candidate->professionalDetail?->current_job_title),
        'current_company' => $this->notUpdated($candidate->professionalDetail?->current_company),

        'experience' => $this->notUpdated($experienceText),

        'location' => $this->notUpdated($candidate->current_location),
        'work_mode' => $this->notUpdated(Schema::hasColumn('ats_candidates', 'work_mode') ? ($candidate->work_mode ?? null) : null),

        'skills' => $candidate->skills?->pluck('skill_name')->filter()->values()->toArray() ?? [],

        'current_ctc' => $this->notUpdated(
            $this->formatCtcForListing($candidate->current_ctc, $candidate->current_ctc_currency, $candidate->current_ctc_unit)
        ),
        'expected_ctc' => $this->notUpdated(
            $this->formatCtcForListing(
                $candidate->professionalDetail?->expected_ctc,
                $candidate->professionalDetail?->expected_ctc_currency,
                $candidate->professionalDetail?->expected_ctc_unit
            )
        ),
        'notice_period' => $this->notUpdated($candidate->notice_period),

        'source' => $this->notUpdated($candidate->source ?: 'ATS'),

        'job_source' => $pipelineMapping?->job_source,
        'job_id' => $pipelineMapping?->job_id,
        'external_job_id' => $pipelineMapping?->external_job_id,

        'is_pipeline_aligned' => (bool) $pipelineMapping,
        'mapping_id' => $pipelineMapping?->id,
        'pipeline_details' => $pipelineDetails,
        'aligned_job' => $alignedJob,

        'stage' => $stage,

        'owner' => $this->listingOwner($candidate->creator?->id, $ownerName, $candidate->creator?->email),

        'updated_at' => $candidate->updated_at,
    ];
}



    private function normalizeCandidateExperience(Request $request, bool $calculate = false): void
    {
        foreach (['total_experience', 'relevant_experience'] as $field) {
            $aliases = [$field . '_year', $field . '_month'];
            foreach ([$field, ...$aliases] as $key) {
                if ($request->filled($key)) {
                    continue;
                }
                $sources = ['professional_details.' . $key, 'candidate.' . $key];
                if ($field === 'total_experience' && $key !== $field) {
                    $alias = $key === $field . '_year' ? 'experience_year' : 'experience_month';
                    $sources = array_merge($sources, [$alias, 'professional_details.' . $alias, 'candidate.' . $alias]);
                }
                foreach ($sources as $source) {
                    if ($request->filled($source)) {
                        $request->merge([$key => $request->input($source)]);
                        break;
                    }
                }
            }
            if (! $calculate) {
                continue;
            }
            $year = $request->input($field . '_year');
            $month = $request->input($field . '_month');
            $decimal = $request->input($field);
            if ($request->filled($field . '_year')) {
                $request->merge([$field => round((int) $year + (int) $month / 12, 2)]);
            } elseif ($request->filled($field . '_month') && ($decimal === null || $decimal === '' || floor((float) $decimal) === (float) $decimal)) {
                $request->merge([$field => round((float) $decimal + (int) $month / 12, 2)]);
            }
        }
    }

private function saveAdditionalProfessionalDetails(
    Request $request,
    Candidate $candidate
): void {

    $additional = $request->only([
        'variable_pay',
        'compensation_benefits',
        'other_benefits',
        'performance_ratings',
        'reason_for_job_change',
    ]);

    if ($additional !== []) {

        CandidateProfessionalDetail::updateOrCreate(
            ['candidate_id' => $candidate->id],
            $additional
        );
    }

    if ($request->has('previous_experiences')) {

        $candidate->previousExperiences()->delete();

        foreach (
            $request->input('previous_experiences', [])
            as $item
        ) {

            $experience = $item['experience'] ?? null;

            if (isset($item['experience_year'])) {

                $experience = round(
                    (int) $item['experience_year']
                    + (int) ($item['experience_month'] ?? 0) / 12,
                    2
                );

            } elseif (
                isset($item['experience_month'])
                && (
                    $experience === null
                    || floor((float) $experience)
                        === (float) $experience
                )
            ) {

                $experience = round(
                    (float) $experience
                    + (int) $item['experience_month'] / 12,
                    2
                );
            }

            $candidate->previousExperiences()->create([
                'company_name' => $item['company_name'],
                'job_title' => $item['job_title'],
                'experience' => $experience,
            ]);
        }
    }
}
private function validationRules(Request $request): array
{
    return [
        'status' => 'nullable|in:draft,active,inactive',

        'full_name' => 'required|string|max:150|regex:/^[\p{L}\p{M} .\'\-]+$/u',

        'email' => 'required|email|max:255|regex:/@[^@\s]+\.(?!www$)[a-z]{2,63}$/iD',

        'mobile_country_code' => 'required|string|max:10',
        'mobile_number' => 'required|string|digits:10',

        'current_location' => 'required|string|max:255',
        'notice_period' => 'required|string|max:100',
        'current_ctc' => 'required|numeric|min:0',

        'current_ctc_currency' => 'nullable|string|max:20',
        'current_ctc_unit' => 'nullable|string|max:20',

        'gender' => 'required|string|max:50',
      'date_of_birth' => 'required|date|before:today',

        'linkedin_profile' => 'nullable|string|max:500',

        'current_job_title' => 'required|string|max:255',
        'current_company' => 'required|string|max:255',

        'total_experience' => 'required_without:total_experience_year|nullable|numeric|min:0',

        'relevant_experience' => 'nullable|numeric|min:0',

        'total_experience_year' => 'required_without:total_experience|nullable|integer|min:0',

        'total_experience_month' => 'nullable|integer|min:0|max:12',
        'relevant_experience_year' => 'nullable|integer|min:0',
        'relevant_experience_month' => 'nullable|integer|min:0|max:12',

        'highest_education' => 'nullable|string|max:255',
        'expected_ctc' => 'nullable|numeric|min:0',
        'expected_ctc_currency' => 'nullable|string|max:20',
        'expected_ctc_unit' => 'nullable|string|max:20',

        'preferred_location' => 'nullable|string|max:255',
        'variable_pay' => 'nullable|numeric|min:0',

'compensation_benefits' => 'nullable|array',

'compensation_benefits.*' => [
    'required',
    'integer',
    'distinct',
    \Illuminate\Validation\Rule::exists(
        'ats_master_entities',
        'id'
    )->where('type', 'compensation_benefits'),
],

'other_benefits' => 'nullable|string',

'performance_ratings' => 'nullable|array|max:3',

'performance_ratings.*' => 'required|array:year,rating',

'performance_ratings.*.year' =>
    'required|integer|min:1900|max:' . now()->year . '|distinct',

'performance_ratings.*.rating' =>
    'required|numeric|min:0|max:5',

'reason_for_job_change' => 'nullable|string',

'previous_experiences' => 'sometimes|array',

'previous_experiences.*' =>
    'required|array:company_name,job_title,experience,experience_year,experience_month',

'previous_experiences.*.company_name' =>
    'required|string|max:255',

'previous_experiences.*.job_title' =>
    'required|string|max:255',

'previous_experiences.*.experience' =>
    'nullable|numeric|min:0|max:999.99',

'previous_experiences.*.experience_year' =>
    'nullable|integer|min:0|max:998',

'previous_experiences.*.experience_month' =>
    'nullable|integer|min:0|max:11',

        'skills' => 'required|array|min:5',
        'skills.*' => 'required|string|max:100|distinct:ignore_case',

        'tags' => 'nullable|array',
        'tags.*' => 'string|max:100',

        'source' => 'required|string|max:100',

        'current_job_status' => 'nullable|string|max:100',
        'relocation_preference' => 'nullable|string|max:100',
        'notes' => 'nullable|string|max:500',

        'resume' => 'nullable|file|mimes:pdf,doc,docx|max:5120',

        'job_id' => 'nullable|exists:ats_job_basic_details,id',
        'job_source' => 'nullable|in:all,ats_jobs_only,ats_posted_workassist_job,workassist_job',
        'external_job_id' => 'nullable|numeric',

        'candidate_source' => 'nullable|in:all,ats_candidate,workassist_candidate,ats_registered,workassist_registered',

        'pipeline_id' => 'nullable|exists:ats_pipelines,id',
        'pipeline_stage_id' => 'nullable|exists:ats_pipeline_stages,id',
        'stage_id' => 'nullable|exists:ats_pipeline_stages,id',
        'stage' => 'nullable|string|max:100',
    ];
}
private function validationMessages(): array
{
    return [
        'full_name.required' => 'Full name is required.',
        'full_name.regex' => 'Please enter a valid full name.',
        'full_name.max' => 'Full name must not exceed 150 characters.',

        'email.required' => 'Email address is required.',
        'email.email' => 'Please enter a valid email address.',
        'email.regex' => 'Please enter a valid email address.',
        'email.max' => 'Email address must not exceed 255 characters.',

        'mobile_country_code.required' => 'Mobile country code is required.',

        'mobile_number.required' => 'Mobile number is required.',
        'mobile_number.digits' => 'Mobile number must be exactly 10 digits.',
        'mobile_number.string' => 'Please enter a valid mobile number.',

        'current_location.required' => 'Current location is required.',
        'current_location.max' => 'Current location must not exceed 255 characters.',

        'notice_period.required' => 'Notice period is required.',
        'notice_period.max' => 'Notice period must not exceed 100 characters.',

        'current_ctc.required' => 'Current CTC is required.',
        'current_ctc.numeric' => 'Current CTC must be a valid number.',
        'current_ctc.min' => 'Current CTC cannot be negative.',

        'gender.required' => 'Please select gender.',

        'date_of_birth.required' => 'Date of birth is required.',
        'date_of_birth.date' => 'Please enter a valid date of birth.',
        'date_of_birth.before' => 'Date of birth must be before today.',
        'performance_ratings.array' =>
    'Performance ratings must be provided as an array.',

'performance_ratings.max' =>
    'Maximum 3 yearly performance ratings are allowed.',

'performance_ratings.*.year.required' =>
    'Performance rating year is required.',

'performance_ratings.*.year.distinct' =>
    'Duplicate performance rating years are not allowed.',

'performance_ratings.*.rating.required' =>
    'Performance rating is required.',

'performance_ratings.*.rating.numeric' =>
    'Performance rating must be a valid number.',

'performance_ratings.*.rating.min' =>
    'Performance rating cannot be less than 0.',

'performance_ratings.*.rating.max' =>
    'Performance rating cannot be greater than 5.',

        'current_job_title.required' => 'Current job title is required.',
        'current_job_title.max' => 'Current job title must not exceed 255 characters.',

        'current_company.required' => 'Current company is required.',
        'current_company.max' => 'Current company must not exceed 255 characters.',

        'total_experience.required_without' => 'Total experience is required.',
        'total_experience.numeric' => 'Total experience must be a valid number.',
        'total_experience.min' => 'Total experience cannot be negative.',

        'total_experience_year.required_without' => 'Total experience in years is required.',
        'total_experience_year.integer' => 'Total experience in years must be a whole number.',
        'total_experience_year.min' => 'Total experience in years cannot be negative.',

        'total_experience_month.integer' => 'Total experience in months must be a whole number.',
        'total_experience_month.min' => 'Total experience in months cannot be negative.',
        'total_experience_month.max' => 'Total experience in months cannot exceed 12.',

        'skills.required' => 'Please add at least 5 key skills.',
        'skills.array' => 'Skills must be provided as an array.',
        'skills.min' => 'Please add at least 5 key skills.',
        'skills.*.required' => 'Skill name is required.',
        'skills.*.string' => 'Please enter a valid skill name.',
        'skills.*.max' => 'Skill name must not exceed 100 characters.',
        'skills.*.distinct' => 'Duplicate skills are not allowed.',

        'source.required' => 'Please select candidate source.',
        'source.max' => 'Candidate source must not exceed 100 characters.',

        'expected_ctc.numeric' => 'Expected CTC must be a valid number.',
        'expected_ctc.min' => 'Expected CTC cannot be negative.',

        'notes.max' => 'Notes must not exceed 500 characters.',

        'resume.file' => 'Please upload a valid resume file.',
        'resume.mimes' => 'Resume must be a PDF, DOC or DOCX file.',
        'resume.max' => 'Resume file size must not exceed 5 MB.',
    ];
}

    private function resolveCandidatePipelineData(Request $request, $user): array
    {
        $jobSource = $request->job_source ?: 'ats_jobs_only';
        $pipelineId = $request->pipeline_id;
        $pipelineStageId = $request->pipeline_stage_id ?? $request->stage_id;
        $jobId = $request->job_id;
        $externalJobId = $request->external_job_id;

        if ($jobSource === 'workassist_job') {
            $jobId = null;
            $externalJobId = $externalJobId ?: $request->job_id;
        }

        if ($jobSource !== 'workassist_job' && $jobId && ! $pipelineId) {
            $jobPipelineMapping = \App\Models\Pipeline\JobPipelineMapping::where('job_id', $jobId)
                ->where('job_source', $jobSource)
                ->where('status', 'active')
                ->first();

            if ($jobPipelineMapping) {
                $pipelineId = $jobPipelineMapping->pipeline_id;
            }
        }

        if (! $pipelineId && $jobSource === 'workassist_job' && $externalJobId) {
            $jobPipelineMapping = \App\Models\Pipeline\JobPipelineMapping::where('external_job_id', $externalJobId)
                ->where('job_source', 'workassist_job')
                ->where('status', 'active')
                ->first();

            if ($jobPipelineMapping) {
                $pipelineId = $jobPipelineMapping->pipeline_id;
            }
        }

        if (! $pipelineId) {
            $pipelineId = Pipeline::where('organization_id', $user->organization_id ?? 1)
                ->where('is_default', true)
                ->where('status', 'active')
                ->value('id');
        }

        $stage = null;

        if ($pipelineStageId && $pipelineId) {
            $stage = PipelineStage::where('id', $pipelineStageId)
                ->where('pipeline_id', $pipelineId)
                ->first();
        }

        if (! $stage && $request->stage && $pipelineId) {
            $stage = PipelineStage::where('pipeline_id', $pipelineId)
                ->where(function ($q) use ($request) {
                    $q->where('name', $request->stage)
                        ->orWhere('slug', $request->stage);
                })
                ->first();
        }

        if (! $stage && $pipelineId) {
            $stage = PipelineStage::where('pipeline_id', $pipelineId)
                ->where('status', 'active')
                ->orderBy('sort_order')
                ->first();
        }

        return [
            'candidate_source' => $this->normalizeMappingCandidateSource($request->candidate_source),
            'job_id' => $jobId,
            'job_source' => $jobSource,
            'external_job_id' => $externalJobId,
            'pipeline_id' => $pipelineId,
            'pipeline_stage_id' => $stage?->id,
            'stage' => $stage?->name ?? $request->stage,
        ];
    }

    private function mappingBaseQuery($user, array $visibleUserIds, Request $request, ?string $candidateSource = null)
    {
        $candidateSource = $this->normalizeCandidateSource($candidateSource ?? $request->candidate_source ?? 'all');
        $jobSource = $request->job_source ?? 'all';
        $pipelineStageId = $request->pipeline_stage_id ?? $request->stage_id;

        return CandidatePipelineMapping::query()
            ->where('status', 'active')
            ->whereIn('candidate_source', $this->candidateSourceValuesForQuery($candidateSource))
            ->when($jobSource !== 'all', function ($q) use ($jobSource) {
                $q->where('job_source', $jobSource);
            })
            ->when($request->filled('job_id'), function ($q) use ($request, $jobSource) {
                $q->where(function ($sub) use ($request, $jobSource) {
                    if ($jobSource === 'workassist_job') {
                        $sub->where('external_job_id', $request->job_id);
                    } elseif ($jobSource === 'all') {
                        $sub->where('job_id', $request->job_id)
                            ->orWhere('external_job_id', $request->job_id);
                    } else {
                        $sub->where('job_id', $request->job_id);
                    }
                });
            })
            ->when($request->filled('pipeline_id'), function ($q) use ($request) {
                $q->where('pipeline_id', $request->pipeline_id);
            })
            ->when(! empty($pipelineStageId), function ($q) use ($pipelineStageId) {
                $q->where('pipeline_stage_id', $pipelineStageId);
            });
    }

   
    private function candidateLocationMasterData($user, array $visibleUserIds, Request $request, bool $includeAtsCandidates, bool $includeWorkassistCandidates, int $perPage, int $offset, string $jobSource, $pipelineStageId): array
    {
        $locationMasterData = collect();

        $locationAtsBaseQuery = Candidate::query()
            ->where('organization_id', $user->organization_id ?? 1)
            ;

        if (! $includeAtsCandidates) {
            $locationAtsBaseQuery->whereRaw('1 = 0');
        }

        if ($jobSource !== 'all' || $request->filled('job_id') || $request->filled('pipeline_id') || ! empty($pipelineStageId)) {
            $locationAtsBaseQuery->whereHas('pipelineMappings', function ($q) use ($request, $jobSource, $pipelineStageId) {
                $q->where('status', 'active')
                    ->whereIn('candidate_source', ['ats_candidate', 'ats_registered'])
                    ->when($jobSource !== 'all', fn ($sub) => $sub->where('job_source', $jobSource))
                    ->when($request->filled('job_id'), function ($sub) use ($request, $jobSource) {
                        $sub->where(function ($jobFilter) use ($request, $jobSource) {
                            if ($jobSource === 'workassist_job') {
                                $jobFilter->where('external_job_id', $request->job_id);
                            } elseif ($jobSource === 'all') {
                                $jobFilter->where('job_id', $request->job_id)
                                    ->orWhere('external_job_id', $request->job_id);
                            } else {
                                $jobFilter->where('job_id', $request->job_id);
                            }
                        });
                    })
                    ->when($request->filled('pipeline_id'), fn ($sub) => $sub->where('pipeline_id', $request->pipeline_id))
                    ->when(! empty($pipelineStageId), fn ($sub) => $sub->where('pipeline_stage_id', $pipelineStageId));
            });
        }

        $locationAtsTotal = (clone $locationAtsBaseQuery)->count();

        $locationAtsSkip = 0;
        $locationAtsTake = 0;
        $locationWorkassistTake = $includeWorkassistCandidates ? $perPage : 0;
        $locationWorkassistOffset = 0;

        if ($offset < $locationAtsTotal) {
            $locationAtsSkip = $offset;
            $locationAtsTake = min($perPage, $locationAtsTotal - $offset);
            $locationWorkassistTake = $includeWorkassistCandidates ? ($perPage - $locationAtsTake) : 0;
            $locationWorkassistOffset = 0;
        } else {
            $locationWorkassistOffset = $offset - $locationAtsTotal;
        }

        if ($locationAtsTake > 0) {
            $locationMasterData = $locationMasterData->merge(
                (clone $locationAtsBaseQuery)
                    ->latest()
                    ->skip($locationAtsSkip)
                    ->take($locationAtsTake)
                    ->pluck('current_location')
            );
        }

        if ($locationWorkassistTake > 0) {
            $locationWorkassistResponse = Http::withHeaders([
                'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
                'Accept' => 'application/json',
            ])->post(
                rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job-seekers',
                $this->workassistCandidatePayload($request, $locationWorkassistTake, $locationWorkassistOffset, $jobSource, $pipelineStageId)
            );

            if ($locationWorkassistResponse->successful()) {
                $locationWorkassistJson = $locationWorkassistResponse->json();

                $locationMasterData = $locationMasterData->merge(
                    collect(data_get($locationWorkassistJson, 'data.job_seekers.data', []))
                        ->map(fn ($candidate) => $this->normalizeLocationValue($candidate['location'] ?? null))
                );
            }
        }

        return $locationMasterData
            ->filter()
            ->reject(fn ($location) => $location === 'Not Updated')
            ->unique()
            ->map(fn ($location) => [
                'id' => $location,
                'name' => $location,
            ])
            ->values()
            ->toArray();
    }

   

    private function normalizeLocationValue($location): ?string
    {
        if (is_array($location)) {
            return $location['city_name'] ?? $location['name'] ?? null;
        }

        if (is_object($location)) {
            return $location->city_name ?? $location->name ?? null;
        }

        return $location;
    }

 public function formDetails(Request $request, $id)
{
    try {
        $user = $request->user();

        $organizationId = $user->organization_id ?? 1;

        $isSuperAdmin = (int) $user->id === 1
            || $user->hasRole('super-admin');

        $candidate = Candidate::with([
            'professionalDetail',
            'skills',
            'tags',
            'resumes',
        ])
            ->where('organization_id', $organizationId)
            ->where('id', $id)
            ->first();

        if (! $candidate) {
            return response()->json(
                data_res(404, 'Candidate not found.', null),
                404
            );
        }

        $professional = $candidate->professionalDetail;

        $resume = $candidate->resumes
            ->sortByDesc('id')
            ->first();

        $data = [
            'id' => $candidate->id,
            'status' => $candidate->status,
            'full_name' => $candidate->full_name,
            'email' => $candidate->email,
            'mobile_country_code' =>
                $candidate->mobile_country_code ?? '+91',
            'mobile_number' => $candidate->mobile_number,
            'current_location' => $candidate->current_location,
            'notice_period' => $candidate->notice_period,
            'current_ctc' => $candidate->current_ctc,
            'current_ctc_currency' =>
                $candidate->current_ctc_currency ?? 'INR',
            'current_ctc_unit' =>
                $candidate->current_ctc_unit ?? 'LPA',
            'gender' => $candidate->gender,
            'date_of_birth' => $candidate->date_of_birth
                ? \Carbon\Carbon::parse(
                    $candidate->date_of_birth
                )->format('Y-m-d')
                : null,
            'linkedin_profile' => $candidate->linkedin_profile,

            'current_job_title' =>
                $professional?->current_job_title,
            'current_company' =>
                $professional?->current_company,
            'total_experience' =>
                $professional?->total_experience,
            'relevant_experience' =>
                $professional?->relevant_experience,
            'highest_education' =>
                $professional?->highest_education,
            'expected_ctc' =>
                $professional?->expected_ctc,
            'expected_ctc_currency' =>
                $professional?->expected_ctc_currency ?? 'INR',
            'expected_ctc_unit' =>
                $professional?->expected_ctc_unit ?? 'LPA',
            'preferred_location' =>
                $professional?->preferred_location,

            'source' => $candidate->source,
            'current_job_status' => $candidate->current_job_status,
            'relocation_preference' =>
                $candidate->relocation_preference,
            'notes' => $candidate->notes,

            'skills' => $candidate->skills
                ->pluck('skill_name')
                ->values()
                ->all(),

            'tags' => $candidate->tags
                ->pluck('tag_name')
                ->values()
                ->all(),

            'resume' => $resume
                ? [
                    'id' => $resume->id,
                    'file_name' => $resume->file_name,
                    'file_path' => $resume->file_path,
                    'file_url' => $resume->file_path
                        ? (filter_var($resume->file_path, FILTER_VALIDATE_URL) ? $resume->file_path : asset('storage/' . preg_replace('#^/?storage/#', '', ltrim($resume->file_path, '/'))))
                        : null,
                    'file_type' => $resume->file_type,
                    'file_size' => $resume->file_size,
                ]
                : null,
        ];

        return response()->json(
            data_res(
                200,
                'Candidate form details fetched successfully.',
                $data
            ),
            200
        );

    } catch (\Exception $e) {
        Log::error(
            'Candidate form details error: ' . $e->getMessage()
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

private function replaceCandidateResume(
    Request $request,
    Candidate $candidate
): void {
    if (! $request->hasFile('resume')) {
        return;
    }

    $file = $request->file('resume');

    $directory = 'candidate-resumes/'
        . $candidate->organization_id
        . '/'
        . $candidate->id;

    // Collect only current candidate's old resume paths.
    $oldResumePaths = CandidateResume::where(
        'candidate_id',
        $candidate->id
    )->pluck('file_path');

    // Save new resume first.
    $path = $file->store($directory, 'public');

    if (! $path) {
        throw new \RuntimeException(
            'Unable to save resume file.'
        );
    }

    // Delete only current candidate's old resume DB records.
    CandidateResume::where(
        'candidate_id',
        $candidate->id
    )->delete();

    // Create new resume record.
    CandidateResume::create([
        'candidate_id' => $candidate->id,
        'file_name' => $file->getClientOriginalName(),
        'file_path' => url(
            Storage::disk('public')->url($path)
        ),
        'file_type' => $file->getClientOriginalExtension(),
        'file_size' => $file->getSize(),
        'is_ai_parsed' => false,
        'ai_parse_status' => 'pending',
    ]);

    // Delete old physical files only after successful DB commit.
    DB::afterCommit(function () use (
        $oldResumePaths,
        $directory,
        $path,
        $candidate
    ) {
        foreach ($oldResumePaths->unique() as $oldFilePath) {
            try {
                $oldFilePath = trim((string) $oldFilePath);

                if ($oldFilePath === '') {
                    continue;
                }

                // Convert full URL into storage-relative path.
                $oldPath = parse_url(
                    $oldFilePath,
                    PHP_URL_PATH
                );

                if (! is_string($oldPath)) {
                    continue;
                }

                $oldPath = ltrim(
                    rawurldecode($oldPath),
                    '/'
                );

                if (str_starts_with($oldPath, 'storage/')) {
                    $oldPath = substr(
                        $oldPath,
                        strlen('storage/')
                    );
                }

                // Safety: only current candidate's directory.
                if (! str_starts_with(
                    $oldPath,
                    $directory . '/'
                )) {
                    continue;
                }

                // Safety: prevent invalid or nested paths.
                $oldFileName = substr(
                    $oldPath,
                    strlen($directory . '/')
                );

                if (
                    $oldFileName === ''
                    || $oldFileName === '.'
                    || $oldFileName === '..'
                    || str_contains($oldFileName, '/')
                    || str_contains($oldFileName, '\\')
                    || str_contains($oldFileName, "\0")
                ) {
                    continue;
                }

                // Never delete newly uploaded resume.
                if ($oldPath === $path) {
                    continue;
                }

                // Do not delete files referenced by another
                // resume record, including legacy URL formats.
                $stillReferenced = CandidateResume::where(
                    'file_path',
                    'like',
                    '%' . $oldFileName . '%'
                )->exists();

                if ($stillReferenced) {
                    continue;
                }

                // Delete only the verified old physical file.
                if (Storage::disk('public')->exists($oldPath)) {
                    if (! Storage::disk('public')->delete($oldPath)) {
                        Log::warning(
                            'Old candidate resume deletion failed.',
                            [
                                'candidate_id' => $candidate->id,
                                'file_path' => $oldPath,
                            ]
                        );
                    }
                }

            } catch (\Throwable $e) {
                Log::warning(
                    'Old candidate resume could not be deleted.',
                    [
                        'candidate_id' => $candidate->id,
                        'file_path' => $oldFilePath,
                        'message' => $e->getMessage(),
                    ]
                );
            }
        }
    });
}


public function store(Request $request)
{
    DB::beginTransaction();

    try {
        $this->normalizeCandidateExperience($request);
        
        $validator = Validator::make(
    $request->all(),
    $this->validationRules($request),
    $this->validationMessages()
);

        if ($validator->fails()) {
            DB::rollBack();
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $this->normalizeCandidateExperience($request, true);

        // Check Workassist before saving an ATS candidate.
        // $workassistEmail = trim((string) $request->email);
        // $workassistMobile = trim((string) $request->mobile_number);

        // if ($workassistEmail !== '' && $workassistMobile !== '') {
        //     try {
        //         $workassistCheck = Http::withHeaders([
        //             'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
        //             'Accept' => 'application/json',
        //         ])->connectTimeout(5)->timeout(10)->post(
        //             rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/candidate-check',
        //             [
        //                 'email' => $workassistEmail,
        //                 'mobile_number' => $workassistMobile,
        //             ]
        //         );
        //     } catch (\Exception $e) {
        //         DB::rollBack();
        //         return response()->json(data_res(503, 'Unable to verify candidate on Workassist. Please try again.', null), 503);
        //     }

        //     if ($workassistCheck->status() === 409 && data_get($workassistCheck->json(), 'data.exists') === true) {
        //         DB::rollBack();
        //         return response()->json(data_res(409, 'This candidate already exists on Workassist.', $workassistCheck->json('data')), 409);
        //     }

        //     if ($workassistCheck->status() !== 200 || data_get($workassistCheck->json(), 'data.exists') !== false || data_get($workassistCheck->json(), 'data.can_create_candidate') !== true) {
        //         DB::rollBack();
        //         return response()->json(data_res(503, 'Unable to verify candidate on Workassist. Please try again.', null), 503);
        //     }
        // }

        $user = $request->user();

        $organizationId = $user->organization_id ?? 1;
        $email = trim((string) $request->email);
        $mobile = trim((string) $request->mobile_number);

        $matches = Candidate::where('organization_id', $organizationId)
            ->where(function ($query) use ($email, $mobile) {
                if ($email !== '') {
                    $query->where('email', $email);
                }
                if ($mobile !== '') {
                    if ($email !== '') {
                        $query->orWhere('mobile_number', $mobile);
                    } else {
                        $query->where('mobile_number', $mobile);
                    }
                }
            })
            ->lockForUpdate()
            ->get();

        if ($matches->count() > 1) {
            DB::rollBack();
            return response()->json(data_res(409, 'Email and mobile number belong to different existing candidates.', null), 409);
        }

        if ($request->filled('id')) {
            if (! preg_match('/^[1-9][0-9]*$/D', (string) $request->id)) {
                DB::rollBack();
                return response()->json(data_res(201, Config::get('api_messages.invalid'), [
                    'id' => ['The candidate id must be a positive integer.'],
                ]), 201);
            }

            $requestedCandidate = Candidate::where('organization_id', $organizationId)
                ->where('id', $request->id)
                ->lockForUpdate()
                ->first();

            if (! $requestedCandidate) {
                DB::rollBack();
                return response()->json(data_res(404, 'Candidate not found.', null), 404);
            }

            if ($matches->contains(fn ($match) => (int) $match->id !== (int) $requestedCandidate->id)) {
                DB::rollBack();
                return response()->json(data_res(409, 'Email or mobile number belongs to another existing candidate.', null), 409);
            }

            $matches = collect([$requestedCandidate]);
        }

        if ($matches->isNotEmpty()) {
            $candidate = $matches->first();
           
            $before = $this->candidateOwnershipAuditSnapshot($candidate);
            $candidate->update([
                'full_name' => $request->full_name,
                'email' => $request->email,
                'mobile_country_code' => $request->mobile_country_code ?? '+91',
                'mobile_number' => $request->mobile_number,
                'current_location' => $request->current_location,
                'notice_period' => $request->notice_period,
                'gender' => $request->gender,
                'date_of_birth' => $request->date_of_birth,
                'linkedin_profile' => $request->linkedin_profile,
                'current_ctc' => $request->current_ctc,
                'current_ctc_currency' => $request->current_ctc_currency ?? 'INR',
                'current_ctc_unit' => $request->current_ctc_unit ?? 'LPA',
                'source' => $request->source,
                'current_job_status' => $request->current_job_status,
                'relocation_preference' => $request->relocation_preference,
                'notes' => $request->notes,
                'status' => $request->status ?? $candidate->status,
            ]);
            CandidateProfessionalDetail::updateOrCreate(
                ['candidate_id' => $candidate->id],
                [
                    'current_job_title' => $request->current_job_title,
                    'current_company' => $request->current_company,
                    'total_experience' => $request->total_experience,
                    'relevant_experience' => $request->relevant_experience,
                    'highest_education' => $request->highest_education,
                    'expected_ctc' => $request->expected_ctc,
                    'expected_ctc_currency' => $request->expected_ctc_currency ?? 'INR',
                    'expected_ctc_unit' => $request->expected_ctc_unit ?? 'LPA',
                    'preferred_location' => $request->preferred_location,
                ]
            );
            $this->saveAdditionalProfessionalDetails($request, $candidate);
            CandidateSkill::where('candidate_id', $candidate->id)->delete();
            foreach ($request->skills ?? [] as $skill) {
                CandidateSkill::create(['candidate_id' => $candidate->id, 'skill_name' => $skill]);
            }
            CandidateTag::where('candidate_id', $candidate->id)->delete();
            foreach ($request->tags ?? [] as $tag) {
                CandidateTag::create(['candidate_id' => $candidate->id, 'tag_name' => $tag]);
            }
           if ($request->hasFile('resume')) {
    $this->replaceCandidateResume($request, $candidate);
}
            if ($request->filled('job_id')) {
                $pipelineData = $this->resolveCandidatePipelineData($request, $user);
                CandidatePipelineMapping::updateOrCreate(
                    [
                        'candidate_id' => $candidate->id,
                        'candidate_source' => 'ats_candidate',
                        'job_id' => $pipelineData['job_id'],
                        'job_source' => $request->job_source ?? 'ats_jobs_only',
                    ],
                    [
                        'external_candidate_id' => null,
                        'external_job_id' => null,
                        'pipeline_id' => $pipelineData['pipeline_id'],
                        'pipeline_stage_id' => $pipelineData['pipeline_stage_id'],
                        'stage' => $pipelineData['stage'],
                        'status' => $candidate->status === 'inactive' ? 'inactive' : 'active',
                        'created_by' => $user->id,
                    ]
                );
            }
            $this->logCandidateOwnershipUpdate($candidate, $user, $request, $before);
            DB::commit();
            return response()->json(
            data_res(
                200,
                'Candidate updated successfully.',
                [
                    'candidate' => $candidate->fresh()->load([
                    'professionalDetail',
                    'previousExperiences',
                    'skills',
                    'tags',
                    'resumes',
                    'pipelineMappings.job:id,job_title,slug',
                    'pipelineMappings.pipeline:id,name,status',
                    'pipelineMappings.pipelineStage:id,pipeline_id,name,slug,sort_order,is_required,status',
                    'creator:id,first_name,last_name,email',
                ]),
                ]
            ),
            200
        );
        }
        // Resume is mandatory for new candidate creation.
if (! $request->hasFile('resume')) {
    DB::rollBack();

    return response()->json(
        data_res(
            201,
            Config::get('api_messages.invalid'),
            [
                'resume' => ['Resume is required.'],
            ]
        ),
        201
    );
}

        $candidate = Candidate::create([
            'organization_id' => $user->organization_id ?? 1,
            'created_by' => $user->id,
            'full_name' => $request->full_name,
            'email' => $request->email,
            'mobile_country_code' => $request->mobile_country_code ?? '+91',
            'mobile_number' => $request->mobile_number,
            'current_location' => $request->current_location,
            'notice_period' => $request->notice_period,
            'gender' => $request->gender,
            'date_of_birth' => $request->date_of_birth,
            'linkedin_profile' => $request->linkedin_profile,
            'current_ctc' => $request->current_ctc,
            'current_ctc_currency' => $request->current_ctc_currency ?? 'INR',
            'current_ctc_unit' => $request->current_ctc_unit ?? 'LPA',
            'source' => $request->source,
            'current_job_status' => $request->current_job_status,
            'relocation_preference' => $request->relocation_preference,
            'notes' => $request->notes,
            'status' => $request->status ?? 'active',
        ]);

        CandidateProfessionalDetail::create([
            'candidate_id' => $candidate->id,
            'current_job_title' => $request->current_job_title,
            'current_company' => $request->current_company,
            'total_experience' => $request->total_experience,
            'relevant_experience' => $request->relevant_experience,
            'highest_education' => $request->highest_education,
            'expected_ctc' => $request->expected_ctc,
            'expected_ctc_currency' => $request->expected_ctc_currency ?? 'INR',
            'expected_ctc_unit' => $request->expected_ctc_unit ?? 'LPA',
            'preferred_location' => $request->preferred_location,
        ]);
        $this->saveAdditionalProfessionalDetails($request, $candidate);

        foreach ($request->skills ?? [] as $skill) {
            CandidateSkill::create([
                'candidate_id' => $candidate->id,
                'skill_name' => $skill,
            ]);
        }

        foreach ($request->tags ?? [] as $tag) {
            CandidateTag::create([
                'candidate_id' => $candidate->id,
                'tag_name' => $tag,
            ]);
        }

       if ($request->hasFile('resume')) {
    $this->replaceCandidateResume($request, $candidate);
}

        if ($request->filled('job_id')) {
            $pipelineData = $this->resolveCandidatePipelineData($request, $user);

            CandidatePipelineMapping::create([
                'candidate_id' => $candidate->id,
                'candidate_source' => 'ats_candidate',
                'external_candidate_id' => null,
                'job_id' => $pipelineData['job_id'],
                'job_source' => $request->job_source ?? 'ats_jobs_only',
                'external_job_id' => null,
                'pipeline_id' => $pipelineData['pipeline_id'],
                'pipeline_stage_id' => $pipelineData['pipeline_stage_id'],
                'stage' => $pipelineData['stage'],
                'status' => $candidate->status === 'inactive' ? 'inactive' : 'active',
                'created_by' => $user->id,
            ]);
        }

        DB::commit();

        return response()->json(
            data_res(
                200,
                'Candidate created successfully.',
                [
                    'candidate' => $candidate->fresh()->load([
                'professionalDetail',
                'previousExperiences',
                'skills',
                'tags',
                'resumes',
                'pipelineMappings.job:id,job_title,slug',
                'pipelineMappings.pipeline:id,name,status',
                'pipelineMappings.pipelineStage:id,pipeline_id,name,slug,sort_order,is_required,status',
                'creator:id,first_name,last_name,email',
            ]),
                ]
            ),
            200
        );

    } catch (QueryException $e) {
        DB::rollBack();
        Log::error('Candidate create DB error: ' . $e->getMessage());

        if (Str::contains($e->getMessage(), 'ats_candidates_org_email_unique')) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), [
                'email' => ['This email already exists for this organization.'],
            ]), 201);
        }

        if (Str::contains($e->getMessage(), 'ats_candidates_org_mobile_unique')) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), [
                'mobile_number' => ['This mobile number already exists for this organization.'],
            ]), 201);
        }

        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);

    } catch (Exception $e) {
        DB::rollBack();
        Log::error('Candidate create error: ' . $e->getMessage());
        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
    }
}
public function update(Request $request, $id)
{
    DB::beginTransaction();

    try {
        $user = $request->user();

        $candidate = Candidate::where('organization_id', $user->organization_id ?? 1)
            ->where('id', $id)
            ->lockForUpdate()
            ->first();

        if (! $candidate) {
            DB::rollBack();
            return response()->json(data_res(404, 'Candidate not found', null), 404);
        }

       
            $before = $this->candidateOwnershipAuditSnapshot($candidate);

        $this->normalizeCandidateExperience($request);
       $validator = Validator::make(
    $request->all(),
    $this->validationRules($request),
    $this->validationMessages()
);

        if ($validator->fails()) {
            DB::rollBack();
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $this->normalizeCandidateExperience($request, true);

        // Check Workassist before saving an ATS candidate.
        // $workassistEmail = trim((string) $request->email);
        // $workassistMobile = trim((string) $request->mobile_number);

        // if ($workassistEmail !== '' && $workassistMobile !== '') {
        //     try {
        //         $workassistCheck = Http::withHeaders([
        //             'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
        //             'Accept' => 'application/json',
        //         ])->connectTimeout(5)->timeout(10)->post(
        //             rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/candidate-check',
        //             [
        //                 'email' => $workassistEmail,
        //                 'mobile_number' => $workassistMobile,
        //             ]
        //         );
        //     } catch (\Exception $e) {
        //         DB::rollBack();
        //         return response()->json(data_res(503, 'Unable to verify candidate on Workassist. Please try again.', null), 503);
        //     }

        //     if ($workassistCheck->status() === 409 && data_get($workassistCheck->json(), 'data.exists') === true) {
        //         DB::rollBack();
        //         return response()->json(data_res(409, 'This candidate already exists on Workassist.', $workassistCheck->json('data')), 409);
        //     }

        //     if ($workassistCheck->status() !== 200 || data_get($workassistCheck->json(), 'data.exists') !== false || data_get($workassistCheck->json(), 'data.can_create_candidate') !== true) {
        //         DB::rollBack();
        //         return response()->json(data_res(503, 'Unable to verify candidate on Workassist. Please try again.', null), 503);
        //     }
        // }

        $candidate->update([
            'full_name' => $request->full_name,
            'email' => $request->email,
            'mobile_country_code' => $request->mobile_country_code ?? '+91',
            'mobile_number' => $request->mobile_number,
            'current_location' => $request->current_location,
            'notice_period' => $request->notice_period,
            'gender' => $request->gender,
            'date_of_birth' => $request->date_of_birth,
            'linkedin_profile' => $request->linkedin_profile,
            'current_ctc' => $request->current_ctc,
            'current_ctc_currency' => $request->current_ctc_currency ?? 'INR',
            'current_ctc_unit' => $request->current_ctc_unit ?? 'LPA',
            'source' => $request->source,
            'current_job_status' => $request->current_job_status,
            'relocation_preference' => $request->relocation_preference,
            'notes' => $request->notes,
            'status' => $request->status ?? $candidate->status,
        ]);

        CandidateProfessionalDetail::updateOrCreate(
            ['candidate_id' => $candidate->id],
            [
                'current_job_title' => $request->current_job_title,
                'current_company' => $request->current_company,
                'total_experience' => $request->total_experience,
                'relevant_experience' => $request->relevant_experience,
                'highest_education' => $request->highest_education,
                'expected_ctc' => $request->expected_ctc,
                'expected_ctc_currency' => $request->expected_ctc_currency ?? 'INR',
                'expected_ctc_unit' => $request->expected_ctc_unit ?? 'LPA',
                'preferred_location' => $request->preferred_location,
            ]
        );
        $this->saveAdditionalProfessionalDetails($request, $candidate);

        CandidateSkill::where('candidate_id', $candidate->id)->delete();

        foreach ($request->skills ?? [] as $skill) {
            CandidateSkill::create([
                'candidate_id' => $candidate->id,
                'skill_name' => $skill,
            ]);
        }

        CandidateTag::where('candidate_id', $candidate->id)->delete();

        foreach ($request->tags ?? [] as $tag) {
            CandidateTag::create([
                'candidate_id' => $candidate->id,
                'tag_name' => $tag,
            ]);
        }

       if ($request->hasFile('resume')) {
    $this->replaceCandidateResume($request, $candidate);
}

        if ($request->filled('job_id')) {
            $pipelineData = $this->resolveCandidatePipelineData($request, $user);

            CandidatePipelineMapping::updateOrCreate(
                [
                    'candidate_id' => $candidate->id,
                    'candidate_source' => 'ats_candidate',
                    'job_id' => $pipelineData['job_id'],
                    'job_source' => $request->job_source ?? 'ats_jobs_only',
                ],
                [
                    'external_candidate_id' => null,
                    'external_job_id' => null,
                    'pipeline_id' => $pipelineData['pipeline_id'],
                    'pipeline_stage_id' => $pipelineData['pipeline_stage_id'],
                    'stage' => $pipelineData['stage'],
                    'status' => $candidate->status === 'inactive' ? 'inactive' : 'active',
                    'created_by' => $user->id,
                ]
            );
        }

        $this->logCandidateOwnershipUpdate($candidate, $user, $request, $before);
        DB::commit();

        return response()->json(
            data_res(
                200,
                'Candidate updated successfully.',
                [
                    'candidate' => $candidate->fresh()->load([
                'professionalDetail',
                'skills',
                'tags',
                'resumes',
                'pipelineMappings.job:id,job_title,slug',
                'pipelineMappings.pipeline:id,name,status',
                'pipelineMappings.pipelineStage:id,pipeline_id,name,slug,sort_order,is_required,status',
                'creator:id,first_name,last_name,email',
            ]),
                ]
            ),
            200
        );

    } catch (QueryException $e) {
        DB::rollBack();
        Log::error('Candidate update DB error: ' . $e->getMessage());

        if (Str::contains($e->getMessage(), 'ats_candidates_org_email_unique')) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), [
                'email' => ['This email already exists for this organization.'],
            ]), 201);
        }

        if (Str::contains($e->getMessage(), 'ats_candidates_org_mobile_unique')) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), [
                'mobile_number' => ['This mobile number already exists for this organization.'],
            ]), 201);
        }

        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);

    } catch (Exception $e) {
        DB::rollBack();
        Log::error('Candidate update error: ' . $e->getMessage());
        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
    }
}







// public function show(Request $request, $id)
// {
//     try {
//         $candidateSource = $this->normalizeCandidateSource(
//             $request->input('candidate_source') ?: 'ats_candidate'
//         );

//         $validator = Validator::make(
//             ['candidate_source' => $candidateSource],
//             ['candidate_source' => 'required|in:ats_candidate,workassist_candidate']
//         );

//         if ($validator->fails()) {
//             return response()->json(
//                 data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
//                 201
//             );
//         }

//         $user = $request->user();
//         $organizationId = $user->organization_id ?? 1;
//         $visibleUserIds = $this->visibleUserIds($user);

//         // CV approval card: use the current decision for this exact candidate and job.
//         $getCvApprovalCard = function () use ($request, $user, $organizationId, $candidateSource, $id) {
//             $jobId = (int) $request->input('job_id');
//             $jobSource = (string) $request->input('job_source');

//             if ($jobId <= 0 || ! in_array($jobSource, ['ats_jobs_only', 'ats_posted_workassist_job'], true)) {
//                 return null;
//             }

//             $query = \App\Models\Approval\AtsCandidateCvApproval::query()
//                 ->with(['requester', 'reviewer'])
//                 ->where('organization_id', $organizationId)
//                 ->where('candidate_source', $candidateSource)
//                 ->where($candidateSource === 'ats_candidate' ? 'candidate_id' : 'external_candidate_id', $id)
//                 ->where('job_source', $jobSource)
//                 ->where('job_id', $jobId);

//             if ($request->filled('external_job_id')) {
//                 $query->where('external_job_id', (int) $request->input('external_job_id'));
//             }

//             if ($request->filled('cv_approval_id')) {
//                 $query->where('id', (int) $request->input('cv_approval_id'));
//             }

//             $isSuperAdmin = (int) $user->id === 1 || $user->hasRole('super-admin');
//             if (! $isSuperAdmin) {
//                 $hasPermission = \App\Models\Job\AtsJobInternalRecruiterResponsibility::query()
//                     ->where('job_basic_detail_id', $jobId)
//                     ->where('user_id', $user->id)
//                     ->where('cv_approval', true)
//                     ->exists();

//                 if (! $hasPermission) {
//                     $query->where('requested_by', $user->id);
//                 }
//             }

//             $approval = $query->latest('updated_at')->latest('id')->first();
//             if (! $approval) {
//                 return null;
//             }

//             $formatPerson = static function ($person): ?array {
//                 if (! $person) {
//                     return null;
//                 }
//                 $name = trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? ''));
//                 $parts = preg_split('/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY);
//                 $initials = $parts ? strtoupper(mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '')) : null;
//                 return [
//                     'id' => $person->id,
//                     'name' => $name ?: null,
//                     'email' => $person->email ?? null,
//                     'designation' => method_exists($person, 'getRoleNames') ? $person->getRoleNames()->values()->all() : [],
//                     'profile_image' => $person->avatar_url ?? null,
//                     'initials' => $initials,
//                 ];
//             };

//             return [
//                 'requested_by' => $formatPerson($approval->requester),
//                 'requested_at' => $approval->requested_at,
//                 'approved_by' => $formatPerson($approval->reviewer),
//                 'reviewed_at' => $approval->reviewed_at,
//                 'status' => $approval->status,
//                 'remarks' => $approval->remarks,
//                 'rejection_reason' => $approval->rejection_reason,
//             ];
//         };

//         $initials = static fn ($name) => collect(preg_split('/\s+/', trim((string) $name)))
//             ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');

//         $slugify = static fn ($value) => $value
//             ? \Illuminate\Support\Str::of((string) $value)->lower()->replace([' ', '/'], '_')->replaceMatches('/[^a-z0-9_]+/', '')->toString()
//             : null;

//         $formatCtc = static fn ($amount, $currency = 'INR', $unit = 'LPA') =>
//             ($amount === null || $amount === '') ? null : trim($amount . ' ' . ($currency ?: 'INR') . ' ' . ($unit ?: 'LPA'));

//         $parseNoticeDays = static function ($value) {
//             if (! $value || ! preg_match('/(\d+)/', strtolower((string) $value), $m)) return null;
//             $n = (int) $m[1];
//             $text = strtolower((string) $value);
//             if (str_contains($text, 'month')) return $n * 30;
//             if (str_contains($text, 'week')) return $n * 7;
//             return $n;
//         };

//         $parseExperience = static function ($value) {
//             if ($value === null || $value === '') {
//                 return ['years' => null, 'months' => null, 'display_value' => null];
//             }

//             if (is_numeric($value)) {
//                 $number = (float) $value;
//                 $years = (int) floor($number);
//                 $months = (int) round(($number - $years) * 12);
//                 return [
//                     'years' => $years,
//                     'months' => $months,
//                     'display_value' => trim($years . ' Years ' . ($months ? $months . ' Months' : '')),
//                 ];
//             }

//             $text = trim((string) $value);
//             preg_match('/(\d+)\s*year/i', $text, $ym);
//             preg_match('/(\d+)\s*month/i', $text, $mm);
//             return [
//                 'years' => isset($ym[1]) ? (int) $ym[1] : null,
//                 'months' => isset($mm[1]) ? (int) $mm[1] : null,
//                 'display_value' => $text,
//             ];
//         };

//         $atsCandidateExists = Candidate::where('organization_id', $organizationId)
//             ->where('id', $id)
//             ->exists();

//         if ($candidateSource === 'ats_candidate' && ! $atsCandidateExists) {
//             return response()->json(data_res(404, 'ATS candidate not found.', null), 404);
//         }

//         if ($candidateSource === 'workassist_candidate' && $atsCandidateExists) {
//             return response()->json(
//                 data_res(201, 'Candidate not belong to requested candidate source.', [
//                     'requested_candidate_source' => 'workassist_candidate',
//                     'actual_candidate_source' => 'ats_candidate',
//                 ]),
//                 201
//             );
//         }

//         $mappingQuery = CandidatePipelineMapping::with([
//             'job:id,job_title,slug',
//             'pipeline:id,name,description,is_default,status',
//             'pipeline.activeStages:id,pipeline_id,name,slug,sort_order,is_required,status',
//             'pipelineStage:id,pipeline_id,name,slug,sort_order,is_required,status',
//             'creator:id,first_name,last_name,email',

//             // Activity feed + notes (notes are stored as activity_type = note_added)
//             'activities' => function ($q) {
//                 $q->with([
//                     'actor:id,first_name,last_name,email',
//                     'fromStage:id,name,slug',
//                     'toStage:id,name,slug',
//                     'pipelineStage:id,name,slug',
//                 ])->orderByDesc('occurred_at')->orderByDesc('id');
//             },

//             // Interview details
//             'interviews' => function ($q) {
//                 $q->with([
//                     'pipelineStage:id,pipeline_id,name,slug,sort_order',
//                     'interviewers.interviewer:id,first_name,last_name,email,avatar',
//                     'feedbacks.interviewInterviewer',
//                     'creator:id,first_name,last_name,email',
//                     'updater:id,first_name,last_name,email',
//                     'decisionMaker:id,first_name,last_name,email',
//                 ])->orderByDesc('interview_date')
//                   ->orderByDesc('start_time')
//                   ->orderByDesc('id');
//             },
//         ])->where('status', 'active');

//         if ($candidateSource === 'ats_candidate') {
//             $mappingQuery->where('candidate_id', $id)
//                 ->whereIn('candidate_source', ['ats_candidate', 'ats_registered']);
//         } else {
//             $mappingQuery->where('external_candidate_id', $id)
//                 ->whereIn('candidate_source', ['workassist_candidate', 'workassist_registered']);
//         }

//         $pipelineMappings = $mappingQuery->latest('id')->get();

//         $mapPipeline = static function ($mapping) {
//             if (! $mapping) return null;
//             return [
//                 'mapping_id' => $mapping->id,
//                 'candidate_id' => $mapping->candidate_id,
//                 'external_candidate_id' => $mapping->external_candidate_id,
//                 'candidate_source' => $mapping->candidate_source,
//                 'pipeline' => $mapping->pipeline ? [
//                     'id' => $mapping->pipeline->id,
//                     'name' => $mapping->pipeline->name,
//                     'description' => $mapping->pipeline->description,
//                     'status' => $mapping->pipeline->status,
//                     'is_default' => (bool) $mapping->pipeline->is_default,
//                     'stages_count' => $mapping->pipeline->activeStages?->count() ?? 0,
//                 ] : null,
//                 'current_stage' => [
//                     'id' => $mapping->pipelineStage?->id,
//                     'name' => $mapping->pipelineStage?->name ?? $mapping->stage,
//                     'short_code' => $mapping->pipelineStage?->slug,
//                 ],
//                 'aligned_job' => [
//                     'job_id' => $mapping->job_id,
//                     'external_job_id' => $mapping->external_job_id,
//                     'job_source' => $mapping->job_source,
//                     'job_title' => $mapping->job?->job_title,
//                     'job_slug' => $mapping->job?->slug,
//                 ],
//                 'status' => $mapping->status,
//                 'created_by' => [
//                     'id' => $mapping->creator?->id,
//                     'name' => trim(($mapping->creator?->first_name ?? '') . ' ' . ($mapping->creator?->last_name ?? '')) ?: null,
//                     'email' => $mapping->creator?->email,
//                 ],
//             ];
//         };

//         $pipeline = [
//             'is_aligned' => $pipelineMappings->isNotEmpty(),
//             'mapping_count' => $pipelineMappings->count(),
//             'current_mapping' => $mapPipeline($pipelineMappings->first()),
//             'mappings' => $pipelineMappings->map(fn ($mapping) => $mapPipeline($mapping))->values()->toArray(),
//         ];


//         /*
//         |--------------------------------------------------------------------------
//         | Pipeline Activity Feed, Notes and Interviews
//         |--------------------------------------------------------------------------
//         | These details are collected from all active mappings of the candidate.
//         | Notes are stored in the same activity table with activity_type=note_added.
//         */
//         $formatActivity = static function ($activity) {
//             return [
//                 'id' => $activity->id,
//                 'type' => $activity->activity_type,
//                 'activity_type' => $activity->activity_type,
//                 'title' => $activity->title,
//                 'description' => $activity->description,
//                 'subject_type' => $activity->subject_type,
//                 'subject_id' => $activity->subject_id,
//                 'pipeline_stage' => $activity->pipelineStage ? [
//                     'id' => $activity->pipelineStage->id,
//                     'name' => $activity->pipelineStage->name,
//                     'slug' => $activity->pipelineStage->slug,
//                 ] : null,
//                 'from_stage' => $activity->fromStage ? [
//                     'id' => $activity->fromStage->id,
//                     'name' => $activity->fromStage->name,
//                     'slug' => $activity->fromStage->slug,
//                 ] : null,
//                 'to_stage' => $activity->toStage ? [
//                     'id' => $activity->toStage->id,
//                     'name' => $activity->toStage->name,
//                     'slug' => $activity->toStage->slug,
//                 ] : null,
//                 'metadata' => $activity->metadata,
//                 'performed_by' => [
//                     'id' => $activity->actor?->id,
//                     'name' => trim(
//                         ($activity->actor?->first_name ?? '') . ' ' .
//                         ($activity->actor?->last_name ?? '')
//                     ) ?: null,
//                     'email' => $activity->actor?->email,
//                     'type' => 'ats_user',
//                 ],
//                 'occurred_at' => $activity->occurred_at,
//                 'created_on' => $activity->occurred_at
//                     ? Carbon::parse($activity->occurred_at)->format('d M Y, h:i A')
//                     : null,
//                 'occurred_at_ago' => $activity->occurred_at
//                     ? Carbon::parse($activity->occurred_at)->diffForHumans()
//                     : null,
//             ];
//         };

//         $formatInterview = static function ($interview) {
//             $interviewers = $interview->interviewers
//                 ? $interview->interviewers->map(function ($assigned) {
//                     $internalUser = $assigned->interviewer;

//                     return [
//                         'id' => $assigned->id,
//                         'interviewer_id' => $assigned->interviewer_id,
//                         'interviewer_type' => $assigned->interviewer_type,
//                         'name' => $assigned->interviewer_name
//                             ?: trim(
//                                 ($internalUser?->first_name ?? '') . ' ' .
//                                 ($internalUser?->last_name ?? '')
//                             ),
//                         'email' => $assigned->interviewer_email
//                             ?: $internalUser?->email,
//                         'profile_image' => $internalUser?->avatar_url
//                             ?? $internalUser?->avatar,
//                         'company' => $assigned->company,
//                         'designation' => $assigned->designation,
//                         'role_in_interview' => $assigned->role_in_interview,
//                         'status' => $assigned->status,
//                     ];
//                 })->values()->toArray()
//                 : [];

//             return [
//                 'id' => $interview->id,
//                 'candidate_pipeline_mapping_id' => $interview->candidate_pipeline_mapping_id,
//                 'candidate_id' => $interview->candidate_id,
//                 'external_candidate_id' => $interview->external_candidate_id,
//                 'candidate_source' => $interview->candidate_source,
//                 'job_id' => $interview->job_id,
//                 'external_job_id' => $interview->external_job_id,
//                 'job_source' => $interview->job_source,
//                 'pipeline_id' => $interview->pipeline_id,
//                 'pipeline_stage_id' => $interview->pipeline_stage_id,
//                 'pipeline_stage' => $interview->pipelineStage ? [
//                     'id' => $interview->pipelineStage->id,
//                     'name' => $interview->pipelineStage->name,
//                     'slug' => $interview->pipelineStage->slug,
//                     'sort_order' => $interview->pipelineStage->sort_order,
//                 ] : null,
//                 'interview_title' => $interview->interview_title,
//                 'description' => $interview->description,
//                 'interview_type' => $interview->interview_type,
//                 'interview_type_name' => match ($interview->interview_type) {
//                     'video_call' => 'Video Call',
//                     'phone_call' => 'Phone Call',
//                     'on_site' => 'On-site',
//                     'other' => 'Other',
//                     default => $interview->interview_type
//                         ? ucfirst(str_replace('_', ' ', $interview->interview_type))
//                         : null,
//                 },
//                 'interview_date' => $interview->interview_date?->format('Y-m-d'),
//                 'interview_date_display' => $interview->interview_date?->format('d M Y'),
//                 'start_time' => $interview->start_time,
//                 'end_time' => $interview->end_time,
//                 'time_display' => $interview->start_time
//                     ? Carbon::parse($interview->start_time)->format('h:i A') .
//                         ($interview->end_time
//                             ? ' - ' . Carbon::parse($interview->end_time)->format('h:i A')
//                             : '')
//                     : null,
//                 'duration_minutes' => $interview->duration_minutes,
//                 'time_zone' => $interview->time_zone,
//                 'interviewer_added' => (bool) $interview->interviewer_added,
//                 'interviewer_display' => $interview->interviewer_display,
//                 'interviewers_count' => count($interviewers),
//                 'interviewers' => $interviewers,
//                 'meeting_link_added' => (bool) $interview->meeting_link_added,
//                 'meeting_link_type' => $interview->meeting_link_type,
//                 'meeting_link' => $interview->meeting_link,
//                 'meeting_link_display' => $interview->meeting_link_display,
//                 'location_added' => (bool) $interview->location_added,
//                 'location' => $interview->location,
//                 'location_display' => $interview->location_display,
//                 'candidate_calendar_invite' => (bool) $interview->candidate_calendar_invite,
//                 'interviewer_calendar_invite' => (bool) $interview->interviewer_calendar_invite,
//                 'candidate_note' => $interview->candidate_note,
//                 'status' => $interview->status,
//                 'status_name' => match ($interview->status) {
//                     'scheduled' => 'Scheduled',
//                     'in_progress' => 'In Progress',
//                     'completed' => 'Completed',
//                     'cancelled' => 'Cancelled',
//                     'rescheduled' => 'Rescheduled',
//                     'no_show' => 'No Show',
//                     default => $interview->status
//                         ? ucfirst(str_replace('_', ' ', $interview->status))
//                         : null,
//                 },
//                 'result' => $interview->result,
//                 'decision_note' => $interview->decision_note,
//                 'decision_at' => $interview->decision_at,
//                 'feedbacks_count' => $interview->feedbacks?->count() ?? 0,
//                 'feedbacks' => $interview->feedbacks?->values()->toArray() ?? [],
//                 'created_at' => $interview->created_at,
//                 'updated_at' => $interview->updated_at,
//             ];
//         };

//         $mappingActivities = $pipelineMappings
//             ->flatMap(fn ($mapping) => $mapping->activities ?? collect())
//             ->sortByDesc(fn ($activity) => $activity->occurred_at ?? $activity->created_at)
//             ->values();

//         $activityFeed = $mappingActivities
//             ->map(fn ($activity) => $formatActivity($activity))
//             ->values()
//             ->toArray();

//         $notes = $mappingActivities
//             ->where('activity_type', 'note_added')
//             ->map(function ($activity) {
//                 return [
//                     'id' => $activity->id,
//                     'note' => $activity->description,
//                     'pipeline_stage' => $activity->pipelineStage ? [
//                         'id' => $activity->pipelineStage->id,
//                         'name' => $activity->pipelineStage->name,
//                         'slug' => $activity->pipelineStage->slug,
//                     ] : null,
//                     'created_by' => [
//                         'id' => $activity->actor?->id,
//                         'name' => trim(
//                             ($activity->actor?->first_name ?? '') . ' ' .
//                             ($activity->actor?->last_name ?? '')
//                         ) ?: null,
//                         'email' => $activity->actor?->email,
//                     ],
//                     'created_on' => $activity->occurred_at
//                         ? Carbon::parse($activity->occurred_at)->format('d M Y, h:i A')
//                         : null,
//                     'created_at' => $activity->occurred_at,
//                     'created_at_ago' => $activity->occurred_at
//                         ? Carbon::parse($activity->occurred_at)->diffForHumans()
//                         : null,
//                 ];
//             })
//             ->values()
//             ->toArray();

//         $interviewItems = $pipelineMappings
//             ->flatMap(fn ($mapping) => $mapping->interviews ?? collect())
//             ->unique('id')
//             ->sortByDesc(function ($interview) {
//                 return sprintf(
//                     '%s %s %010d',
//                     $interview->interview_date?->format('Y-m-d') ?? '',
//                     $interview->start_time ?? '',
//                     $interview->id
//                 );
//             })
//             ->map(fn ($interview) => $formatInterview($interview))
//             ->values()
//             ->toArray();

//         if ($candidateSource === 'workassist_candidate') {
//             $response = Http::timeout(30)
//                 ->connectTimeout(8)
//                 ->retry(1, 500)
//                 ->withHeaders([
//                     'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
//                     'Accept' => 'application/json',
//                 ])
//                 ->post(
//                     rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job-seekers-preview',
//                     ['job_seeker_id' => $id, 'candidate_source' => 'workassist_candidate']
//                 );

//             if (! $response->successful()) {
//                 return response()->json(
//                     data_res($response->status(), 'Unable to fetch Workassist job seeker details.', null),
//                     $response->status()
//                 );
//             }

//             $body = $response->json();
//             $data = data_get($body, 'data');

//             if (! is_array($data)) {
//                 return response()->json(data_res(404, 'Workassist candidate not found.', null), 404);
//             }

//             $data['pipeline'] = $pipeline;

//             // Fill already-existing candidate preview sections.
//             $data['interviews'] = $interviewItems;
//             $data['notes'] = $notes;
//             $data['activity_feed'] = $activityFeed;

//             data_set($data, 'tab_counts.interviews', count($interviewItems));
//             data_set($data, 'tab_counts.notes', count($notes));
//             data_set($data, 'tab_counts.activities', count($activityFeed));

//             data_set($data, 'permissions.can_change_stage', $pipeline['is_aligned']);
//             if ($request->filled('job_id') && $request->filled('job_source')) {
//                 $data['approval_card'] = $getCvApprovalCard();
//             }

//             data_set($body, 'data', $data);

//             return response()->json($body, $response->status());
//         }

//         $candidate = Candidate::with([
//                 'professionalDetail', 'skills', 'tags', 'resumes',
//                 'creator:id,first_name,last_name,email',
//             ])
//             ->where('organization_id', $organizationId)
//             ->where('id', $id)
//             ->first();

//         if (! $candidate) {
//             return response()->json(data_res(404, 'ATS candidate not found.', null), 404);
//         }

//         $professional = $candidate->professionalDetail;
//         $latestResume = $candidate->resumes?->sortByDesc('id')->first();
//         $skills = $candidate->skills?->pluck('skill_name')->filter()->unique()->values()->toArray() ?? [];
//         $isOwner = (int) $candidate->created_by === (int) $user->id;
//         $ownershipEvents = collect(\App\Services\AuditLogService::getEntityLog((int) $candidate->organization_id, 'candidates', 'candidate', (int) $candidate->id)['activity_logs'] ?? [])->reverse()->values();
//         $lastOwnershipUpdate = $ownershipEvents->firstWhere('action', 'updated');
//         $creatorName = trim(($candidate->creator?->first_name ?? '') . ' ' . ($candidate->creator?->last_name ?? '')) ?: null;
//         $experience = $parseExperience($professional?->total_experience);
//         $noticeDays = $parseNoticeDays($candidate->notice_period);

//         /*
//         |--------------------------------------------------------------------------
//         | ATS Activity Feed, Notes and Interviews
//         |--------------------------------------------------------------------------
//         | Already prepared above from candidate pipeline mappings.
//         */

//         $applications = collect();
//         $applicationTable = null;
//         foreach (['ats_job_platform_applied_application', 'ats_job_platform_applied_applications'] as $table) {
//             if (Schema::hasTable($table)) {
//                 $applicationTable = $table;
//                 break;
//             }
//         }

//         if ($applicationTable) {
//             $candidateColumn = null;
//             foreach (['candidate_id', 'ats_candidate_id', 'job_seeker_id'] as $column) {
//                 if (Schema::hasColumn($applicationTable, $column)) {
//                     $candidateColumn = $column;
//                     break;
//                 }
//             }

//             if ($candidateColumn) {
//                 $rows = DB::table($applicationTable)
//                     ->where($candidateColumn, $candidate->id)
//                     ->orderByDesc('id')
//                     ->get();

//                 $jobs = JobBasicDetail::whereIn('id', $rows->pluck('job_id')->filter()->unique())
//                     ->get(['id', 'job_title', 'slug'])
//                     ->keyBy('id');

//                 $applications = $rows->map(function ($row) use ($jobs, $pipelineMappings) {
//                     $jobId = $row->job_id ?? null;
//                     $job = $jobId ? $jobs->get($jobId) : null;
//                     $mapping = $pipelineMappings->first(fn ($item) => (int) $item->job_id === (int) $jobId);
//                     return [
//                         'id' => $row->id ?? null,
//                         'job' => ['id' => $jobId, 'title' => $job?->job_title],
//                         'applied_on' => ! empty($row->created_at) ? Carbon::parse($row->created_at)->format('d M Y') : null,
//                         'status' => [
//                             'id' => $row->application_status_id ?? $row->status_id ?? null,
//                             'code' => $row->status_short_code ?? null,
//                             'label' => $row->status_name ?? $row->stage ?? $row->status ?? null,
//                         ],
//                         'pipeline' => $mapping ? ['id' => $mapping->pipeline?->id, 'name' => $mapping->pipeline?->name] : null,
//                         'current_stage' => $mapping ? [
//                             'id' => $mapping->pipelineStage?->id,
//                             'name' => $mapping->pipelineStage?->name ?? $mapping->stage,
//                             'short_code' => $mapping->pipelineStage?->slug,
//                         ] : null,
//                         'match_percentage' => null,
//                     ];
//                 })->values();
//             }
//         }

//         $resumeFilePath = $latestResume?->file_path;

//         if (! empty($resumeFilePath)
//             && ! str_starts_with($resumeFilePath, 'https://ats.workassist.tech/storage/')
//             && ! filter_var($resumeFilePath, FILTER_VALIDATE_URL)) {
//             $resumeFilePath = 'https://ats.workassist.tech/storage/'
//                 . ltrim($resumeFilePath, '/');
//         }

//         $resumeItems = [];
//         if ($latestResume) {
//             $size = $latestResume->file_size;
//             $resumeItems[] = [
//                 'id' => $latestResume->id,
//                 'document_type' => 'resume',
//                 'file_name' => $latestResume->file_name,
//                 'file_url' => $resumeFilePath,
//                 'preview_url' => $resumeFilePath,
//                 'download_url' => $resumeFilePath,
//                 'file_type' => $latestResume->file_type,
//                 'file_size_bytes' => $size,
//                 'file_size_display' => $size ? ($size >= 1048576 ? round($size / 1048576, 2) . ' MB' : round($size / 1024, 2) . ' KB') : null,
//                 'uploaded_on' => $latestResume->created_at?->format('d M Y, h:i A'),
//                 'ai_parsing' => [
//                     'is_parsed' => (bool) $latestResume->is_ai_parsed,
//                     'status' => $latestResume->ai_parse_status,
//                     'confidence' => $latestResume->ai_confidence,
//                     'summary' => $latestResume->ai_summary,
//                     'parsed_on' => null,
//                 ],
//             ];
//         }

//         $progressValues = [
//             'profile_image' => 0,
//             'basic_details' => ($candidate->full_name || $candidate->email || $candidate->mobile_number) ? 5 : 0,
//             'resume' => $latestResume ? 10 : 0,
//             'summary' => $candidate->notes ? 10 : 0,
//             'education' => $professional?->highest_education ? 10 : 0,
//             'certifications' => 0,
//             'employment' => ($professional?->current_job_title || $professional?->current_company) ? 10 : 0,
//             'personal_details' => ($candidate->gender || $candidate->date_of_birth || $candidate->current_location || $candidate->linkedin_profile || $candidate->relocation_preference) ? 15 : 0,
//             'professional_details' => $professional ? 15 : 0,
//             'preferred_job' => $professional?->preferred_location ? 10 : 0,
//         ];
//         $completion = min(array_sum($progressValues), 100);
//         $breakdown = collect($progressValues)->mapWithKeys(fn ($value, $key) => [
//             $key => ['percentage' => $value, 'is_completed' => $value > 0],
//         ])->toArray();

//         $currentCtc = [
//             'amount' => $candidate->current_ctc,
//             'currency' => $candidate->current_ctc_currency ?: 'INR',
//             'unit' => $candidate->current_ctc_unit ?: 'LPA',
//             'display_value' => $formatCtc($candidate->current_ctc, $candidate->current_ctc_currency, $candidate->current_ctc_unit),
//         ];
//         $expectedCtc = [
//             'amount' => $professional?->expected_ctc,
//             'currency' => $professional?->expected_ctc_currency ?: 'INR',
//             'unit' => $professional?->expected_ctc_unit ?: 'LPA',
//             'display_value' => $formatCtc($professional?->expected_ctc, $professional?->expected_ctc_currency, $professional?->expected_ctc_unit),
//         ];

//         $data = [
//             'id' => $candidate->id,
//             'candidate_source' => 'ats_candidate',
//             'registration' => [
//                 'is_ats_registered' => true,
//                 'is_workassist_registered' => false,
//             ],
//             'permissions' => [
//                 'can_edit' => $isOwner || (int) $user->id === 1 || $user->hasRole('super-admin'),
//                 'can_change_stage' => $pipeline['is_aligned'],
//                 'can_schedule_interview' => true,
//                 'can_download_resume' => (bool) $latestResume,
//                 'can_preview_resume' => (bool) $latestResume,
//                 'can_assign_owner' => $isOwner,
//             ],
//             'header' => [
//                 'full_name' => $candidate->full_name,
//                 'profile_image_url' => null,
//                 'initials' => $initials($candidate->full_name),
//                 'status' => ['code' => $candidate->status, 'label' => $candidate->status ? ucfirst($candidate->status) : null],
//                 'current_job_title' => $professional?->current_job_title,
//                 'current_company' => $professional?->current_company,
//                 'email' => $candidate->email,
//                 'mobile_number' => trim(($candidate->mobile_country_code ?? '') . ' ' . ($candidate->mobile_number ?? '')) ?: null,
//                 'location' => ['city' => $candidate->current_location, 'state' => null, 'country' => null, 'display_value' => $candidate->current_location],
//                 'total_experience' => $experience,
//                 'notice_period' => ['days' => $noticeDays, 'display_value' => $candidate->notice_period],
//                 'current_ctc' => $currentCtc,
//                 'key_skills' => $skills,
//                 'profile_completion' => ['percentage' => $completion, 'label' => $completion . '% Complete'],
//                 'match' => ['percentage' => null, 'label' => null, 'status' => null, 'matched_job_id' => null],
//             ],
//             'candidate_information' => [
//                 'source' => ['code' => $slugify($candidate->source ?: 'ats'), 'label' => $candidate->source ?: 'ATS'],
//                 'source_type' => ['code' => 'ats', 'label' => 'ATS'],
//                 'added_by' => ['id' => $candidate->creator?->id, 'name' => $creatorName, 'email' => $candidate->creator?->email],
//                 'owner' => ['id' => $candidate->creator?->id, 'name' => $creatorName, 'email' => $candidate->creator?->email],
//                 'created_on' => $candidate->created_at?->format('d M Y, h:i A'),
//                 'last_updated_on' => $candidate->updated_at?->format('d M Y, h:i A'),
//                 'last_updated_by' => $lastOwnershipUpdate ? ['id' => $lastOwnershipUpdate['ats_user_id'] ?? null, 'name' => $lastOwnershipUpdate['actor_name'] ?? null] : null,
//                 'last_update_source' => data_get($lastOwnershipUpdate, 'data.source'),
//                 'ownership_audit_logs' => $ownershipEvents->all(),
//                 'last_updated_ago' => $candidate->updated_at?->diffForHumans(),
//             ],
//             'tab_counts' => [
//                 'applications' => $applications->count(),
//                 'interviews' => count($interviewItems),
//                 'assessments' => 0,
//                 'documents' => count($resumeItems),
//                 'notes' => count($notes),
//                 'activities' => count($activityFeed),
//             ],
//             'summary_about' => ['summary' => $candidate->notes],
//             'personal_details' => [
//                 'date_of_birth' => $candidate->date_of_birth?->format('d-m-Y'),
//                 'gender' => $candidate->gender,
//                 'marital_status' => null,
//                 'nationality' => null,
//                 'identification' => ['aadhar_number' => null, 'pan_number' => null],
//                 'address' => [
//                     'address_line_1' => $candidate->current_location,
//                     'address_line_2' => null,
//                     'city' => $candidate->current_location,
//                     'state' => null,
//                     'country' => null,
//                     'pincode' => null,
//                     'display_value' => $candidate->current_location,
//                 ],
//                 'alternate_contact' => ['email' => null, 'mobile_number' => null],
//                 'languages' => [],
//                 'linkedin_url' => $candidate->linkedin_profile,
//                 'relocation_preference' => $candidate->relocation_preference,
//             ],
//             'professional_details' => [
//                 'employment_status' => ['code' => $slugify($candidate->current_job_status), 'label' => $candidate->current_job_status],
//                 'current_job_title' => $professional?->current_job_title,
//                 'current_company' => $professional?->current_company,
//                 'total_experience' => $experience,
//                 'industry' => null,
//                 'functional_area' => null,
//                 'work_mode' => Schema::hasColumn('ats_candidates', 'work_mode') ? ($candidate->work_mode ?? null) : null,
//                 'job_type' => null,
//                 'current_ctc' => $currentCtc,
//                 'expected_ctc' => $expectedCtc,
//                 'notice_period' => ['days' => $noticeDays, 'display_value' => $candidate->notice_period],
//                 'key_skills' => $skills,
//             ],
//             'competencies' => [
//                 'work_level' => null,
//                 'core_strengths' => [],
//                 'leadership_strengths' => [],
//                 'role_based_strengths' => [],
//             ],
//             'education' => $professional?->highest_education ? [[
//                 'id' => null,
//                 'qualification' => $professional->highest_education,
//                 'course' => null,
//                 'specialization' => null,
//                 'university' => null,
//                 'institution' => null,
//                 'passing_year' => null,
//                 'course_type' => null,
//             ]] : [],
//             'certifications' => [],
//             'employment_history' => ($professional?->current_job_title || $professional?->current_company) ? [[
//                 'id' => null,
//                 'job_title' => $professional?->current_job_title,
//                 'company_name' => $professional?->current_company,
//                 'start_date' => null,
//                 'end_date' => null,
//                 'is_current' => true,
//                 'duration' => $experience,
//                 'location' => ['city' => $candidate->current_location, 'state' => null, 'country' => null, 'display_value' => $candidate->current_location],
//                 'description' => null,
//             ]] : [],
//             'preferred_job' => [
//                 'industries' => [],
//                 'functional_areas' => [],
//                 'job_roles' => [],
//                 'locations' => $professional?->preferred_location ? [$professional->preferred_location] : [],
//                 'expected_ctc' => [
//                     'minimum' => null,
//                     'maximum' => $professional?->expected_ctc,
//                     'currency' => $professional?->expected_ctc_currency ?: 'INR',
//                     'unit' => $professional?->expected_ctc_unit ?: 'LPA',
//                     'display_value' => $expectedCtc['display_value'],
//                 ],
//                 'job_types' => [],
//                 'work_modes' => [],
//                 'preferred_shifts' => [],
//             ],
//             'applications' => $applications->toArray(),
//             'interviews' => $interviewItems,
//             'assessments' => [],
//             'documents' => ['count' => count($resumeItems), 'items' => $resumeItems],
//             'notes' => $notes,
//             'activity_feed' => $activityFeed,
//             'pipeline' => $pipeline,
//             'profile_completion' => [
//                 'percentage' => $completion,
//                 'breakdown' => $breakdown,
//                 'last_updated_ago' => $candidate->updated_at?->diffForHumans(),
//             ],
//             'created_at' => $candidate->created_at,
//             'updated_at' => $candidate->updated_at,
//         ];

//         // Optional requested job details; existing candidate response stays unchanged.
//         if ($request->filled('job_id') && $request->filled('job_source')) {
//             $requestedJobId = (int) $request->input('job_id');
//             $requestedJobSource = (string) $request->input('job_source');
//             $data['job_details'] = null;

//             if ($requestedJobId > 0 && in_array($requestedJobSource, [
//                 'ats_jobs_only', 'ats_posted_workassist_job', 'workassist_job',
//             ], true)) {
//                 $jobPreviewRequest = $request->duplicate();
//                 $jobPreviewRequest->merge([
//                     'job_id' => $requestedJobId,
//                     'job_source' => $requestedJobSource,
//                 ]);

//                 $jobPreviewResponse = (new \App\Http\Controllers\Api\Job\JobDetailsController())
//                     ->job_preview($jobPreviewRequest, $requestedJobId);

//                 $jobPreviewBody = $jobPreviewResponse->getData(true);
//                 if ($jobPreviewResponse->getStatusCode() === 200
//                     && (int) ($jobPreviewBody['status'] ?? 0) === 200) {
//                     $jobPreviewData = $jobPreviewBody['data'] ?? null;
//                     if (is_array($jobPreviewData)) {
//                         $jobPipelineId = data_get($jobPreviewData, 'pipeline_id')
//                             ?? data_get($jobPreviewData, 'pipeline.pipeline_id');
//                         $data['job_details'] = [
//                             'job_title' => data_get($jobPreviewData, 'job_title'),
//                             'job_location' => data_get($jobPreviewData, 'job_location'),
//                             'slug' => data_get($jobPreviewData, 'slug'),
//                             'created_at' => data_get($jobPreviewData, 'created_at'),
//                             'created_by' => data_get($jobPreviewData, 'created_by_user'),
//                             'ctc' => data_get($jobPreviewData, 'ctc_text'),
//                             'experience' => data_get($jobPreviewData, 'experience'),
//                             'company_module' => data_get($jobPreviewData, 'company_module'),
//                             'pipeline_name' => $jobPipelineId
//                                 ? Pipeline::where('id', $jobPipelineId)->value('name')
//                                 : null,
//                         ];
//                     }
//                 }
//             }
//         }

//         if ($request->filled('job_id') && $request->filled('job_source')) {
//             $data['approval_card'] = $getCvApprovalCard();
//         }

//         return response()->json(data_res(200, 'Candidate details fetched successfully', $data), 200);

//     } catch (Exception $e) {
//         Log::error('Candidate detail error: ' . $e->getMessage(), [
//             'line' => $e->getLine(),
//             'file' => $e->getFile(),
//         ]);

//         return response()->json(
//             data_res(500, Config::get('api_messages.went_wrong'), null),
//             500
//         );
//     }
// }

public function show(Request $request, $id)
{
    try {
        $candidateSource = $this->normalizeCandidateSource(
            $request->input('candidate_source') ?: 'ats_candidate'
        );

        $validator = Validator::make(
            ['candidate_source' => $candidateSource],
            ['candidate_source' => 'required|in:ats_candidate,workassist_candidate']
        );

        if ($validator->fails()) {
            return response()->json(
                data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                201
            );
        }

        $user = $request->user();
        $organizationId = $user->organization_id ?? 1;
        $visibleUserIds = $this->visibleUserIds($user);

        // CV approval card: use the current decision for this exact candidate and job.
       // START: APPROVAL QUERY SECTION

$candidateQueryFlags = null;
$canRaiseNewQuery = false;

// END: APPROVAL QUERY SECTION

$getCvApprovalCard = function () use (
    $request,
    $user,
    $organizationId,
    $candidateSource,
    $id,
    &$candidateQueryFlags,
    &$canRaiseNewQuery
) {
            $jobId = (int) $request->input('job_id');
            $jobSource = (string) $request->input('job_source');

            if ($jobId <= 0 || ! in_array($jobSource, ['ats_jobs_only', 'ats_posted_workassist_job'], true)) {
                return null;
            }

            $query = \App\Models\Approval\AtsCandidateCvApproval::query()
                ->with(['requester', 'reviewer'])
                ->where('organization_id', $organizationId)
                ->where('candidate_source', $candidateSource)
                ->where($candidateSource === 'ats_candidate' ? 'candidate_id' : 'external_candidate_id', $id)
                ->where('job_source', $jobSource)
                ->where('job_id', $jobId);

            if ($request->filled('external_job_id')) {
                $query->where('external_job_id', (int) $request->input('external_job_id'));
            }

            if ($request->filled('cv_approval_id')) {
                $query->where('id', (int) $request->input('cv_approval_id'));
            }
            // START: APPROVAL QUERY SECTION

$queryApproval = (clone $query)->latest('updated_at')->latest('id')->first();

if ($queryApproval) {
    $queryService = app(\App\Services\Approvals\ApprovalQueryService::class);

    $candidateQueryFlags = $queryService->singleQueryFlags(
        $user,
        'cv',
        (int) $queryApproval->id
    );

    $canRaiseNewQuery = (bool) ($candidateQueryFlags['can_raise_new_query'] ?? false);
}

// END: APPROVAL QUERY SECTION

            $isSuperAdmin = (int) $user->id === 1 || $user->hasRole('super-admin');
            if (! $isSuperAdmin) {
                $hasPermission = \App\Models\Job\AtsJobInternalRecruiterResponsibility::query()
                    ->where('job_basic_detail_id', $jobId)
                    ->where('user_id', $user->id)
                    ->where('cv_approval', true)
                    ->exists();

                $isJobCreator = \App\Models\Job\JobBasicDetail::query()
    ->where('id', $jobId)
    ->where('recruiter_id', $user->id)
    ->exists();

if (! $hasPermission && ! $isJobCreator) {
    $query->where('requested_by', $user->id);
}
            }

            $approval = $query->latest('updated_at')->latest('id')->first();
            if (! $approval) {
                return null;
            }

            $formatPerson = static function ($person): ?array {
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
                    'profile_image' => $person->avatar_url ?? null,
                    'initials' => $initials,
                ];
            };

            return [
                'requested_by' => $formatPerson($approval->requester),
                'requested_at' => $approval->requested_at,
                'approved_by' => $formatPerson($approval->reviewer),
                'reviewed_at' => $approval->reviewed_at,
                'status' => $approval->status,
                'remarks' => $approval->remarks,
                'rejection_reason' => $approval->rejection_reason,
            ];
        };

        $initials = static fn ($name) => collect(preg_split('/\s+/', trim((string) $name)))
            ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');

        $slugify = static fn ($value) => $value
            ? \Illuminate\Support\Str::of((string) $value)->lower()->replace([' ', '/'], '_')->replaceMatches('/[^a-z0-9_]+/', '')->toString()
            : null;

        $formatCtc = static fn ($amount, $currency = 'INR', $unit = 'LPA') =>
            ($amount === null || $amount === '') ? null : trim($amount . ' ' . ($currency ?: 'INR') . ' ' . ($unit ?: 'LPA'));

        $parseNoticeDays = static function ($value) {
            if (! $value || ! preg_match('/(\d+)/', strtolower((string) $value), $m)) return null;
            $n = (int) $m[1];
            $text = strtolower((string) $value);
            if (str_contains($text, 'month')) return $n * 30;
            if (str_contains($text, 'week')) return $n * 7;
            return $n;
        };

        $parseExperience = static function ($value) {
            if ($value === null || $value === '') {
                return ['years' => null, 'months' => null, 'display_value' => null];
            }

            if (is_numeric($value)) {
                $number = (float) $value;
                $years = (int) floor($number);
                $months = (int) round(($number - $years) * 12);
                return [
                    'years' => $years,
                    'months' => $months,
                    'display_value' => trim($years . ' Years ' . ($months ? $months . ' Months' : '')),
                ];
            }

            $text = trim((string) $value);
            preg_match('/(\d+)\s*year/i', $text, $ym);
            preg_match('/(\d+)\s*month/i', $text, $mm);
            return [
                'years' => isset($ym[1]) ? (int) $ym[1] : null,
                'months' => isset($mm[1]) ? (int) $mm[1] : null,
                'display_value' => $text,
            ];
        };

        $atsCandidateExists = Candidate::where('organization_id', $organizationId)
            ->where('id', $id)
            ->exists();

        if ($candidateSource === 'ats_candidate' && ! $atsCandidateExists) {
            return response()->json(data_res(404, 'ATS candidate not found.', null), 404);
        }

        if ($candidateSource === 'workassist_candidate' && $atsCandidateExists) {
            return response()->json(
                data_res(201, 'Candidate not belong to requested candidate source.', [
                    'requested_candidate_source' => 'workassist_candidate',
                    'actual_candidate_source' => 'ats_candidate',
                ]),
                201
            );
        }

        $mappingQuery = CandidatePipelineMapping::with([
            'job:id,job_title,slug',
            'pipeline:id,name,description,is_default,status',
            'pipeline.activeStages:id,pipeline_id,name,slug,sort_order,is_required,status',
            'pipelineStage:id,pipeline_id,name,slug,sort_order,is_required,status',
            'creator:id,first_name,last_name,email',

            // Activity feed + notes (notes are stored as activity_type = note_added)
            'activities' => function ($q) {
                $q->with([
                    'actor:id,first_name,last_name,email',
                    'fromStage:id,name,slug',
                    'toStage:id,name,slug',
                    'pipelineStage:id,name,slug',
                ])->orderByDesc('occurred_at')->orderByDesc('id');
            },

            // Interview details
            'interviews' => function ($q) {
                $q->with([
                    'pipelineStage:id,pipeline_id,name,slug,sort_order',
                    'interviewers.interviewer:id,first_name,last_name,email,avatar',
                    'feedbacks.interviewInterviewer',
                    'creator:id,first_name,last_name,email',
                    'updater:id,first_name,last_name,email',
                    'decisionMaker:id,first_name,last_name,email',
                ])->orderByDesc('interview_date')
                  ->orderByDesc('start_time')
                  ->orderByDesc('id');
            },
        ])->where('status', 'active');

        if ($candidateSource === 'ats_candidate') {
            $mappingQuery->where('candidate_id', $id)
                ->whereIn('candidate_source', ['ats_candidate', 'ats_registered']);
        } else {
            $mappingQuery->where('external_candidate_id', $id)
                ->whereIn('candidate_source', ['workassist_candidate', 'workassist_registered']);
        }

        $pipelineMappings = $mappingQuery->latest('id')->get();

        $mapPipeline = static function ($mapping) {
            if (! $mapping) return null;
            return [
                'mapping_id' => $mapping->id,
                'candidate_id' => $mapping->candidate_id,
                'external_candidate_id' => $mapping->external_candidate_id,
                'candidate_source' => $mapping->candidate_source,
                'pipeline' => $mapping->pipeline ? [
                    'id' => $mapping->pipeline->id,
                    'name' => $mapping->pipeline->name,
                    'description' => $mapping->pipeline->description,
                    'status' => $mapping->pipeline->status,
                    'is_default' => (bool) $mapping->pipeline->is_default,
                    'stages_count' => $mapping->pipeline->activeStages?->count() ?? 0,
                ] : null,
                'current_stage' => [
                    'id' => $mapping->pipelineStage?->id,
                    'name' => $mapping->pipelineStage?->name ?? $mapping->stage,
                    'short_code' => $mapping->pipelineStage?->slug,
                ],
                'aligned_job' => [
                    'job_id' => $mapping->job_id,
                    'external_job_id' => $mapping->external_job_id,
                    'job_source' => $mapping->job_source,
                    'job_title' => $mapping->job?->job_title,
                    'job_slug' => $mapping->job?->slug,
                ],
                'status' => $mapping->status,
                'created_by' => [
                    'id' => $mapping->creator?->id,
                    'name' => trim(($mapping->creator?->first_name ?? '') . ' ' . ($mapping->creator?->last_name ?? '')) ?: null,
                    'email' => $mapping->creator?->email,
                ],
            ];
        };

        $pipeline = [
            'is_aligned' => $pipelineMappings->isNotEmpty(),
            'mapping_count' => $pipelineMappings->count(),
            'current_mapping' => $mapPipeline($pipelineMappings->first()),
            'mappings' => $pipelineMappings->map(fn ($mapping) => $mapPipeline($mapping))->values()->toArray(),
        ];


        /*
        |--------------------------------------------------------------------------
        | Pipeline Activity Feed, Notes and Interviews
        |--------------------------------------------------------------------------
        | These details are collected from all active mappings of the candidate.
        | Notes are stored in the same activity table with activity_type=note_added.
        */
        $formatActivity = static function ($activity) {
            return [
                'id' => $activity->id,
                'type' => $activity->activity_type,
                'activity_type' => $activity->activity_type,
                'title' => $activity->title,
                'description' => $activity->description,
                'subject_type' => $activity->subject_type,
                'subject_id' => $activity->subject_id,
                'pipeline_stage' => $activity->pipelineStage ? [
                    'id' => $activity->pipelineStage->id,
                    'name' => $activity->pipelineStage->name,
                    'slug' => $activity->pipelineStage->slug,
                ] : null,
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
                'metadata' => $activity->metadata,
                'performed_by' => [
                    'id' => $activity->actor?->id,
                    'name' => trim(
                        ($activity->actor?->first_name ?? '') . ' ' .
                        ($activity->actor?->last_name ?? '')
                    ) ?: null,
                    'email' => $activity->actor?->email,
                    'type' => 'ats_user',
                ],
                'occurred_at' => $activity->occurred_at,
                'created_on' => $activity->occurred_at
                    ? Carbon::parse($activity->occurred_at)->format('d M Y, h:i A')
                    : null,
                'occurred_at_ago' => $activity->occurred_at
                    ? Carbon::parse($activity->occurred_at)->diffForHumans()
                    : null,
            ];
        };

        $formatInterview = static function ($interview) {
            $interviewers = $interview->interviewers
                ? $interview->interviewers->map(function ($assigned) {
                    $internalUser = $assigned->interviewer;

                    return [
                        'id' => $assigned->id,
                        'interviewer_id' => $assigned->interviewer_id,
                        'interviewer_type' => $assigned->interviewer_type,
                        'name' => $assigned->interviewer_name
                            ?: trim(
                                ($internalUser?->first_name ?? '') . ' ' .
                                ($internalUser?->last_name ?? '')
                            ),
                        'email' => $assigned->interviewer_email
                            ?: $internalUser?->email,
                        'profile_image' => $internalUser?->avatar_url
                            ?? $internalUser?->avatar,
                        'company' => $assigned->company,
                        'designation' => $assigned->designation,
                        'role_in_interview' => $assigned->role_in_interview,
                        'status' => $assigned->status,
                    ];
                })->values()->toArray()
                : [];

            return [
                'id' => $interview->id,
                'candidate_pipeline_mapping_id' => $interview->candidate_pipeline_mapping_id,
                'candidate_id' => $interview->candidate_id,
                'external_candidate_id' => $interview->external_candidate_id,
                'candidate_source' => $interview->candidate_source,
                'job_id' => $interview->job_id,
                'external_job_id' => $interview->external_job_id,
                'job_source' => $interview->job_source,
                'pipeline_id' => $interview->pipeline_id,
                'pipeline_stage_id' => $interview->pipeline_stage_id,
                'pipeline_stage' => $interview->pipelineStage ? [
                    'id' => $interview->pipelineStage->id,
                    'name' => $interview->pipelineStage->name,
                    'slug' => $interview->pipelineStage->slug,
                    'sort_order' => $interview->pipelineStage->sort_order,
                ] : null,
                'interview_title' => $interview->interview_title,
                'description' => $interview->description,
                'interview_type' => $interview->interview_type,
                'interview_type_name' => match ($interview->interview_type) {
                    'video_call' => 'Video Call',
                    'phone_call' => 'Phone Call',
                    'on_site' => 'On-site',
                    'other' => 'Other',
                    default => $interview->interview_type
                        ? ucfirst(str_replace('_', ' ', $interview->interview_type))
                        : null,
                },
                'interview_date' => $interview->interview_date?->format('Y-m-d'),
                'interview_date_display' => $interview->interview_date?->format('d M Y'),
                'start_time' => $interview->start_time,
                'end_time' => $interview->end_time,
                'time_display' => $interview->start_time
                    ? Carbon::parse($interview->start_time)->format('h:i A') .
                        ($interview->end_time
                            ? ' - ' . Carbon::parse($interview->end_time)->format('h:i A')
                            : '')
                    : null,
                'duration_minutes' => $interview->duration_minutes,
                'time_zone' => $interview->time_zone,
                'interviewer_added' => (bool) $interview->interviewer_added,
                'interviewer_display' => $interview->interviewer_display,
                'interviewers_count' => count($interviewers),
                'interviewers' => $interviewers,
                'meeting_link_added' => (bool) $interview->meeting_link_added,
                'meeting_link_type' => $interview->meeting_link_type,
                'meeting_link' => $interview->meeting_link,
                'meeting_link_display' => $interview->meeting_link_display,
                'location_added' => (bool) $interview->location_added,
                'location' => $interview->location,
                'location_display' => $interview->location_display,
                'candidate_calendar_invite' => (bool) $interview->candidate_calendar_invite,
                'interviewer_calendar_invite' => (bool) $interview->interviewer_calendar_invite,
                'candidate_note' => $interview->candidate_note,
                'status' => $interview->status,
                'status_name' => match ($interview->status) {
                    'scheduled' => 'Scheduled',
                    'in_progress' => 'In Progress',
                    'completed' => 'Completed',
                    'cancelled' => 'Cancelled',
                    'rescheduled' => 'Rescheduled',
                    'no_show' => 'No Show',
                    default => $interview->status
                        ? ucfirst(str_replace('_', ' ', $interview->status))
                        : null,
                },
                'result' => $interview->result,
                'decision_note' => $interview->decision_note,
                'decision_at' => $interview->decision_at,
                'feedbacks_count' => $interview->feedbacks?->count() ?? 0,
                'feedbacks' => $interview->feedbacks?->values()->toArray() ?? [],
                'created_at' => $interview->created_at,
                'updated_at' => $interview->updated_at,
            ];
        };

        $mappingActivities = $pipelineMappings
            ->flatMap(fn ($mapping) => $mapping->activities ?? collect())
            ->sortByDesc(fn ($activity) => $activity->occurred_at ?? $activity->created_at)
            ->values();

        $activityFeed = $mappingActivities
            ->map(fn ($activity) => $formatActivity($activity))
            ->values()
            ->toArray();

        $notes = $mappingActivities
            ->where('activity_type', 'note_added')
            ->map(function ($activity) {
                return [
                    'id' => $activity->id,
                    'note' => $activity->description,
                    'pipeline_stage' => $activity->pipelineStage ? [
                        'id' => $activity->pipelineStage->id,
                        'name' => $activity->pipelineStage->name,
                        'slug' => $activity->pipelineStage->slug,
                    ] : null,
                    'created_by' => [
                        'id' => $activity->actor?->id,
                        'name' => trim(
                            ($activity->actor?->first_name ?? '') . ' ' .
                            ($activity->actor?->last_name ?? '')
                        ) ?: null,
                        'email' => $activity->actor?->email,
                    ],
                    'created_on' => $activity->occurred_at
                        ? Carbon::parse($activity->occurred_at)->format('d M Y, h:i A')
                        : null,
                    'created_at' => $activity->occurred_at,
                    'created_at_ago' => $activity->occurred_at
                        ? Carbon::parse($activity->occurred_at)->diffForHumans()
                        : null,
                ];
            })
            ->values()
            ->toArray();

        $interviewItems = $pipelineMappings
            ->flatMap(fn ($mapping) => $mapping->interviews ?? collect())
            ->unique('id')
            ->sortByDesc(function ($interview) {
                return sprintf(
                    '%s %s %010d',
                    $interview->interview_date?->format('Y-m-d') ?? '',
                    $interview->start_time ?? '',
                    $interview->id
                );
            })
            ->map(fn ($interview) => $formatInterview($interview))
            ->values()
            ->toArray();

        if ($candidateSource === 'workassist_candidate') {
            $response = Http::timeout(30)
                ->connectTimeout(8)
                ->retry(1, 500)
                ->withHeaders([
                    'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
                    'Accept' => 'application/json',
                ])
                ->post(
                    rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job-seekers-preview',
                    ['job_seeker_id' => $id, 'candidate_source' => 'workassist_candidate']
                );

            if (! $response->successful()) {
                return response()->json(
                    data_res($response->status(), 'Unable to fetch Workassist job seeker details.', null),
                    $response->status()
                );
            }

            $body = $response->json();
            $data = data_get($body, 'data');

            if (! is_array($data)) {
                return response()->json(data_res(404, 'Workassist candidate not found.', null), 404);
            }

            $data['pipeline'] = $pipeline;

            // Fill already-existing candidate preview sections.
            $data['interviews'] = $interviewItems;
            $data['notes'] = $notes;
            $data['activity_feed'] = $activityFeed;

            data_set($data, 'tab_counts.interviews', count($interviewItems));
            data_set($data, 'tab_counts.notes', count($notes));
            data_set($data, 'tab_counts.activities', count($activityFeed));

            data_set($data, 'permissions.can_change_stage', $pipeline['is_aligned']);
            if ($request->filled('job_id') && $request->filled('job_source')) {
                $data['approval_card'] = $getCvApprovalCard();
            }
            // START: APPROVAL QUERY SECTION

$data['query'] = $candidateQueryFlags;
$data['can_raise_new_query'] = $canRaiseNewQuery;

// END: APPROVAL QUERY SECTION

            $data['work_management'] = $this->candidateWorkManagement((int) $organizationId, $candidateSource, (int) $id);

            data_set($body, 'data', $data);

            return response()->json($body, $response->status());
        }

        $candidate = Candidate::with([
                'professionalDetail', 'skills', 'tags', 'resumes',
                'creator:id,first_name,last_name,email',
            ])
            ->where('organization_id', $organizationId)
            ->where('id', $id)
            ->first();

        if (! $candidate) {
            return response()->json(data_res(404, 'ATS candidate not found.', null), 404);
        }

        $professional = $candidate->professionalDetail;
        $candidate->loadMissing('previousExperiences');

$previousExperiences = $candidate->previousExperiences
    ->map(function ($item) {

        $totalMonths = $item->experience !== null
            ? (int) round((float) $item->experience * 12)
            : null;

        return [
            'id' => $item->id,
            'company_name' => $item->company_name,
            'job_title' => $item->job_title,
            'experience' => $item->experience,

            'experience_year' => $totalMonths !== null
                ? intdiv($totalMonths, 12)
                : null,

            'experience_month' => $totalMonths !== null
                ? $totalMonths % 12
                : null,
        ];
    })
    ->values()
    ->toArray();
        $latestResume = $candidate->resumes?->sortByDesc('id')->first();
        $skills = $candidate->skills?->pluck('skill_name')->filter()->unique()->values()->toArray() ?? [];
        $isOwner = (int) $candidate->created_by === (int) $user->id;
        $ownershipEvents = collect(\App\Services\AuditLogService::getEntityLog((int) $candidate->organization_id, 'candidates', 'candidate', (int) $candidate->id)['activity_logs'] ?? [])->reverse()->values();
        $lastOwnershipUpdate = $ownershipEvents->firstWhere('action', 'updated');
        $creatorName = trim(($candidate->creator?->first_name ?? '') . ' ' . ($candidate->creator?->last_name ?? '')) ?: null;
        $experience = $parseExperience($professional?->total_experience);
        $noticeDays = $parseNoticeDays($candidate->notice_period);

        /*
        |--------------------------------------------------------------------------
        | ATS Activity Feed, Notes and Interviews
        |--------------------------------------------------------------------------
        | Already prepared above from candidate pipeline mappings.
        */

        $applications = collect();
        $applicationTable = null;
        foreach (['ats_job_platform_applied_application', 'ats_job_platform_applied_applications'] as $table) {
            if (Schema::hasTable($table)) {
                $applicationTable = $table;
                break;
            }
        }

        if ($applicationTable) {
            $candidateColumn = null;
            foreach (['candidate_id', 'ats_candidate_id', 'job_seeker_id'] as $column) {
                if (Schema::hasColumn($applicationTable, $column)) {
                    $candidateColumn = $column;
                    break;
                }
            }

            if ($candidateColumn) {
                $rows = DB::table($applicationTable)
                    ->where($candidateColumn, $candidate->id)
                    ->orderByDesc('id')
                    ->get();

                $jobs = JobBasicDetail::whereIn('id', $rows->pluck('job_id')->filter()->unique())
                    ->get(['id', 'job_title', 'slug'])
                    ->keyBy('id');

                $applications = $rows->map(function ($row) use ($jobs, $pipelineMappings) {
                    $jobId = $row->job_id ?? null;
                    $job = $jobId ? $jobs->get($jobId) : null;
                    $mapping = $pipelineMappings->first(fn ($item) => (int) $item->job_id === (int) $jobId);
                    return [
                        'id' => $row->id ?? null,
                        'job' => ['id' => $jobId, 'title' => $job?->job_title],
                        'applied_on' => ! empty($row->created_at) ? Carbon::parse($row->created_at)->format('d M Y') : null,
                        'status' => [
                            'id' => $row->application_status_id ?? $row->status_id ?? null,
                            'code' => $row->status_short_code ?? null,
                            'label' => $row->status_name ?? $row->stage ?? $row->status ?? null,
                        ],
                        'pipeline' => $mapping ? ['id' => $mapping->pipeline?->id, 'name' => $mapping->pipeline?->name] : null,
                        'current_stage' => $mapping ? [
                            'id' => $mapping->pipelineStage?->id,
                            'name' => $mapping->pipelineStage?->name ?? $mapping->stage,
                            'short_code' => $mapping->pipelineStage?->slug,
                        ] : null,
                        'match_percentage' => null,
                    ];
                })->values();
            }
        }

        $resumeFilePath = $latestResume?->file_path;

        if (! empty($resumeFilePath)
            && ! str_starts_with($resumeFilePath, 'https://ats.workassist.tech/storage/')
            && ! filter_var($resumeFilePath, FILTER_VALIDATE_URL)) {
            $resumeFilePath = 'https://ats.workassist.tech/storage/'
                . ltrim($resumeFilePath, '/');
        }

        $resumeItems = [];
        if ($latestResume) {
            $size = $latestResume->file_size;
            $resumeItems[] = [
                'id' => $latestResume->id,
                'document_type' => 'resume',
                'file_name' => $latestResume->file_name,
                'file_url' => $resumeFilePath,
                'preview_url' => $resumeFilePath,
                'download_url' => $resumeFilePath,
                'file_type' => $latestResume->file_type,
                'file_size_bytes' => $size,
                'file_size_display' => $size ? ($size >= 1048576 ? round($size / 1048576, 2) . ' MB' : round($size / 1024, 2) . ' KB') : null,
                'uploaded_on' => $latestResume->created_at?->format('d M Y, h:i A'),
                'ai_parsing' => [
                    'is_parsed' => (bool) $latestResume->is_ai_parsed,
                    'status' => $latestResume->ai_parse_status,
                    'confidence' => $latestResume->ai_confidence,
                    'summary' => $latestResume->ai_summary,
                    'parsed_on' => null,
                ],
            ];
        }

        $progressValues = [
            'profile_image' => 0,
            'basic_details' => ($candidate->full_name || $candidate->email || $candidate->mobile_number) ? 5 : 0,
            'resume' => $latestResume ? 10 : 0,
            'summary' => $candidate->notes ? 10 : 0,
            'education' => $professional?->highest_education ? 10 : 0,
            'certifications' => 0,
            'employment' => ($professional?->current_job_title || $professional?->current_company) ? 10 : 0,
            'personal_details' => ($candidate->gender || $candidate->date_of_birth || $candidate->current_location || $candidate->linkedin_profile || $candidate->relocation_preference) ? 15 : 0,
            'professional_details' => $professional ? 15 : 0,
            'preferred_job' => $professional?->preferred_location ? 10 : 0,
        ];
        $completion = min(array_sum($progressValues), 100);
        $breakdown = collect($progressValues)->mapWithKeys(fn ($value, $key) => [
            $key => ['percentage' => $value, 'is_completed' => $value > 0],
        ])->toArray();

        $currentCtc = [
            'amount' => $candidate->current_ctc,
            'currency' => $candidate->current_ctc_currency ?: 'INR',
            'unit' => $candidate->current_ctc_unit ?: 'LPA',
            'display_value' => $formatCtc($candidate->current_ctc, $candidate->current_ctc_currency, $candidate->current_ctc_unit),
        ];
        $expectedCtc = [
            'amount' => $professional?->expected_ctc,
            'currency' => $professional?->expected_ctc_currency ?: 'INR',
            'unit' => $professional?->expected_ctc_unit ?: 'LPA',
            'display_value' => $formatCtc($professional?->expected_ctc, $professional?->expected_ctc_currency, $professional?->expected_ctc_unit),
        ];

        $data = [
            'id' => $candidate->id,
            'candidate_source' => 'ats_candidate',
            'registration' => [
                'is_ats_registered' => true,
                'is_workassist_registered' => false,
            ],
            'permissions' => [
                'can_edit' => $isOwner || (int) $user->id === 1 || $user->hasRole('super-admin'),
                'can_change_stage' => $pipeline['is_aligned'],
                'can_schedule_interview' => true,
                'can_download_resume' => (bool) $latestResume,
                'can_preview_resume' => (bool) $latestResume,
                'can_assign_owner' => $isOwner,
            ],
            'header' => [
                'full_name' => $candidate->full_name,
                'profile_image_url' => null,
                'initials' => $initials($candidate->full_name),
                'status' => ['code' => $candidate->status, 'label' => $candidate->status ? ucfirst($candidate->status) : null],
                'current_job_title' => $professional?->current_job_title,
                'current_company' => $professional?->current_company,
                'email' => $candidate->email,
                'mobile_number' => trim(($candidate->mobile_country_code ?? '') . ' ' . ($candidate->mobile_number ?? '')) ?: null,
                'location' => ['city' => $candidate->current_location, 'state' => null, 'country' => null, 'display_value' => $candidate->current_location],
                'total_experience' => $experience,
'notice_period' => ['days' => $noticeDays, 'display_value' => $candidate->notice_period],
'current_ctc' => $currentCtc,
'key_skills' => $skills,
                'profile_completion' => ['percentage' => $completion, 'label' => $completion . '% Complete'],
                'match' => ['percentage' => null, 'label' => null, 'status' => null, 'matched_job_id' => null],
            ],
            'candidate_information' => [
                'source' => ['code' => $slugify($candidate->source ?: 'ats'), 'label' => $candidate->source ?: 'ATS'],
                'source_type' => ['code' => 'ats', 'label' => 'ATS'],
                'added_by' => ['id' => $candidate->creator?->id, 'name' => $creatorName, 'email' => $candidate->creator?->email],
                'owner' => ['id' => $candidate->creator?->id, 'name' => $creatorName, 'email' => $candidate->creator?->email],
                'created_on' => $candidate->created_at?->format('d M Y, h:i A'),
                'last_updated_on' => $candidate->updated_at?->format('d M Y, h:i A'),
                'last_updated_by' => $lastOwnershipUpdate ? ['id' => $lastOwnershipUpdate['ats_user_id'] ?? null, 'name' => $lastOwnershipUpdate['actor_name'] ?? null] : null,
                'last_update_source' => data_get($lastOwnershipUpdate, 'data.source'),
                'ownership_audit_logs' => $ownershipEvents->all(),
                'last_updated_ago' => $candidate->updated_at?->diffForHumans(),
            ],
            'tab_counts' => [
                'applications' => $applications->count(),
                'interviews' => count($interviewItems),
                'assessments' => 0,
                'documents' => count($resumeItems),
                'notes' => count($notes),
                'activities' => count($activityFeed),
            ],
            'summary_about' => ['summary' => $candidate->notes],
            'personal_details' => [
                'date_of_birth' => $this->calculateCandidateAge($candidate->date_of_birth),
                'gender' => $candidate->gender,
                'marital_status' => null,
                'nationality' => null,
                'identification' => ['aadhar_number' => null, 'pan_number' => null],
                'address' => [
                    'address_line_1' => $candidate->current_location,
                    'address_line_2' => null,
                    'city' => $candidate->current_location,
                    'state' => null,
                    'country' => null,
                    'pincode' => null,
                    'display_value' => $candidate->current_location,
                ],
                'alternate_contact' => ['email' => null, 'mobile_number' => null],
                'languages' => [],
                'linkedin_url' => $candidate->linkedin_profile,
                'relocation_preference' => $candidate->relocation_preference,
            ],
            'professional_details' => [
    'employment_status' => ['code' => $slugify($candidate->current_job_status), 'label' => $candidate->current_job_status],
    'current_job_title' => $professional?->current_job_title,
    'current_company' => $professional?->current_company,
    'total_experience' => $experience,
    'relevant_experience' => $parseExperience($professional?->relevant_experience),
    'industry' => null,
    'functional_area' => null,
    'work_mode' => Schema::hasColumn('ats_candidates', 'work_mode') ? ($candidate->work_mode ?? null) : null,
    'job_type' => null,
    'current_ctc' => $currentCtc,

    // Additional professional details
    'variable_pay' => $professional?->variable_pay,
    'compensation_benefits' => $professional?->compensation_benefit_details ?? [],
    'other_benefits' => $professional?->other_benefits,
    'performance_ratings' => $professional?->performance_ratings ?? [],
    'reason_for_job_change' => $professional?->reason_for_job_change,

    'expected_ctc' => $expectedCtc,
    'notice_period' => ['days' => $noticeDays, 'display_value' => $candidate->notice_period],
    'key_skills' => $skills,
],
            'competencies' => [
                'work_level' => null,
                'core_strengths' => [],
                'leadership_strengths' => [],
                'role_based_strengths' => [],
            ],
            'education' => $professional?->highest_education ? [[
                'id' => null,
                'qualification' => $professional->highest_education,
                'course' => null,
                'specialization' => null,
                'university' => null,
                'institution' => null,
                'passing_year' => null,
                'course_type' => null,
            ]] : [],
            'certifications' => [],
            'previous_experiences' => $previousExperiences,
            'employment_history' => ($professional?->current_job_title || $professional?->current_company) ? [[
                'id' => null,
                'job_title' => $professional?->current_job_title,
                'company_name' => $professional?->current_company,
                'start_date' => null,
                'end_date' => null,
                'is_current' => true,
                'duration' => $experience,
                'location' => ['city' => $candidate->current_location, 'state' => null, 'country' => null, 'display_value' => $candidate->current_location],
                'description' => null,
            ]] : [],
            'preferred_job' => [
                'industries' => [],
                'functional_areas' => [],
                'job_roles' => [],
                'locations' => $professional?->preferred_location ? [$professional->preferred_location] : [],
                'expected_ctc' => [
                    'minimum' => null,
                    'maximum' => $professional?->expected_ctc,
                    'currency' => $professional?->expected_ctc_currency ?: 'INR',
                    'unit' => $professional?->expected_ctc_unit ?: 'LPA',
                    'display_value' => $expectedCtc['display_value'],
                ],
                'job_types' => [],
                'work_modes' => [],
                'preferred_shifts' => [],
            ],
            'applications' => $applications->toArray(),
            'interviews' => $interviewItems,
            'assessments' => [],
            'documents' => ['count' => count($resumeItems), 'items' => $resumeItems],
            'notes' => $notes,
            'activity_feed' => $activityFeed,
            'pipeline' => $pipeline,
            'profile_completion' => [
                'percentage' => $completion,
                'breakdown' => $breakdown,
                'last_updated_ago' => $candidate->updated_at?->diffForHumans(),
            ],
            'created_at' => $candidate->created_at,
            'updated_at' => $candidate->updated_at,
        ];

        // Optional requested job details; existing candidate response stays unchanged.
        if ($request->filled('job_id') && $request->filled('job_source')) {
            $requestedJobId = (int) $request->input('job_id');
            $requestedJobSource = (string) $request->input('job_source');
            $data['job_details'] = null;

            if ($requestedJobId > 0 && in_array($requestedJobSource, [
                'ats_jobs_only', 'ats_posted_workassist_job', 'workassist_job',
            ], true)) {
                $jobPreviewRequest = $request->duplicate();
                $jobPreviewRequest->merge([
                    'job_id' => $requestedJobId,
                    'job_source' => $requestedJobSource,
                ]);

                $jobPreviewResponse = (new \App\Http\Controllers\Api\Job\JobDetailsController())
                    ->job_preview($jobPreviewRequest, $requestedJobId);

                $jobPreviewBody = $jobPreviewResponse->getData(true);
                if ($jobPreviewResponse->getStatusCode() === 200
                    && (int) ($jobPreviewBody['status'] ?? 0) === 200) {
                    $jobPreviewData = $jobPreviewBody['data'] ?? null;
                    if (is_array($jobPreviewData)) {
                        $jobPipelineId = data_get($jobPreviewData, 'pipeline_id')
                            ?? data_get($jobPreviewData, 'pipeline.pipeline_id');
                        $data['job_details'] = [
                            'job_title' => data_get($jobPreviewData, 'job_title'),
                            'job_location' => data_get($jobPreviewData, 'job_location'),
                            'slug' => data_get($jobPreviewData, 'slug'),
                            'created_at' => data_get($jobPreviewData, 'created_at'),
                            'created_by' => data_get($jobPreviewData, 'created_by_user'),
                            'ctc' => data_get($jobPreviewData, 'ctc_text'),
                            'experience' => data_get($jobPreviewData, 'experience'),
                            'company_module' => data_get($jobPreviewData, 'company_module'),
                            'pipeline_name' => $jobPipelineId
                                ? Pipeline::where('id', $jobPipelineId)->value('name')
                                : null,
                        ];
                    }
                }
            }
        }

        if ($request->filled('job_id') && $request->filled('job_source')) {
            $data['approval_card'] = $getCvApprovalCard();
        }
        // START: APPROVAL QUERY SECTION

$data['query'] = $candidateQueryFlags;
$data['can_raise_new_query'] = $canRaiseNewQuery;

// END: APPROVAL QUERY SECTION

        $data['work_management'] = $this->candidateWorkManagement((int) $organizationId, $candidateSource, (int) $id);

        return response()->json(data_res(200, 'Candidate details fetched successfully', $data), 200);

    } catch (Exception $e) {
        Log::error('Candidate detail error: ' . $e->getMessage(), [
            'line' => $e->getLine(),
            'file' => $e->getFile(),
        ]);

        return response()->json(
            data_res(500, Config::get('api_messages.went_wrong'), null),
            500
        );
    }
}

private function calculateCandidateAge($dateOfBirth): ?string
{
    if (empty($dateOfBirth)) {
        return null;
    }

    try {
        $dob = \Carbon\Carbon::parse(
            $dateOfBirth instanceof \DateTimeInterface
                ? $dateOfBirth->format('Y-m-d')
                : $dateOfBirth,
            'Asia/Kolkata'
        )->startOfDay();

        $today = \Carbon\Carbon::today('Asia/Kolkata');

        if ($dob->gt($today)) {
            return null;
        }

        $age = $dob->diff($today);

        return $dob->format('d-m-Y')
            . ' (' . $age->y . ' Years '
            . $age->m . ' Months)';

    } catch (\Throwable $e) {
        return null;
    }
}

// private function candidateWorkManagement(int $organizationId, string $candidateSource, int $candidateId): array
// {
//     $entries = \App\Models\WorkManage\WorkManageTaskCandidate::query()
//         ->with(['task.job.companyDetail.company', 'cvApproval.requester', 'cvApproval.reviewer'])
//         // ->where('organization_id', $organizationId)
//         ->where('candidate_source', $candidateSource)
//         ->where($candidateSource === 'ats_candidate' ? 'candidate_id' : 'external_candidate_id', $candidateId)
//         ->whereHas('task', fn ($query) => $query->where('organization_id', $organizationId))
//         ->latest('created_at')->latest('id')->get();

//     $userIds = $entries->flatMap(fn ($entry) => [
//         $entry->task?->user_id, $entry->created_by, $entry->updated_by,
//     ])->filter()->unique()->values();
//     $users = \App\Models\User::query()->whereIn('id', $userIds)
//         ->get(['id', 'first_name', 'last_name'])->keyBy('id');
//     $person = static function ($id) use ($users) {
//         if (! $id) return null;
//         $user = $users->get($id);
//         return ['id' => (int) $id, 'name' => $user
//             ? trim($user->first_name . ' ' . $user->last_name) : null];
//     };
//     $approvalPerson = static fn ($user) => $user ? [
//         'id' => (int) $user->id,
//         'name' => trim($user->first_name . ' ' . $user->last_name),
//     ] : null;
//     $auditByTask = [];
//     $tasks = $entries->map(function ($entry) use ($organizationId, $person, $approvalPerson, &$auditByTask) {
//         $task = $entry->task;
//         $approval = $entry->cvApproval;
//         if (! array_key_exists($task->id, $auditByTask)) {
//             $auditByTask[$task->id] = \App\Services\AuditLogService::getEntityLog(
//                 organizationId: $organizationId,
//                 module: 'work_management',
//                 entityType: 'work_manage_task',
//                 entityId: (int) $task->id
//             );
//         }
//         $events = collect($auditByTask[$task->id]['activity_logs'] ?? [])
//             ->filter(fn ($event) => (int) data_get($event, 'data.task_candidate_id', data_get($event, 'task_candidate_id', 0)) === (int) $entry->id)
//             ->values()->all();
//         return [
//             'id' => (int) $entry->id,
//             'work_manage_task_id' => (int) $task->id,
//             'candidate_source' => $entry->candidate_source,
//             'candidate_id' => $entry->candidate_id,
//             'external_candidate_id' => $entry->external_candidate_id,
//             'user' => $person($task->user_id),
//             'created_by' => $person($entry->created_by),
//             'updated_by' => $person($entry->updated_by),
//             'job_id' => $task->job_id,
//             'external_job_id' => $task->external_job_id,
//             'job_source' => $task->job_source,
//             'job_title' => $task->job?->job_title,
//             'company_name' => $task->job?->companyDetail?->company?->company_name,
//             'calling_status' => $entry->calling_status,
//             'notes' => $entry->notes,
//             'task_date' => $entry->created_at?->toDateString(),
//             'created_at' => $entry->created_at,
//             'updated_at' => $entry->updated_at,
//             'reminder_at' => $entry->reminder_at,
//             'cv_approval_id' => $entry->cv_approval_id,
//             'cv_approval' => $approval ? [
//                 'id' => $approval->id,
//                 'status' => $approval->status,
//                 'requested_by' => $approvalPerson($approval->requester),
//                 'requested_at' => $approval->requested_at,
//                 'reviewed_by' => $approvalPerson($approval->reviewer),
//                 'reviewed_at' => $approval->reviewed_at,
//                 'remarks' => $approval->remarks,
//                 'rejection_reason' => $approval->rejection_reason,
//             ] : null,
//             'audit_history' => $events,
//         ];
//     })->values()->all();

//     return ['total_tasks' => count($tasks), 'tasks' => $tasks];
// }
private function candidateWorkManagement(int $organizationId, string $candidateSource, int $candidateId): array
{
    $entries = \App\Models\WorkManage\WorkManageTaskCandidate::query()
        ->with(['task.job.companyDetail.company', 'task.job.jobLocation.state', 'cvApproval.requester', 'cvApproval.reviewer'])
        // ->where('organization_id', $organizationId)
        ->where('candidate_source', $candidateSource)
        ->where($candidateSource === 'ats_candidate' ? 'candidate_id' : 'external_candidate_id', $candidateId)
        ->whereHas('task', fn ($query) => $query->where('organization_id', $organizationId))
        ->latest('created_at')->latest('id')->get();

    $userIds = $entries->flatMap(fn ($entry) => [
        $entry->task?->user_id, $entry->created_by, $entry->updated_by,
    ])->filter()->unique()->values();

    $users = \App\Models\User::query()->with('roles')->whereIn('id', $userIds)
        ->get(['id', 'first_name', 'last_name', 'avatar'])->keyBy('id');

    $person = static function ($id) use ($users) {
        if (! $id) return null;
        $user = $users->get($id);
        return ['id' => (int) $id, 'name' => $user
            ? trim($user->first_name . ' ' . $user->last_name) : null, 'profile_image' => $user?->avatar_url,
            'role' => $user?->getRoleNames()->implode(', ') ?: null];
    };

    $approvalPerson = static fn ($user) => $user ? [
        'id' => (int) $user->id,
        'name' => trim($user->first_name . ' ' . $user->last_name),
    ] : null;

    $auditByTask = [];

    $tasks = $entries->map(function ($entry) use ($organizationId, $person, $approvalPerson, &$auditByTask) {
        $task = $entry->task;
        $approval = $entry->cvApproval;

        if (! array_key_exists($task->id, $auditByTask)) {
            $auditByTask[$task->id] = \App\Services\AuditLogService::getEntityLog(
                organizationId: $organizationId,
                module: 'work_management',
                entityType: 'work_manage_task',
                entityId: (int) $task->id
            );
        }

        $events = collect($auditByTask[$task->id]['activity_logs'] ?? [])
            ->filter(fn ($event) => (int) data_get($event, 'data.task_candidate_id', data_get($event, 'task_candidate_id', 0)) === (int) $entry->id)
            ->values()->all();

        return [
            'id' => (int) $entry->id,
            'work_manage_task_id' => (int) $task->id,
            'candidate_source' => $entry->candidate_source,
            'candidate_id' => $entry->candidate_id,
            'external_candidate_id' => $entry->external_candidate_id,
            'user' => $person($task->user_id),
            'created_by' => $person($entry->created_by),
            'updated_by' => $person($entry->updated_by),
            'job_id' => $task->job_id,
            'external_job_id' => $task->external_job_id,
            'job_source' => $task->job_source,
            'job_title' => $task->job?->job_title,
            'slug' => $task->job?->slug,
            'job_location' => $task->job ? $task->job->jobLocation->map(function ($location) {
                $state = $location->state?->state_name;
                return $state ? $location->city_name . '-' . $state : $location->city_name;
            })->filter()->unique()->values()->all() : [],
            'company_name' => $task->job?->companyDetail?->company?->company_name,
            'calling_status' => $entry->calling_status,
            'notes' => $entry->notes,
            'task_date' => $entry->created_at?->toDateString(),
            'created_at' => $entry->created_at,
            'updated_at' => $entry->updated_at,
            'reminder_at' => $entry->reminder_at,
            'cv_approval_id' => $entry->cv_approval_id,
            'cv_approval' => $approval ? [
                'id' => $approval->id,
                'status' => $approval->status,
                'requested_by' => $approvalPerson($approval->requester),
                'requested_at' => $approval->requested_at,
                'reviewed_by' => $approvalPerson($approval->reviewer),
                'reviewed_at' => $approval->reviewed_at,
                'remarks' => $approval->remarks,
                'rejection_reason' => $approval->rejection_reason,
            ] : null,
            'audit_history' => $events,
        ];
    })->values()->all();

    $statusCounts = array_fill_keys(['interested', 'follow_up', 'not_interested', 'scheduled', 'called', 'call_later'], 0);

    foreach ($entries as $entry) {
        $key = str_replace([' ', '-'], '_', strtolower(trim((string) $entry->calling_status)));

        if (array_key_exists($key, $statusCounts)) {
            $statusCounts[$key]++;
        }
    }

    return [
        'total_tasks' => count($tasks),
        'unique_users' => $entries->pluck('task.user_id')->filter()->unique()->count(),
        'unique_jobs' => $entries->map(function ($entry) {
            $task = $entry->task;
            return $task->job_id ? 'ats:' . $task->job_id
                : ($task->external_job_id ? 'wa:' . $task->external_job_id : null);
        })->filter()->unique()->count(),
        'status_counts' => $statusCounts,
        'tasks' => $tasks,
    ];
}

    public function preview(Request $request, $id)
    {
        return $this->show($request, $id);
    }

    public function statusChange(Request $request, $id)
    {
        try {
            $validator = Validator::make($request->all(), [
                'status' => 'required|in:active,inactive,draft',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $user = $request->user();
            $visibleUserIds = $this->visibleUserIds($user);

            $candidate = Candidate::where('organization_id', $user->organization_id ?? 1)
                ->whereIn('created_by', $visibleUserIds)
                ->where('id', $id)
                ->first();

            if (! $candidate) {
                return response()->json(data_res(404, 'Candidate not found', null), 404);
            }

            $candidate->update([
                'status' => $request->status,
            ]);

            CandidatePipelineMapping::where('candidate_id', $candidate->id)->update([
                'status' => $request->status === 'inactive' ? 'inactive' : 'active',
            ]);

            return response()->json(data_res(200, 'Candidate status updated successfully', [
                'candidate_id' => $candidate->id,
                'status' => $candidate->status,
            ]), 200);

        } catch (Exception $e) {
            Log::error('Candidate status change error: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }

  public function stageChange(Request $request, $id)
{
    try {
        $user = $request->user();
        $visibleUserIds = $this->visibleUserIds($user);
        $candidateSource = $this->normalizeCandidateSource($request->get('candidate_source', 'ats_candidate'));

        $validator = Validator::make($request->all(), [
            'candidate_source' => 'required|in:ats_candidate,workassist_candidate,ats_registered,workassist_registered',
            'job_id' => 'required_if:job_source,ats_jobs_only,ats_posted_workassist_job|nullable|numeric',
            'external_job_id' => 'required_if:job_source,workassist_job|nullable|numeric',
            'job_source' => 'required|in:ats_jobs_only,ats_posted_workassist_job,workassist_job',
            'pipeline_id' => 'required|exists:ats_pipelines,id',
            'pipeline_stage_id' => 'required|exists:ats_pipeline_stages,id',
        ]);

        if ($validator->fails()) {
            return response()->json(
                data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                201
            );
        }

        $stage = PipelineStage::where('id', $request->pipeline_stage_id)
            ->where('pipeline_id', $request->pipeline_id)
            ->where('status', 'active')
            ->first();

        if (! $stage) {
            return response()->json(data_res(201, 'Invalid pipeline stage.', null), 201);
        }

        $atsCandidate = Candidate::where('organization_id', $user->organization_id ?? 1)
            ->whereIn('created_by', $visibleUserIds)
            ->where('id', $id)
            ->first();

        $actualCandidateSource = $atsCandidate ? 'ats_candidate' : 'workassist_candidate';

        if ($candidateSource !== $actualCandidateSource) {
            return response()->json(data_res(201, 'Candidate not belong to requested candidate source.', [
                'requested_candidate_source' => $candidateSource,
                'actual_candidate_source' => $actualCandidateSource,
            ]), 201);
        }

        if ($atsCandidate && $atsCandidate->status === 'inactive') {
            return response()->json(data_res(201, 'Inactive candidate stage cannot be updated.', null), 201);
        }

        $requestedJobSource = $request->job_source;
        $resolvedJobSource = null;
        $resolvedJobId = null;
        $resolvedExternalJobId = null;

        if ($requestedJobSource === 'ats_jobs_only') {
            $jobMapping = AtsJobMapping::where('ats_job_id', $request->job_id)
                ->whereIn(DB::raw('LOWER(TRIM(external_platform))'), ['workassist', 'workasssit'])
                ->where('sync_status', 'published')
                ->first();

            if ($jobMapping) {
                return response()->json(data_res(201, 'Job not belong to requested job source.', [
                    'requested_job_source' => 'ats_jobs_only',
                    'actual_job_source' => 'ats_posted_workassist_job',
                ]), 201);
            }

            $atsJob = JobBasicDetail::where('id', $request->job_id)->first();

            if (! $atsJob) {
                return response()->json(data_res(201, 'Job not belong to requested job source.', [
                    'requested_job_source' => 'ats_jobs_only',
                    'actual_job_source' => 'workassist_job',
                ]), 201);
            }

            $resolvedJobSource = 'ats_jobs_only';
            $resolvedJobId = $atsJob->id;
            $resolvedExternalJobId = null;
        }

        if ($requestedJobSource === 'ats_posted_workassist_job') {
            $jobMapping = AtsJobMapping::where(function ($q) use ($request) {
                    $q->where('ats_job_id', $request->job_id);

                    if ($request->filled('external_job_id')) {
                        $q->orWhere('external_job_id', $request->external_job_id);
                    }
                })
                ->whereIn(DB::raw('LOWER(TRIM(external_platform))'), ['workassist', 'workasssit'])
                ->where('sync_status', 'published')
                ->first();

            if (! $jobMapping) {
                return response()->json(data_res(201, 'Job not belong to requested job source.', [
                    'requested_job_source' => 'ats_posted_workassist_job',
                ]), 201);
            }

            $resolvedJobSource = 'ats_posted_workassist_job';
            $resolvedJobId = $jobMapping->ats_job_id;
            $resolvedExternalJobId = $jobMapping->external_job_id;
        }

        if ($requestedJobSource === 'workassist_job') {
            $externalJobId = $request->external_job_id ?? $request->job_id;

            $jobMapping = AtsJobMapping::where('external_job_id', $externalJobId)
                ->whereIn(DB::raw('LOWER(TRIM(external_platform))'), ['workassist', 'workasssit'])
                ->where('sync_status', 'published')
                ->first();

            if ($jobMapping) {
                return response()->json(data_res(201, 'Job not belong to requested job source.', [
                    'requested_job_source' => 'workassist_job',
                    'actual_job_source' => 'ats_posted_workassist_job',
                ]), 201);
            }

            $resolvedJobSource = 'workassist_job';
            $resolvedJobId = null;
            $resolvedExternalJobId = $externalJobId;
        }

        $uniqueWhere = [
            'candidate_source' => $actualCandidateSource,
            'job_source' => $resolvedJobSource,
            'job_id' => $resolvedJobId,
            'external_job_id' => $resolvedExternalJobId,
        ];

        if ($actualCandidateSource === 'ats_candidate') {
            $uniqueWhere['candidate_id'] = $atsCandidate->id;
        } else {
            $uniqueWhere['external_candidate_id'] = $id;
        }

        $mapping = CandidatePipelineMapping::updateOrCreate(
            $uniqueWhere,
            [
                'candidate_id' => $actualCandidateSource === 'ats_candidate' ? $atsCandidate->id : null,
                'external_candidate_id' => $actualCandidateSource === 'workassist_candidate' ? $id : null,
                'pipeline_id' => $request->pipeline_id,
                'pipeline_stage_id' => $stage->id,
                'stage' => $stage->name,
                'status' => $atsCandidate && $atsCandidate->status === 'inactive' ? 'inactive' : 'active',
                'created_by' => $user->id,
            ]
        );

        return response()->json(data_res(200, 'Candidate stage updated successfully.', [
            'candidate_id' => $mapping->candidate_id,
            'external_candidate_id' => $mapping->external_candidate_id,
            'candidate_source' => $mapping->candidate_source,
            'job_id' => $mapping->job_id,
            'job_source' => $mapping->job_source,
            'external_job_id' => $mapping->external_job_id,
            'pipeline_id' => $mapping->pipeline_id,
            'pipeline_stage_id' => $stage->id,
            'stage' => $stage->name,
            'status' => $mapping->status,
        ]), 200);

    } catch (Exception $e) {
        Log::error('Candidate stage change error: ' . $e->getMessage(), [
            'line' => $e->getLine(),
            'file' => $e->getFile(),
        ]);

        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
    }
}

public function destroy(Request $request, $id)
{
    DB::beginTransaction();

    try {
        $user = $request->user();

        if (! $user) {
            DB::rollBack();

            return response()->json(
                data_res(
                    401,
                    'Unauthenticated.',
                    null
                ),
                401
            );
        }

        $visibleUserIds = $this->visibleUserIds($user);

        /*
        |--------------------------------------------------------------------------
        | Find ATS Candidate
        |--------------------------------------------------------------------------
        */

        $candidate = Candidate::with([
                'professionalDetail',
                'skills',
                'tags',
                'resumes',
                'pipelineMappings',
            ])
            ->where(
                'organization_id',
                $user->organization_id ?? 1
            )
            ->whereIn(
                'created_by',
                $visibleUserIds
            )
            ->where(
                'id',
                $id
            )
            ->first();

        if (! $candidate) {
            DB::rollBack();

            return response()->json(
                data_res(
                    404,
                    'ATS candidate not found.',
                    null
                ),
                404
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Collect Resume Physical Paths Before DB Delete
        |--------------------------------------------------------------------------
        */

        $resumePaths = collect(
            $candidate->resumes ?? []
        )
            ->map(function ($resume) {

                $filePath = trim(
                    (string) (
                        $resume->file_path
                        ?? ''
                    )
                );

                if ($filePath === '') {
                    return null;
                }

                /*
                |--------------------------------------------------------------------------
                | Full URL Stored In DB
                |--------------------------------------------------------------------------
                |
                | Example:
                |
                | https://ats.workassist.tech/storage/candidate-resumes/1/100/file.pdf
                |
                | Convert to:
                |
                | candidate-resumes/1/100/file.pdf
                |--------------------------------------------------------------------------
                */

                if (
                    str_starts_with(
                        $filePath,
                        'http://'
                    )
                    ||
                    str_starts_with(
                        $filePath,
                        'https://'
                    )
                ) {
                    $urlPath = parse_url(
                        $filePath,
                        PHP_URL_PATH
                    );

                    if (
                        ! is_string($urlPath)
                        ||
                        $urlPath === ''
                    ) {
                        return null;
                    }

                    if (
                        str_starts_with(
                            $urlPath,
                            '/storage/'
                        )
                    ) {
                        return substr(
                            $urlPath,
                            strlen('/storage/')
                        );
                    }

                    return ltrim(
                        $urlPath,
                        '/'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Old Relative Path Support
                |--------------------------------------------------------------------------
                */

                $relativePath = ltrim(
                    $filePath,
                    '/'
                );

                if (
                    str_starts_with(
                        $relativePath,
                        'storage/'
                    )
                ) {
                    $relativePath = substr(
                        $relativePath,
                        strlen('storage/')
                    );
                }

                return $relativePath;
            })
            ->filter()
            ->unique()
            ->values();

        /*
        |--------------------------------------------------------------------------
        | Candidate Pipeline Mapping IDs
        |--------------------------------------------------------------------------
        */

        $mappingIds = CandidatePipelineMapping::query()
            ->where(
                'candidate_id',
                $candidate->id
            )
            ->whereIn(
                'candidate_source',
                [
                    'ats_candidate',
                    'ats_registered',
                ]
            )
            ->pluck('id')
            ->map(
                fn ($mappingId) =>
                    (int) $mappingId
            )
            ->filter()
            ->values();

        /*
        |--------------------------------------------------------------------------
        | Interview Related Data
        |--------------------------------------------------------------------------
        |
        | Interview feedback/interviewers must be removed before interviews.
        |--------------------------------------------------------------------------
        */

        if (
            Schema::hasTable(
                'ats_interviews'
            )
        ) {
            $interviewQuery =
                DB::table(
                    'ats_interviews'
                );

            $interviewQuery->where(
                function ($query) use (
                    $candidate,
                    $mappingIds
                ) {
                    if (
                        Schema::hasColumn(
                            'ats_interviews',
                            'candidate_id'
                        )
                    ) {
                        $query->where(
                            'candidate_id',
                            $candidate->id
                        );
                    }

                    if (
                        $mappingIds->isNotEmpty()
                        &&
                        Schema::hasColumn(
                            'ats_interviews',
                            'candidate_pipeline_mapping_id'
                        )
                    ) {
                        $query->orWhereIn(
                            'candidate_pipeline_mapping_id',
                            $mappingIds->all()
                        );
                    }
                }
            );

            $interviewIds =
                $interviewQuery
                    ->pluck('id')
                    ->map(
                        fn ($interviewId) =>
                            (int) $interviewId
                    )
                    ->values();

            if (
                $interviewIds->isNotEmpty()
            ) {
                if (
                    Schema::hasTable(
                        'ats_interview_feedbacks'
                    )
                    &&
                    Schema::hasColumn(
                        'ats_interview_feedbacks',
                        'interview_id'
                    )
                ) {
                    DB::table(
                        'ats_interview_feedbacks'
                    )
                        ->whereIn(
                            'interview_id',
                            $interviewIds->all()
                        )
                        ->delete();
                }

                if (
                    Schema::hasTable(
                        'ats_interview_interviewers'
                    )
                    &&
                    Schema::hasColumn(
                        'ats_interview_interviewers',
                        'interview_id'
                    )
                ) {
                    DB::table(
                        'ats_interview_interviewers'
                    )
                        ->whereIn(
                            'interview_id',
                            $interviewIds->all()
                        )
                        ->delete();
                }

                DB::table(
                    'ats_interviews'
                )
                    ->whereIn(
                        'id',
                        $interviewIds->all()
                    )
                    ->delete();
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Offer Related Data
        |--------------------------------------------------------------------------
        */

        if (
            Schema::hasTable(
                'ats_offers'
            )
        ) {
            $offerQuery =
                DB::table(
                    'ats_offers'
                );

            $offerQuery->where(
                function ($query) use (
                    $candidate,
                    $mappingIds
                ) {
                    if (
                        Schema::hasColumn(
                            'ats_offers',
                            'candidate_id'
                        )
                    ) {
                        $query->where(
                            'candidate_id',
                            $candidate->id
                        );
                    }

                    if (
                        $mappingIds->isNotEmpty()
                        &&
                        Schema::hasColumn(
                            'ats_offers',
                            'candidate_pipeline_mapping_id'
                        )
                    ) {
                        $query->orWhereIn(
                            'candidate_pipeline_mapping_id',
                            $mappingIds->all()
                        );
                    }
                }
            );

            $offerIds =
                $offerQuery
                    ->pluck('id')
                    ->map(
                        fn ($offerId) =>
                            (int) $offerId
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Offer Child Tables
            |--------------------------------------------------------------------------
            */

            if (
                $offerIds->isNotEmpty()
            ) {
                $offerChildTables = [
                    'ats_offer_compensation_components',
                ];

                foreach (
                    $offerChildTables
                    as $offerChildTable
                ) {
                    if (
                        Schema::hasTable(
                            $offerChildTable
                        )
                        &&
                        Schema::hasColumn(
                            $offerChildTable,
                            'offer_id'
                        )
                    ) {
                        DB::table(
                            $offerChildTable
                        )
                            ->whereIn(
                                'offer_id',
                                $offerIds->all()
                            )
                            ->delete();
                    }
                }

                DB::table(
                    'ats_offers'
                )
                    ->whereIn(
                        'id',
                        $offerIds->all()
                    )
                    ->delete();
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate Activities
        |--------------------------------------------------------------------------
        */

        $activityTables = [
            'ats_candidate_activities',
            'candidate_activities',
        ];

        foreach (
            $activityTables
            as $activityTable
        ) {
            if (
                ! Schema::hasTable(
                    $activityTable
                )
            ) {
                continue;
            }

            $activityQuery =
                DB::table(
                    $activityTable
                );

            $hasCondition = false;

            if (
                Schema::hasColumn(
                    $activityTable,
                    'candidate_id'
                )
            ) {
                $activityQuery->where(
                    'candidate_id',
                    $candidate->id
                );

                $hasCondition = true;
            }

            if (
                $mappingIds->isNotEmpty()
                &&
                Schema::hasColumn(
                    $activityTable,
                    'candidate_pipeline_mapping_id'
                )
            ) {
                if ($hasCondition) {
                    $activityQuery->orWhereIn(
                        'candidate_pipeline_mapping_id',
                        $mappingIds->all()
                    );
                } else {
                    $activityQuery->whereIn(
                        'candidate_pipeline_mapping_id',
                        $mappingIds->all()
                    );
                }

                $hasCondition = true;
            }

            if ($hasCondition) {
                $activityQuery->delete();
            }
        }

        /*
        |--------------------------------------------------------------------------
        | CV Approval Related Data
        |--------------------------------------------------------------------------
        */

        $cvApprovalTables = [
            'ats_cv_approvals',
            'ats_cv_approval_requests',
        ];

        foreach (
            $cvApprovalTables
            as $cvApprovalTable
        ) {
            if (
                Schema::hasTable(
                    $cvApprovalTable
                )
                &&
                Schema::hasColumn(
                    $cvApprovalTable,
                    'candidate_id'
                )
            ) {
                DB::table(
                    $cvApprovalTable
                )
                    ->where(
                        'candidate_id',
                        $candidate->id
                    )
                    ->delete();
            }
        }

        /*
        |--------------------------------------------------------------------------
        | ATS Application Table
        |--------------------------------------------------------------------------
        |
        | Current candidate preview already checks these two possible table names.
        |--------------------------------------------------------------------------
        */

        foreach (
            [
                'ats_job_platform_applied_application',
                'ats_job_platform_applied_applications',
            ]
            as $applicationTable
        ) {
            if (
                ! Schema::hasTable(
                    $applicationTable
                )
            ) {
                continue;
            }

            foreach (
                [
                    'candidate_id',
                    'ats_candidate_id',
                    'job_seeker_id',
                ]
                as $candidateColumn
            ) {
                if (
                    Schema::hasColumn(
                        $applicationTable,
                        $candidateColumn
                    )
                ) {
                    DB::table(
                        $applicationTable
                    )
                        ->where(
                            $candidateColumn,
                            $candidate->id
                        )
                        ->delete();

                    break;
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Resume Import History Reference
        |--------------------------------------------------------------------------
        |
        | Do not allow old import rows to point to deleted candidate.
        |--------------------------------------------------------------------------
        */

        if (
            Schema::hasTable(
                'ats_resume_import_items'
            )
        ) {
            if (
                Schema::hasColumn(
                    'ats_resume_import_items',
                    'saved_candidate_id'
                )
            ) {
                DB::table(
                    'ats_resume_import_items'
                )
                    ->where(
                        'saved_candidate_id',
                        $candidate->id
                    )
                    ->update([
                        'saved_candidate_id' =>
                            null,
                    ]);
            }

            if (
                Schema::hasColumn(
                    'ats_resume_import_items',
                    'existing_candidate_id'
                )
            ) {
                DB::table(
                    'ats_resume_import_items'
                )
                    ->where(
                        'existing_candidate_id',
                        $candidate->id
                    )
                    ->update([
                        'existing_candidate_id' =>
                            null,
                    ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate Pipeline Mappings
        |--------------------------------------------------------------------------
        */

        CandidatePipelineMapping::query()
            ->where(
                'candidate_id',
                $candidate->id
            )
            ->whereIn(
                'candidate_source',
                [
                    'ats_candidate',
                    'ats_registered',
                ]
            )
            ->delete();

        /*
        |--------------------------------------------------------------------------
        | Candidate Professional Details
        |--------------------------------------------------------------------------
        */

        CandidateProfessionalDetail::query()
            ->where(
                'candidate_id',
                $candidate->id
            )
            ->delete();

        /*
        |--------------------------------------------------------------------------
        | Candidate Skills
        |--------------------------------------------------------------------------
        */

        CandidateSkill::query()
            ->where(
                'candidate_id',
                $candidate->id
            )
            ->delete();

        /*
        |--------------------------------------------------------------------------
        | Candidate Tags
        |--------------------------------------------------------------------------
        */

        CandidateTag::query()
            ->where(
                'candidate_id',
                $candidate->id
            )
            ->delete();

        /*
        |--------------------------------------------------------------------------
        | Candidate Resume DB Records
        |--------------------------------------------------------------------------
        */

        CandidateResume::query()
            ->where(
                'candidate_id',
                $candidate->id
            )
            ->delete();

        /*
        |--------------------------------------------------------------------------
        | Finally Delete ATS Candidate
        |--------------------------------------------------------------------------
        */

        $candidate->delete();

        DB::commit();

        /*
        |--------------------------------------------------------------------------
        | Delete Physical Resume Files
        |--------------------------------------------------------------------------
        |
        | DB transaction success ke baad physical files delete kar rahe hain.
        |--------------------------------------------------------------------------
        */

        foreach (
            $resumePaths
            as $resumePath
        ) {
            try {
                if (
                    Storage::disk('public')
                        ->exists(
                            $resumePath
                        )
                ) {
                    Storage::disk('public')
                        ->delete(
                            $resumePath
                        );
                }
            } catch (Throwable $fileException) {
                Log::warning(
                    'ATS candidate resume physical file could not be deleted.',
                    [
                        'candidate_id' =>
                            $id,

                        'file_path' =>
                            $resumePath,

                        'message' =>
                            $fileException
                                ->getMessage(),
                    ]
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Delete Candidate Resume Directory
        |--------------------------------------------------------------------------
        */

        try {
            $candidateResumeDirectory =
                'candidate-resumes/'
                . ($user->organization_id ?? 1)
                . '/'
                . $id;

            if (
                Storage::disk('public')
                    ->exists(
                        $candidateResumeDirectory
                    )
            ) {
                Storage::disk('public')
                    ->deleteDirectory(
                        $candidateResumeDirectory
                    );
            }
        } catch (Throwable $directoryException) {
            Log::warning(
                'ATS candidate resume directory could not be deleted.',
                [
                    'candidate_id' =>
                        $id,

                    'message' =>
                        $directoryException
                            ->getMessage(),
                ]
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Clear Candidate Master Cache
        |--------------------------------------------------------------------------
        */

        $this->forgetCandidateMasterCache(
            $user
        );

        return response()->json(
            data_res(
                200,
                'ATS candidate and all related details deleted successfully.',
                [
                    'candidate_id' =>
                        (int) $id,

                    'candidate_source' =>
                        'ats_candidate',
                ]
            ),
            200
        );

    } catch (Throwable $e) {

        DB::rollBack();

        Log::error(
            'ATS candidate delete error: '
            . $e->getMessage(),
            [
                'candidate_id' =>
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

private function formatJobCompanyModule($job): ?array
{
    $companyDetail = $job->companyDetail;

    if (! $companyDetail) {
        return null;
    }

    return [
        'company' => $companyDetail->company ? [
            'id' => $companyDetail->company->id,
            'company_code' => $companyDetail->company->company_code,
            'name' => $companyDetail->company->company_name,
            'legal_name' => $companyDetail->company->legal_name,
            'industry' => $companyDetail->company->industry,
            'status' => $companyDetail->company->status,
        ] : null,
        'primary_hr' => $companyDetail->primaryHr ? [
            'id' => $companyDetail->primaryHr->id,
            'name' => $companyDetail->primaryHr->full_name,
            'work_email' => $companyDetail->primaryHr->work_email,
            'designation' => $companyDetail->primaryHr->designation,
            'status' => $companyDetail->primaryHr->status,
            'is_primary' => (bool) $companyDetail->primaryHr->is_primary,
        ] : null,
        'external_hr' => $companyDetail->externalHr ? [
            'id' => $companyDetail->externalHr->id,
            'name' => $companyDetail->externalHr->full_name,
            'work_email' => $companyDetail->externalHr->work_email,
            'designation' => $companyDetail->externalHr->designation,
            'status' => $companyDetail->externalHr->status,
            'is_primary' => (bool) $companyDetail->externalHr->is_primary,
        ] : null,
        'visibility_type' => $companyDetail->visibility_type,
        'visibility_user_ids' => $companyDetail->visibility_type === 'selected'
            ? $job->visibilityUsers->pluck('id')->map(fn ($userId) => (int) $userId)->values()
            : collect([]),
        'visibility_users' => $companyDetail->visibility_type === 'selected'
            ? $job->visibilityUsers->map(function ($visibilityUser) {
                return [
                    'id' => $visibilityUser->id,
                    'name' => trim(($visibilityUser->first_name ?? '') . ' ' . ($visibilityUser->last_name ?? '')),
                    'email' => $visibilityUser->email,
                    'mobile_number' => trim(($visibilityUser->mobile_country_code ?? '') . ' ' . ($visibilityUser->mobile_number ?? '')),
                    'status' => $visibilityUser->status,
                ];
            })->values()
            : collect([]),
        'internal_recruiter_responsibilities' => $job->internalRecruiterResponsibilities->map(function ($responsibility) {
            return [
                'id' => $responsibility->id,
                'user_id' => $responsibility->user_id,
                'user' => $responsibility->user ? [
                    'id' => $responsibility->user->id,
                    'name' => trim(($responsibility->user->first_name ?? '') . ' ' . ($responsibility->user->last_name ?? '')),
                    'email' => $responsibility->user->email,
                    'mobile_number' => trim(($responsibility->user->mobile_country_code ?? '') . ' ' . ($responsibility->user->mobile_number ?? '')),
                    'status' => $responsibility->user->status,
                ] : null,
                'job_approval' => (bool) $responsibility->job_approval,
                'sourcing' => (bool) $responsibility->sourcing,
                'cv_approval' => (bool) $responsibility->cv_approval,
            ];
        })->values(),
    ];
}

    private function candidateOwnershipAuditSnapshot(Candidate $candidate): array
    {
        $candidate = $candidate->fresh()->load(['professionalDetail', 'skills', 'tags', 'resumes']);
        return [
            'candidate' => $candidate->getAttributes(),
            'professional_details' => $candidate->professionalDetail?->getAttributes(),
            'skills' => $candidate->skills->pluck('skill_name')->sort()->values()->all(),
            'tags' => $candidate->tags->pluck('tag_name')->sort()->values()->all(),
            'resume_ids' => $candidate->resumes->pluck('id')->sort()->values()->all(),
        ];
    }

    private function logCandidateOwnershipUpdate(Candidate $candidate, $user, Request $request, array $before): void
    {
        $after = $this->candidateOwnershipAuditSnapshot($candidate);
        $changes = [];
        foreach ($after as $section => $value) {
            if ($before[$section] !== $value) {
                $changes[$section] = ['old' => $before[$section], 'new' => $value];
            }
        }
        \App\Services\AuditLogService::log('candidates', 'candidate', (int) $candidate->id, 'updated', $user, [
            'created_by' => $candidate->created_by,
            'source' => $request->hasFile('resume') ? 'resume_upload' : 'manual_edit',
            'changed_fields' => $changes,
        ], (int) $candidate->organization_id);
    }
}