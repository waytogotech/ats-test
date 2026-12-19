<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use Illuminate\Http\Request;
use App\Models\Job\JobApplication;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class JobSeekerApplicationControlller extends Controller
{
    public function index(){

        try {
            $applications = JobApplication::with(['jobBasicDetail' => function ($query) {
                $query->select('id', 'job_title','slug','recruiter_id','ctc_type','min_ctc','max_ctc','fixed_ctc','job_post_date');
            },'applicationStatus:id,type,name','jobBasicDetail.jobLocation:id,city_name','jobBasicDetail.recruiter:id,first_name,middle_name,last_name',
            'jobBasicDetail.recruiter.companyDetails:recruiter_id,company_name,company_logo,website_url','jobBasicDetail.primaryResponsibilityDetail.jobScreeningQuestions'])->where('job_seeker_id', AuthUser()->id)
                ->orderBy('created_at', 'desc')
                ->paginate(10);
               

            return response()->json(data_res(200, Config::get('api_messages.job_details'), $applications), 200);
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
    
     public function individual_job_appilcation(Request $request){

        try {
            $validator = Validator::make($request->all(), [
                'job_id' => 'required|numeric|exists:wa_job_basic_details,id'
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $applications = JobApplication::with(['jobBasicDetail' => function ($query) {
                $query->select('id', 'job_title','recruiter_id','ctc_type','min_ctc','max_ctc','fixed_ctc');
            },'applicationStatus:id,type,name','jobBasicDetail.jobLocation:id,city_name','jobBasicDetail.recruiter:id,first_name,middle_name,last_name',
            'jobBasicDetail.recruiter.companyDetails:recruiter_id,company_name,company_logo,website_url'])
            ->where('job_seeker_id', AuthUser()->id)
            ->where('job_id', $request->job_id)
            ->first();
               
            return response()->json(data_res(200, Config::get('api_messages.job_details'), $applications), 200);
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
