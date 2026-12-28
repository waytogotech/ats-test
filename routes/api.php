<?php

use App\Http\Controllers\Api\Approval\ApprovalController;
use App\Http\Controllers\Api\Approval\ApprovalQueryController;
use App\Http\Controllers\Api\Approval\BulkEmailApprovalController;
use App\Http\Controllers\Api\Approval\CvApprovalController;
use App\Http\Controllers\Api\Approval\EmailApprovalController;
use App\Http\Controllers\Api\Audit\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Candidates\CandidateActivityController;
use App\Http\Controllers\Api\Candidates\CandidateController;
use App\Http\Controllers\Api\Candidates\CandidateResumeParserController;
use App\Http\Controllers\Api\Candidates\ResumeBulkImportController;
use App\Http\Controllers\Api\Common\CompetencyMasterDataController;
use App\Http\Controllers\Api\Common\LocationController;
use App\Http\Controllers\Api\Common\MasterDataController;
use App\Http\Controllers\Api\Common\ScreeningQuestionsController;
use App\Http\Controllers\Api\Company\CompanyController;
use App\Http\Controllers\Api\Company\CompanyHrContactController;
use App\Http\Controllers\Api\Corphive\CorphiveApplicationIntegrationController;
use App\Http\Controllers\Api\Corphive\CorphiveJobIntegrationController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\GoogleCalendarController;
use App\Http\Controllers\Api\Interview\InterviewController;
use App\Http\Controllers\Api\Job\JobApplicationsController;
use App\Http\Controllers\Api\Job\JobDetailsController;
use App\Http\Controllers\Api\Job\JobMergeController;
use App\Http\Controllers\Api\Mis\AtsMisController;
use App\Http\Controllers\Api\Notification\AtsNotificationController;
use App\Http\Controllers\Api\Offer\OfferController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\Pipeline\PipelineController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WorkManage\WorkManageController;
use App\Mail\UserCredentialsMail;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public routes
|--------------------------------------------------------------------------
*/

