<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use App\Models\User;
use Illuminate\Http\Request;
use App\Models\JobSeeker\JobSeeker;
use App\Models\User\RolePermission;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use App\Models\JobSeeker\JobSeekerResume;
use Illuminate\Support\Facades\Validator;

class JobSeekerProfileResumeController extends Controller
{
    public function index()
    {
        $resume = JobSeekerResume::where('job_seeker_id', AuthUser()->id)
            ->select('resume')
            ->first();
            if($resume)
            {
            $filenameWithTimestamp = basename($resume->resume); // Get the filename with timestamp
            $parts = explode("**", $filenameWithTimestamp); // Split the filename by "**"
            $filename = end($parts); // Get the last part which is the filename
            $resume->file_name = $filename;
            }
        return response()->json(data_res(200, Config::get('api_messages.job_seeker_resume'), $resume), 200);
    }
   public function update(Request $request)
    {
        try {
           $validator = Validator::make($request->all(), [
                'resume' => 'required|mimetypes:application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/rtf,application/pdf|max:3072',
            ], [
                'resume.required' => 'The resume file is required.',
                'resume.mimetypes' => 'Supported file formats: doc, rtf, docx, pdf.',
                'resume.max' => 'The resume file must be up to 3 MB.',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $jobSeekerId = AuthUser()->id;
            $jobSeeker = JobSeeker::where('id', $jobSeekerId)
                ->select('mobile_number')
                ->first();
            if ($request->hasFile('resume')) {
                
                $path = Storage::disk('s3')->put('resumes', $request->file('resume'));
                $resumeFilePath = Storage::disk('s3')->url($path);

                $resume = JobSeekerResume::updateOrCreate(
                    ['job_seeker_id' => $jobSeekerId],
                    ['resume' => $resumeFilePath] // Save the file path in the database
                );
            }
            $data = JobSeekerResume::where('job_seeker_id', AuthUser()->id)
                ->select('resume')
                ->first();
                
                if($data)
                {
                    //bell notification
                    $roleIds = RolePermission::whereIn('element_id', [11, 12, 15, 16])->pluck('role_id')->unique()->all();
                     $permit_user_ids = User::whereHas('role', function ($query) use ($roleIds) {
                    $query->whereIn('role_id', $roleIds);
                     })->pluck('id')->toArray();
                    
                    $authUser =  JobSeeker::where('id', AuthUser()->id)->first();
                    if (!empty($permit_user_ids)) {
                            foreach ($permit_user_ids as $user_id) {
                                $sender_type = 'job_seeker';
                                $receiver_type = 'user';
                                $profile_image = '';
                                $message = $authUser->first_name . " " . $authUser->last_name . " has updated their resume.";
                                $from_id = $authUser->id;
                                $to_id = $user_id; // Use the user_id from the loop iteration
                                $url = 'job-seeker-manage/view/'.base64_encode($authUser->id);
                        
                                bellNotification($sender_type, $receiver_type, $profile_image, $message, $from_id, $to_id, $url);
                            }
                    }
                }
            return response()->json(data_res(200, Config::get('api_messages.job_seeker_resume_update'), $data), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the resume: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
}
