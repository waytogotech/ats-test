<?php

use App\Http\Controllers\Api\Approval\BulkEmailApprovalResponseController;
use App\Http\Controllers\Api\Approval\EmailApprovalController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    return view('welcome');
});

/*
|--------------------------------------------------------------------------
| Public Email Approval Response
|--------------------------------------------------------------------------
*/

Route::get(
    '/email-approval/respond/{token}',
    [EmailApprovalController::class, 'showResponsePage']
)
    ->middleware('throttle:30,1')
    ->name('email-approval.respond');

Route::post(
    '/email-approval/respond/{token}',
    [EmailApprovalController::class, 'submitResponse']
)
    ->middleware('throttle:10,1')
    ->name('email-approval.submit');

/*
|--------------------------------------------------------------------------
| Public Bulk Email Approval Response
|--------------------------------------------------------------------------
*/

Route::prefix('bulk-email-approvals')->group(function () {

    // Show Candidate Approval Page
    Route::get(
        '/respond/{token}',
        [
            BulkEmailApprovalResponseController::class,
            'showResponsePage',
        ]
    )
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:30,1')
        ->name('bulk-email-approvals.respond');

    // Submit Individual Candidate Approval
    Route::post(
        '/respond/{token}/{itemId}',
        [
            BulkEmailApprovalResponseController::class,
            'submitResponse',
        ]
    )
        ->where('token', '[A-Za-z0-9]{64}')
        ->whereNumber('itemId')
        ->middleware('throttle:30,1')
        ->name('bulk-email-approvals.submit');

    // Secure Candidate Resume View
    Route::get(
        '/resume/{token}/{itemId}',
        [
            BulkEmailApprovalResponseController::class,
            'viewResume',
        ]
    )
        ->where('token', '[A-Za-z0-9]{64}')
        ->whereNumber('itemId')
        ->middleware('throttle:60,1')
        ->name('bulk-email-approvals.resume');
});
