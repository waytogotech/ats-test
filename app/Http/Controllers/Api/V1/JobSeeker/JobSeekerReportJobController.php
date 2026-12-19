<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeekerReportJob;
use App\Models\JobSeeker\JobSeekerReportCompany;

class JobSeekerReportJobController extends Controller
{
    public function job_seeker_report_job(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'job_id' => 'required|numeric|exists:wa_job_basic_details,id',
                'report_reason_id' => 'required|numeric|exists:wa_master_report,id',
                'report_reason_comment' => 'required|string',
                'is_job_remove' => 'required|numeric|in:0,1'
                 ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $reportJobData = [
                'job_id' => $request->job_id,
                'report_reason_id' => $request->report_reason_id,
                'report_reason_comment' => $request->report_reason_comment,
                'job_seeker_id' => AuthUser()->id,
                'is_job_remove' => $request->is_job_remove
            ];

            $jobSeekerReportJob = JobSeekerReportJob::where(['job_seeker_id' => AuthUser()->id,'job_id' => $request->job_id])->first();

            if ($jobSeekerReportJob) {
                $jobSeekerReportJob->update($reportJobData);
            } else {
                $jobSeekerReportJob = jobSeekerReportJob::create($reportJobData);
            }
          
           
     return response()->json(data_res(200, Config::get('api_messages.job_report_detail'), $jobSeekerReportJob), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the job seeker Report job details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    public function all_job_seeker_report_job()
    {
        try {

            $jobSeekerReportJob = JobSeekerReportJob::where('job_seeker_id',AuthUser()->id)->get();
            
     return response()->json(data_res(200, Config::get('api_messages.job_report_detail'),$jobSeekerReportJob), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the job seeker Report job details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }

    public function job_seeker_report_company(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'recruiter_id' => 'required|numeric|exists:wa_recruiters,id',
                'report_reason_id' => 'required|numeric|exists:wa_master_report,id',
                'report_reason_comment' => 'required|string',
                'is_recruiter_remove' => 'required|numeric|in:0,1'
                 ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $reportCompanyData = [
                'recruiter_id' => $request->recruiter_id,
                'report_reason_id' => $request->report_reason_id,
                'report_reason_comment' => $request->report_reason_comment,
                'job_seeker_id' => AuthUser()->id,
                'is_recruiter_remove' => $request->is_recruiter_remove
            ];

            $jobSeekerReportCompany = JobSeekerReportCompany::where(['job_seeker_id' => AuthUser()->id,'recruiter_id' => $request->recruiter_id])->first();

            if ($jobSeekerReportCompany) {
                $jobSeekerReportCompany->update($reportCompanyData);
            } else {
                $jobSeekerReportCompany = JobSeekerReportCompany::create($reportCompanyData);
            }
          
           
     return response()->json(data_res(200, Config::get('api_messages.job_report_detail'), $jobSeekerReportCompany), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the job seeker Report job details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
}
