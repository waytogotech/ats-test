<?php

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
