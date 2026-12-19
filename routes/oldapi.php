<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Candidates\CandidateActivityController;
use App\Http\Controllers\Api\Candidates\CandidateController;
use App\Http\Controllers\Api\Candidates\CandidateResumeParserController;
use App\Http\Controllers\Api\Candidates\ResumeBulkImportController;
use App\Http\Controllers\Api\Common\CompetencyMasterDataController;
use App\Http\Controllers\Api\Common\LocationController;
use App\Http\Controllers\Api\Common\MasterDataController;
use App\Http\Controllers\Api\Common\ScreeningQuestionsController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\GoogleCalendarController;
use App\Http\Controllers\Api\Interview\InterviewController;
use App\Http\Controllers\Api\Job\JobApplicationsController;
use App\Http\Controllers\Api\Job\JobDetailsController;
use App\Http\Controllers\Api\Offer\OfferController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\Pipeline\PipelineController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public routes
|--------------------------------------------------------------------------
*/

Route::post('/login', [AuthController::class, 'login']);
Route::post('/verify-otp', [AuthController::class, 'verifyOtp']);
Route::get('/google/calendar/callback', [GoogleCalendarController::class, 'callback']);

Route::middleware('auth:sanctum')->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Google Calendar
    |--------------------------------------------------------------------------
    */

    Route::get('/google/calendar/connect', [GoogleCalendarController::class, 'connect']);
    Route::get('/google/calendar/status', [GoogleCalendarController::class, 'status']);
    Route::get('/google/calendar/connection-status', [GoogleCalendarController::class, 'connectionStatus']);
    Route::post('/google/calendar/disconnect', [GoogleCalendarController::class, 'disconnect']);

    /*
    |--------------------------------------------------------------------------
    | Authentication and profile
    |--------------------------------------------------------------------------
    */

    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/profile', [AuthController::class, 'updateProfile']);
    Route::post('/change-password', [AuthController::class, 'changePassword']);
    Route::post('/logout', [AuthController::class, 'logout']);

    /*
    |--------------------------------------------------------------------------
    | Users, permissions, roles and departments
    |--------------------------------------------------------------------------
    */

    Route::apiResource('users', UserController::class);
    Route::post('/users/{user}', [UserController::class, 'update']);
    Route::post('/users/{user}/assign-role', [UserController::class, 'assignRole']);

    Route::get('/permissions', [PermissionController::class, 'index']);

    Route::get('/roles-hierarchy', [RoleController::class, 'hierarchy']);
    Route::apiResource('/roles', RoleController::class);
    Route::post('/roles/{role}/permissions', [RoleController::class, 'syncPermissions']);

    Route::apiResource('/departments', DepartmentController::class);

    /*
    |--------------------------------------------------------------------------
    | Master APIs
    |--------------------------------------------------------------------------
    */

    Route::get('/competency/work/level', [CompetencyMasterDataController::class, 'all_work_level_competencies']);
    Route::get('/competency/core', [CompetencyMasterDataController::class, 'all_core_competencies']);
    Route::get('/competency/leadership', [CompetencyMasterDataController::class, 'all_leadership_competencies']);

    Route::get('/location-by-pincode', [LocationController::class, 'getLocationByPincode']);
    Route::get('/get-all-cities', [LocationController::class, 'getAllCity']);
    Route::get('/get-all-states', [LocationController::class, 'getAllState']);
    Route::get('/get-city-by-state', [LocationController::class, 'getCityByState']);
    Route::get('/get-state-by-country', [LocationController::class, 'getStateByCountry']);

    Route::get('/institutes', [MasterDataController::class, 'institutes']);
    Route::get('/board', [MasterDataController::class, 'board']);
    Route::get('/schools', [MasterDataController::class, 'schools']);
    Route::get('/status', [MasterDataController::class, 'status']);
    Route::get('/entity', [MasterDataController::class, 'entity']);
    Route::get('/country', [MasterDataController::class, 'country']);
    Route::get('/range-entity', [MasterDataController::class, 'range_entity']);
    Route::get('/functional-areas', [MasterDataController::class, 'functional_areas']);
    Route::get('/report-reasons', [MasterDataController::class, 'report_reasons']);
    Route::get('/nationality', [MasterDataController::class, 'nationality']);

    /*
    |--------------------------------------------------------------------------
    | Screening questions
    |--------------------------------------------------------------------------
    */

    Route::get('/screening-questions', [ScreeningQuestionsController::class, 'index']);
    Route::post('/screening-question/store', [ScreeningQuestionsController::class, 'store']);
    Route::post('/screening-question/update', [ScreeningQuestionsController::class, 'update']);
    Route::get('/screening-question/delete', [ScreeningQuestionsController::class, 'destroy']);

    /*
    |--------------------------------------------------------------------------
    | Jobs
    |--------------------------------------------------------------------------
    */

    Route::post('/job-create', [JobDetailsController::class, 'job_create']);
    Route::get('/job-preview/{id}', [JobDetailsController::class, 'job_preview'])
        ->whereNumber('id');
    Route::post('/job-update/{id}', [JobDetailsController::class, 'job_update'])
        ->whereNumber('id');
    Route::post('/job-status-change', [JobDetailsController::class, 'job_status_change']);
    Route::get('/job-list', [JobDetailsController::class, 'job_list']);
    Route::post('/jobs/{job_id}/pipelines-align', [JobDetailsController::class, 'alignJobPipeline'])
        ->whereNumber('job_id');
    Route::get('/jobs/{id}', [JobDetailsController::class, 'job_detail'])
        ->whereNumber('id');

    /*
    |--------------------------------------------------------------------------
    | Applications
    |--------------------------------------------------------------------------
    */

    Route::get('/job-applications', [JobApplicationsController::class, 'index']);
    Route::get('/job-applications/export', [JobApplicationsController::class, 'export']);

    /*
    |--------------------------------------------------------------------------
    | Candidates - fixed/static routes first
    |--------------------------------------------------------------------------
    */

    Route::get('/candidates', [CandidateController::class, 'index']);
    Route::post('/candidates', [CandidateController::class, 'store']);

    Route::post('/candidates/import', [CandidateController::class, 'importCandidates']);
    Route::post('/candidates/export', [CandidateController::class, 'exportCandidates']);

    Route::post('/candidates/parse-resume', [CandidateResumeParserController::class, 'parse']);

    Route::get('/candidates/file-processes/{processId}/download', [
        CandidateController::class,
        'downloadCandidateExport',
    ])
        ->whereNumber('processId')
        ->name('candidates.file-process.download');

    Route::get('/candidates/file-processes/{processId}', [
        CandidateController::class,
        'candidateFileProcessStatus',
    ])
        ->whereNumber('processId')
        ->name('candidates.file-process.status');

    /*
    |--------------------------------------------------------------------------
    | Bulk resume import
    |--------------------------------------------------------------------------
    |
    | These routes must stay before /candidates/{id}; otherwise Laravel may
    | treat "resume-imports" as a candidate ID.
    |
    */

    Route::post('/candidates/resume-imports', [
        ResumeBulkImportController::class,
        'upload',
    ])->name('candidates.resume-imports.upload');

    Route::get('/candidates/resume-imports/incomplete-batch/status', [
        ResumeBulkImportController::class,
        'incompleteBatchStatus',
    ]);

    Route::delete('/candidates/resume-imports/incomplete-batch/{batchId}', [
        ResumeBulkImportController::class,
        'discardIncompleteBatch',
    ])->whereNumber('batchId');

    Route::get('/candidates/resume-imports/{batchId}/status', [
        ResumeBulkImportController::class,
        'status',
    ])
        ->whereNumber('batchId')
        ->name('candidates.resume-imports.status');

    Route::post('/candidates/resume-imports/{batchId}/save', [
        ResumeBulkImportController::class,
        'save',
    ])
        ->whereNumber('batchId')
        ->name('candidates.resume-imports.save');

    Route::get('/candidates/resume-imports/{batchId}/items/{itemId}', [
        ResumeBulkImportController::class,
        'show',
    ])
        ->whereNumber('batchId')
        ->whereNumber('itemId')
        ->name('candidates.resume-imports.items.show');

    Route::post('/candidates/resume-imports/{batchId}/items/{itemId}', [
        ResumeBulkImportController::class,
        'update',
    ])
        ->whereNumber('batchId')
        ->whereNumber('itemId')
        ->name('candidates.resume-imports.items.update');

    Route::delete('/candidates/resume-imports/{batchId}/items/{itemId}', [
        ResumeBulkImportController::class,
        'destroy',
    ])
        ->whereNumber('batchId')
        ->whereNumber('itemId')
        ->name('candidates.resume-imports.items.destroy');

    Route::get('/candidates/resume-imports/{batchId}', [
        ResumeBulkImportController::class,
        'index',
    ])->whereNumber('batchId')->name('candidates.resume-imports.index');

    /*
    |--------------------------------------------------------------------------
    | Candidates - dynamic ID routes last
    |--------------------------------------------------------------------------
    */

    Route::get('/candidates/{id}', [CandidateController::class, 'show'])
        ->whereNumber('id');
    Route::post('/candidates/{id}', [CandidateController::class, 'update'])
        ->whereNumber('id');
    Route::post('/candidates/{id}/preview', [CandidateController::class, 'preview'])
        ->whereNumber('id');
    Route::post('/candidates/{id}/status', [CandidateController::class, 'statusChange'])
        ->whereNumber('id');
    Route::post('/candidates/{id}/stage', [CandidateController::class, 'stageChange'])
        ->whereNumber('id');

    /*
    |--------------------------------------------------------------------------
    | Pipelines - fixed/static routes first
    |--------------------------------------------------------------------------
    */

    Route::get('/pipelines/board', [PipelineController::class, 'board']);
    Route::get('/pipelines/jobs/list', [PipelineController::class, 'pipelineJobsList']);

    Route::post('/pipelines/jobs/{job_id}/assign-candidate', [
        PipelineController::class,
        'assignCandidate',
    ])->whereNumber('job_id');

    Route::post('/pipelines/candidates/{mapping_id}/move', [
        PipelineController::class,
        'moveCandidate',
    ])->whereNumber('mapping_id');

    Route::delete('/pipelines/candidate-mapping/{mapping_id}', [
        PipelineController::class,
        'removeCandidate',
    ])->whereNumber('mapping_id');

    Route::get('/pipelines/mappings/{mapping_id}/activities', [
        CandidateActivityController::class,
        'index',
    ])->whereNumber('mapping_id');

    Route::post('/pipelines/mappings/{mapping_id}/activities/note', [
        CandidateActivityController::class,
        'addNote',
    ])->whereNumber('mapping_id');

    Route::get('/pipelines', [PipelineController::class, 'index']);
    Route::post('/pipelines', [PipelineController::class, 'store']);

    /*
    |--------------------------------------------------------------------------
    | Pipelines - dynamic ID routes last
    |--------------------------------------------------------------------------
    */

    Route::post('/pipelines/{id}/change-status', [PipelineController::class, 'changeStatus'])
        ->whereNumber('id');

    Route::get('/pipelines/{id}/usage-details', [PipelineController::class, 'pipelineUsageDetails'])
        ->whereNumber('id');

    Route::post('/pipelines/{id}', [PipelineController::class, 'update'])
        ->whereNumber('id');

    Route::get('/pipelines/{id}', [PipelineController::class, 'show'])
        ->whereNumber('id');

    Route::delete('/pipelines/{id}', [PipelineController::class, 'destroy'])
        ->whereNumber('id');

    /*
    |--------------------------------------------------------------------------
    | Interviews
    |--------------------------------------------------------------------------
    */

    Route::post('/interview-store', [InterviewController::class, 'store']);
    Route::post('/interview-update/{id}', [InterviewController::class, 'update'])
        ->whereNumber('id');
    Route::delete('/interview-delete/{id}', [InterviewController::class, 'destroy'])
        ->whereNumber('id');
    Route::get('/interview-list', [InterviewController::class, 'index']);
    Route::get('/interview-details/{id}', [InterviewController::class, 'show'])
        ->whereNumber('id');
    Route::post('/interview-change-status/{id}', [InterviewController::class, 'changeStatus'])
        ->whereNumber('id');
    Route::post('/interview-reschedule/{id}', [InterviewController::class, 'reschedule'])
        ->whereNumber('id');
    Route::post('/interview-feedback/{id}', [InterviewController::class, 'feedback'])
        ->whereNumber('id');

    /*
    |--------------------------------------------------------------------------
    | Offers - fixed/static routes first
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | Offer Listing
    |--------------------------------------------------------------------------
    */

    Route::get('/offers', [
        OfferController::class,
        'index',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Offer Create Context
    |--------------------------------------------------------------------------
    */

    Route::get('/offers/create-context/{mappingId}', [
        OfferController::class,
        'createContext',
    ])->whereNumber('mappingId');

    /*
    |--------------------------------------------------------------------------
    | Offer Create / Update / Send
    |--------------------------------------------------------------------------
    */

    Route::post('/offers/save', [
        OfferController::class,
        'save',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Offer Letter Templates
    |--------------------------------------------------------------------------
    |
    | Keep all template routes before generic /offers/{id}.
    |
    */

    Route::get('/offers/templates/list', [
        OfferController::class,
        'templates',
    ]);

    Route::post('/offers/templates', [
        OfferController::class,
        'storeTemplate',
    ]);

    Route::post('/offers/templates/{id}', [
        OfferController::class,
        'updateTemplate',
    ])->whereNumber('id');

    Route::delete('/offers/templates/{id}', [
        OfferController::class,
        'deleteTemplate',
    ])->whereNumber('id');

    /*
    |--------------------------------------------------------------------------
    | Offer Specific ID Actions
    |--------------------------------------------------------------------------
    |
    | Keep these before generic /offers/{id}.
    |
    */

    Route::get('/offers/{id}/preview', [
        OfferController::class,
        'preview',
    ])->whereNumber('id');

    Route::post('/offers/{id}/status', [
        OfferController::class,
        'updateStatus',
    ])->whereNumber('id');

    Route::post('/offers/{id}/result', [
        OfferController::class,
        'updateResult',
    ])->whereNumber('id');

    /*
    |--------------------------------------------------------------------------
    | Offer Dynamic ID Routes Last
    |--------------------------------------------------------------------------
    */

    Route::get('/offers/{id}', [
        OfferController::class,
        'show',
    ])->whereNumber('id');

    Route::delete('/offers/{id}', [
        OfferController::class,
        'destroy',
    ])->whereNumber('id');

});