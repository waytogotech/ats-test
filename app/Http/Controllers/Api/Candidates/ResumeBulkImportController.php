<?php

namespace App\Http\Controllers\Api\Candidates;

use App\Http\Controllers\Controller;
use App\Services\Candidates\ResumeImportQueueCleanupService;
use App\Jobs\ParseResumeImportItemJob;
use App\Jobs\SaveResumeImportBatchJob;
use App\Jobs\SaveResumeImportParallelBatchJob;
use App\Models\Candidates\Candidate;
use App\Services\Candidates\CandidateBulkFieldRules;
use App\Models\Candidates\ResumeImportBatch;
use App\Models\Candidates\ResumeImportItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;
use Illuminate\Support\Facades\DB;

class ResumeBulkImportController extends Controller
{
    
    public function incompleteBatchStatus(Request $request)
{
    try {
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

        $organizationId = (int) (
            $user->organization_id ?? 1
        );

        /*
        |--------------------------------------------------------------------------
        | Latest incomplete resume-import batch
        |--------------------------------------------------------------------------
        |
        | processing:
        | Resume parsing is still running.
        |
        | parsed:
        | Parsing completed, but candidates have not been saved yet.
        |
        | saving:
        | Candidate save job is currently running.
        |
        | failed:
        | Previous batch failed and may be discarded.
        |
        */
        $batch = ResumeImportBatch::query()
            ->where(
                'organization_id',
                $organizationId
            )
            ->where(
                'created_by',
                $user->id
            )
            ->whereIn(
                'status',
                [
                    'processing',
                    'parsed',
                    'saving',
                    'failed',
                ]
            )
            ->latest('id')
            ->first();

        if (! $batch) {
            return response()->json(
                data_res(
                    200,
                    'No incomplete resume import batch was found.',
                    [
                        'has_incomplete_batch' => false,
                        'batch' => null,
                    ]
                ),
                200
            );
        }

        /*
         * Recover a previously finalized import left in parsed state only
         * when saved items exist and no actionable items remain.
         * Never complete an active saving batch or skip reviewable resumes.
         */
        if ($batch->status === 'parsed') {
            $itemCounts = ResumeImportItem::query()
                ->where('batch_id', $batch->id)
                ->selectRaw("SUM(parse_status = 'saved') as saved_count")
                ->selectRaw("SUM(parse_status = 'ready' AND classification IN ('new', 'needs_attention')) as actionable_count")
                ->first();

            if (
                (int) ($itemCounts->saved_count ?? 0) > 0
                && (int) ($itemCounts->actionable_count ?? 0) === 0
            ) {
                $batch->update([
                    'status' => 'completed',
                    'save_completed_at' => $batch->save_completed_at ?? now(),
                ]);

                return response()->json(
                    data_res(
                        200,
                        'No incomplete resume import batch was found.',
                        [
                            'has_incomplete_batch' => false,
                            'batch' => null,
                        ]
                    ),
                    200
                );
            }
        }

        $uploadedResumes = (int) $batch->total_resumes;

        $totalResumes = (
            $batch->upload_completed_at === null
            && $batch->expected_resumes !== null
        )
            ? (int) $batch->expected_resumes
            : $uploadedResumes;

        // Live parsing progress from item states, not a potentially stale batch counter.
        $pendingParsing = ResumeImportItem::query()
            ->where('batch_id', $batch->id)
            ->whereIn('parse_status', ['pending', 'processing'])
            ->count();
        $processedResumes = max(0, $uploadedResumes - $pendingParsing);

        $progressPercentage = $totalResumes > 0
            ? round(
                (
                    $processedResumes
                    / $totalResumes
                ) * 100,
                2
            )
            : 0;

        // During candidate saving, show save progress instead of completed parsing progress.
        if ($batch->status === 'saving') {
            $saveCounts = ResumeImportItem::query()
                ->where('batch_id', $batch->id)
                ->selectRaw("SUM(parse_status = 'saved') as saved_count")
                ->selectRaw("SUM(parse_status = 'ready' AND classification = 'new') as pending_count")
                ->first();

            $savedCount = (int) ($saveCounts->saved_count ?? 0);
            $saveTotal = $savedCount + (int) ($saveCounts->pending_count ?? 0);
            $progressPercentage = $saveTotal > 0
                ? min(99, round(($savedCount / $saveTotal) * 100, 2))
                : 0;
        }

        /*
         * A batch cannot safely be discarded while its candidate-save
         * job is running. This avoids partial candidate creation.
         */
        $discardAllowed = $batch->status !== 'saving';
        $continueAvailable = $batch->status !== 'saving';

        return response()->json(
            data_res(
                200,
                'A resume import batch was started earlier. Do you want to continue?',
                [
                    'has_incomplete_batch' => true,

                    'message' =>
                        'This resume import batch was started earlier. Continue it or discard it before starting a new batch.',

                    'continue_available' => $continueAvailable,

                    'discard_available' =>
                        $discardAllowed,

                    'batch' => [
                        'batch_id' =>
                            $batch->id,

                        'batch_uuid' =>
                            $batch->batch_uuid,

                        'status' =>
                            $batch->status,

                        'progress_percentage' =>
                            $progressPercentage,

                        'summary' =>
                            $this->summary($batch),

                        'started_at' =>
                            $batch->started_at,

                        'completed_at' =>
                            $batch->completed_at,

                        'save_started_at' =>
                            $batch->save_started_at,

                        'save_completed_at' =>
                            $batch->save_completed_at,

                        'failure_message' =>
                            $batch->failure_message,

                        'listing_api' =>
                            '/api/candidates/resume-imports/'
                            . $batch->id,

                        'status_api' =>
                            '/api/candidates/resume-imports/'
                            . $batch->id
                            . '/status',

                        'discard_api' =>
                            $discardAllowed
                                ? '/api/candidates/resume-imports/incomplete-batch/'
                                    . $batch->id
                                : null,
                    ],
                ]
            ),
            200
        );
    } catch (Throwable $e) {
        Log::error(
            'Incomplete resume import batch status error: '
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

// public function discardIncompleteBatch(
//     Request $request,
//     int $batchId
// ) {
//     try {
//         $user = $request->user();

//         if (! $user) {
//             return response()->json(
//                 data_res(
//                     401,
//                     'Unauthenticated.',
//                     null
//                 ),
//                 401
//             );
//         }

//         $organizationId = (int) (
//             $user->organization_id ?? 1
//         );

//         $batch = ResumeImportBatch::query()
//             ->whereKey($batchId)
//             ->where(
//                 'organization_id',
//                 $organizationId
//             )
//             ->where(
//                 'created_by',
//                 $user->id
//             )
//             ->first();

//         if (! $batch) {
//             return response()->json(
//                 data_res(
//                     404,
//                     'Resume import batch not found.',
//                     null
//                 ),
//                 404
//             );
//         }

//         /*
//          * Completed/saved batch is history and must not be discarded
//          * using this endpoint.
//          */
//         if (
//             in_array(
//                 $batch->status,
//                 [
//                     'completed',
//                     'saved',
//                 ],
//                 true
//             )
//         ) {
//             return response()->json(
//                 data_res(
//                     422,
//                     'Completed resume import batch cannot be discarded.',
//                     null
//                 ),
//                 422
//             );
//         }

//         /*
//          * Do not discard while candidate save job is processing.
//          * Candidate records may otherwise become partially stored.
//          */
//         if ($batch->status === 'saving') {
//             return response()->json(
//                 data_res(
//                     422,
//                     'Candidate save process is currently running. Please wait for it to complete.',
//                     [
//                         'batch_id' =>
//                             $batch->id,

//                         'status' =>
//                             $batch->status,

//                         'status_api' =>
//                             '/api/candidates/resume-imports/'
//                             . $batch->id
//                             . '/status',
//                     ]
//                 ),
//                 422
//             );
//         }

//         $items = ResumeImportItem::query()
//             ->where(
//                 'batch_id',
//                 $batch->id
//             )
//             ->get([
//                 'id',
//                 'stored_file_path',
//                 'saved_candidate_id',
//                 'parse_status',
//             ]);

//         /*
//          * This endpoint is for incomplete unsaved batches only.
//          * If any item has already been saved as a candidate, do not
//          * remove the batch because that would delete its import history.
//          */
//         $hasSavedItems = $items->contains(
//             function (ResumeImportItem $item) {
//                 return $item->parse_status === 'saved'
//                     || ! empty(
//                         $item->saved_candidate_id
//                     );
//             }
//         );

//         if ($hasSavedItems) {
//             return response()->json(
//                 data_res(
//                     422,
//                     'This batch contains candidates that have already been saved and cannot be discarded.',
//                     null
//                 ),
//                 422
//             );
//         }

//         $filePaths = $items
//             ->pluck('stored_file_path')
//             ->filter()
//             ->unique()
//             ->values();

//         /*
//          * Permanently delete import items and batch.
//          * ResumeImportItem does not use soft delete in this flow.
//          */
//         DB::transaction(
//             function () use (
//                 $batch
//             ) {
//                 ResumeImportItem::query()
//                     ->where(
//                         'batch_id',
//                         $batch->id
//                     )
//                     ->delete();

//                 $batch->delete();
//             }
//         );

//         /*
//          * Remove temporary resume files after database deletion.
//          */
//         foreach ($filePaths as $filePath) {
//             try {
//                 Storage::disk('public')->delete(
//                     $filePath
//                 );
//             } catch (Throwable $fileException) {
//                 Log::warning(
//                     'Discarded resume import file could not be deleted.',
//                     [
//                         'batch_id' =>
//                             $batchId,

//                         'file_path' =>
//                             $filePath,

//                         'message' =>
//                             $fileException->getMessage(),
//                     ]
//                 );
//             }
//         }

//         /*
//          * Delete the now-empty batch directory when possible.
//          */
//         $batchDirectory =
//             'candidate-resume-imports/'
//             . $organizationId
//             . '/'
//             . $batch->batch_uuid;

//         try {
//             Storage::disk('public')->deleteDirectory(
//                 $batchDirectory
//             );
//         } catch (Throwable $directoryException) {
//             Log::warning(
//                 'Discarded resume import directory could not be deleted.',
//                 [
//                     'batch_id' =>
//                         $batchId,

//                     'directory' =>
//                         $batchDirectory,

//                     'message' =>
//                         $directoryException->getMessage(),
//                 ]
//             );
//         }

//         return response()->json(
//             data_res(
//                 200,
//                 'Previous incomplete resume import batch was discarded successfully. You can now start a new batch.',
//                 [
//                     'discarded_batch_id' =>
//                         $batchId,

//                     'removed_items' =>
//                         $items->count(),

//                     'new_import_allowed' =>
//                         true,

//                     'upload_api' =>
//                         '/api/candidates/resume-imports',
//                 ]
//             ),
//             200
//         );
//     } catch (Throwable $e) {
//         Log::error(
//             'Discard incomplete resume import batch error: '
//             . $e->getMessage(),
//             [
//                 'batch_id' => $batchId,
//                 'line' => $e->getLine(),
//                 'file' => $e->getFile(),
//             ]
//         );

//         return response()->json(
//             data_res(
//                 500,
//                 Config::get('api_messages.went_wrong'),
//                 null
//             ),
//             500
//         );
//     }
// }

public function discardIncompleteBatch(
    Request $request,
    int $batchId
) {
    try {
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

        $organizationId = (int) (
            $user->organization_id ?? 1
        );

        /*
        |--------------------------------------------------------------------------
        | Find User Owned Batch
        |--------------------------------------------------------------------------
        */

        $batch = ResumeImportBatch::query()
            ->whereKey($batchId)
            ->where(
                'organization_id',
                $organizationId
            )
            ->where(
                'created_by',
                $user->id
            )
            ->first();

        if (! $batch) {
            return response()->json(
                data_res(
                    404,
                    'Resume import batch not found.',
                    null
                ),
                404
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Do Not Discard While Save Job Is Actively Running
        |--------------------------------------------------------------------------
        |
        | This protection should remain because deleting items while the queue
        | job is saving candidates can cause partial processing.
        |--------------------------------------------------------------------------
        */

        if ($batch->status === 'saving') {
            return response()->json(
                data_res(
                    422,
                    'Candidate save process is currently running. Please wait for it to complete.',
                    [
                        'batch_id' =>
                            $batch->id,

                        'status' =>
                            $batch->status,

                        'status_api' =>
                            '/api/candidates/resume-imports/'
                            . $batch->id
                            . '/status',
                    ]
                ),
                422
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Get Previous Import Items
        |--------------------------------------------------------------------------
        */

        $items = ResumeImportItem::query()
            ->where(
                'batch_id',
                $batch->id
            )
            ->get([
                'id',
                'stored_file_path',
                'saved_candidate_id',
                'parse_status',
            ]);

        /*
        |--------------------------------------------------------------------------
        | Collect Only Temporary Import Files
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | A successfully saved item may now contain a permanent candidate resume
        | path such as:
        |
        | candidate-resumes/{organization}/{candidate}/resume_x.pdf
        |
        | That file belongs to ats_candidate_resumes and MUST NOT be deleted.
        |
        | Only paths inside candidate-resume-imports/... are temporary import
        | files and can safely be removed.
        |--------------------------------------------------------------------------
        */

        $temporaryFilePaths = $items
            ->pluck('stored_file_path')
            ->filter(
                function ($filePath) use (
                    $organizationId,
                    $batch
                ) {
                    if (
                        ! is_string($filePath)
                        ||
                        $filePath === ''
                    ) {
                        return false;
                    }

                    $temporaryPrefix =
                        'candidate-resume-imports/'
                        . $organizationId
                        . '/'
                        . $batch->batch_uuid
                        . '/';

                    return str_starts_with(
                        $filePath,
                        $temporaryPrefix
                    );
                }
            )
            ->unique()
            ->values();

        /*
        |--------------------------------------------------------------------------
        | Delete Import History Only
        |--------------------------------------------------------------------------
        |
        | DO NOT delete:
        |
        | ats_candidates
        | ats_candidate_resumes
        | candidate professional details
        | candidate skills
        | candidate tags
        |
        | Discard means discard the previous IMPORT BATCH, not already saved
        | candidate records.
        |--------------------------------------------------------------------------
        */

        $removedItems = $items->count();

        // Stop pending jobs from this user's selected batch only.
        Cache::put('resume-import-cancelled:' . $batch->id, true, now()->addDay());
        $batch->update(['status' => 'discarded']);
        app(ResumeImportQueueCleanupService::class)->deletePendingJobs(
            (int) $batch->id,
            $items->pluck('id')->map(fn ($id) => (int) $id)->all()
        );

        DB::transaction(
            function () use (
                $batch
            ) {
                ResumeImportItem::query()
                    ->where(
                        'batch_id',
                        $batch->id
                    )
                    ->delete();

                $batch->delete();
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Remove Temporary Files
        |--------------------------------------------------------------------------
        */

        foreach ($temporaryFilePaths as $filePath) {
            try {
                if (
                    Storage::disk('public')
                        ->exists(
                            $filePath
                        )
                ) {
                    Storage::disk('public')
                        ->delete(
                            $filePath
                        );
                }
            } catch (Throwable $fileException) {
                Log::warning(
                    'Discarded resume import temporary file could not be deleted.',
                    [
                        'batch_id' =>
                            $batchId,

                        'file_path' =>
                            $filePath,

                        'message' =>
                            $fileException->getMessage(),
                    ]
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Remove Temporary Batch Directory
        |--------------------------------------------------------------------------
        */

        $batchDirectory =
            'candidate-resume-imports/'
            . $organizationId
            . '/'
            . $batch->batch_uuid;

        try {
            if (
                Storage::disk('public')
                    ->exists(
                        $batchDirectory
                    )
            ) {
                Storage::disk('public')
                    ->deleteDirectory(
                        $batchDirectory
                    );
            }
        } catch (Throwable $directoryException) {
            Log::warning(
                'Discarded resume import directory could not be deleted.',
                [
                    'batch_id' =>
                        $batchId,

                    'directory' =>
                        $batchDirectory,

                    'message' =>
                        $directoryException->getMessage(),
                ]
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Success Response
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'Previous resume import batch was discarded successfully. You can now start a new batch.',
                [
                    'discarded_batch_id' =>
                        $batchId,

                    'removed_items' =>
                        $removedItems,

                    'new_import_allowed' =>
                        true,

                    'upload_api' =>
                        '/api/candidates/resume-imports',
                ]
            ),
            200
        );

    } catch (Throwable $e) {

        Log::error(
            'Discard incomplete resume import batch error: '
            . $e->getMessage(),
            [
                'batch_id' =>
                    $batchId,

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
   



// public function upload(Request $request)
// {
//     try {
//         $validator = Validator::make(
//             $request->all(),
//             [
//                 /*
//                 |--------------------------------------------------------------------------
//                 | Maximum Physical Files Per HTTP Request
//                 |--------------------------------------------------------------------------
//                 |
//                 | PHP server has max_file_uploads = 100.
//                 | Frontend later 50 files per request bhejega.
//                 |
//                 */
//                 'resumes' =>
//                     'required|array|min:1|max:100',

//                 'resumes.*' =>
//                     'required|file|mimes:pdf,doc,docx|max:5120',

//                 /*
//                 |--------------------------------------------------------------------------
//                 | Unified Chunk Upload Fields
//                 |--------------------------------------------------------------------------
//                 */
//                 'batch_id' =>
//                     'nullable|integer|min:1',

//                 'total_resumes' =>
//                     'nullable|integer|min:1|max:5000',

//                 'is_last_chunk' =>
//                     'nullable|boolean',
//             ],
//             [
//                 'resumes.required' =>
//                     'At least one resume file is required.',

//                 'resumes.array' =>
//                     'Resumes must be uploaded as an array.',

//                 'resumes.max' =>
//                     'Maximum 100 resumes are allowed per upload request.',

//                 'resumes.*.file' =>
//                     'Each uploaded resume must be a valid file.',

//                 'resumes.*.mimes' =>
//                     'Resume must be a PDF, DOC, or DOCX file.',

//                 'resumes.*.max' =>
//                     'Each resume file must not exceed 5 MB.',
//             ]
//         );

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

//         $user = $request->user();

//         if (! $user) {
//             return response()->json(
//                 data_res(
//                     401,
//                     'Unauthenticated.',
//                     null
//                 ),
//                 401
//             );
//         }

//         $organizationId = (int) (
//             $user->organization_id
//             ?? 1
//         );

//         $files = $request->file(
//             'resumes',
//             []
//         );

//         $batchId = $request->filled('batch_id')
//             ? (int) $request->batch_id
//             : null;

//         $requestedTotal = $request->filled(
//             'total_resumes'
//         )
//             ? (int) $request->total_resumes
//             : count($files);

//         $isLastChunk = $request->boolean(
//             'is_last_chunk',
//             $batchId === null
//             && $requestedTotal <= count($files)
//         );

//         /*
//         |--------------------------------------------------------------------------
//         | Existing Batch OR Create New Batch
//         |--------------------------------------------------------------------------
//         */

//         if ($batchId !== null) {
//             $batch = $this->ownedBatch(
//                 $request,
//                 $batchId
//             );

//             if (! $batch) {
//                 return response()->json(
//                     data_res(
//                         404,
//                         'Resume import batch not found.',
//                         null
//                     ),
//                     404
//                 );
//             }

//             if (
//                 in_array(
//                     $batch->status,
//                     [
//                         'saving',
//                         'completed',
//                         'failed',
//                     ],
//                     true
//                 )
//             ) {
//                 return response()->json(
//                     data_res(
//                         422,
//                         'Resume files cannot be added to this batch in its current state.',
//                         [
//                             'batch_id' =>
//                                 $batch->id,

//                             'status' =>
//                                 $batch->status,
//                         ]
//                     ),
//                     422
//                 );
//             }

//             /*
//              * Protect against switching the expected total
//              * in the middle of the same import.
//              */
//             if (
//                 $batch->expected_resumes !== null
//                 &&
//                 $request->filled(
//                     'total_resumes'
//                 )
//                 &&
//                 (int) $batch->expected_resumes
//                     !== $requestedTotal
//             ) {
//                 return response()->json(
//                     data_res(
//                         422,
//                         'Total resume count does not match the active import batch.',
//                         [
//                             'batch_id' =>
//                                 $batch->id,

//                             'expected_resumes' =>
//                                 (int) $batch->expected_resumes,

//                             'received_total_resumes' =>
//                                 $requestedTotal,
//                         ]
//                     ),
//                     422
//                 );
//             }
//         } else {

//             /*
//             |--------------------------------------------------------------------------
//             | Prevent Another Active Batch
//             |--------------------------------------------------------------------------
//             */

//             $activeBatch =
//                 ResumeImportBatch::query()
//                     ->where(
//                         'organization_id',
//                         $organizationId
//                     )
//                     ->where(
//                         'created_by',
//                         $user->id
//                     )
//                     ->whereIn(
//                         'status',
//                         [
//                             'processing',
//                             'saving',
//                         ]
//                     )
//                     ->whereNull(
//                         'save_completed_at'
//                     )
//                     ->latest('id')
//                     ->first();

//             if ($activeBatch) {
//                 return response()->json(
//                     data_res(
//                         422,
//                         'A resume import batch is already in progress. Please wait for it to complete.',
//                         [
//                             'active_batch' => [
//                                 'batch_id' =>
//                                     $activeBatch->id,

//                                 'batch_uuid' =>
//                                     $activeBatch->batch_uuid,

//                                 'status' =>
//                                     $activeBatch->status,

//                                 'total_resumes' =>
//                                     (int) (
//                                         $activeBatch
//                                             ->expected_resumes
//                                         ?? $activeBatch
//                                             ->total_resumes
//                                     ),

//                                 'processed_resumes' =>
//                                     (int) $activeBatch
//                                         ->processed_resumes,

//                                 'status_api' =>
//                                     '/api/candidates/resume-imports/'
//                                     . $activeBatch->id
//                                     . '/status',

//                                 'listing_api' =>
//                                     '/api/candidates/resume-imports/'
//                                     . $activeBatch->id,
//                             ],
//                         ]
//                     ),
//                     422
//                 );
//             }

//             $batch = ResumeImportBatch::create([
//                 'organization_id' =>
//                     $organizationId,

//                 'created_by' =>
//                     $user->id,

//                 'batch_uuid' =>
//                     (string) Str::uuid(),

//                 'status' =>
//                     'processing',

//                 /*
//                  * total_resumes = actual physical items uploaded.
//                  * expected_resumes = complete user selection.
//                  */
//                 'total_resumes' =>
//                     0,

//                 'expected_resumes' =>
//                     $requestedTotal,

//                 'processed_resumes' =>
//                     0,

//                 'ready_resumes' =>
//                     0,

//                 'error_resumes' =>
//                     0,

//                 'existing_resumes' =>
//                     0,

//                 'duplicate_resumes' =>
//                     0,

//                 'skipped_resumes' =>
//                     0,

//                 'saved_resumes' =>
//                     0,

//                 'started_at' =>
//                     now(),

//                 'completed_at' =>
//                     null,

//                 'upload_completed_at' =>
//                     null,

//                 'failure_message' =>
//                     null,
//             ]);
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Lock Only This Chunk
//         |--------------------------------------------------------------------------
//         */

//         $lock = Cache::lock(
//             'resume-import-unified-upload:'
//             . $batch->id,
//             300
//         );

//         if (! $lock->get()) {
//             return response()->json(
//                 data_res(
//                     422,
//                     'Another resume chunk is already being uploaded. Please wait.',
//                     [
//                         'batch_id' =>
//                             $batch->id,
//                     ]
//                 ),
//                 422
//             );
//         }

//         try {
//             $currentCount =
//                 ResumeImportItem::query()
//                     ->where(
//                         'batch_id',
//                         $batch->id
//                     )
//                     ->count();

//             $maximumAllowed =
//                 (int) (
//                     $batch->expected_resumes
//                     ?? 5000
//                 );

//             /*
//              * Never exceed selected count or hard limit.
//              */
//             $maximumAllowed =
//                 min(
//                     5000,
//                     max(
//                         1,
//                         $maximumAllowed
//                     )
//                 );

//             $rows = [];
//             $failedFiles = 0;
//             $duplicateFiles = 0;
//             $now = now();

//             /*
//             |--------------------------------------------------------------------------
//             | Existing Exact Resume Files In This Batch
//             |--------------------------------------------------------------------------
//             |
//             | The database already has a unique constraint on batch_id + file_hash.
//             | Load those hashes once so an exact same file can be skipped without
//             | failing the whole chunk. This check is ONLY for the current batch.
//             |
//             | A resume uploaded in an older batch is NOT skipped here. After parsing,
//             | the existing candidate lookup below will continue to mark it ready with
//             | existing_candidate_id so the normal save flow can update that candidate.
//             |--------------------------------------------------------------------------
//             */

//             $existingHashes =
//                 ResumeImportItem::query()
//                     ->where(
//                         'batch_id',
//                         $batch->id
//                     )
//                     ->whereNotNull('file_hash')
//                     ->pluck('file_hash')
//                     ->filter()
//                     ->mapWithKeys(
//                         static function ($existingHash) {
//                             $normalizedHash = strtolower(
//                                 trim((string) $existingHash)
//                             );

//                             return $normalizedHash !== ''
//                                 ? [$normalizedHash => true]
//                                 : [];
//                         }
//                     )
//                     ->all();

//             /*
//              * Also stop the same exact file appearing twice inside this HTTP chunk.
//              */
//             $chunkHashes = [];

//             foreach ($files as $file) {
//                 try {
//                     $realPath =
//                         $file->getRealPath();

//                     if (
//                         ! is_string($realPath)
//                         ||
//                         $realPath === ''
//                         ||
//                         ! is_file($realPath)
//                     ) {
//                         $failedFiles++;
//                         continue;
//                     }

//                     $hash = hash_file(
//                         'sha256',
//                         $realPath
//                     );

//                     if (
//                         ! is_string($hash)
//                         ||
//                         $hash === ''
//                     ) {
//                         $failedFiles++;
//                         continue;
//                     }

//                     $hash = strtolower(
//                         trim($hash)
//                     );

//                     /*
//                     |------------------------------------------------------------------
//                     | Skip Only Exact Duplicate Files In This Batch
//                     |------------------------------------------------------------------
//                     |
//                     | Same content + same batch => skip the duplicate file completely.
//                     | Do not store it again and do not dispatch another parser job.
//                     |
//                     | This does NOT change existing-candidate behavior. A resume that
//                     | belongs to a candidate already stored in ats_candidates is still
//                     | parsed normally and the existing candidate is updated on save.
//                     |------------------------------------------------------------------
//                     */

//                     if (
//                         isset($existingHashes[$hash])
//                         ||
//                         isset($chunkHashes[$hash])
//                     ) {
//                         $duplicateFiles++;
//                         continue;
//                     }

//                     $chunkHashes[$hash] = true;

//                     $storedPath =
//                         $file->store(
//                             'candidate-resume-imports/'
//                             . $organizationId
//                             . '/'
//                             . $batch->batch_uuid,
//                             'public'
//                         );

//                     if (! $storedPath) {
//                         $failedFiles++;
//                         continue;
//                     }

//                     $rows[] = [
//                         'batch_id' =>
//                             $batch->id,

//                         'organization_id' =>
//                             $organizationId,

//                         'created_by' =>
//                             $user->id,

//                         'original_file_name' =>
//                             $file
//                                 ->getClientOriginalName(),

//                         'stored_file_path' =>
//                             $storedPath,

//                         'file_hash' =>
//                             $hash,

//                         'file_type' =>
//                             strtolower(
//                                 $file
//                                     ->getClientOriginalExtension()
//                             ),

//                         'file_size' =>
//                             $file->getSize(),

//                         'parse_status' =>
//                             'pending',

//                         'classification' =>
//                             'new',

//                         'duplicate_item_id' =>
//                             null,

//                         'error_message' =>
//                             null,

//                         'created_at' =>
//                             $now,

//                         'updated_at' =>
//                             $now,
//                     ];
//                 } catch (Throwable $fileException) {
//                     $failedFiles++;

//                     Log::warning(
//                         'Resume file could not be prepared for chunk import.',
//                         [
//                             'batch_id' =>
//                                 $batch->id,

//                             'file_name' =>
//                                 $file
//                                     ->getClientOriginalName(),

//                             'message' =>
//                                 $fileException
//                                     ->getMessage(),
//                         ]
//                     );
//                 }
//             }

//             /*
//             |--------------------------------------------------------------------------
//             | Capacity Check After Duplicate Filtering
//             |--------------------------------------------------------------------------
//             |
//             | Exact duplicates do not create import items, therefore they must not
//             | consume the expected batch capacity.
//             |--------------------------------------------------------------------------
//             */

//             if (
//                 $currentCount
//                 + count($rows)
//                 > $maximumAllowed
//             ) {
//                 return response()->json(
//                     data_res(
//                         422,
//                         'Uploaded resume count exceeds the expected batch size.',
//                         [
//                             'batch_id' =>
//                                 $batch->id,

//                             'already_uploaded' =>
//                                 $currentCount,

//                             'incoming_files' =>
//                                 count($files),

//                             'incoming_unique_files' =>
//                                 count($rows),

//                             'duplicate_files' =>
//                                 $duplicateFiles,

//                             'expected_resumes' =>
//                                 $maximumAllowed,
//                         ]
//                     ),
//                     422
//                 );
//             }

//             if (
//                 $rows === []
//                 && $duplicateFiles === 0
//             ) {
//                 return response()->json(
//                     data_res(
//                         422,
//                         'No valid resume file could be queued for processing.',
//                         [
//                             'batch_id' =>
//                                 $batch->id,

//                             'failed_files' =>
//                                 $failedFiles,

//                             'duplicate_files' =>
//                                 $duplicateFiles,

//                             'queued_resumes' =>
//                                 0,
//                         ]
//                     ),
//                     422
//                 );
//             }

//             /*
//             |--------------------------------------------------------------------------
//             | Get Current Maximum ID Before Insert
//             |--------------------------------------------------------------------------
//             */

//             $maxIdBefore =
//                 (int) (
//                     ResumeImportItem::query()
//                         ->where(
//                             'batch_id',
//                             $batch->id
//                         )
//                         ->max('id')
//                     ?? 0
//                 );

//             /*
//             |--------------------------------------------------------------------------
//             | Bulk Insert
//             |--------------------------------------------------------------------------
//             */

//             foreach (
//                 array_chunk(
//                     $rows,
//                     100
//                 )
//                 as $insertRows
//             ) {
//                 ResumeImportItem::query()
//                     ->insertOrIgnore(
//                         $insertRows
//                     );
//             }

//             /*
//             |--------------------------------------------------------------------------
//             | Dispatch Only Newly Added Resume Items
//             |--------------------------------------------------------------------------
//             */

//             $newItemIds =
//                 ResumeImportItem::query()
//                     ->where(
//                         'batch_id',
//                         $batch->id
//                     )
//                     ->where(
//                         'id',
//                         '>',
//                         $maxIdBefore
//                     )
//                     ->orderBy('id')
//                     ->pluck('id');

//             foreach ($newItemIds as $itemId) {
//                 ParseResumeImportItemJob::dispatch(
//                     (int) $itemId
//                 );
//             }

//             $actualItemsCount =
//                 ResumeImportItem::query()
//                     ->where(
//                         'batch_id',
//                         $batch->id
//                     )
//                     ->count();

//             $batchUpdate = [
//                 'status' =>
//                     'processing',

//                 'total_resumes' =>
//                     $actualItemsCount,

//                 'completed_at' =>
//                     null,
//             ];

//             /*
//             |--------------------------------------------------------------------------
//             | Last Chunk Marks Physical Upload Complete
//             |--------------------------------------------------------------------------
//             */

//             if ($isLastChunk) {
//                 $batchUpdate[
//                     'upload_completed_at'
//                 ] = now();

//                 /*
//                  * From now on parsing progress uses actual valid uploaded files.
//                  * Invalid/failed files will not block 100%.
//                  */
//                 $batchUpdate[
//                     'expected_resumes'
//                 ] = $actualItemsCount;
//             }

//             $batch->update(
//                 $batchUpdate
//             );

//             /*
//              * Important:
//              * Parsing jobs may already finish before last chunk.
//              * Recount only after upload state has been updated.
//              */
//             $this->recountBatch(
//                 $batch->id
//             );

//             $batch->refresh();

//             return response()->json(
//                 data_res(
//                     202,
//                     $isLastChunk
//                         ? 'Resume upload completed and parsing is in progress.'
//                         : 'Resume chunk uploaded and parsing started successfully.',
//                     [
//                         'batch_id' =>
//                             $batch->id,

//                         'batch_uuid' =>
//                             $batch->batch_uuid,

//                         'status' =>
//                             $batch->status,

//                         'uploaded_this_request' =>
//                             count($rows),

//                         'failed_files' =>
//                             $failedFiles,

//                         'duplicate_files' =>
//                             $duplicateFiles,

//                         'queued_resumes' =>
//                             $newItemIds->count(),

//                         'total_uploaded' =>
//                             $actualItemsCount,

//                         'total_resumes' =>
//                             (int) (
//                                 $batch
//                                     ->expected_resumes
//                                 ?? $actualItemsCount
//                             ),

//                         'upload_completed' =>
//                             $batch
//                                 ->upload_completed_at
//                                 !== null,

//                         'is_last_chunk' =>
//                             $isLastChunk,

//                         'status_api' =>
//                             '/api/candidates/resume-imports/'
//                             . $batch->id
//                             . '/status',

//                         'listing_api' =>
//                             '/api/candidates/resume-imports/'
//                             . $batch->id,
//                     ]
//                 ),
//                 202
//             );
//         } finally {
//             $lock->release();
//         }
//     } catch (Throwable $e) {
//         Log::error(
//             'Resume unified upload error: '
//             . $e->getMessage(),
//             [
//                 'line' =>
//                     $e->getLine(),

//                 'file' =>
//                     $e->getFile(),

//                 'batch_id' =>
//                     $request->batch_id
//                     ?? null,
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

public function upload(Request $request)
{
    try {
        Log::info(
            'RESUME IMPORT REQUEST REACHED LARAVEL',
            [
                'time' =>
                    now()->toDateTimeString(),

                'ip' =>
                    $request->ip(),

                'files_count' =>
                    count(
                        $request->file(
                            'resumes',
                            []
                        )
                    ),

                'batch_id' =>
                    $request->batch_id
                    ?? null,

                'total_resumes' =>
                    $request->total_resumes
                    ?? null,

                'is_last_chunk' =>
                    $request->is_last_chunk
                    ?? null,
            ]
        );

        $validator = Validator::make(
            $request->all(),
            [
                /*
                |--------------------------------------------------------------------------
                | Maximum Physical Files Per HTTP Request
                |--------------------------------------------------------------------------
                |
                | PHP server has max_file_uploads = 100.
                | Frontend later 50 files per request bhejega.
                |
                */
                'resumes' =>
                    'required|array|min:1|max:100',

                'resumes.*' =>
                    'required|file|extensions:pdf,doc,docx|max:5120',

                /*
                |--------------------------------------------------------------------------
                | Unified Chunk Upload Fields
                |--------------------------------------------------------------------------
                */
                'batch_id' =>
                    'nullable|integer|min:1',

                'total_resumes' =>
                    'nullable|integer|min:1|max:5000',

                'is_last_chunk' =>
                    'nullable|boolean',
            ],
            [
                'resumes.required' =>
                    'At least one resume file is required.',

                'resumes.array' =>
                    'Resumes must be uploaded as an array.',

                'resumes.max' =>
                    'Maximum 100 resumes are allowed per upload request.',

                'resumes.*.file' =>
                    'Each uploaded resume must be a valid file.',

                'resumes.*.mimes' =>
                    'Resume must be a PDF, DOC, or DOCX file.',

                'resumes.*.max' =>
                    'Each resume file must not exceed 5 MB.',
            ]
        );

        if ($validator->fails()) {
            return response()->json(
                data_res(
                    422,
                    Config::get('api_messages.invalid'),
                    $validator->errors()
                ),
                422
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

        $organizationId = (int) (
            $user->organization_id
            ?? 1
        );

        $files = $request->file(
            'resumes',
            []
        );

        $batchId = $request->filled('batch_id')
            ? (int) $request->batch_id
            : null;

        $requestedTotal = $request->filled(
            'total_resumes'
        )
            ? (int) $request->total_resumes
            : count($files);

        $isLastChunk = $request->boolean(
            'is_last_chunk',
            $batchId === null
            && $requestedTotal <= count($files)
        );

        /*
        |--------------------------------------------------------------------------
        | Existing Batch OR Create New Batch
        |--------------------------------------------------------------------------
        */

        if ($batchId === null) {
            $cleanup = app(ResumeImportQueueCleanupService::class);
            $cleanup->clearFailedQueueHistory();
            $cleanup->cleanupPreviousTerminalBatches($organizationId, (int) $user->id);
        }

        if ($batchId !== null) {
            $batch = $this->ownedBatch(
                $request,
                $batchId
            );

            if (! $batch) {
                return response()->json(
                    data_res(
                        404,
                        'Resume import batch not found.',
                        null
                    ),
                    404
                );
            }

            if (
                in_array(
                    $batch->status,
                    [
                        'saving',
                        'completed',
                        'failed',
                    ],
                    true
                )
            ) {
                return response()->json(
                    data_res(
                        422,
                        'Resume files cannot be added to this batch in its current state.',
                        [
                            'batch_id' =>
                                $batch->id,

                            'status' =>
                                $batch->status,
                        ]
                    ),
                    422
                );
            }

            if (
                $batch->expected_resumes !== null
                &&
                $request->filled(
                    'total_resumes'
                )
                &&
                (int) $batch->expected_resumes
                    !== $requestedTotal
            ) {
                return response()->json(
                    data_res(
                        422,
                        'Total resume count does not match the active import batch.',
                        [
                            'batch_id' =>
                                $batch->id,

                            'expected_resumes' =>
                                (int) $batch->expected_resumes,

                            'received_total_resumes' =>
                                $requestedTotal,
                        ]
                    ),
                    422
                );
            }
        } else {

            $activeBatch =
                ResumeImportBatch::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'created_by',
                        $user->id
                    )
                    ->whereIn(
                        'status',
                        [
                            'processing',
                            'parsed',
                            'saving',
                            'failed',
                        ]
                    )
                    ->whereNull(
                        'save_completed_at'
                    )
                    ->latest('id')
                    ->first();

            if ($activeBatch) {
                return response()->json(
                    data_res(
                        422,
                        'A resume import batch is already in progress. Please wait for it to complete.',
                        [
                            'active_batch' => [
                                'batch_id' =>
                                    $activeBatch->id,

                                'batch_uuid' =>
                                    $activeBatch->batch_uuid,

                                'status' =>
                                    $activeBatch->status,

                                'total_resumes' =>
                                    (int) (
                                        $activeBatch
                                            ->expected_resumes
                                        ?? $activeBatch
                                            ->total_resumes
                                    ),

                                'processed_resumes' =>
                                    (int) $activeBatch
                                        ->processed_resumes,

                                'status_api' =>
                                    '/api/candidates/resume-imports/'
                                    . $activeBatch->id
                                    . '/status',

                                'listing_api' =>
                                    '/api/candidates/resume-imports/'
                                    . $activeBatch->id,
                            ],
                        ]
                    ),
                    422
                );
            }

            $batch = ResumeImportBatch::create([
                'organization_id' =>
                    $organizationId,

                'created_by' =>
                    $user->id,

                'batch_uuid' =>
                    (string) Str::uuid(),

                'status' =>
                    'processing',

                'total_resumes' =>
                    0,

                'expected_resumes' =>
                    $requestedTotal,

                'processed_resumes' =>
                    0,

                'ready_resumes' =>
                    0,

                'error_resumes' =>
                    0,

                'existing_resumes' =>
                    0,

                'duplicate_resumes' =>
                    0,

                'skipped_resumes' =>
                    0,

                'saved_resumes' =>
                    0,

                'started_at' =>
                    now(),

                'completed_at' =>
                    null,

                'upload_completed_at' =>
                    null,

                'failure_message' =>
                    null,
            ]);
        }

        $lock = Cache::lock(
            'resume-import-unified-upload:'
            . $batch->id,
            300
        );

        if (! $lock->get()) {
            return response()->json(
                data_res(
                    422,
                    'Another resume chunk is already being uploaded. Please wait.',
                    [
                        'batch_id' =>
                            $batch->id,
                    ]
                ),
                422
            );
        }

        try {
            $currentCount =
                ResumeImportItem::query()
                    ->where(
                        'batch_id',
                        $batch->id
                    )
                    ->count();

            $maximumAllowed =
                (int) (
                    $batch->expected_resumes
                    ?? 5000
                );

            $maximumAllowed =
                min(
                    5000,
                    max(
                        1,
                        $maximumAllowed
                    )
                );

            $rows = [];
            $failedFiles = 0;
            $duplicateFiles = 0;
            $now = now();

            $existingHashes =
                ResumeImportItem::query()
                    ->where(
                        'batch_id',
                        $batch->id
                    )
                    ->whereNotNull('file_hash')
                    ->pluck('file_hash')
                    ->filter()
                    ->mapWithKeys(
                        static function ($existingHash) {
                            $normalizedHash = strtolower(
                                trim((string) $existingHash)
                            );

                            return $normalizedHash !== ''
                                ? [$normalizedHash => true]
                                : [];
                        }
                    )
                    ->all();

            $chunkHashes = [];

            foreach ($files as $file) {
                try {
                    $realPath =
                        $file->getRealPath();

                    if (
                        ! is_string($realPath)
                        ||
                        $realPath === ''
                        ||
                        ! is_file($realPath)
                    ) {
                        $failedFiles++;
                        continue;
                    }

                    $hash = hash_file(
                        'sha256',
                        $realPath
                    );

                    if (
                        ! is_string($hash)
                        ||
                        $hash === ''
                    ) {
                        $failedFiles++;
                        continue;
                    }

                    $hash = strtolower(
                        trim($hash)
                    );

                    if (
                        isset($existingHashes[$hash])
                        ||
                        isset($chunkHashes[$hash])
                    ) {
                        $duplicateFiles++;
                        continue;
                    }

                    $chunkHashes[$hash] = true;

                    $storedPath =
                        $file->store(
                            'candidate-resume-imports/'
                            . $organizationId
                            . '/'
                            . $batch->batch_uuid,
                            'public'
                        );

                    if (! $storedPath) {
                        $failedFiles++;
                        continue;
                    }

                    $rows[] = [
                        'batch_id' =>
                            $batch->id,

                        'organization_id' =>
                            $organizationId,

                        'created_by' =>
                            $user->id,

                        'original_file_name' =>
                            $file
                                ->getClientOriginalName(),

                        'stored_file_path' =>
                            $storedPath,

                        'file_hash' =>
                            $hash,

                        'file_type' =>
                            strtolower(
                                $file
                                    ->getClientOriginalExtension()
                            ),

                        'file_size' =>
                            $file->getSize(),

                        'parse_status' =>
                            'pending',

                        'classification' =>
                            'new',

                        'duplicate_item_id' =>
                            null,

                        'error_message' =>
                            null,

                        'created_at' =>
                            $now,

                        'updated_at' =>
                            $now,
                    ];
                } catch (Throwable $fileException) {
                    $failedFiles++;

                    Log::warning(
                        'Resume file could not be prepared for chunk import.',
                        [
                            'batch_id' =>
                                $batch->id,

                            'file_name' =>
                                $file
                                    ->getClientOriginalName(),

                            'message' =>
                                $fileException
                                    ->getMessage(),
                        ]
                    );
                }
            }

            if (
                $currentCount
                + count($rows)
                > $maximumAllowed
            ) {
                return response()->json(
                    data_res(
                        422,
                        'Uploaded resume count exceeds the expected batch size.',
                        [
                            'batch_id' =>
                                $batch->id,

                            'already_uploaded' =>
                                $currentCount,

                            'incoming_files' =>
                                count($files),

                            'incoming_unique_files' =>
                                count($rows),

                            'duplicate_files' =>
                                $duplicateFiles,

                            'expected_resumes' =>
                                $maximumAllowed,
                        ]
                    ),
                    422
                );
            }

            if (
                $rows === []
                && $duplicateFiles === 0
            ) {
                return response()->json(
                    data_res(
                        422,
                        'No valid resume file could be queued for processing.',
                        [
                            'batch_id' =>
                                $batch->id,

                            'failed_files' =>
                                $failedFiles,

                            'duplicate_files' =>
                                $duplicateFiles,

                            'queued_resumes' =>
                                0,
                        ]
                    ),
                    422
                );
            }

            $maxIdBefore =
                (int) (
                    ResumeImportItem::query()
                        ->where(
                            'batch_id',
                            $batch->id
                        )
                        ->max('id')
                    ?? 0
                );

            foreach (
                array_chunk(
                    $rows,
                    100
                )
                as $insertRows
            ) {
                ResumeImportItem::query()
                    ->insertOrIgnore(
                        $insertRows
                    );
            }

            $newItemIds =
                ResumeImportItem::query()
                    ->where(
                        'batch_id',
                        $batch->id
                    )
                    ->where(
                        'id',
                        '>',
                        $maxIdBefore
                    )
                    ->orderBy('id')
                    ->pluck('id');

            foreach ($newItemIds as $itemId) {
                ParseResumeImportItemJob::dispatch(
                    (int) $itemId
                );
            }

            $actualItemsCount =
                ResumeImportItem::query()
                    ->where(
                        'batch_id',
                        $batch->id
                    )
                    ->count();

            $batchUpdate = [
                'status' =>
                    'processing',

                'total_resumes' =>
                    $actualItemsCount,

                'completed_at' =>
                    null,
            ];

            if ($isLastChunk) {
                $batchUpdate[
                    'upload_completed_at'
                ] = now();

                $batchUpdate[
                    'expected_resumes'
                ] = $actualItemsCount;
            }

            $batch->update(
                $batchUpdate
            );

            $this->recountBatch(
                $batch->id
            );

            $batch->refresh();

            return response()->json(
                data_res(
                    202,
                    $isLastChunk
                        ? 'Resume upload completed and parsing is in progress.'
                        : 'Resume chunk uploaded and parsing started successfully.',
                    [
                        'batch_id' =>
                            $batch->id,

                        'batch_uuid' =>
                            $batch->batch_uuid,

                        'status' =>
                            $batch->status,

                        'uploaded_this_request' =>
                            count($rows),

                        'failed_files' =>
                            $failedFiles,

                        'duplicate_files' =>
                            $duplicateFiles,

                        'queued_resumes' =>
                            $newItemIds->count(),

                        'total_uploaded' =>
                            $actualItemsCount,

                        'total_resumes' =>
                            (int) (
                                $batch
                                    ->expected_resumes
                                ?? $actualItemsCount
                            ),

                        'upload_completed' =>
                            $batch
                                ->upload_completed_at
                                !== null,

                        'is_last_chunk' =>
                            $isLastChunk,

                        'status_api' =>
                            '/api/candidates/resume-imports/'
                            . $batch->id
                            . '/status',

                        'listing_api' =>
                            '/api/candidates/resume-imports/'
                            . $batch->id,
                    ]
                ),
                202
            );
        } finally {
            $lock->release();
        }
    } catch (Throwable $e) {
        Log::error(
            'Resume unified upload error: '
            . $e->getMessage(),
            [
                'line' =>
                    $e->getLine(),

                'file' =>
                    $e->getFile(),

                'batch_id' =>
                    $request->batch_id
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

public function status(
    Request $request,
    int $batchId
) {
    $batch = $this->ownedBatch(
        $request,
        $batchId
    );

    if (! $batch) {
        return response()->json(
            data_res(
                404,
                'Resume import batch not found.',
                null
            ),
            404
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Upload / Parsing Totals
    |--------------------------------------------------------------------------
    |
    | During chunk upload:
    | - total_resumes = physically uploaded resumes so far
    | - expected_resumes = total resumes selected by user
    |
    | Once upload is completed, actual uploaded count becomes final total.
    |--------------------------------------------------------------------------
    */

    $uploadedResumes =
        (int) $batch->total_resumes;

    $uploadCompleted =
        $batch->upload_completed_at
        !== null;

    $totalResumes =
        ! $uploadCompleted
        && $batch->expected_resumes !== null
            ? (int) $batch->expected_resumes
            : $uploadedResumes;

    // Live parsing progress from item states, not a potentially stale batch counter.
    $pendingParsing = ResumeImportItem::query()
        ->where('batch_id', $batch->id)
        ->whereIn('parse_status', ['pending', 'processing'])
        ->count();
    $processedResumes = max(0, $uploadedResumes - $pendingParsing);

    /*
    |--------------------------------------------------------------------------
    | Progress Percentage
    |--------------------------------------------------------------------------
    */

    $progress = $totalResumes > 0
        ? round(
            (
                $processedResumes
                / $totalResumes
            ) * 100,
            2
        )
        : 0;

    /*
     * Never allow percentage above 100.
     */
    $progress = min(
        100,
        $progress
    );

    // While saving candidates, report saving progress; keep parsing counters unchanged.
    if ($batch->status === 'saving') {
        $saveCounts = ResumeImportItem::query()
            ->where('batch_id', $batch->id)
            ->selectRaw("SUM(parse_status = 'saved') as saved_count")
            ->selectRaw("SUM(parse_status = 'ready' AND classification = 'new') as pending_count")
            ->first();

        $savedCount = (int) ($saveCounts->saved_count ?? 0);
        $saveTotal = $savedCount + (int) ($saveCounts->pending_count ?? 0);
        $progress = $saveTotal > 0
            ? min(99, round(($savedCount / $saveTotal) * 100, 2))
            : 0;
    }

    $remainingResumes = max(
        0,
        $totalResumes
        - $processedResumes
    );

    /*
    |--------------------------------------------------------------------------
    | Parsing Time
    |--------------------------------------------------------------------------
    |
    | Before parsing completion:
    | started_at -> now()
    |
    | After parsing completion:
    | started_at -> completed_at
    |
    | This prevents elapsed time from increasing forever after parsing finishes.
    |--------------------------------------------------------------------------
    */

    if ($batch->started_at) {
        $elapsedUntil =
            $batch->completed_at
            ?? now();

        $elapsedSeconds = max(
            0,
            $batch->started_at
                ->diffInSeconds(
                    $elapsedUntil
                )
        );
    } else {
        $elapsedSeconds = 0;
    }

    /*
    |--------------------------------------------------------------------------
    | Average Parsing Time Per Resume
    |--------------------------------------------------------------------------
    */

    $averageSecondsPerResume = (
        $processedResumes > 0
        && $elapsedSeconds > 0
    )
        ? round(
            $elapsedSeconds
            / $processedResumes,
            2
        )
        : null;

    /*
    |--------------------------------------------------------------------------
    | Estimated Remaining Time
    |--------------------------------------------------------------------------
    |
    | Estimate is useful only while resumes remain to be processed.
    |--------------------------------------------------------------------------
    */

    $estimatedRemainingSeconds = (
        $averageSecondsPerResume !== null
        && $remainingResumes > 0
    )
        ? (int) round(
            $remainingResumes
            * $averageSecondsPerResume
        )
        : (
            $remainingResumes === 0
                ? 0
                : null
        );

    /*
    |--------------------------------------------------------------------------
    | Estimated Completion Time
    |--------------------------------------------------------------------------
    */

    if (
        $estimatedRemainingSeconds !== null
        && $remainingResumes > 0
    ) {
        $estimatedCompletionAt =
            now()
                ->addSeconds(
                    $estimatedRemainingSeconds
                )
                ->toISOString();
    } elseif (
        $processedResumes > 0
        && $remainingResumes === 0
    ) {
        $estimatedCompletionAt =
            $batch->completed_at
                ?->toISOString();
    } else {
        $estimatedCompletionAt = null;
    }

    return response()->json(
        data_res(
            200,
            'Resume import status fetched successfully.',
            [
                'batch_id' =>
                    $batch->id,

                'batch_uuid' =>
                    $batch->batch_uuid,

                'status' =>
                    $batch->status,

                'progress_percentage' =>
                    $progress,

                'progress' => [
                    /*
                    |--------------------------------------------------------------------------
                    | Overall Selected / Expected Resumes
                    |--------------------------------------------------------------------------
                    */

                    'total_resumes' =>
                        $totalResumes,

                    /*
                    |--------------------------------------------------------------------------
                    | Actually Uploaded Files
                    |--------------------------------------------------------------------------
                    */

                    'uploaded_resumes' =>
                        $uploadedResumes,

                    /*
                    |--------------------------------------------------------------------------
                    | Parsing Progress
                    |--------------------------------------------------------------------------
                    */

                    'processed_resumes' =>
                        $processedResumes,

                    'remaining_resumes' =>
                        $remainingResumes,

                    /*
                    |--------------------------------------------------------------------------
                    | Chunk Upload State
                    |--------------------------------------------------------------------------
                    */

                    'upload_completed' =>
                        $uploadCompleted,

                    /*
                    |--------------------------------------------------------------------------
                    | Timing
                    |--------------------------------------------------------------------------
                    */

                    'elapsed_seconds' =>
                        $elapsedSeconds,

                    'elapsed_time' =>
                        $this->formatDuration(
                            $elapsedSeconds
                        ),

                    'average_seconds_per_resume' =>
                        $averageSecondsPerResume,

                    'estimated_remaining_seconds' =>
                        $estimatedRemainingSeconds,

                    'estimated_remaining_time' =>
                        $estimatedRemainingSeconds !== null
                            ? $this->formatDuration(
                                $estimatedRemainingSeconds
                            )
                            : null,

                    'estimated_completion_at' =>
                        $estimatedCompletionAt,
                ],

                'summary' =>
                    $this->summary(
                        $batch
                    ),

                /*
                |--------------------------------------------------------------------------
                | Skipped / Unreadable Resume Details
                |--------------------------------------------------------------------------
                |
                | Existing response keys are unchanged. This additional key lets the
                | frontend know exactly which uploaded resumes were skipped by the parser
                | and the reason stored in error_message.
                |
                */
                'skipped_files' =>
                    $this->skippedResumeFiles(
                        $batch->id
                    ),

                'started_at' =>
                    $batch->started_at,

                'completed_at' =>
                    $batch->completed_at,

                'upload_completed_at' =>
                    $batch->upload_completed_at,

                'save_started_at' =>
                    $batch->save_started_at,

                'save_completed_at' =>
                    $batch->save_completed_at,

                'failure_message' =>
                    $batch->failure_message,
            ]
        ),
        200
    );
}

private function formatDuration(
    ?int $seconds
): ?string {
    if ($seconds === null) {
        return null;
    }

    $seconds = max(0, $seconds);

    $hours = intdiv($seconds, 3600);
    $minutes = intdiv(
        $seconds % 3600,
        60
    );
    $remainingSeconds = $seconds % 60;

    $parts = [];

    if ($hours > 0) {
        $parts[] = $hours . ' hr';
    }

    if ($minutes > 0) {
        $parts[] = $minutes . ' min';
    }

    if (
        $remainingSeconds > 0
        || $parts === []
    ) {
        $parts[] =
            $remainingSeconds . ' sec';
    }

    return implode(' ', $parts);
}

    public function index(Request $request, int $batchId)
    {
        $batch = $this->ownedBatch($request, $batchId);

        if (! $batch) {
            return response()->json(
                data_res(
                    404,
                    'Resume import batch not found.',
                    null
                ),
                404
            );
        }

        $validator = Validator::make($request->all(), [
            'tab' =>
                'nullable|in:to_be_added,needs_attention,error,skipped,existing,duplicate,saved,all',
            'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json(
                data_res(
                    422,
                    Config::get('api_messages.invalid'),
                    $validator->errors()
                ),
                422
            );
        }

        /*
         * While parsing is running, each parse job is responsible for classifying
         * its own item. Avoid repeatedly scanning all items on every listing poll.
         *
         * Once parsing has finished, synchronization remains available to keep
         * edited/older records correctly classified.
         */
        if (! in_array($batch->status, ['processing'], true)) {
            // PERFORMANCE (2000 resumes): parsing jobs already classify items.
            // Final existing-candidate protection is handled again inside saveItem().
            // $this->synchronizeBatchClassifications($batch);
            $batch->refresh();
        }

        // Correct only unsaved items incorrectly marked saved before saving began.
        $this->restoreUnsavedParsedItems($batch);
        $batch->refresh();

        $query = ResumeImportItem::query()
            ->where('batch_id', $batch->id);

        $tab = $request->get('tab', 'to_be_added');

        match ($tab) {
            'to_be_added' => $query
                ->where('classification', 'new')
                ->where('parse_status', 'ready'),

            'needs_attention' => $query
                ->where('classification', 'needs_attention')
                ->where('parse_status', 'ready'),

            'error' => $query
                ->where('classification', 'error')
                ->where('parse_status', 'error'),

            'skipped' => $query
                ->where('parse_status', 'skipped'),

            'existing' => $query
                ->where('classification', 'existing')
                ->where('parse_status', 'existing'),

            'duplicate' => $query
                ->where('classification', 'duplicate')
                ->where('parse_status', 'duplicate'),

            'saved' => $query
                ->where('parse_status', 'saved'),

            default => null,
        };

        if ($request->filled('search')) {
            $search = trim($request->search);

            $query->where(function ($q) use ($search) {
                $q->where(
                    'original_file_name',
                    'like',
                    "%{$search}%"
                )
                    ->orWhere(
                        'candidate_email',
                        'like',
                        "%{$search}%"
                    )
                    ->orWhere(
                        'candidate_mobile',
                        'like',
                        "%{$search}%"
                    )
                    ->orWhereRaw(
                        "JSON_UNQUOTE(JSON_EXTRACT(parsed_data, '$.candidate.full_name')) LIKE ?",
                        ["%{$search}%"]
                    );
            });
        }

        $items = $query
            ->latest('id')
            ->paginate(
                $request->integer('per_page', 20)
            );

        $items->getCollection()->transform(
            fn (ResumeImportItem $item) =>
                $this->formatItem($item)
        );

        return response()->json(
            data_res(
                200,
                'Resume import items fetched successfully.',
                [
                    'batch' => [
                        'id' => $batch->id,
                        'batch_uuid' => $batch->batch_uuid,
                        'status' => $batch->status,
                    ],
                    'summary' => $this->summary($batch),
                    'active_tab' => $tab,
                    'items' => $items,
                ]
            ),
            200
        );
    }

    public function show(
        Request $request,
        int $batchId,
        int $itemId
    ) {
        $item = $this->ownedItem(
            $request,
            $batchId,
            $itemId
        );

        if (! $item) {
            return response()->json(
                data_res(
                    404,
                    'Resume import item not found.',
                    null
                ),
                404
            );
        }

        return response()->json(
            data_res(
                200,
                'Resume import item fetched successfully.',
                $this->formatItem($item, true)
            ),
            200
        );
    }

    // public function update(
    //     Request $request,
    //     int $batchId,
    //     int $itemId
    // ) {
    //     $item = $this->ownedItem(
    //         $request,
    //         $batchId,
    //         $itemId
    //     );

    //     if (! $item) {
    //         return response()->json(
    //             data_res(
    //                 404,
    //                 'Resume import item not found.',
    //                 null
    //             ),
    //             404
    //         );
    //     }

    //     if ($item->parse_status === 'saved') {
    //         return response()->json(
    //             data_res(
    //                 422,
    //                 'Saved resume import item cannot be edited.',
    //                 null
    //             ),
    //             422
    //         );
    //     }

    //     $validator = Validator::make(
    //         $request->all(),
    //         [
    //             'candidate' => 'required|array',
    //             'candidate.full_name' => 'required|string|max:150',
    //             'candidate.email' => 'required|email:rfc|max:255',
    //             'candidate.mobile_country_code' =>
    //                 'nullable|string|max:10',
    //             'candidate.mobile_number' => [
    //                 'required',
    //                 'digits:10',
    //                 'regex:/^[6-9][0-9]{9}$/',
    //             ],
    //             'candidate.current_location' =>
    //                 'nullable|string|max:255',
    //             'candidate.notice_period' =>
    //                 'nullable|string|max:100',
    //             'candidate.gender' =>
    //                 'nullable|string|max:50',
    //             'candidate.date_of_birth' =>
    //                 'nullable|date',
    //             'candidate.linkedin_profile' =>
    //                 'nullable|string|max:500',
    //             'candidate.current_ctc' =>
    //                 'nullable|numeric|min:0',
    //             'candidate.current_ctc_currency' =>
    //                 'nullable|string|max:20',
    //             'candidate.current_ctc_unit' =>
    //                 'nullable|string|max:20',
    //             'candidate.source' =>
    //                 'nullable|string|max:100',
    //             'candidate.current_job_status' =>
    //                 'nullable|string|max:100',
    //             'candidate.relocation_preference' =>
    //                 'nullable|string|max:100',
    //             'candidate.notes' =>
    //                 'nullable|string|max:5000',
    //             'candidate.status' =>
    //                 'nullable|in:draft,active,inactive',
    //             'professional_details' =>
    //                 'nullable|array',
    //             'professional_details.current_job_title' =>
    //                 'nullable|string|max:255',
    //             'professional_details.current_company' =>
    //                 'nullable|string|max:255',
    //             'professional_details.total_experience' =>
    //                 'nullable|numeric|min:0',
    //             'professional_details.relevant_experience' =>
    //                 'nullable|numeric|min:0',
    //             'professional_details.highest_education' =>
    //                 'nullable|string|max:255',
    //             'professional_details.expected_ctc' =>
    //                 'nullable|numeric|min:0',
    //             'professional_details.expected_ctc_currency' =>
    //                 'nullable|string|max:20',
    //             'professional_details.expected_ctc_unit' =>
    //                 'nullable|string|max:20',
    //             'professional_details.preferred_location' =>
    //                 'nullable|string|max:255',
    //             'skills' => 'nullable|array',
    //             'skills.*' => 'nullable|string|max:100',
    //             'tags' => 'nullable|array',
    //             'tags.*' => 'nullable|string|max:100',
    //             'summary' => 'nullable|string',
    //         ],
    //         [
    //             'candidate.full_name.required' =>
    //                 'Full name is required before adding this candidate.',
    //             'candidate.email.required' =>
    //                 'Email is required before adding this candidate.',
    //             'candidate.email.email' =>
    //                 'Please enter a valid candidate email address.',
    //             'candidate.mobile_country_code.required' =>
    //                 'Mobile country code is required.',
    //             'candidate.mobile_number.required' =>
    //                 'Mobile number is required before adding this candidate.',
    //             'candidate.mobile_number.digits' =>
    //                 'Mobile number must contain exactly 10 digits.',
    //             'candidate.mobile_number.regex' =>
    //                 'Please enter a valid 10-digit Indian mobile number.',
    //         ]
    //     );

    //     if ($validator->fails()) {
    //         $currentParsedData = array_replace_recursive(
    //             $item->parsed_data ?? [],
    //             $request->all()
    //         );

    //         $item->update([
    //             'parsed_data' => $currentParsedData,
    //             'candidate_email' => strtolower(
    //                 trim(
    //                     (string) data_get(
    //                         $currentParsedData,
    //                         'candidate.email'
    //                     )
    //                 )
    //             ),
    //             'candidate_mobile' =>
    //                 $this->normalizeMobileNumber(
    //                     data_get(
    //                         $currentParsedData,
    //                         'candidate.mobile_number'
    //                     )
    //                 ),
    //             'classification' => 'error',
    //             'parse_status' => 'error',
    //             'existing_candidate_id' => null,
    //             'duplicate_item_id' => null,
    //             'error_message' =>
    //                 $this->validationErrorMessage(
    //                     $validator->errors()->toArray()
    //                 ),
    //         ]);

    //         $this->recountBatch($batchId);

    //         return response()->json(
    //             data_res(
    //                 201,
    //                 Config::get('api_messages.invalid'),
    //                 [
    //                     'validation_errors' =>
    //                         $validator->errors(),
    //                     'item' => $this->formatItem(
    //                         $item->fresh(),
    //                         true
    //                     ),
    //                 ]
    //             ),
    //             201
    //         );
    //     }

    //     $parsedData = array_replace_recursive(
    //         $item->parsed_data ?? [],
    //         $validator->validated()
    //     );

    //     $email = strtolower(
    //         trim(
    //             (string) data_get(
    //                 $parsedData,
    //                 'candidate.email'
    //             )
    //         )
    //     );

    //     $mobile = $this->normalizeMobileNumber(
    //         data_get(
    //             $parsedData,
    //             'candidate.mobile_number'
    //         )
    //     );

    //     $item->update([
    //         'parsed_data' => $parsedData,
    //         'candidate_email' => $email,
    //         'candidate_mobile' => $mobile,
    //     ]);

    //     $this->classifyItem($item->fresh());
    //     $this->recountBatch($batchId);

    //     $freshItem = $item->fresh();
    //     $classification = $freshItem->classification;

    //     $message = match ($classification) {
    //         'new' =>
    //             'Candidate details updated successfully. Resume is now ready to be added.',

    //         'existing' =>
    //             'Candidate details updated, but this candidate already exists in ATS.',

    //         'duplicate' =>
    //             'Candidate details updated, but the same email or mobile number was already imported.',

    //         default =>
    //             'Parsed candidate data updated successfully.',
    //     };

    //     return response()->json(
    //         data_res(
    //             200,
    //             $message,
    //             [
    //                 'moved_to' => match ($classification) {
    //                     'new' => 'to_be_added',
    //                     'existing' => 'existing',
    //                     'duplicate' => 'duplicate',
    //                     default => 'error',
    //                 },
    //                 'item' => $this->formatItem(
    //                     $freshItem,
    //                     true
    //                 ),
    //                 'summary' => $this->summary(
    //                     ResumeImportBatch::query()
    //                         ->findOrFail($batchId)
    //                 ),
    //             ]
    //         ),
    //         200
    //     );
    // }
    public function update(
    Request $request,
    int $batchId,
    int $itemId
) {
    $item = $this->ownedItem(
        $request,
        $batchId,
        $itemId
    );

    if (! $item) {
        return response()->json(
            data_res(
                404,
                'Resume import item not found.',
                null
            ),
            404
        );
    }

    if ($item->parse_status === 'saved') {
        return response()->json(
            data_res(
                422,
                'Saved resume import item cannot be edited.',
                null
            ),
            422
        );
    }

    // if ($item->parse_status === 'skipped'
    //     && $item->error_message === 'This candidate already exists on Workassist.') {
    //     return response()->json(
    //         data_res(422, 'This candidate already exists on Workassist.', null),
    //         422
    //     );
    // }

    // Normalize submitted experience field aliases to the same canonical
    // fields used by CandidateController validation and bulk classification.
    // A numeric zero is a valid experience value.
    $requestData = $request->all();
    $originalExperienceData = $requestData;
    $experienceSources = [
        'total_experience' => [
            'professional_details.total_experience',
            'professional_details.total_experience_year',
            'professional_details.experience_year',
            'candidate.total_experience',
            'candidate.total_experience_year',
            'candidate.experience_year',
            'total_experience',
            'total_experience_year',
            'experience_year',
        ],
        'total_experience_month' => [
            'professional_details.total_experience_month',
            'professional_details.experience_month',
            'candidate.total_experience_month',
            'candidate.experience_month',
            'total_experience_month',
            'experience_month',
        ],
    ];

    foreach ($experienceSources as $field => $sources) {
        foreach ($sources as $source) {
            $value = data_get($requestData, $source);
            if ($value !== null && $value !== '') {
                data_set($requestData, 'professional_details.' . $field, $value);
                break;
            }
        }
    }

    // If only months were supplied, the years component is zero.
    $years = data_get($requestData, 'professional_details.total_experience');
    foreach (['total_experience', 'relevant_experience'] as $field) {
        foreach ([$field, $field . '_year', $field . '_month'] as $key) {
            $sources = ['professional_details.' . $key, 'candidate.' . $key, $key];
            if ($field === 'total_experience' && $key !== $field) {
                $alias = $key === $field . '_year' ? 'experience_year' : 'experience_month';
                $sources = array_merge($sources, ['professional_details.' . $alias, 'candidate.' . $alias, $alias]);
            }
            foreach ($sources as $source) {
                $value = data_get($originalExperienceData, $source);
                if ($value !== null && $value !== '') {
                    data_set($requestData, 'professional_details.' . $key, $value);
                    break;
                }
            }
        }
    }
    $months = data_get($requestData, 'professional_details.total_experience_month');
    if (($years === null || $years === '') && $months !== null && $months !== '') {
        data_set($requestData, 'professional_details.total_experience', 0);
    }

    $validator = Validator::make(
        $requestData,
        [
            'candidate' => 'required|array',
           'candidate.full_name' => 'nullable|string|max:150|regex:/^[\p{L}\p{M} .\'\-]+$/u',
'candidate.email' => 'nullable|email|max:255|regex:/@[^@\s]+\.(?!www$)[a-z]{2,63}$/iD',
'candidate.mobile_country_code' => 'nullable|string|max:10',
'candidate.mobile_number' => 'nullable|string|digits:10',
            'candidate.current_location' => 'nullable|string|max:255',
            'candidate.notice_period' => 'nullable|string|max:100',
            'candidate.current_ctc' => 'nullable|numeric|min:0',
            'candidate.current_ctc_currency' => 'nullable|string|max:20',
            'candidate.current_ctc_unit' => 'nullable|string|max:20',
            'candidate.gender' => 'required|string|max:50',
           'candidate.date_of_birth' => 'required|date|before:today',
            'candidate.linkedin_profile' => 'nullable|string|max:500',
            'candidate.source' => 'required|string|max:100',
            'candidate.current_job_status' => 'nullable|string|max:100',
            'candidate.relocation_preference' => 'nullable|string|max:100',
            'candidate.notes' => 'nullable|string|max:500',
            'candidate.status' => 'nullable|in:draft,active,inactive',
            'professional_details' => 'nullable|array',
            'professional_details.current_job_title' => 'nullable|string|max:255',
            'professional_details.current_company' => 'nullable|string|max:255',
            'professional_details.total_experience' => 'nullable|numeric|min:0',
            'professional_details.relevant_experience' => 'nullable|numeric|min:0',
            'professional_details.total_experience_month' => 'nullable|integer|min:0|max:12',
            'professional_details.relevant_experience_month' => 'nullable|integer|min:0|max:12',
            'professional_details.total_experience_year' => 'nullable|integer|min:0',
            'professional_details.relevant_experience_year' => 'nullable|integer|min:0',
            'professional_details.highest_education' => 'nullable|string|max:255',
            'professional_details.expected_ctc' => 'nullable|numeric|min:0',
            'professional_details.expected_ctc_currency' => 'nullable|string|max:20',
            'professional_details.expected_ctc_unit' => 'nullable|string|max:20',
            'professional_details.preferred_location' => 'nullable|string|max:255',
            'professional_details.variable_pay' =>
    'nullable|numeric|min:0',

'professional_details.compensation_benefits' =>
    'nullable|array',

'professional_details.compensation_benefits.*' => [
    'required',
    'integer',
    'distinct',
    \Illuminate\Validation\Rule::exists(
        'ats_master_entities',
        'id'
    )->where('type', 'compensation_benefits'),
],

'professional_details.other_benefits' =>
    'nullable|string',

'professional_details.performance_ratings' =>
    'nullable|array|max:3',

'professional_details.performance_ratings.*' =>
    'required|array:year,rating',

'professional_details.performance_ratings.*.year' =>
    'required|integer|min:1900|max:' . now()->year . '|distinct',

'professional_details.performance_ratings.*.rating' =>
    'required|numeric|min:0|max:5',

'professional_details.reason_for_job_change' =>
    'nullable|string',

'previous_experiences' =>
    'sometimes|array',

'previous_experiences.*' =>
    'required|array:id,company_name,job_title,experience,experience_year,experience_month',

'previous_experiences.*.id' =>
    'nullable|integer|min:1',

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
            'skills' => 'nullable|array',
            'skills.*' => 'required|string|max:100|distinct:ignore_case',
            'tags' => 'nullable|array',
            'tags.*' => 'string|max:100',
            'summary' => 'nullable|string',
        ]
    );

    if ($validator->fails()) {
        $currentParsedData = array_replace_recursive(
            $item->parsed_data ?? [],
            $requestData
        );
        foreach ([
    'professional_details.compensation_benefits',
    'professional_details.performance_ratings',
    'previous_experiences',
] as $path) {
    if (\Illuminate\Support\Arr::has($requestData, $path)) {
        data_set(
            $currentParsedData,
            $path,
            data_get($requestData, $path)
        );
    }
}

        $attentionFields =
            $this->requiredAttentionFields(
                $currentParsedData
            );

        $currentParsedData['needs_attention'] = true;
        $currentParsedData['attention_fields'] = $attentionFields;

        $item->update([
            'parsed_data' => $currentParsedData,

            'candidate_email' => strtolower(
                trim(
                    (string) data_get(
                        $currentParsedData,
                        'candidate.email'
                    )
                )
            ),

            'candidate_mobile' =>
                $this->normalizeMobileNumber(
                    data_get(
                        $currentParsedData,
                        'candidate.mobile_number'
                    )
                ),

            'classification' => 'needs_attention',
            'parse_status' => 'ready',
            'existing_candidate_id' => null,
            'duplicate_item_id' => null,

            'error_message' =>
                $this->validationErrorMessage(
                    $validator->errors()->toArray()
                ),
        ]);

        $this->recountBatch($batchId);

        return response()->json(
            data_res(
                422,
                Config::get('api_messages.invalid'),
                [
                    'validation_errors' =>
                        $validator->errors(),

                    'item' => $this->formatItem(
                        $item->fresh(),
                        true
                    ),
                ]
            ),
            422
        );
    }

    $validatedData = $validator->validated();
if (array_key_exists('previous_experiences', $validatedData)) {
    foreach ($validatedData['previous_experiences'] as &$previous) {

        $experience = $previous['experience'] ?? null;

        if (isset($previous['experience_year'])) {
            $experience = round(
                (int) $previous['experience_year']
                + (int) ($previous['experience_month'] ?? 0) / 12,
                2
            );
        } elseif (
            isset($previous['experience_month'])
            && (
                $experience === null
                || floor((float) $experience) === (float) $experience
            )
        ) {
            $experience = round(
                (float) $experience
                + (int) $previous['experience_month'] / 12,
                2
            );
        }

        if ($experience !== null) {
            $previous['experience'] = $experience;

            $months = (int) round(
                (float) $experience * 12
            );

            $previous['experience_year'] = intdiv($months, 12);
            $previous['experience_month'] = $months % 12;
        }
    }

    unset($previous);
}
    // Convert split experience once, after validation and before merging old parsed data.
    foreach (['total_experience', 'relevant_experience'] as $field) {
        $prefix = 'professional_details.' . $field;
        $year = data_get($validatedData, $prefix . '_year');
        $month = data_get($validatedData, $prefix . '_month');
        $decimal = data_get($validatedData, $prefix);
        if ($year !== null && $year !== '') {
            $decimal = round((int) $year + (int) $month / 12, 2);
        } elseif ($month !== null && $month !== '' && ($decimal === null || $decimal === '' || floor((float) $decimal) === (float) $decimal)) {
            $decimal = round((float) $decimal + (int) $month / 12, 2);
        } elseif ($decimal === null || $decimal === '') {
            continue;
        }
        data_set($validatedData, $prefix, $decimal);
        // Keep parser year/month metadata synchronized with the canonical decimal.
        $totalMonths = (int) round((float) $decimal * 12);
        data_set($validatedData, $prefix . '_year', intdiv($totalMonths, 12));
        data_set($validatedData, $prefix . '_month', $totalMonths % 12);
    }

    /*
    |--------------------------------------------------------------------------
    | Default Mobile Country Code
    |--------------------------------------------------------------------------
    |
    | mobile_country_code is nullable/optional.
    | If it is not sent or comes blank in request, use +91 by default.
    |
    */

    if (
        ! isset(
            $validatedData['candidate']['mobile_country_code']
        )
        ||
        blank(
            $validatedData['candidate']['mobile_country_code']
        )
    ) {
        $validatedData['candidate']['mobile_country_code'] = '+91';
    }

$parsedData = array_replace_recursive(
    $item->parsed_data ?? [],
    $validatedData
);
foreach ([
    'professional_details.compensation_benefits',
    'professional_details.performance_ratings',
    'previous_experiences',
] as $path) {
    if (\Illuminate\Support\Arr::has($validatedData, $path)) {
        data_set(
            $parsedData,
            $path,
            data_get($validatedData, $path)
        );
    }
}

// Replace submitted skills completely instead of merging old indexes.
if (array_key_exists('skills', $validatedData)) {
    $parsedData['skills'] = array_values(
        $validatedData['skills']
    );
}

    $email = strtolower(
        trim(
            (string) data_get(
                $parsedData,
                'candidate.email'
            )
        )
    );

    $mobile = $this->normalizeMobileNumber(
        data_get(
            $parsedData,
            'candidate.mobile_number'
        )
    );

    $item->update([
        'parsed_data' => $parsedData,
        'candidate_email' => $email,
        'candidate_mobile' => $mobile,
    ]);

    $this->classifyItem($item->fresh());
    $this->recountBatch($batchId);

    $freshItem = $item->fresh();
    $classification = $freshItem->classification;

    /*
     * Editing may be syntactically valid while mandatory candidate details
     * are still missing. Return field-level feedback without marking Ready.
     */
    if ($classification === 'needs_attention') {
        $attentionFields = $this->requiredAttentionFields(
            (array) ($freshItem->parsed_data ?? [])
        );

        $fieldLabels = [
            'full_name' => 'Full name',
            'email' => 'Valid email',
            'mobile_number' => 'Valid 10-digit mobile number',
            'current_location' => 'Current location',
            'notice_period' => 'Notice period',
            'gender' => 'Gender',
            'date_of_birth' => 'Date of birth',
            'current_ctc' => 'Current CTC',
            'current_job_title' => 'Current job title',
            'current_company' => 'Current company',
            'total_experience' => 'Total experience',
            'source' => 'Source',
            'skills' => 'At least 5 unique skills',
        ];

        $validationErrors = [];
        foreach ($attentionFields as $field) {
            $validationErrors[$field] = [
                ($fieldLabels[$field] ?? ucfirst(str_replace('_', ' ', $field)))
                . ' is required before this resume can be marked Ready.',
            ];
        }

        return response()->json(
            data_res(
                422,
                'Candidate details saved, but required fields need attention.',
                [
                    'validation_errors' => $validationErrors,
                    'item' => $this->formatItem($freshItem, true),
                    'summary' => $this->summary(
                        ResumeImportBatch::query()->findOrFail($batchId)
                    ),
                ]
            ),
            422
        );
    }

    $message = match ($classification) {
        'new' =>
            'Candidate details updated successfully. Resume is now ready to be added.',

        'needs_attention' =>
            'Candidate details were updated, but required fields still need attention.',

        'existing' =>
            'Candidate details updated, but this candidate already exists in ATS.',

        'duplicate' =>
            'Candidate details updated, but the same email or mobile number was already imported.',

        default =>
            'Parsed candidate data updated successfully.',
    };

    return response()->json(
        data_res(
            200,
            $message,
            [
                'moved_to' => match ($classification) {
                    'new' => 'to_be_added',
                    'needs_attention' => 'needs_attention',
                    'existing' => 'existing',
                    'duplicate' => 'duplicate',
                    default => 'error',
                },

                'item' => $this->formatItem(
                    $freshItem,
                    true
                ),

                'summary' => $this->summary(
                    ResumeImportBatch::query()
                        ->findOrFail($batchId)
                ),
            ]
        ),
        200
    );
}

    private function requiredAttentionFields(
        array $parsedData
    ): array {
        return CandidateBulkFieldRules::missingFields($parsedData);
    }

    private function normalizeMobileNumber(
        mixed $mobileNumber
    ): string {
        $mobileNumber = preg_replace(
            '/\D+/',
            '',
            (string) $mobileNumber
        );

        if (! is_string($mobileNumber)) {
            return '';
        }

        if (
            strlen($mobileNumber) === 12 &&
            str_starts_with($mobileNumber, '91')
        ) {
            return substr($mobileNumber, 2);
        }

        return $mobileNumber;
    }

    private function validationErrorMessage(
        array $errors
    ): string {
        return collect($errors)
            ->flatten()
            ->filter()
            ->unique()
            ->implode(' ');
    }

    public function destroy(
        Request $request,
        int $batchId,
        int $itemId
    ) {
        $item = $this->ownedItem(
            $request,
            $batchId,
            $itemId
        );

        if (! $item) {
            return response()->json(
                data_res(
                    404,
                    'Resume import item not found.',
                    null
                ),
                404
            );
        }

        if ($item->parse_status === 'saved') {
            return response()->json(
                data_res(
                    422,
                    'Saved resume import item cannot be removed from import.',
                    null
                ),
                422
            );
        }

        Storage::disk('public')->delete(
            $item->stored_file_path
        );

        $item->delete();

        $this->recountBatch($batchId);

        return response()->json(
            data_res(
                200,
                'Resume removed from import successfully.',
                [
                    'item_id' => $itemId,
                ]
            ),
            200
        );
    }


    /*
    |--------------------------------------------------------------------------
    | LARGE IMPORT - START ONE LOGICAL BATCH (MAX 5000)
    |--------------------------------------------------------------------------
    |
    | Existing upload() remains unchanged. This flow is additive and lets the
    | frontend select up to 5000 files while physically uploading 250-500 per
    | HTTP request into the same batch.
    */
    public function startLargeImport(Request $request)
    {
        try {
            $validator = Validator::make(
                $request->all(),
                [
                    'total_resumes' => 'required|integer|min:1|max:5000',
                ]
            );

            if ($validator->fails()) {
                return response()->json(
                    data_res(
                        422,
                        Config::get('api_messages.invalid'),
                        $validator->errors()
                    ),
                    422
                );
            }

            $user = $request->user();

            if (! $user) {
                return response()->json(
                    data_res(401, 'Unauthenticated.', null),
                    401
                );
            }

            $organizationId = (int) ($user->organization_id ?? 1);

            $lock = Cache::lock(
                sprintf(
                    'resume-import-large-start:%d:%d',
                    $organizationId,
                    (int) $user->id
                ),
                60
            );

            if (! $lock->get()) {
                return response()->json(
                    data_res(
                        422,
                        'Another resume import request is already being processed. Please wait.',
                        null
                    ),
                    422
                );
            }

            try {
                $cleanup = app(ResumeImportQueueCleanupService::class);
                $cleanup->clearFailedQueueHistory();
                $cleanup->cleanupPreviousTerminalBatches($organizationId, (int) $user->id);

                $activeBatch = ResumeImportBatch::query()
                    ->where('organization_id', $organizationId)
                    ->where('created_by', $user->id)
                    ->whereIn('status', ['processing', 'parsed', 'saving', 'failed'])
                    ->latest('id')
                    ->first();

                if ($activeBatch) {
                    return response()->json(
                        data_res(
                            422,
                            'A resume import batch is already in progress. Please wait for it to complete.',
                            [
                                'active_batch' => [
                                    'batch_id' => $activeBatch->id,
                                    'batch_uuid' => $activeBatch->batch_uuid,
                                    'status' => $activeBatch->status,
                                    'total_resumes' => (int) (
                                        $activeBatch->expected_resumes
                                        ?? $activeBatch->total_resumes
                                    ),
                                    'processed_resumes' => (int) $activeBatch->processed_resumes,
                                    'status_api' => '/api/candidates/resume-imports/' . $activeBatch->id . '/status',
                                    'listing_api' => '/api/candidates/resume-imports/' . $activeBatch->id,
                                ],
                            ]
                        ),
                        422
                    );
                }

                $batch = ResumeImportBatch::create([
                    'organization_id' => $organizationId,
                    'created_by' => $user->id,
                    'batch_uuid' => (string) Str::uuid(),
                    'status' => 'processing',
                    'total_resumes' => 0,
                    'expected_resumes' => (int) $request->total_resumes,
                    'processed_resumes' => 0,
                    'ready_resumes' => 0,
                    'error_resumes' => 0,
                    'existing_resumes' => 0,
                    'duplicate_resumes' => 0,
                    'skipped_resumes' => 0,
                    'saved_resumes' => 0,
                    'started_at' => now(),
                    'completed_at' => null,
                    'upload_completed_at' => null,
                ]);

                return response()->json(
                    data_res(
                        201,
                        'Resume import batch created successfully.',
                        [
                            'batch_id' => $batch->id,
                            'batch_uuid' => $batch->batch_uuid,
                            'status' => $batch->status,
                            'requested_resumes' => (int) $request->total_resumes,
                            'max_resumes' => 5000,
                            'recommended_chunk_size' => 50,
                            'maximum_chunk_size' => 100,
                            'upload_chunk_api' => '/api/candidates/resume-imports/' . $batch->id . '/upload-chunk',
                            'complete_upload_api' => '/api/candidates/resume-imports/' . $batch->id . '/complete-upload',
                            'status_api' => '/api/candidates/resume-imports/' . $batch->id . '/status',
                            'listing_api' => '/api/candidates/resume-imports/' . $batch->id,
                        ]
                    ),
                    201
                );
            } finally {
                $lock->release();
            }
        } catch (Throwable $e) {
            Log::error('Large resume import start error: ' . $e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

    public function uploadChunk(Request $request, int $batchId)
    {
        try {
            $batch = $this->ownedBatch($request, $batchId);

            if (! $batch) {
                return response()->json(
                    data_res(404, 'Resume import batch not found.', null),
                    404
                );
            }

            if (in_array($batch->status, ['saving', 'completed'], true)) {
                return response()->json(
                    data_res(
                        422,
                        'Resume files cannot be added to this batch in its current state.',
                        [
                            'batch_id' => $batch->id,
                            'status' => $batch->status,
                        ]
                    ),
                    422
                );
            }

            $validator = Validator::make(
                $request->all(),
                [
                    'resumes' => 'required|array|min:1|max:100',
                    'resumes.*' => 'required|file|mimes:pdf,doc,docx|max:5120',
                ],
                [
                    'resumes.required' => 'At least one resume file is required.',
                    'resumes.array' => 'Resumes must be uploaded as an array.',
                    'resumes.*.file' => 'Each uploaded resume must be a valid file.',
                    'resumes.*.mimes' => 'Resume must be a PDF, DOC, or DOCX file.',
                    'resumes.*.max' => 'Each resume file must not exceed 5 MB.',
                ]
            );

            if ($validator->fails()) {
                return response()->json(
                    data_res(
                        422,
                        Config::get('api_messages.invalid'),
                        $validator->errors()
                    ),
                    422
                );
            }

            $lock = Cache::lock(
                'resume-import-large-upload:' . $batch->id,
                300
            );

            if (! $lock->get()) {
                return response()->json(
                    data_res(
                        422,
                        'Another chunk for this resume import is already being uploaded. Please wait.',
                        null
                    ),
                    422
                );
            }

            try {
                $files = $request->file('resumes', []);

                $existingCount = ResumeImportItem::query()
                    ->where('batch_id', $batch->id)
                    ->count();

                $maximumAllowed = (int) (
                    $batch->expected_resumes
                    ?? 5000
                );

                $maximumAllowed = min(
                    5000,
                    max(1, $maximumAllowed)
                );

                $organizationId = (int) $batch->organization_id;
                $failedFiles = 0;
                $duplicateFiles = 0;
                $rows = [];
                $now = now();

                /*
                |--------------------------------------------------------------------------
                | Existing Exact Resume Files In This Batch
                |--------------------------------------------------------------------------
                |
                | Skip only exact same file hashes already present in this logical batch.
                | Previous batches are intentionally not checked here so the normal
                | existing-candidate update behavior remains unchanged.
                |--------------------------------------------------------------------------
                */

                $existingHashes = ResumeImportItem::query()
                    ->where('batch_id', $batch->id)
                    ->whereNotNull('file_hash')
                    ->pluck('file_hash')
                    ->filter()
                    ->mapWithKeys(
                        static function ($existingHash) {
                            $normalizedHash = strtolower(
                                trim((string) $existingHash)
                            );

                            return $normalizedHash !== ''
                                ? [$normalizedHash => true]
                                : [];
                        }
                    )
                    ->all();

                $chunkHashes = [];

                foreach ($files as $file) {
                    $realPath = $file->getRealPath();

                    if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
                        $failedFiles++;
                        continue;
                    }

                    $hash = hash_file('sha256', $realPath);

                    if (! is_string($hash) || $hash === '') {
                        $failedFiles++;
                        continue;
                    }

                    $hash = strtolower(trim($hash));

                    if (
                        isset($existingHashes[$hash])
                        || isset($chunkHashes[$hash])
                    ) {
                        $duplicateFiles++;
                        continue;
                    }

                    $chunkHashes[$hash] = true;

                    $storedPath = $file->store(
                        'candidate-resume-imports/' . $organizationId . '/' . $batch->batch_uuid,
                        'public'
                    );

                    if (! $storedPath) {
                        $failedFiles++;
                        continue;
                    }

                    $rows[] = [
                        'batch_id' => $batch->id,
                        'organization_id' => $organizationId,
                        'created_by' => $batch->created_by,
                        'original_file_name' => $file->getClientOriginalName(),
                        'stored_file_path' => $storedPath,
                        'file_hash' => $hash,
                        'file_type' => strtolower($file->getClientOriginalExtension()),
                        'file_size' => $file->getSize(),
                        'parse_status' => 'pending',
                        'classification' => 'new',
                        'duplicate_item_id' => null,
                        'error_message' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($existingCount + count($rows) > $maximumAllowed) {
                    return response()->json(
                        data_res(
                            422,
                            'Uploaded resume count exceeds the expected batch size.',
                            [
                                'already_uploaded' => $existingCount,
                                'incoming_files' => count($files),
                                'incoming_unique_files' => count($rows),
                                'duplicate_files' => $duplicateFiles,
                                'expected_resumes' => $maximumAllowed,
                            ]
                        ),
                        422
                    );
                }

                if ($rows === [] && $duplicateFiles === 0) {
                    return response()->json(
                        data_res(
                            422,
                            'No valid resume file could be queued for processing.',
                            [
                                'failed_files' => $failedFiles,
                                'duplicate_files' => $duplicateFiles,
                                'queued_resumes' => 0,
                            ]
                        ),
                        422
                    );
                }

                $maxIdBefore = (int) (
                    ResumeImportItem::query()
                        ->where('batch_id', $batch->id)
                        ->max('id') ?? 0
                );

                foreach (array_chunk($rows, 250) as $insertRows) {
                    ResumeImportItem::query()->insertOrIgnore($insertRows);
                }

                $newItemIds = ResumeImportItem::query()
                    ->where('batch_id', $batch->id)
                    ->where('id', '>', $maxIdBefore)
                    ->orderBy('id')
                    ->pluck('id');

                foreach ($newItemIds as $itemId) {
                    ParseResumeImportItemJob::dispatch((int) $itemId);
                }

                $actualItemsCount = ResumeImportItem::query()
                    ->where('batch_id', $batch->id)
                    ->count();

                $batch->update([
                    'status' => 'processing',
                    'total_resumes' => $actualItemsCount,
                    'completed_at' => null,
                ]);

                return response()->json(
                    data_res(
                        202,
                        'Resume chunk uploaded and AI parsing started successfully.',
                        [
                            'batch_id' => $batch->id,
                            'batch_uuid' => $batch->batch_uuid,
                            'status' => 'processing',
                            'uploaded_this_request' => count($rows),
                            'failed_files' => $failedFiles,
                            'duplicate_files' => $duplicateFiles,
                            'queued_resumes' => $newItemIds->count(),
                            'total_uploaded' => $actualItemsCount,
                            'remaining_capacity' => max(
                                0,
                                ((int) ($batch->expected_resumes ?? 5000))
                                - $actualItemsCount
                            ),
                            'status_api' => '/api/candidates/resume-imports/' . $batch->id . '/status',
                            'listing_api' => '/api/candidates/resume-imports/' . $batch->id,
                        ]
                    ),
                    202
                );
            } finally {
                $lock->release();
            }
        } catch (Throwable $e) {
            Log::error('Resume chunk upload error: ' . $e->getMessage(), [
                'batch_id' => $batchId,
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

    public function completeLargeImport(Request $request, int $batchId)
    {
        try {
            $batch = $this->ownedBatch($request, $batchId);

            if (! $batch) {
                return response()->json(
                    data_res(404, 'Resume import batch not found.', null),
                    404
                );
            }

            $query = ResumeImportItem::query()
                ->where('batch_id', $batch->id);

            $totalItems = (clone $query)->count();
            $pendingItems = (clone $query)
                ->whereIn('parse_status', ['pending', 'processing'])
                ->count();

            if ($totalItems === 0) {
                return response()->json(
                    data_res(422, 'No resumes were uploaded in this batch.', null),
                    422
                );
            }

            $batch->update([
                'expected_resumes' => $totalItems,
                'upload_completed_at' =>
                    $batch->upload_completed_at ?? now(),
            ]);

            $this->recountBatch($batch->id);
            $batch->refresh();

            if ($pendingItems > 0) {
                return response()->json(
                    data_res(
                        202,
                        'Resume upload is complete. AI parsing is still in progress.',
                        [
                            'batch_id' => $batch->id,
                            'status' => $batch->status,
                            'total_resumes' => $totalItems,
                            'remaining_parsing' => $pendingItems,
                            'summary' => $this->summary($batch),
                            'status_api' => '/api/candidates/resume-imports/' . $batch->id . '/status',
                            'listing_api' => '/api/candidates/resume-imports/' . $batch->id,
                        ]
                    ),
                    202
                );
            }

            return response()->json(
                data_res(
                    200,
                    'Resume upload and AI parsing completed successfully.',
                    [
                        'batch_id' => $batch->id,
                        'status' => $batch->status,
                        'total_resumes' => $totalItems,
                        'summary' => $this->summary($batch),
                        'listing_api' => '/api/candidates/resume-imports/' . $batch->id,
                        'save_api' => '/api/candidates/resume-imports/' . $batch->id . '/save',
                    ]
                ),
                200
            );
        } catch (Throwable $e) {
            Log::error('Complete large resume import error: ' . $e->getMessage(), [
                'batch_id' => $batchId,
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

    public function save(
        Request $request,
        int $batchId
    ) {
        $batch = $this->ownedBatch(
            $request,
            $batchId
        );

        if (! $batch) {
            return response()->json(
                data_res(
                    404,
                    'Resume import batch not found.',
                    null
                ),
                404
            );
        }

        $validator = Validator::make(
            $request->all(),
            [
                'item_ids' =>
                    'nullable|array|min:1|max:5000',
                'item_ids.*' =>
                    'integer|distinct',
            ]
        );

        if ($validator->fails()) {
            return response()->json(
                data_res(
                    422,
                    Config::get('api_messages.invalid'),
                    $validator->errors()
                ),
                422
            );
        }

        if (
            in_array(
                $batch->status,
                ['saving'],
                true
            )
        ) {
            return response()->json(
                data_res(
                    202,
                    'Candidate save process is already running.',
                    [
                        'batch_id' => $batch->id,
                        'status' => $batch->status,
                    ]
                ),
                202
            );
        }

        $itemIds = collect(
            $request->input('item_ids', [])
        )
            ->map(
                fn ($id) => (int) $id
            )
            ->unique()
            ->values()
            ->all();

        /*
         * Re-check every item before dispatching the save job. This prevents
         * candidates already present in ats_candidates from being inserted again.
         */
        // PERFORMANCE (2000 resumes): avoid re-scanning/reclassifying the entire batch before save.
        // saveItem() performs the final existing-candidate lookup immediately before create/update.
        // $this->synchronizeBatchClassifications(
        //     $batch,
        //     $itemIds
        // );

        $batch->refresh();

        $saveableQuery = ResumeImportItem::query()
            ->where('batch_id', $batch->id)
            ->where('classification', 'new')
            ->where('parse_status', 'ready')
            ->when(
                $itemIds !== [],
                fn ($q) =>
                    $q->whereIn('id', $itemIds)
            );

        $saveable = (clone $saveableQuery)->count();

        if ($saveable === 0) {
            return response()->json(
                data_res(
                    422,
                    'No parsed candidates are ready to save.',
                    [
                        'summary' => $this->summary($batch),
                    ]
                ),
                422
            );
        }

        $batch->update([
            'status' => 'saving',
            'save_started_at' => now(),
            'save_completed_at' => null,
        ]);

        SaveResumeImportParallelBatchJob::dispatch(
            $batch->id,
            $itemIds
        );

        return response()->json(
            data_res(
                200,
                'Saving parsed candidates started successfully.',
                [
                    'batch_id' => $batch->id,
                    'status' => 'saving',
                    'saveable_candidates' => $saveable,
                    'status_api' =>
                        '/api/candidates/resume-imports/'
                        . $batch->id
                        . '/status',
                ]
            ),
            200
        );
    }

    private function ownedBatch(
        Request $request,
        int $batchId
    ): ?ResumeImportBatch {
        $user = $request->user();

        if (! $user) {
            return null;
        }

        return ResumeImportBatch::query()
            ->where(
                'organization_id',
                $user->organization_id ?? 1
            )
            ->where(
                'created_by',
                $user->id
            )
            ->find($batchId);
    }

    private function ownedItem(
        Request $request,
        int $batchId,
        int $itemId
    ): ?ResumeImportItem {
        $batch = $this->ownedBatch(
            $request,
            $batchId
        );

        if (! $batch) {
            return null;
        }

        return ResumeImportItem::query()
            ->where('batch_id', $batch->id)
            ->find($itemId);
    }

    private function skippedResumeFiles(
        int $batchId
    ): array {
        return ResumeImportItem::query()
            ->where(
                'batch_id',
                $batchId
            )
            ->where(
                'parse_status',
                'skipped'
            )
            ->orderBy('id')
            ->get([
                'id',
                'original_file_name',
                'file_type',
                'file_size',
                'parse_status',
                'classification',
                'error_message',
                'parsed_at',
            ])
            ->map(
                static function (ResumeImportItem $item) {
                    return [
                        'id' =>
                            $item->id,

                        'file_name' =>
                            $item->original_file_name,

                        'file_type' =>
                            $item->file_type,

                        'file_size' =>
                            $item->file_size,

                        'parse_status' =>
                            $item->parse_status,

                        'classification' =>
                            $item->classification,

                        'reason' =>
                            $item->error_message,

                        'error_message' =>
                            $item->error_message,

                        'parsed_at' =>
                            $item->parsed_at,
                    ];
                }
            )
            ->values()
            ->all();
    }

    /**
     * An item cannot be saved before the batch save flow starts. Repair only
     * items with no save evidence; preserve genuine saved candidate records.
     */
    private function restoreUnsavedParsedItems(ResumeImportBatch $batch): void
    {
        if (
            $batch->save_started_at !== null
            || in_array($batch->status, ['saving', 'completed', 'discarded'], true)
        ) {
            return;
        }

        $items = ResumeImportItem::query()
            ->where('batch_id', $batch->id)
            ->where('parse_status', 'saved')
            ->whereNull('saved_candidate_id')
            ->whereNull('saved_at')
            ->get();

        if ($items->isEmpty()) {
            return;
        }

        foreach ($items as $item) {
            $parsed = $item->parsed_data ?? [];
            $attentionFields = $this->requiredAttentionFields($parsed);
            $parsed['needs_attention'] = $attentionFields !== [];
            $parsed['attention_fields'] = $attentionFields;

            $item->update([
                'parsed_data' => $parsed,
                'classification' => $attentionFields === [] ? 'new' : 'needs_attention',
                'parse_status' => 'ready',
                'error_message' => $attentionFields === []
                    ? null
                    : 'Required fields missing or invalid: ' . implode(', ', $attentionFields) . '.',
            ]);
        }

        $this->recountBatch($batch->id);
    }

    private function summary(
        ResumeImportBatch $batch
    ): array {
        $this->restoreUnsavedParsedItems($batch);
        $batch->refresh();

        $needsAttention = ResumeImportItem::query()
            ->where('batch_id', $batch->id)
            ->where('classification', 'needs_attention')
            ->where('parse_status', 'ready')
            ->count();

        $savedCount = $batch->status === 'saving'
            ? ResumeImportItem::query()
                ->where('batch_id', $batch->id)
                ->where('parse_status', 'saved')
                ->count()
            : (int) $batch->saved_resumes;

        return [
            'total_resumes' =>
                (int) $batch->total_resumes,

            'to_be_added' =>
                (int) $batch->ready_resumes,

            'needs_attention' =>
                (int) $needsAttention,

            'mistake_resumes' =>
                (int) $batch->error_resumes,

            'existing_resumes' =>
                (int) $batch->existing_resumes,

            'duplicate_resumes' =>
                (int) $batch->duplicate_resumes,

            'skipped_resumes' =>
                (int) $batch->skipped_resumes,

            'saved_resumes' =>
                $savedCount,

            'processed_resumes' =>
                (int) $batch->processed_resumes,
        ];
    }

    private function formatItem(
        ResumeImportItem $item,
        bool $includeParsedData = false
    ): array {
        $parsed = $item->parsed_data ?? [];
        $professional =
            $parsed['professional_details'] ?? [];

        $experience =
            $professional['total_experience'] ?? null;

        $duplicateReference = null;

        if ($item->duplicate_item_id) {
            $duplicateItem = ResumeImportItem::query()
                ->find($item->duplicate_item_id);

            if ($duplicateItem) {
                $duplicateParsed =
                    $duplicateItem->parsed_data ?? [];

                $duplicateReference = [
                    'batch_id' =>
                        $duplicateItem->batch_id,

                    'batch_uuid' =>
                        ResumeImportBatch::query()
                            ->whereKey(
                                $duplicateItem->batch_id
                            )
                            ->value('batch_uuid'),

                    'resume_import_item_id' =>
                        $duplicateItem->id,

                    'file_name' =>
                        $duplicateItem->original_file_name,

                    'file_type' =>
                        $duplicateItem->file_type,

                    'file_size' =>
                        $duplicateItem->file_size,

                    'resume_url' =>
                        Storage::disk('public')->url(
                            $duplicateItem->stored_file_path
                        ),

                    'parse_status' =>
                        $this->resolveParseStatus(
                            $duplicateItem
                        ),

                    'classification' =>
                        $duplicateItem->classification,

                    'candidate' => [
                        'full_name' =>
                            data_get(
                                $duplicateParsed,
                                'candidate.full_name'
                            ),

                        'email' =>
                            data_get(
                                $duplicateParsed,
                                'candidate.email'
                            ),

                        'mobile_country_code' =>
                            data_get(
                                $duplicateParsed,
                                'candidate.mobile_country_code'
                            ),

                        'mobile_number' =>
                            data_get(
                                $duplicateParsed,
                                'candidate.mobile_number'
                            ),
                    ],

                    'saved_candidate_id' =>
                        $duplicateItem->saved_candidate_id,
                ];
            }
        }

        $data = [
            'id' => $item->id,
            'batch_id' => $item->batch_id,
            'file_name' => $item->original_file_name,
            'file_type' => $item->file_type,
            'file_size' => $item->file_size,
            'resume_url' =>
                Storage::disk('public')->url(
                    $item->stored_file_path
                ),
            'parse_status' =>
                $this->resolveParseStatus($item),
            'classification' => $item->classification,
            'needs_attention' =>
                $item->classification === 'needs_attention',
            'attention_fields' =>
                $parsed['attention_fields'] ?? [],
            'accuracy_matched' => $item->accuracy_matched,

            'candidate' => [
                'full_name' =>
                    data_get(
                        $parsed,
                        'candidate.full_name'
                    ),

                'email' =>
                    data_get(
                        $parsed,
                        'candidate.email'
                    ),

                'mobile_country_code' =>
                    data_get(
                        $parsed,
                        'candidate.mobile_country_code'
                    ),

                'mobile_number' =>
                    data_get(
                        $parsed,
                        'candidate.mobile_number'
                    ),

                'current_location' =>
                    data_get(
                        $parsed,
                        'candidate.current_location'
                    ),
                    'date_of_birth' =>
    data_get(
        $parsed,
        'candidate.date_of_birth'
    ),
            ],

            'professional_details' => [
                'current_job_title' =>
                    $professional['current_job_title']
                    ?? null,

                'current_company' =>
                    $professional['current_company']
                    ?? null,

                'total_experience' =>
                    $experience,

                'highest_education' =>
                    $professional['highest_education']
                    ?? null,
                    'variable_pay' =>
    $professional['variable_pay'] ?? null,

'compensation_benefits' =>
    $professional['compensation_benefits'] ?? [],

'other_benefits' =>
    $professional['other_benefits'] ?? null,

'performance_ratings' =>
    $professional['performance_ratings'] ?? [],

'reason_for_job_change' =>
    $professional['reason_for_job_change'] ?? null,
            ],
            'previous_experiences' =>
    $parsed['previous_experiences'] ?? [],

            'skills' =>
                $parsed['skills'] ?? [],

            'existing_candidate_id' =>
                $item->existing_candidate_id,

            'duplicate_item_id' =>
                $item->duplicate_item_id,

            'duplicate_reference' =>
                $duplicateReference,

            'saved_candidate_id' =>
                $item->saved_candidate_id,

            'error_message' =>
                $item->existing_candidate_id && $item->classification === 'new'
                    ? null
                    : $item->error_message,

            'warning_message' =>
                $item->existing_candidate_id && $item->classification === 'new'
                    ? 'Candidate already exists in ATS with the same email or mobile number. Saving will update the existing candidate.'
                    : null,

            'parsed_at' =>
                $item->parsed_at,

            'saved_at' =>
                $item->saved_at,
        ];

        if ($includeParsedData) {
            $data['parsed_data'] = $parsed;
        }

        return $data;
    }

    private function resolveParseStatus(
        ResumeImportItem $item
    ): string {
        if ($item->parse_status === 'saved') {
            return 'saved';
        }

        return match ($item->classification) {
            'needs_attention' => 'needs_attention',
            'duplicate' => 'duplicate',
            'existing' => 'existing',
            'error' => 'error',
            default => $item->parse_status,
        };
    }

    private function synchronizeBatchClassifications(
        ResumeImportBatch $batch,
        array $itemIds = []
    ): void {
        ResumeImportItem::query()
            ->where('batch_id', $batch->id)
            ->whereNotIn(
                'parse_status',
                [
                    'pending',
                    'processing',
                    'saved',
                    'skipped',
                ]
            )
            ->when(
                $itemIds !== [],
                fn ($query) =>
                    $query->whereIn('id', $itemIds)
            )
            ->orderBy('id')
            ->get()
            ->each(
                function (ResumeImportItem $item) {
                    $this->classifyItem($item);
                }
            );

        $this->recountBatch($batch->id);
    }

    // private function classifyItem(
    //     ResumeImportItem $item
    // ): void {
    //     $parsed = $item->parsed_data ?? [];

    //     $email = strtolower(
    //         trim(
    //             (string) (
    //                 $item->candidate_email
    //                 ?: data_get(
    //                     $parsed,
    //                     'candidate.email'
    //                 )
    //             )
    //         )
    //     );

    //     $mobile = $this->normalizeMobileNumber(
    //         $item->candidate_mobile
    //         ?: data_get(
    //             $parsed,
    //             'candidate.mobile_number'
    //         )
    //     );

    //     if (
    //         blank(
    //             data_get(
    //                 $parsed,
    //                 'candidate.full_name'
    //             )
    //         )
    //         || ! filter_var(
    //             $email,
    //             FILTER_VALIDATE_EMAIL
    //         )
    //         || ! preg_match(
    //             '/^[6-9][0-9]{9}$/',
    //             $mobile
    //         )
    //     ) {
    //         $item->update([
    //             'candidate_email' => $email,
    //             'candidate_mobile' => $mobile,
    //             'classification' => 'error',
    //             'parse_status' => 'error',
    //             'existing_candidate_id' => null,
    //             'duplicate_item_id' => null,
    //             'error_message' =>
    //                 'Full name, a valid email and a valid 10-digit mobile number are required.',
    //         ]);

    //         return;
    //     }

    //     $existingCandidate = Candidate::query()
    //         ->where(
    //             'organization_id',
    //             $item->organization_id
    //         )
    //         ->where(
    //             function ($query) use (
    //                 $email,
    //                 $mobile
    //             ) {
    //                 $query->whereRaw(
    //                     'LOWER(email) = ?',
    //                     [$email]
    //                 )
    //                     ->orWhere(
    //                         'mobile_number',
    //                         $mobile
    //                     );
    //             }
    //         )
    //         ->first();

    //     if ($existingCandidate) {
    //         $item->update([
    //             'candidate_email' => $email,
    //             'candidate_mobile' => $mobile,
    //             'classification' => 'existing',
    //             'parse_status' => 'existing',
    //             'existing_candidate_id' =>
    //                 $existingCandidate->id,
    //             'duplicate_item_id' => null,
    //             'error_message' =>
    //                 'Candidate already exists in ATS with the same email or mobile number.',
    //         ]);

    //         return;
    //     }

    //     $duplicateItem = ResumeImportItem::query()
    //         ->where(
    //             'organization_id',
    //             $item->organization_id
    //         )
    //         ->where(
    //             'id',
    //             '!=',
    //             $item->id
    //         )
    //         ->where(
    //             function ($scope) use ($item) {
    //                 $scope->where(
    //                     'batch_id',
    //                     '<',
    //                     $item->batch_id
    //                 )
    //                     ->orWhere(
    //                         function ($sameBatch) use ($item) {
    //                             $sameBatch->where(
    //                                 'batch_id',
    //                                 $item->batch_id
    //                             )
    //                                 ->where(
    //                                     'id',
    //                                     '<',
    //                                     $item->id
    //                                 );
    //                         }
    //                     );
    //             }
    //         )
    //         ->whereNotIn(
    //             'parse_status',
    //             [
    //                 'pending',
    //                 'processing',
    //                 'error',
    //             ]
    //         )
    //         ->where(
    //             function ($query) use (
    //                 $email,
    //                 $mobile
    //             ) {
    //                 $query->whereRaw(
    //                     'LOWER(candidate_email) = ?',
    //                     [$email]
    //                 )
    //                     ->orWhere(
    //                         'candidate_mobile',
    //                         $mobile
    //                     );
    //             }
    //         )
    //         ->orderBy('batch_id')
    //         ->orderBy('id')
    //         ->first();

    //     if ($duplicateItem) {
    //         $item->update([
    //             'candidate_email' => $email,
    //             'candidate_mobile' => $mobile,
    //             'classification' => 'duplicate',
    //             'parse_status' => 'duplicate',
    //             'existing_candidate_id' => null,
    //             'duplicate_item_id' =>
    //                 $duplicateItem->id,
    //             'error_message' =>
    //                 $duplicateItem->batch_id
    //                 === $item->batch_id
    //                     ? 'Another resume in this batch has the same email or mobile number.'
    //                     : 'A resume with the same email or mobile number was already imported in another batch.',
    //         ]);

    //         return;
    //     }

    //     $item->update([
    //         'candidate_email' => $email,
    //         'candidate_mobile' => $mobile,
    //         'classification' => 'new',
    //         'parse_status' => 'ready',
    //         'existing_candidate_id' => null,
    //         'duplicate_item_id' => null,
    //         'error_message' => null,
    //     ]);
    // }
    private function classifyItem(
    ResumeImportItem $item
): void {
    $parsed = $item->parsed_data ?? [];

    $email = strtolower(
        trim(
            (string) (
                $item->candidate_email
                ?: data_get(
                    $parsed,
                    'candidate.email'
                )
            )
        )
    );

    $mobile = $this->normalizeMobileNumber(
        $item->candidate_mobile
        ?: data_get(
            $parsed,
            'candidate.mobile_number'
        )
    );

    $attentionFields =
        $this->requiredAttentionFields(
            $parsed
        );

    $parsed['needs_attention'] =
        $attentionFields !== [];

    $parsed['attention_fields'] =
        $attentionFields;

    /*
    |--------------------------------------------------------------------------
    | Required Fields Validation
    |--------------------------------------------------------------------------
    |
    | Required field missing/invalid hone par item parsing error nahi hoga.
    | Recruiter correction ke liye Needs Attention me rahega.
    |--------------------------------------------------------------------------
    */

    if ($attentionFields !== []) {
        $item->update([
            'parsed_data' =>
                $parsed,

            'candidate_email' =>
                $email,

            'candidate_mobile' =>
                $mobile,

            'classification' =>
                'needs_attention',

            'parse_status' =>
                'ready',

            'existing_candidate_id' =>
                null,

            'duplicate_item_id' =>
                null,

            'error_message' =>
                'Required fields missing or invalid: ' . implode(', ', $attentionFields) . '.',
        ]);

        return;
    }


    /*
    |--------------------------------------------------------------------------
    | Check Existing ATS Candidate
    |--------------------------------------------------------------------------
    |
    | Existing candidate ko block nahi karna hai.
    |
    | Earlier:
    | classification = existing
    | parse_status    = existing
    |
    | NOW:
    | classification = new
    | parse_status    = ready
    |
    | existing_candidate_id retain rahega so final save job knows that
    | existing candidate has to be updated.
    |--------------------------------------------------------------------------
    */

    $existingCandidate = Candidate::query()
        ->where(
            'organization_id',
            $item->organization_id
        )
        ->where(
            function ($query) use (
                $email,
                $mobile
            ) {
                $query->whereRaw(
                    'LOWER(email) = ?',
                    [$email]
                )
                    ->orWhere(
                        'mobile_number',
                        $mobile
                    );
            }
        )
        ->first();


    if ($existingCandidate) {

        $parsed['needs_attention'] = false;
        $parsed['attention_fields'] = [];

        $item->update([
            'parsed_data' =>
                $parsed,

            'candidate_email' =>
                $email,

            'candidate_mobile' =>
                $mobile,

            /*
            |--------------------------------------------------------------------------
            | IMPORTANT
            |--------------------------------------------------------------------------
            |
            | Existing candidate bhi READY rahega.
            |--------------------------------------------------------------------------
            */

            'classification' =>
                'new',

            'parse_status' =>
                'ready',

            'existing_candidate_id' =>
                $existingCandidate->id,

            'duplicate_item_id' =>
                null,

            /*
            |--------------------------------------------------------------------------
            | Warning Message Retained
            |--------------------------------------------------------------------------
            |
            | Frontend existing error_message section already show kar sakta hai.
            | Status Ready rahega but message bhi show hoga.
            |--------------------------------------------------------------------------
            */

            'error_message' =>
                null,
        ]);

        return;
    }


    /*
    |--------------------------------------------------------------------------
    | Duplicate Resume / Candidate Import Blocking Removed
    |--------------------------------------------------------------------------
    |
    | Purana duplicateItem query intentionally nahi chalana hai.
    |
    | Same email/mobile ka resume previous/current batch me ho:
    | usko duplicate classification me nahi bhejna.
    |
    | Final save time candidate lookup decide karega:
    |
    | existing candidate -> update
    | no candidate       -> create
    |--------------------------------------------------------------------------
    */


    /*
    |--------------------------------------------------------------------------
    | New Candidate
    |--------------------------------------------------------------------------
    */

    $parsed['needs_attention'] = false;
    $parsed['attention_fields'] = [];

    $item->update([
        'parsed_data' =>
            $parsed,

        'candidate_email' =>
            $email,

        'candidate_mobile' =>
            $mobile,

        'classification' =>
            'new',

        'parse_status' =>
            'ready',

        'existing_candidate_id' =>
            null,

        'duplicate_item_id' =>
            null,

        'error_message' =>
            null,
    ]);
}

   private function recountBatch(
    int $batchId
): void {
    $batch = ResumeImportBatch::query()
        ->find($batchId);

    if (! $batch) {
        return;
    }

    $query = ResumeImportItem::query()
        ->where(
            'batch_id',
            $batchId
        );

    $counts = (clone $query)
        ->selectRaw(
            'COUNT(*) as total'
        )
        ->selectRaw(
            "SUM(parse_status IN ('ready','error','existing','duplicate','saved','skipped')) as processed"
        )
        ->selectRaw(
            "SUM(classification = 'new' AND parse_status = 'ready') as ready_count"
        )
        ->selectRaw(
            "SUM(classification = 'error' AND parse_status = 'error') as error_count"
        )
        ->selectRaw(
            "SUM(classification = 'existing' AND parse_status = 'existing') as existing_count"
        )
        ->selectRaw(
            "SUM(classification = 'duplicate' AND parse_status = 'duplicate') as duplicate_count"
        )
        ->selectRaw(
            "SUM(parse_status = 'skipped') as skipped_count"
        )
        ->selectRaw(
            "SUM(parse_status = 'saved') as saved_count"
        )
        ->first();

    $totalResumes =
        (int) (
            $counts->total
            ?? 0
        );

    $processedResumes =
        (int) (
            $counts->processed
            ?? 0
        );

    /*
    |--------------------------------------------------------------------------
    | Upload Must Be Finished Before Batch Can Become Parsed
    |--------------------------------------------------------------------------
    */

    $uploadCompleted =
        $batch->upload_completed_at
        !== null;

    $allProcessed =
        $uploadCompleted
        &&
        $totalResumes > 0
        &&
        $processedResumes
            >= $totalResumes;

    $batch->update([
        'total_resumes' =>
            $totalResumes,

        'processed_resumes' =>
            $processedResumes,

        'ready_resumes' =>
            (int) (
                $counts->ready_count
                ?? 0
            ),

        'error_resumes' =>
            (int) (
                $counts->error_count
                ?? 0
            ),

        'existing_resumes' =>
            (int) (
                $counts->existing_count
                ?? 0
            ),

        'duplicate_resumes' =>
            (int) (
                $counts->duplicate_count
                ?? 0
            ),

        'skipped_resumes' =>
            (int) (
                $counts->skipped_count
                ?? 0
            ),

        'saved_resumes' =>
            (int) (
                $counts->saved_count
                ?? 0
            ),

        'status' =>
            in_array($batch->status, ['saving', 'completed', 'discarded', 'failed'], true)
                ? $batch->status
                : (
                    $allProcessed
                        ? 'parsed'
                        : 'processing'
                ),

        'completed_at' =>
            $allProcessed
                ? (
                    $batch->completed_at
                    ?? now()
                )
                : null,
    ]);
}
}