Route::post('/login', [AuthController::class, 'login'])->name('login');
Route::post('/verify-otp', [AuthController::class, 'verifyOtp']);
Route::get('/google/calendar/callback', [GoogleCalendarController::class, 'callback']);
Route::get('/test-user-credentials-mail', function () {

    try {

        /*
        |--------------------------------------------------------------------------
        | Dummy User Data
        |--------------------------------------------------------------------------
        */

        $user = new User;

        $user->first_name = 'Jaina';
        $user->last_name = 'Ruparel';
        $user->email = 'alok.kumar@workassist.in';

        /*
        |--------------------------------------------------------------------------
        | Dummy Generated Password
        |--------------------------------------------------------------------------
        */

        $plainPassword = 'Jaina@123';

        /*
        |--------------------------------------------------------------------------
        | Login URL
        |--------------------------------------------------------------------------
        */

        $loginUrl = env(
            'ATS_LOGIN_URL',
            config('app.url').'/login'
        );

        /*
        |--------------------------------------------------------------------------
        | Send Same User Credentials Mail
        |--------------------------------------------------------------------------
        */

        Mail::to(
            $user->email
        )->send(
            new UserCredentialsMail(
                $user,
                $plainPassword,
                $loginUrl
            )
        );

        return response()->json([
            'status' => 200,
            'message' => 'User credentials test mail sent successfully.',
            'sent_to' => $user->email,
            'dummy_password' => $plainPassword,
            'login_url' => $loginUrl,
        ], 200);

    } catch (Throwable $e) {

        return response()->json([
            'status' => 500,
            'message' => 'User credentials test mail failed.',
            'error' => $e->getMessage(),
        ], 500);
    }
});
Route::get('/temporary-reset-user-passwords', function () {

    $updatedUsers = [];

    User::where('id', '!=', 1)
        ->get()
        ->each(function ($user) use (&$updatedUsers) {

            $plainPassword =
                ucfirst(strtolower(trim($user->first_name))).'@123';

            $user->password = Hash::make($plainPassword);
            $user->save();

            $updatedUsers[] = [
                'id' => $user->id,
                'name' => $user->first_name,
                'email' => $user->email,
                'password' => $plainPassword,
            ];
        });

    return response()->json([
        'message' => 'Passwords updated successfully.',
        'total_updated' => count($updatedUsers),
        'users' => $updatedUsers,
    ]);
});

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
    Route::put('/change-password', [AuthController::class, 'changePassword']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/dashboard', [
        DashboardController::class,
        'index',
    ]);
    Route::get('/dashboard/overview', [
        DashboardController::class,
        'dashboardOverview',
    ]);
    Route::get(
        '/audit-logs',
        [
            AuditLogController::class,
            'show',
        ]
    );
    Route::get(
        '/module-audit-logs',
        [AuditLogController::class, 'index']
    );
    /*
    |--------------------------------------------------------------------------
    | Users, permissions, roles and departments
    |--------------------------------------------------------------------------
    */

    Route::apiResource('users', UserController::class);
    Route::post('/users/{user}', [UserController::class, 'update']);
    Route::post('/users/{user}/assign-role', [UserController::class, 'assignRole']);
    Route::post('/admin/workassist-recruiters', [UserController::class, 'workassistRecruiters'])
        ->name('workassist-recruiters');

    Route::get('/permissions', [PermissionController::class, 'index']);

    Route::get('/roles-hierarchy', [RoleController::class, 'hierarchy']);
    Route::apiResource('/roles', RoleController::class);
    Route::post('/roles/{role}/permissions', [RoleController::class, 'syncPermissions']);

    Route::apiResource('/departments', DepartmentController::class);
    /*
|--------------------------------------------------------------------------
| Email Approval
|--------------------------------------------------------------------------
*/
    Route::prefix('bulk-email-approvals')->group(function () {

        Route::get('/master', [BulkEmailApprovalController::class, 'master']);

        Route::get('/eligible-candidates', [BulkEmailApprovalController::class, 'eligibleCandidates']);

        Route::get('/recipients', [BulkEmailApprovalController::class, 'recipients']);
        Route::match(['get', 'post'], '/tracker-preview', [
            BulkEmailApprovalController::class,
            'trackerPreview',
        ]);

        Route::get('/summary', [BulkEmailApprovalController::class, 'summary']);

        Route::get('/', [BulkEmailApprovalController::class, 'index']);

        Route::post('/store', [BulkEmailApprovalController::class, 'store']);

        Route::post('/skip', [BulkEmailApprovalController::class, 'skip']);

        Route::get('/{id}', [BulkEmailApprovalController::class, 'show'])
            ->whereNumber('id');

        Route::post('/{id}/resend', [BulkEmailApprovalController::class, 'resend'])
            ->whereNumber('id');
        Route::post(
            '{id}/manual-response',
            [BulkEmailApprovalController::class, 'manualResponse']
        );
        Route::post('/prefill/request-missing-data', [
            BulkEmailApprovalController::class,
            'requestMissingData',
        ]);

        Route::get('/prefill', [
            BulkEmailApprovalController::class,
            'myEmailPrefill',
        ]);

        Route::get('/prefill/{id}', [
            BulkEmailApprovalController::class,
            'emailPrefillDetails',
        ])->whereNumber('id');

        Route::post('/prefill/{id}/items/{mappingId}', [
            BulkEmailApprovalController::class,
            'saveEmailPrefill',
        ])->whereNumber('id')->whereNumber('mappingId');
        Route::post(
    'prefill/{id}/remind',
    [BulkEmailApprovalController::class, 'remindEmailPrefill']
);
    });

    Route::prefix('email-approvals')->group(function () {

        Route::get('/master', [EmailApprovalController::class, 'master']);

        Route::get('/', [EmailApprovalController::class, 'index']);

        Route::get('/summary', [EmailApprovalController::class, 'summary']);

        Route::get('/recipients', [EmailApprovalController::class, 'recipients']);

        Route::get('/context', [EmailApprovalController::class, 'context']);

        Route::post('/skip', [EmailApprovalController::class, 'skip']);

        // Save Approval & Send Email
        Route::post('/store', [EmailApprovalController::class, 'store']);

        Route::get('/{id}', [EmailApprovalController::class, 'show'])
            ->whereNumber('id');

        // Resend Email
        Route::post('/{id}/resend', [EmailApprovalController::class, 'resend'])
            ->whereNumber('id');

        // Add New Recipients
        Route::post('/{id}/recipients', [EmailApprovalController::class, 'addRecipients'])
            ->whereNumber('id');

        // Manual Approval / Rejection
        Route::post('/{id}/recipients/{recipientId}/status', [
            EmailApprovalController::class,
            'updateRecipientStatus',
        ])->whereNumber('id')->whereNumber('recipientId');

        Route::post('/{id}/complete', [EmailApprovalController::class, 'complete'])
            ->whereNumber('id');

        Route::post('/{id}/note', [EmailApprovalController::class, 'addNote'])
            ->whereNumber('id');
    });
    /*
|--------------------------------------------------------------------------
| ATS MIS
|--------------------------------------------------------------------------
*/

    Route::get(
        '/mis/daily-preview',
        [
            AtsMisController::class,
            'dailyPreview',
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | Master APIs
    |--------------------------------------------------------------------------
    */

    Route::get('/competency/work/level', [CompetencyMasterDataController::class, 'all_work_level_competencies']);
    Route::get('/competency/core', [CompetencyMasterDataController::class, 'all_core_competencies']);
    Route::get('/competency/leadership', [CompetencyMasterDataController::class, 'all_leadership_competencies']);

    Route::get('/location-by-pincode', [LocationController::class, 'getLocationByPincode']);
    Route::get('/get-all-cities', [LocationController::class, 'getCityByState']);
    Route::get('/get-all-states', [LocationController::class, 'getStateByCountry']);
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

    Route::get(
        'jobs/{jobId}/internal-recruiters',
        [JobDetailsController::class, 'getJobInternalRecruiters']
    )->whereNumber('jobId');

    Route::post(
        'jobs/{jobId}/internal-recruiters',
        [JobDetailsController::class, 'saveJobInternalRecruiters']
    )->whereNumber('jobId');

    // Approval
    Route::get(
        '/approvals/jobs',
        [
            ApprovalController::class,
            'jobApprovals',
        ]
    );
    Route::get(
        '/my-job-sourcing',
        [ApprovalController::class, 'myJobSourcing']
    );
    Route::get(
        '/my-approval-status',
        [
            ApprovalController::class,
            'myApprovalStatus',
        ]
    );
    Route::post(
        '/approvals/jobs/{jobId}/status',
        [
            ApprovalController::class,
            'changeJobApprovalStatus',
        ]
    )->whereNumber('jobId');

    Route::prefix('approval-queries')->group(function () {

        Route::get(
            '/',
            [ApprovalQueryController::class, 'index']
        );
        Route::get(
            '/my-queries',
            [ApprovalQueryController::class, 'myQueries']
        );

        Route::get(
            '/summary',
            [ApprovalQueryController::class, 'summary']
        );

        Route::get(
            '/status-master',
            [ApprovalQueryController::class, 'statusMaster']
        );

        Route::post(
            '/',
            [ApprovalQueryController::class, 'store']
        );

        Route::get(
            '/{id}',
            [ApprovalQueryController::class, 'show']
        )->whereNumber('id');

        Route::post(
            '/{id}/reply',
            [ApprovalQueryController::class, 'reply']
        )->whereNumber('id');

        Route::post(
            '/{id}/close',
            [ApprovalQueryController::class, 'close']
        )->whereNumber('id');
    });

    Route::prefix('work-manage')->group(function () {

        Route::get('/master-data', [WorkManageController::class, 'masterData']);

        Route::get('/candidate-search', [WorkManageController::class, 'candidateSearch']);

        Route::post('/tasks', [WorkManageController::class, 'store']);

        Route::post('/tasks/{id}/candidates', [WorkManageController::class, 'addCandidate'])
            ->whereNumber('id');

        Route::post('/tasks/{id}/candidates/{entryId}', [WorkManageController::class, 'updateCandidate'])
            ->whereNumber('id')
            ->whereNumber('entryId');

        Route::delete('/tasks/{id}/candidates/{entryId}', [WorkManageController::class, 'removeCandidate'])
            ->whereNumber('id')
            ->whereNumber('entryId');
        Route::get(
            '/tasks/{id}/candidates/{entryId}',
            [WorkManageController::class, 'showCandidate']
        )->whereNumber('id')->whereNumber('entryId');

        Route::delete('/tasks/{id}', [WorkManageController::class, 'destroy'])
            ->whereNumber('id');

    });

    // CV Approval

    Route::prefix('cv-approvals')->group(function () {

        /*
        |--------------------------------------------------------------------------
        | CV Approval Master Data
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/master',
            [CvApprovalController::class, 'master']
        );

        /*
        |--------------------------------------------------------------------------
        | CV Approval Listing
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/',
            [CvApprovalController::class, 'index']
        );
        Route::post(
    '/tracker-preview',
    [CvApprovalController::class, 'previewTracker']
);

Route::post(
    '/tracker-save',
    [CvApprovalController::class, 'saveTracker']
);

        /*
        |--------------------------------------------------------------------------
        | Send Candidate For CV Approval
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/request',
            [CvApprovalController::class, 'requestApproval']
        );

        /*
        |--------------------------------------------------------------------------
        | Review CV Approval
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/{approvalId}/review',
            [CvApprovalController::class, 'review']
        )->whereNumber('approvalId');

        /*
        |--------------------------------------------------------------------------
        | Remove Pending CV Approval
        |--------------------------------------------------------------------------
        */

        Route::delete(
            '/{approvalId}',
            [CvApprovalController::class, 'destroy']
        )->whereNumber('approvalId');
    });
    //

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
    Route::get('/candidates/{id}/form-details', [
        CandidateController::class,
        'formDetails',
    ])->whereNumber('id');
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
| Fast Resume Import V2
|--------------------------------------------------------------------------
|
| Keep all fast resume import routes before /candidates/{id}.
|
*/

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
    Route::delete(
        '/candidates/{id}',
        [CandidateController::class, 'destroy']
    )->whereNumber('id');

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

    Route::get(
        '/pipelines/jobs/{job_id}/tracking',
        [PipelineController::class, 'jobTracking']
    )->whereNumber('job_id');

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
    Route::get(
        '{id}/preparation-attachment',
        [InterviewController::class, 'downloadPreparationAttachment']
    )->name('ats.interviews.preparation-attachment');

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
    Route::post('/offers/{id}/send', [
        OfferController::class,
        'sendOffer',
    ])->whereNumber('id');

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

    /*
    |--------------------------------------------------------------------------
    | Companies - fixed/static routes first
    |--------------------------------------------------------------------------
    |
    | Keep static/fixed company routes before dynamic company ID routes.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Company Masters
    |--------------------------------------------------------------------------
    */

    Route::get('/companies/master', [
        CompanyController::class,
        'companyMaster',
    ]);

    Route::get('/companies/internal-owners/master', [
        CompanyController::class,
        'internalOwnersMaster',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Company Listing / Save
    |--------------------------------------------------------------------------
    */

    Route::get('/companies', [
        CompanyController::class,
        'index',
    ]);

    Route::post('/companies/save', [
        CompanyController::class,
        'save',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Company HR - fixed/static routes first
    |--------------------------------------------------------------------------
    |
    | Keep /hr/master, /hr/save and /hr/import before routes containing {hrId}.
    |
    */

    Route::get('/companies/{companyId}/hr/master', [
        CompanyHrContactController::class,
        'hrMaster',
    ])->whereNumber('companyId');

    Route::post('/companies/{companyId}/hr/save', [
        CompanyHrContactController::class,
        'save',
    ])->whereNumber('companyId');

    Route::post('/companies/{companyId}/hr/import', [
        CompanyHrContactController::class,
        'import',
    ])->whereNumber('companyId');

    /*
    |--------------------------------------------------------------------------
    | Company HR Comments
    |--------------------------------------------------------------------------
    |
    | Keep comment routes before generic HR detail/delete routes.
    |
    */

    Route::post('/companies/{companyId}/hr/{hrId}/comments', [
        CompanyHrContactController::class,
        'addComment',
    ])
        ->whereNumber('companyId')
        ->whereNumber('hrId');

    Route::get('/companies/{companyId}/hr/{hrId}/comments', [
        CompanyHrContactController::class,
        'comments',
    ])
        ->whereNumber('companyId')
        ->whereNumber('hrId');

    /*
    |--------------------------------------------------------------------------
    | Company HR Specific ID Actions
    |--------------------------------------------------------------------------
    */

    Route::post('/companies/{companyId}/hr/{hrId}/primary', [
        CompanyHrContactController::class,
        'setPrimary',
    ])
        ->whereNumber('companyId')
        ->whereNumber('hrId');

    /*
    |--------------------------------------------------------------------------
    | Company HR Detail / Delete
    |--------------------------------------------------------------------------
    */

    Route::get('/companies/{companyId}/hr/{hrId}', [
        CompanyHrContactController::class,
        'show',
    ])
        ->whereNumber('companyId')
        ->whereNumber('hrId');

    Route::delete('/companies/{companyId}/hr/{hrId}', [
        CompanyHrContactController::class,
        'destroy',
    ])
        ->whereNumber('companyId')
        ->whereNumber('hrId');

    /*
    |--------------------------------------------------------------------------
    | Company Specific Actions
    |--------------------------------------------------------------------------
    */

    Route::post('/companies/{companyId}/status', [
        CompanyController::class,
        'changeStatus',
    ])->whereNumber('companyId');

    /*
    |--------------------------------------------------------------------------
    | Generic Company Routes Last
    |--------------------------------------------------------------------------
    */

    Route::get('/companies/{id}', [
        CompanyController::class,
        'show',
    ])->whereNumber('id');

    Route::delete('/companies/{id}', [
        CompanyController::class,
        'destroy',
    ])->whereNumber('id');

    /*
|--------------------------------------------------------------------------
| Corphive Integration
|--------------------------------------------------------------------------
*/

    /*
    |--------------------------------------------------------------------------
    | Corphive User Bulk Check And Mapping
    |--------------------------------------------------------------------------
    */

    Route::post(
        '/corphive/users/bulk-check-and-map',
        [
            CorphiveJobIntegrationController::class,
            'bulkCheckAndMapCorphiveUsers',
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | Corphive Job Approval List
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/corphive/job-approval-list',
        [
            CorphiveJobIntegrationController::class,
            'approvalList',
        ]
    );

    Route::prefix('corphive/jobs')->group(function () {

        Route::post(
            '/save',
            [
                CorphiveJobIntegrationController::class,
                'save',
            ]
        );

        Route::get(
            '/',
            [
                CorphiveJobIntegrationController::class,
                'index',
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Status Change
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/status',
            [
                CorphiveJobIntegrationController::class,
                'changeStatus',
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Delete
        |--------------------------------------------------------------------------
        */

        Route::delete(
            '/delete',
            [
                CorphiveJobIntegrationController::class,
                'destroy',
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Single Details
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/{id}',
            [
                CorphiveJobIntegrationController::class,
                'show',
            ]
        )->whereNumber('id');
    });

    Route::prefix('corphive/applications')->group(function () {

        /*
        |--------------------------------------------------------------------------
        | Applications Listing
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/',
            [
                CorphiveApplicationIntegrationController::class,
                'index',
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Application / Applicant Details
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/details',
            [
                CorphiveApplicationIntegrationController::class,
                'show',
            ]
        );

    });
    Route::prefix('notifications')->group(function () {

        Route::get(
            '/',
            [AtsNotificationController::class, 'index']
        );

        Route::get(
            '/unread-count',
            [AtsNotificationController::class, 'unreadCount']
        );

        Route::post(
            '/read-all',
            [AtsNotificationController::class, 'markAllAsRead']
        );

        Route::post(
            '/{id}/read',
            [AtsNotificationController::class, 'markAsRead']
        );

        Route::delete(
            '/clear-read',
            [AtsNotificationController::class, 'clearRead']
        );

        Route::delete(
            '/{id}',
            [AtsNotificationController::class, 'destroy']
        );
    });

    Route::prefix('job-merging')->group(function () {

        // Job matching list with percentage
        Route::get('/suggestions', [
            JobMergeController::class,
            'suggestions',
        ]);

        // Create / Update merge request
        Route::post('/requests', [
            JobMergeController::class,
            'store',
        ]);

        // Merge request listing
        Route::get('/requests', [
            JobMergeController::class,
            'index',
        ]);

        // Merge request details
        Route::get('/requests/{id}', [
            JobMergeController::class,
            'show',
        ])->whereNumber('id');

        // NEW: Single job details within merge request
        Route::get('/requests/{id}/jobs/{jobId}', [
            JobMergeController::class,
            'jobDetails',
        ])->whereNumber('id')->whereNumber('jobId');

        // Approve / Reject merge request
        Route::post('/approvals/{id}/decision', [
            JobMergeController::class,
            'decision',
        ])->whereNumber('id');

        // Cancel pending merge request
        Route::post('/requests/{id}/cancel', [
            JobMergeController::class,
            'cancel',
        ])->whereNumber('id');
        // Delete merge request (creator only)
        Route::delete('/requests/{id}', [
            JobMergeController::class,
            'destroy',
        ])->whereNumber('id');

    });
});
