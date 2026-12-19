<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use Carbon\Carbon;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\JobSeeker\JobSeeker;
use App\Models\User\RolePermission;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use App\Models\JobSeeker\JobSeekerResume;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeekerPreferredJob;
use App\Models\JobSeeker\JobSeekerProfileImage;
use App\Models\JobSeeker\JobSeekerCertification;
use App\Models\JobSeeker\JobSeekerPersonalDetail;
use App\Models\JobSeeker\JobSeekerProfileSummary;
use App\Models\JobSeeker\JobSeekerEmploymentDetail;
use App\Models\JobSeeker\JobSeekerEducationalDetail;
use App\Notifications\JobSeeker\AccountModification;
use App\Models\JobSeeker\JobSeekerProfessionalDetail;

class JobSeekerBasicDetailController extends Controller
{
    private $lastUpdate;
    public function index()
    {
        $basic_details = JobSeeker::with(['profileImage',
        'resume' => function ($query) {
            $query->select('id', 'job_seeker_id', 'resume');
        }])
            ->select(
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'mobile_number',
            )->where('id', AuthUser()->id)->first();
        $data = [];
        if ($basic_details) {
            $profileImage = null;
            if ($basic_details->profileImage && $basic_details->profileImage->profile_image) {
                $profileImage = $basic_details->profileImage->profile_image;
            }
            
            if($basic_details->resume)
            {
            $filenameWithTimestamp = basename($basic_details->resume->resume); // Get the filename with timestamp
            $parts = explode("**", $filenameWithTimestamp); // Split the filename by "**"
            $filename = end($parts); // Get the last part which is the filename
            $basic_details->resume->file_name = $filename;
            }

            $data = [
                'first_name' => $basic_details->first_name ?? '',
                'middle_name' => $basic_details->middle_name ?? '',
                'last_name' => $basic_details->last_name ?? '',
                'email' => $basic_details->email ?? '',
                'mobile_number' => $basic_details->mobile_number ?? '',
                'profile_image' => $profileImage ?? '',
                'resume' =>  $basic_details->resume->resume ?? '',
                'file_name' =>  $basic_details->resume->file_name ?? '',
            ];
        }

        return response()->json(data_res(200, Config::get('api_messages.basic_details'), $data), 200);
    }

