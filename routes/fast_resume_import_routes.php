<?php

use App\Http\Controllers\Api\Candidates\FastResumeImport\FastResumeImportController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')
    ->prefix('candidates/fast-resume-imports')
    ->group(function () {
        Route::post('/', [FastResumeImportController::class, 'upload'])
            ->name('candidates.fast-resume-imports.upload');

        Route::get('/{batchId}/status', [FastResumeImportController::class, 'status'])
            ->name('candidates.fast-resume-imports.status');

        Route::get('/{batchId}/items', [FastResumeImportController::class, 'items'])
            ->name('candidates.fast-resume-imports.items');
    });
