<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters,
     * and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {

            $rateLimitKey =
                $request->user()?->id
                    ? 'user:' . $request->user()->id
                    : 'ip:' . $request->ip();

            /*
            |--------------------------------------------------------------------------
            | Bulk Resume Upload
            |--------------------------------------------------------------------------
            |
            | Large resume imports upload multiple chunks.
            | Keep a high dedicated limit for upload requests.
            |--------------------------------------------------------------------------
            */

            if (
                $request->routeIs(
                    'candidates.resume-imports.upload'
                )
            ) {
                return Limit::perMinute(1000)
                    ->by(
                        'resume-import-upload:'
                        . $rateLimitKey
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Resume Import Processing / Polling
            |--------------------------------------------------------------------------
            |
            | Resume import frontend polls status repeatedly and may also call
            | listing, retry and save endpoints while the import is active.
            |
            | Give these routes their own bucket so repeated polling does not
            | consume the normal ATS API rate limit.
            |--------------------------------------------------------------------------
            */

            if (
                $request->routeIs(
                    'candidates.resume-imports.status',
                    'candidates.resume-imports.index',
                    'candidates.resume-imports.retry',
                    'candidates.resume-imports.save',
                    'candidates.resume-imports.items.show',
                    'candidates.resume-imports.items.update',
                    'candidates.resume-imports.items.destroy'
                )
            ) {
                return Limit::perMinute(600)
                    ->by(
                        'resume-import-processing:'
                        . $rateLimitKey
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Normal ATS API
            |--------------------------------------------------------------------------
            |
            | ATS pages load multiple APIs together:
            |
            | - me
            | - candidates
            | - jobs
            | - companies
            | - master APIs
            | - states / cities
            | - approvals
            | - interviews
            |
            | 60 requests/minute is too low for this application.
            |--------------------------------------------------------------------------
            */

            return Limit::perMinute(300)
                ->by($rateLimitKey);
        });

        $this->routes(function () {

            Route::middleware('api')
                ->prefix('api')
                ->group(
                    base_path('routes/api.php')
                );

            Route::middleware('web')
                ->group(
                    base_path('routes/web.php')
                );
        });
    }
}