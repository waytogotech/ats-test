<?php

namespace App\Http\Controllers\Api\V1\Recruiter;

use Exception;
use App\Models\User\Blog;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Models\Job\JobApplication;
use App\Models\Job\JobBasicDetail;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class DashboardController extends Controller
{
    public function dashboard_cards()
    {
        try {
            $recruiterId = AuthUser()->id;

            // Retrieve the active jobs of the recruiter
            $activeJobsCount = JobBasicDetail::where('recruiter_id', $recruiterId)
                ->where(['status_id' => 26, 'is_published' => 2])   //status 26 - Active & published - 2 means published
                ->count();

            // Retrieve the count of applied candidates for the recruiter's jobs
            $appliedCandidatesCount = JobApplication::whereIn('job_id', function ($query) use ($recruiterId) {
                $query->select('id')
                    ->from('wa_job_basic_details')
                    ->where('recruiter_id', $recruiterId);
            })->count();

            // Retrieve the count of shortlisted candidates for the recruiter's jobs
            $shortlistedCandidatesCount = JobApplication::whereIn('job_id', function ($query) use ($recruiterId) {
                $query->select('id')
                    ->from('wa_job_basic_details')
                    ->where('recruiter_id', $recruiterId);
            })->where('application_status_id', 19) // 19 - Shortlisted candidate
                ->count();

            // Retrieve the count of on-hold candidates for the recruiter's jobs
            $onHoldCandidatesCount = JobApplication::whereIn('job_id', function ($query) use ($recruiterId) {
                $query->select('id')
                    ->from('wa_job_basic_details')
                    ->where('recruiter_id', $recruiterId);
            })->where('application_status_id', 17) // 17 - On-Hold candidates status
                ->count();

            $dashboardData = [
                'active_jobs' => $activeJobsCount,
                'applied_candidates' => $appliedCandidatesCount,
                'shortlisted_candidates' => $shortlistedCandidatesCount,
                'on_hold_candidates' => $onHoldCandidatesCount,
            ];

            return response()->json(data_res(200, Config::get('api_messages.job_details'), $dashboardData), 200);
        } catch (ModelNotFoundException $e) {
            // Handle the case where a model (record) was not found
            Log::error('Model not found: ' . $e->getMessage());
            return response()->json(['message' => 'Resource not found.'], Response::HTTP_NOT_FOUND);
        } catch (QueryException $e) {
            // Handle database query exceptions
            Log::error('Database error: ' . $e->getMessage());
            return response()->json(['message' => 'Database error.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (Exception $e) {
            // Handle other exceptions
            Log::error('An error occurred: ' . $e->getMessage());
            return response()->json(['message' => 'An error occurred.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
    public function all_jobs_title(Request $request)
    {
        $query = JobBasicDetail::select(
           
            'job_title',
            'status_id',
            'is_published',
            'created_at'
        )
        ->where('recruiter_id', AuthUser()->id)
        // ->where('is_published', 2)
        ->whereIn('status_id', [26, 24, 29, 25, 30, 31]); 

       
        $job_basic_details = $query->orderByDesc('created_at')->get();

        return response()->json(data_res(200, Config::get('api_messages.job_details'), $job_basic_details), 200);
    }
    public function recruiter_blogs(Request $request)
    {
        $blogList = Blog::with(['blogCategory' => function ($query) {
            $query->select('id', 'name');
        }, 'postedBy' => function ($query) {
            $query->select('id', 'first_name', 'last_name');
            $query->with('userImage:id,user_id,user_image');
        }, 'blogImage' => function ($query) {
            $query->select('blog_id', 'blog_image');
        }])
            ->select('id', 'blog_title', 'blog_slug', 'blog_details', 'blog_category_id', 'status_id', 'posted_by_id')
            ->orderBy('created_at', 'desc');

        // Check if the request has 'blog_title' parameter
        if ($request->has('blog_title')) {
            $blog_title = $request->input('blog_title');

            $blogList->where(function ($query) use ($blog_title) {
                $query->where('blog_title', 'like', '%' . $blog_title . '%');
            });
        }

        $blogList = $blogList->where(['status_id' => 37, 'is_post' => 2])->orderByDesc('created_at')->take(3)->get();
        // status 37 Active

        if ($blogList->isEmpty()) {
            return response()->json(data_res(201, Config::get('api_messages.blogs_not_found'), []), 201);
        }

        return response()->json(data_res(200, Config::get('api_messages.blogs_details'), $blogList), 200);
    }
    
    public function job_report(Request $request)
{
    try {
        // Define the base query to fetch job details
        $totalAppliedCandidatesCount = JobApplication::whereIn('job_id', function ($query) {
            $query->select('id')
                ->from('wa_job_basic_details')
                ->where('recruiter_id', AuthUser()->id);
        })->count();

        $query = JobBasicDetail::with([
            'recruiter:id,first_name,middle_name,last_name',
            'status:id,type,name'
        ])->select(
            'id',
            'recruiter_id',
            'job_title',
            'slug',
            'status_id',
            'is_published',
            'view_count',
            'created_at'
        )->where('recruiter_id', AuthUser()->id);

        if ($request->has(['from_date', 'to_date'])) {
            $query->whereBetween('created_at', [
                \Carbon\Carbon::createFromFormat('d-m-Y', $request->input('from_date'))->startOfDay(),
                \Carbon\Carbon::createFromFormat('d-m-Y', $request->input('to_date'))->endOfDay()
            ]);
        }

        if ($request->has('job_title')) {
            $query->where('job_title', 'like', '%' . $request->input('job_title') . '%');
        }

        if ($request->has('status_id')) {
            $query->where('status_id', $request->input('status_id'));
        }

        if ($request->has('status_name')) {
            $query->whereHas('status', function ($subQuery) use ($request) {
                $subQuery->where('name', $request->input('status_name'));
            });
        }

        if ($request->has('orderby')) {
            $orderby = $request->input('orderby');
            $query->orderBy('created_at', $orderby);
        }

        // Fetch job details
        $job_basic_details = $query->orderByDesc('created_at')->paginate(10);

        foreach ($job_basic_details as $job_basic_detail) {
            $jobId = $job_basic_detail->id;

            $counts = JobApplication::selectRaw('COUNT(*) as total_count, 
                SUM(application_status_id = 19) as shortlisted_count, 
                SUM(application_status_id = 16) as rejected_count, 
                SUM(read_at_by_recruiter IS NULL) as new_count')
                ->where('job_id', $jobId)
                ->first();

            $job_basic_detail->allAppliedCandidatesCount = $counts->total_count ?? 0;
            $job_basic_detail->newAppliedCandidatesCount = $counts->new_count ?? 0;
            $job_basic_detail->shortlistedCandidatesCount = $counts->shortlisted_count ?? 0;
            $job_basic_detail->rejectedCandidatesCount = $counts->rejected_count ?? 0;
        }

        $postedJobsCount = JobBasicDetail::where('recruiter_id', AuthUser()->id)->count();

        $activeJobsCount = JobBasicDetail::where('recruiter_id', AuthUser()->id)
            ->where('status_id', 26) // Status 26: Active
            ->where('is_published', 2) // is_published 2: Published
            ->count();

        $expiredJobsCount = JobBasicDetail::where('recruiter_id', AuthUser()->id)
            ->where('status_id', 30) // Status 30: Expired
            ->count();

        $count = [
            'postedJobsCount' => $postedJobsCount ?? 0,
            'activeJobsCount' => $activeJobsCount ?? 0,
            'expiredJobsCount' => $expiredJobsCount ?? 0,
            'totalJobApplications' => $totalAppliedCandidatesCount,
        ];

        // Custom pagination logic
        $currentPage = $job_basic_details->currentPage();
        $lastPage = $job_basic_details->lastPage();
        $paginationLinks = [];

        $paginationLinks[] = [
            'url' => $job_basic_details->previousPageUrl(),
            'label' => '&laquo; Previous',
            'active' => false
        ];

        // Always show the first 3 pages
        for ($i = 1; $i <= min(3, $lastPage); $i++) {
            $paginationLinks[] = [
                'url' => $job_basic_details->url($i),
                'label' => $i,
                'active' => $i == $currentPage
            ];
        }

        // Add ellipsis if needed
        if ($currentPage > 4) {
            $paginationLinks[] = [
                'url' => null,
                'label' => '...',
                'active' => false
            ];
        }

        // Add the current page if it's between the first 3 and last 2 pages
        if ($currentPage > 3 && $currentPage < $lastPage - 2) {
            $paginationLinks[] = [
                'url' => $job_basic_details->url($currentPage),
                'label' => $currentPage,
                'active' => true
            ];
        }

        // Add ellipsis if needed
        if ($currentPage < $lastPage - 2) {
            $paginationLinks[] = [
                'url' => null,
                'label' => '...',
                'active' => false
            ];
        }

        // Always show the last 2 pages
        for ($i = max(4, $lastPage - 1); $i <= $lastPage; $i++) {
            $paginationLinks[] = [
                'url' => $job_basic_details->url($i),
                'label' => $i,
                'active' => $i == $currentPage
            ];
        }

        $paginationLinks[] = [
            'url' => $job_basic_details->nextPageUrl(),
            'label' => 'Next &raquo;',
            'active' => false
        ];

        // Combine data for response
        $combineData = [
            'job_basic_details' => ['data'=>$job_basic_details->items(),'links' => $paginationLinks],
            'count' => $count,
            
        ];

        // Check the data structure before returning
        if (empty($combineData['job_basic_details'])) {
            Log::error('No job basic details found.');
            return response()->json(['message' => 'No job basic details found.'], Response::HTTP_NOT_FOUND);
        }

    
        return response()->json(data_res(200, Config::get('api_messages.job_details'), $combineData), 200);
    } catch (ModelNotFoundException $e) {
        // Handle the case where a model (record) was not found
        Log::error('Model not found: ' . $e->getMessage());
        return response()->json(['message' => 'Resource not found.'], Response::HTTP_NOT_FOUND);
    } catch (QueryException $e) {
        // Handle database query exceptions
        Log::error('Database error: ' . $e->getMessage());
        return response()->json(['message' => 'Database error.'], Response::HTTP_INTERNAL_SERVER_ERROR);
    } catch (Exception $e) {
        // Handle other exceptions
        Log::error('An error occurred: ' . $e->getMessage());
        return response()->json(['message' => 'An error occurred.'], Response::HTTP_INTERNAL_SERVER_ERROR);
    }
}



}
