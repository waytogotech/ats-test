<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use Illuminate\Http\Request;
use App\Models\JobSeeker\JobSeeker;
use App\Models\User\RolePermission;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeekerCompetency;
use App\Models\JobSeeker\JobSeekerRoleSpecific;

class JobSeekerCompetencyController extends Controller
{
    public function jobSeeker_competency_store(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'work_level_competency_id' => 'required|numeric|exists:wa_master_work_level_competency,id',
                'core_competency_id' => 'required|exists:wa_master_core_competencies,id|array',
                'core_competency_id.*' => 'numeric',
                'leadership_competency_id' => 'required|exists:wa_master_leadership_competencies,id|array',
                'leadership_competency_id.*' => 'numeric',
                'role_specific' => 'nullable|array',
                'role_specific.*' => 'string'
            ]);
    
            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
    
            $jobSeeker = JobSeeker::find(AuthUser()->id);
    
            if (!$jobSeeker) {
                return response()->json(data_res(200, Config::get('api_messages.user_not_found'), []), 200);
            }
    
            $job_seeker_competency = JobSeekerCompetency::where('job_seeker_id', AuthUser()->id)->first();
            if ($job_seeker_competency) {
                // If record exists, update it
                $job_seeker_competency->update(['work_level_competency_id' => $request->work_level_competency_id]);
            } else {
                $job_seeker_competency = JobSeekerCompetency::create([
                    'job_seeker_id' => AuthUser()->id,
                    'work_level_competency_id' => $request->work_level_competency_id,
                ]);
            }
    
            $jobSeeker->coreCompetency()->sync($request->core_competency_id);
    
            $jobSeeker->leadershipCompetency()->sync($request->leadership_competency_id);
    
            $jobSeeker->roleSpecific()->sync($request->role_specific);
    
             if($jobSeeker->coreCompetency){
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
                 
                $core_competency_details = $jobSeeker->coreCompetency->map(function ($competency) {
                    return ['id' => $competency->id, 'name' => $competency->name];
                })->toArray();
             }else {$core_competency_details = [];}
             if($jobSeeker->leadershipCompetency){
                $leadership_competency_details = $jobSeeker->leadershipCompetency->map(function ($competency) {
                    return ['id' => $competency->id, 'name' => $competency->name];
                })->toArray();
            }else {$leadership_competency_details = []; }
            
            $response = [
                'work_level_competency_id' => $jobSeeker->workLevel?$jobSeeker->workLevel->id:'',
                'work_level_competency_name' => $jobSeeker->workLevel?$jobSeeker->workLevel->name:'',
                'core_competency' =>  $core_competency_details,
                'leadership_competency_' =>  $leadership_competency_details,
                'role_specific' =>  $request->role_specific
            ];
    
            return response()->json(data_res(200, Config::get('api_messages.job_details_store'), $response), 200);
    
        } catch (Exception $e) {
            // Log error
            Log::error('An exception occurred while storing job basic details: ' . $e->getMessage());
            // Return error response
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
        
    public function jobseeker_competency()
    {
        if(Authuser()->work_experience == 'Experienced'){
        $work__competency = JobSeekerCompetency::where('job_seeker_id', AuthUser()->id)->select('id', 'job_seeker_id', 'work_level_competency_id')->first();
    
        $jobSeeker = JobSeeker::with([
            'workLevel.workLevel:id,name',
            'coreCompetency:id,name,work_level_competency_id',
            'leadershipCompetency:id,name,work_level_competency_id'
        ])->where('id', AuthUser()->id)->first();
    
        $syncedRoleSpecific = JobSeekerRoleSpecific::where('job_seeker_id', AuthUser()->id)
            ->select('id', 'job_seeker_id', 'role_specific')
            ->get();
    if($jobSeeker->coreCompetency){
        $coreCompetencyDetails = $jobSeeker->coreCompetency->map(function ($competency) {
            return [
                'id' => $competency->id,
                'name' => $competency->name
            ];
        })->toArray();
        
    }else{ $coreCompetencyDetails = []; }
      if($jobSeeker->leadershipCompetency){
        $leadershipCompetencyDetails = $jobSeeker->leadershipCompetency->map(function ($competency) {
            return [
                'id' => $competency->id,
                'name' => $competency->name
            ];
        })->toArray();
      }else{$leadershipCompetencyDetails = [];}
        $syncedRoleSpecificDetails = $syncedRoleSpecific->map(function ($role) {
            return [
                'id' => $role->id,
                'name' => $role->role_specific
            ];
        })->toArray();
    
        $response = [
           'work_level_competency_id' => $jobSeeker->workLevel->work_level_competency_id ?? '', // "work_level_competency_id": 1,
            'work_level_competency_name' => $jobSeeker->workLevel->workLevel->name ?? '', // "name": "Individual"

            'core_competency' => $coreCompetencyDetails,
            'leadership_competency' => $leadershipCompetencyDetails,
            'role_specific' => $syncedRoleSpecificDetails
        ];
        }else{
            $response = [];
        }
    
        return response()->json(data_res(200, Config::get('api_messages.job_seeker_summary'), $response), 200);
    }
    
    
}
