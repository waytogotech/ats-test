<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use App\Models\TempEntity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeeker;
use App\Models\JobSeeker\JobSeekerPreferredJob;
use App\Models\User\RolePermission;
use App\Models\User;

class JobSeekerPreferredJobController extends Controller
{
   public function index()
{
    $preferred_job = JobSeekerPreferredJob::with('industry', 'functionalArea', 'location', 'jobRoles', 'jobType')
        ->where('job_seeker_id', AuthUser()->id)
        ->select(
            'id',
            'industry_id',
            'functional_area_id',
            'location_id',
            'expected_ctc',
            'job_type_id',
        )
        ->first();

    $tempData = TempEntity::where('via_user_id', AuthUser()->id)->latest()->get();
    
    $data = [];

    if ($preferred_job) {
        $skills = $preferred_job->jobRoles()->pluck('name');

        $industry_other = '';
        $functional_area_other = '';
        $job_role_other = '';

        
        $job_role_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                                                  ->where('key_type', 'job_role_other')
                                                  ->where('row_id', $preferred_job->id)
                                                  ->latest()
                                                  ->first();
        $job_role_other = $job_role_other_entity ? $job_role_other_entity->key : '';
                    
        $industry_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                                                  ->where('key_type', 'industry_other')
                                                  ->where('row_id', $preferred_job->id)
                                                  ->latest()
                                                  ->first();
        $industry_other = $industry_other_entity ? $industry_other_entity->key : '';
       $functional_area_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                                                  ->where('key_type', 'functional_area_other')
                                                  ->where('row_id', $preferred_job->id)
                                                  ->latest()
                                                  ->first();
        $functional_area_other = $functional_area_other_entity ? $functional_area_other_entity->key : '';
                    
        $data = [
            'id' => $preferred_job->id,
            'industry_id' => $preferred_job->industry_id,
            'industry_name' => $preferred_job->industry ? $preferred_job->industry->name : '',
            'industry_other' => $preferred_job->industry_id != 1989 ? '' : $industry_other,
            'job_role' => $skills,
            'job_role_other' => $preferred_job->jobRoles->contains('id', 1986) ? $job_role_other: '',
            'functional_area_id' => $preferred_job->functional_area_id,
            'functional_area' => $preferred_job->functionalArea ? $preferred_job->functionalArea->name : '',
            'functional_area_other' => $preferred_job->functional_area_id != 1559 ? '' : $functional_area_other,
            'location_id' => $preferred_job->location_id,
            'location' => $preferred_job->location ? $preferred_job->location->city_name : '',
            'expected_ctc' => $preferred_job->expected_ctc,
            'job_type_id' => $preferred_job->job_type_id,
            'job_type' => $preferred_job->jobType ? $preferred_job->jobType->name : '',
        ];
    }

    return response()->json(data_res(200, Config::get('api_messages.preferred_job'), $data), 200);
}




    public function update(Request $request)
    {
        try{
          $validator = Validator::make($request->all(), [
    'industry_id' => 'required',
    'functional_area_id' => 'required|exists:wa_master_functional_areas,id',
    'job_role_id' => 'required|array',
    'job_role_id.*' => 'exists:wa_master_entities,id',
    'location_id' => 'required|exists:wa_master_cities,id',
    'expected_ctc' => 'nullable|numeric',
    'job_type_id' => 'required|exists:wa_master_entities,id',
    'industry_other' => $request->industry_id == '1989' ? 'required|string' : 'nullable|string',
    'functional_area_other' => $request->functional_area_id == '1559' ? 'required|string' : 'nullable|string',
    'job_role_other' => in_array('1986', $request->job_role_id) ? 'required|string' : 'nullable|string',
        ]);




            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $data = [
                'industry_id' => $request->industry_id,
                'functional_area_id' => $request->functional_area_id,
                'location_id' => $request->location_id,
                'expected_ctc' => $request->expected_ctc,
                'job_type_id' => $request->job_type_id,
            ];

            $jobSeekerId = AuthUser()->id;

            $jobSeekerPreferred = JobSeekerPreferredJob::where('job_seeker_id', $jobSeekerId)->first();

            if ($jobSeekerPreferred) {
                $jobSeekerPreferred->update($data);
                $jobSeekerPreferred->jobRoles()->sync($request->job_role_id);
            } else {
                $jobSeekerPreferred = JobSeekerPreferredJob::create(array_merge($data, ['job_seeker_id' => $jobSeekerId]));
                $jobSeekerPreferred->jobRoles()->sync($request->job_role_id);
            }
            $otherKeys = [
                'industry_other',
                'functional_area_other',
                'job_role_other',
            ];

            foreach ($otherKeys as $key) {
                if (!empty($request->$key)) {
                    $data = [
                        'row_id' => $jobSeekerPreferred->id,
                        'via_user_type' => 'job_seeker',
                        'via_user_id' => AuthUser()->id,
                        'model' => JobSeekerPreferredJob::class,
                        'key' => $request->$key,
                        'key_type' => $key,
                    ];
                    TempEntity::create($data);
                }
            }

            $preferred_job = JobSeekerPreferredJob::with('industry', 'functionalArea', 'location', 'jobRoles', 'jobType')
                ->where('job_seeker_id', AuthUser()->id)
                ->select(
                    'id',
                    'industry_id',
                    'functional_area_id',
                    'location_id',
                    'expected_ctc',
                    'job_type_id',
                )
                ->first();
            $preferred_job_data = [];
            if ($preferred_job) {
                
                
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
                    
                    
                $skills = $preferred_job->jobRoles()->pluck('name');
                $preferred_job_data = [
                    'id' => $preferred_job->id,
                    'industry_name' => $preferred_job->industry ? $preferred_job->industry->name : '',
                    'job_role' => $skills,
                    'functional_area' => $preferred_job->functionalArea ? $preferred_job->functionalArea->name : '',
                    'location' => $preferred_job->location ? $preferred_job->location->city_name : '',
                    'expected_ctc' => $preferred_job->expected_ctc,
                    'job_type' => $preferred_job->jobType ? $preferred_job->jobType->name : '',
                ];
            }
            return response()->json(data_res(200, Config::get('api_messages.preferred_job_update'), $preferred_job_data), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the job seeker preferred details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
}
