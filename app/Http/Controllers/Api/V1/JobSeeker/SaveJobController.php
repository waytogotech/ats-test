<?php

namespace App\Http\Controllers\Api\V1\Job;

use Exception;
use App\Models\Job\SaveJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;

class SaveJobController extends Controller
{
    public function save_jobs()
    {
        
        $saveJobs_details = SaveJob::with([
            'jobBasicDetails' => function ($query) {
                $query->select('*')
                    ->with('industry:id,name', 'functionalArea:id,name','status:id,name','jobLocation:id,city_name',
                    'educationalQualification:id,name','minExperience:id,type','maxExperience:id,type','preferredSkill:id,type,name,short_code','jobLocation:id,city_name'
                ,'primaryResponsibilityDetail.jobType:type,name','primaryResponsibilityDetail.WorkPlaceType:type,name','primaryResponsibilityDetail.jobScreeningQuestions', 'jobApplications.applicationStatus');
            },
        ])->select(
                'id',
                'job_seeker_id',
                'job_id'
            )
            ->where('job_seeker_id', '=', AuthUser()->id)->paginate(25);
            
            if ($saveJobs_details) {
                return response()->json(data_res(200, Config::get('api_messages.job_details'), $saveJobs_details), 200);
            } else {
                return response()->json(data_res(200, Config::get('api_messages.job_details'), []), 200);
            }
        }
        public function save_job_store(Request $request)
        {
            try {
                $validator = Validator::make($request->all(), [
                    'job_id' => 'required|numeric|exists:wa_job_basic_details,id'
                ]);
        
                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }
        
                $jobId = $request->job_id;
                $jobSeekerId = AuthUser()->id;
        
                // Check if a record with the specified job_id and job_seeker_id exists
                $existingRecord = SaveJob::where('job_seeker_id', $jobSeekerId)
                    ->where('job_id', $jobId)
                    ->first();
        
                if ($existingRecord) {
                    // If the record exists, update it
                    $existingRecord->update([
                        'job_seeker_id' => $jobSeekerId,
                        'job_id' => $jobId
                        // Add any other fields you want to update
                    ]);
        
                    return response()->json(data_res(200, Config::get('api_messages.job_save'), $existingRecord), 200);
                }
        
                // If the record does not exist, create a new one
                $save_jobData = SaveJob::create([
                    'job_seeker_id' => $jobSeekerId,
                    'job_id' => $jobId
                    // Add any other fields you want to create
                ]);
        
                return response()->json(data_res(200, Config::get('api_messages.job_save'), $save_jobData), 200);
            } catch (Exception $e) {
                Log::error('An exception occurred during job saving: ' . $e->getMessage());
        
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
        }
        
    public function save_job_remove(Request $request)
{
    try {
        $validator = Validator::make($request->all(), [
            'job_id' => 'required|numeric|exists:wa_job_basic_details,id'
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $jobId = $request->job_id;

        // Check if the job exists for the authenticated user
        $existingJob = SaveJob::where('job_seeker_id', AuthUser()->id)
            ->where('job_id', $jobId)
            ->first();

        if (!$existingJob) {
            return response()->json(data_res(404, Config::get('api_messages.job_remove'), null), 404);
        }

        // Delete the saved job
        $removeJob = $existingJob->delete();

        if ($removeJob) {
            $data = true;
            return response()->json(data_res(200, Config::get('api_messages.job_remove'), $data), 200);
        } else {
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    } catch (Exception $e) {
        Log::error('An exception occurred during job removal: ' . $e->getMessage());

        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
    }
}

}