    public function update(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'first_name' => 'required|string',
                'middle_name' => 'nullable|string',
                'last_name' => 'required|string',
                'mobile_number' => 'required|numeric|unique:wa_job_seekers,mobile_number,' . AuthUser()->id,
                'email' => 'required|email|email:rfc,dns|unique:wa_job_seekers,email,' . AuthUser()->id,
                'profile_image' => 'nullable|file|mimes:jpeg,png,jpg,gif|max:3072',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $data = [
                'first_name' => $request->first_name,
                'middle_name' => $request->middle_name,
                'last_name' => $request->last_name,
                'mobile_number' => $request->mobile_number,
                'email' => $request->email,
            ];

            $jobSeekerId = AuthUser()->id;

            $jobSeeker = JobSeeker::find($jobSeekerId);

            if ($jobSeeker) {
                $jobSeeker->update($data);
            } else {
                $data['id'] = $jobSeekerId;
                $jobSeeker = JobSeeker::create($data);
            }

            // Handle profile image upload
            if ($request->hasFile('profile_image')) {

                $path = Storage::disk('s3')->put('profile_image', $request->file('profile_image'));
                $profile_image_path = Storage::disk('s3')->url($path);

                $profile = JobSeekerProfileImage::updateOrCreate(
                    ['job_seeker_id' => $jobSeekerId],
                    ['profile_image' => $profile_image_path]
                );
            }

            $basic_details = JobSeeker::with('profileImage')
                ->select(
                    'id',
                    'first_name',
                    'middle_name',
                    'last_name',
                    'email',
                    'mobile_number',
                )->where('id', AuthUser()->id)->first();

            $jobSeekerData = [];
            if ($basic_details) {
                $profileImage = null;
                if ($basic_details->profileImage && $basic_details->profileImage->profile_image) {
                    $profileImage = $basic_details->profileImage->profile_image;
                }

                $jobSeekerData = [
                    'first_name' => $basic_details->first_name ?? '',
                    'middle_name' => $basic_details->middle_name ?? '',
                    'last_name' => $basic_details->last_name ?? '',
                    'email' => $basic_details->email ?? '',
                    'mobile_number' => $basic_details->mobile_number ?? '',
                    'profile_image' => $profileImage ?? '',
                ];
                
                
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
                                $message = $authUser->first_name . " " . $authUser->last_name . " has updated their profile information.";
                                $from_id = $authUser->id;
                                $to_id = $user_id; // Use the user_id from the loop iteration
                                $url = 'job-seeker-manage/view/'.base64_encode($authUser->id);
                        
                                bellNotification($sender_type, $receiver_type, $profile_image, $message, $from_id, $to_id, $url);
                            }
                    }
            }

             // portal notifications

             $jobseeker = JobSeeker::where('id', AuthUser()->id)->first();
             $jobseeker->notify(new AccountModification());
 
             $notification = new AccountModification();
             $notificationData = $notification->toDatabase($jobseeker);
             $notificationData = array_merge($notificationData, [
                 'created_at' => now(),
                 'updated_at' => now(),
             ]);
 
             DB::table('wa_portal_notifications')->insert($notificationData);
            return response()->json(data_res(200, Config::get('api_messages.basic_details_update'), $jobSeekerData), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the job seeker basic details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    
    public function job_Seeker_progress_bar()
    {
        try {
            $progressBarData = JobSeeker::with('profileImage', 'summary','resume', 'educationQualification', 'certification', 'employment', 'personalDetails', 'professionalDetails', 'preferredJobs')
                ->where('id',AuthUser()->id)
                ->first();
            if ($progressBarData) {
                $lastUpdatedAt = Carbon::parse($progressBarData->updated_at);
                $relatedModels = [
                    $progressBarData->profileImage,
                    $progressBarData->summary,
                    $progressBarData->resume,
                    $progressBarData->educationQualification,
                    $progressBarData->certification,
                    $progressBarData->employment,
                    $progressBarData->personalDetails,
                    $progressBarData->professionalDetails,
                    $progressBarData->preferredJobs
                ];
            $a = 0;
                foreach ($relatedModels as $relatedModel) {
                    if ($relatedModel) {
                        // If the related model is a collection (hasMany relationship), loop through each item
                        if ($relatedModel instanceof \Illuminate\Database\Eloquent\Collection) {
                            foreach ($relatedModel as $item) {
                                if ($item && isset($item->updated_at)) {
                                    $lastUpdatedAt = max($lastUpdatedAt, $item->updated_at);
                                }
                            }
                        } else {
                            // If the related model is not a collection, check its updated_at directly
                            if ($relatedModel && isset($relatedModel->updated_at)) {
                                $lastUpdatedAt = max($lastUpdatedAt, $relatedModel->updated_at);
                            }
                        }
                    }
                }
                $daysSinceLastUpdate = $lastUpdatedAt->diffForHumans();
                $data = [
                    'profileImage' => JobSeekerProfileImage::where('job_seeker_id',AuthUser()->id)->first() ? 5 : 0,
                    'basicDetails' => $progressBarData ? 5 : 0,
                    'resume' => JobSeekerResume::where('job_seeker_id',AuthUser()->id)->first() ? 10 : 0,
                    'summary' => JobSeekerProfileSummary::where('job_seeker_id',AuthUser()->id)->first() ? 10 : 0,
                    'educationQualification' => JobSeekerEducationalDetail::where('job_seeker_id',AuthUser()->id)->first() ? 10 : 0,
                   'certification' => JobSeekerCertification::where('job_seeker_id',AuthUser()->id)->first() ? 10 : 0,
                    'employment' => JobSeekerEmploymentDetail::where('job_seeker_id',AuthUser()->id)->first() ? 10 : 0,
                    'personalDetails' => JobSeekerPersonalDetail::where('job_seeker_id',AuthUser()->id)->first() ? 15 : 0,
                    'professionalDetails' => JobSeekerProfessionalDetail::where('job_seeker_id',AuthUser()->id)->first() ? 15 : 0,
                    'preferredJobs' => JobSeekerPreferredJob::where('job_seeker_id',AuthUser()->id)->first() ? 10 : 0,
                    'profileLastUpdate' => $daysSinceLastUpdate
                ];
                return response()->json(data_res(200, Config::get('api_messages.basic_details_update'), $data), 200);
            } else {
                return response()->json(data_res(404, Config::get('api_messages.job_seeker_not_found'), null), 404);
            }
        } catch (\Exception $e) {
            Log::error('An exception occurred while getting the job seeker basic details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    
 private function updateLastUpdate($timestamp)
    {
        if ($timestamp && ($this->lastUpdate === null || $timestamp > $this->lastUpdate)) {
            $this->lastUpdate = $timestamp;
        }
    }
}
