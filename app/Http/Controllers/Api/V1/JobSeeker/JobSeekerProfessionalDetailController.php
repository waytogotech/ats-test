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
use App\Models\User\RolePermission;
use App\Models\User;
use App\Models\JobSeeker\JobSeekerProfessionalDetail;

class JobSeekerProfessionalDetailController extends Controller
{
   public function index()
{
    $professional_details = JobSeekerProfessionalDetail::with('skills', 'exp_month', 'exp_year', 'industry', 'functional_area', 'work_level', 'joining_availability','work_mode','job_type')
        ->where('job_seeker_id', AuthUser()->id)
        ->select(
            'id',
            'total_work_exp_months_id',
            'total_work_exp_years_id',
            'industry_id',
            'functional_area_id',
            'work_level_id',
            'work_mode_id',
            'job_type_id',
            'current_ctc',
            'joining_availability_id',
        )
        ->first();
    
    $data = [];
    $skills_other = '';
    $industry_other = '';
    $functional_area_other = '';
  
                if ($professional_details) {
                   $skills_other = '';
            $industry_other = '';
            $functional_area_other = '';
            
            // Check if skills array has values and then check for 'Other'
            $skills = $professional_details->skills()->pluck('name')->toArray();
            if (!empty($skills) && in_array('Other', $skills)) {
                $skills_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                                                  ->where('key_type', 'skills_other')
                                                //   ->where('row_id',  $professional_details->id)
                                                  ->latest()
                                                  ->first();
                $skills_other = $skills_other_entity ? $skills_other_entity->key : '';
            }
            
            // Check if industry_name array has values and then check for 'Other'
            $industry_name = $professional_details->industry()->pluck('name')->toArray();
            if (!empty($industry_name) && in_array('Other', $industry_name)) {
                $industry_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                                                  ->where('key_type', 'industry_other')
                                                //   ->where('row_id',  $professional_details->id)
                                                  ->latest()
                                                  ->first();
                $industry_other = $industry_other_entity ? $industry_other_entity->key : '';
            }
            
            // Check if functional_area_name array has values and then check for 'Other'
            $functional_area_name = $professional_details->functional_area()->pluck('name')->toArray();
            if (!empty($functional_area_name) && in_array('Other', $functional_area_name)) {
                $functional_area_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                                                  ->where('key_type', 'functional_area_other')
                                                //   ->where('row_id',  $professional_details->id)
                                                  ->latest()
                                                  ->first();
                $functional_area_other = $functional_area_other_entity ? $functional_area_other_entity->key : '';
            }

        $data = [
            'id' => $professional_details->id,
            'total_work_exp_months_id' => $professional_details->total_work_exp_months_id,
            'total_work_exp_months' => $professional_details->exp_month ? $professional_details->exp_month->name : '',
            'total_work_exp_years_id' => $professional_details->total_work_exp_years_id,
            'total_work_exp_years' => $professional_details->exp_year ? $professional_details->exp_year->name : '',
            'industry_id' => $professional_details->industry_id,
            'industry' => $professional_details->industry ? $professional_details->industry->name : '',
            'industry_other'=>$industry_other,
            'functional_area_id' => $professional_details->functional_area_id,
            'functional_area' => $professional_details->functional_area ? $professional_details->functional_area->name : '',
             'functional_area_other'=>$functional_area_other,
            'work_level_id' => $professional_details->work_level_id,
            'work_level' => $professional_details->work_level ? $professional_details->work_level->name : '',
            'work_mode_id' => $professional_details->work_mode_id,
            'work_mode' => $professional_details->work_mode ? $professional_details->work_mode->name : '',
            'job_type_id' => $professional_details->job_type_id,
            'job_type' => $professional_details->job_type ? $professional_details->job_type->name : '',
            'current_ctc' => $professional_details->current_ctc,
            'joining_availability_id' => $professional_details->joining_availability_id,
            'joining_availability' => $professional_details->joining_availability ? $professional_details->joining_availability->name : '',
            'skills' => $skills,
            "skills_other" => $skills_other,
        ];
    }
    return response()->json(data_res(200, Config::get('api_messages.professional_details'), $data), 200);
}

    public function update(Request $request)
{
    try {
        $validator = Validator::make($request->all(), [
            'total_work_exp_months_id' => 'required|exists:wa_master_entities,id',
            'total_work_exp_years_id' => 'required|exists:wa_master_entities,id',
            'industry_id' => 'required|exists:wa_master_entities,id',
            'functional_area_id' => 'required|exists:wa_master_functional_areas,id',
            'work_level_id' => 'nullable|exists:wa_master_entities,id',
            'work_mode_id' => 'required|exists:wa_master_entities,id',
            'job_type_id' => 'required|exists:wa_master_entities,id',
            'current_ctc' => 'nullable',
            'joining_availability_id' => 'nullable|exists:wa_master_entities,id',
            'skills' => 'nullable|array',
            'skills.*' => 'exists:wa_master_entities,id',
            'industry_other' => $request->industry_id == '1989' ? 'required|string' : 'nullable|string',
            'functional_area_other' => $request->functional_area_id == '1559' ? 'required|string' : 'nullable|string',
        ]);

        // Check if '1987' is present in the skills array, then make skills_other required
        $validator->sometimes('skills_other', 'required|string', function ($input) {
            return in_array('1987', $input->skills ?? []);
        });

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $data = [
            'total_work_exp_months_id' => $request->total_work_exp_months_id,
            'total_work_exp_years_id' => $request->total_work_exp_years_id,
            'industry_id' => $request->industry_id,
            'functional_area_id' => $request->functional_area_id,
            'work_level_id' => $request->work_level_id,
            'job_type_id' => $request->job_type_id,
            'work_mode_id' => $request->work_mode_id,
            'current_ctc' => $request->current_ctc,
            'joining_availability_id' => $request->joining_availability_id,
        ];

        $jobSeekerId = AuthUser()->id;

        $jobSeekerProfessionalDetail = JobSeekerProfessionalDetail::where('job_seeker_id', $jobSeekerId)->first();

        if ($jobSeekerProfessionalDetail) {
            $jobSeekerProfessionalDetail->update($data);
        } else {
            $data['job_seeker_id'] = $jobSeekerId;
            $jobSeekerProfessionalDetail = JobSeekerProfessionalDetail::create($data);
        }

        if ($jobSeekerProfessionalDetail) {
            if (AuthUser()->work_experience == 'Fresher') {
                $jobSeeker = JobSeeker::find(AuthUser()->id);
                if ($jobSeeker) {
                    $jobSeeker->update(['work_experience' => '1']);
                }
            }
        }

        $otherKeys = ['industry_other', 'functional_area_other', 'skills_other'];

        foreach ($otherKeys as $key) {
            if (!empty($request->$key)) {
                $existingTempEntity = TempEntity::where('via_user_id', $jobSeekerId)
                    ->where('key_type', $key)
                    ->latest()->first();

                if ($existingTempEntity) {
                    // Update existing record
                    $existingTempEntity->update(['key' => $request->$key]);
                } else {
                    // Create new record
                    $data = [
                        'row_id' => $jobSeekerProfessionalDetail->id,
                        'via_user_type' => 'job_seeker',
                        'via_user_id' => $jobSeekerId,
                        'model' => JobSeekerProfessionalDetail::class,
                        'key' => $request->$key,
                        'key_type' => $key,
                    ];
                    TempEntity::create($data);
                }
            }
        }

        $skills = $request->skills ?? [];

        $jobSeekerProfessionalDetail->skills()->sync($skills);

        $professional_details = JobSeekerProfessionalDetail::with('skills', 'exp_month', 'exp_year', 'industry', 'functional_area', 'work_level', 'joining_availability','work_mode','job_type')
            ->where('job_seeker_id', $jobSeekerId)
            ->select(
                'id',
                'total_work_exp_months_id',
                'total_work_exp_years_id',
                'industry_id',
                'functional_area_id',
                'work_level_id',
                'work_mode_id',
                'job_type_id',
                'current_ctc',
                'joining_availability_id',
            )
            ->first();

        $professional_details_data = [];
        if ($professional_details) {
            //bell notification
            $roleIds = RolePermission::whereIn('element_id', [11, 12, 15, 16])->pluck('role_id')->unique()->all();
            $permit_user_ids = User::whereHas('role', function ($query) use ($roleIds) {
                $query->whereIn('role_id', $roleIds);
            })->pluck('id')->toArray();

            $authUser =  JobSeeker::find($jobSeekerId);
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

            $skills = $professional_details->skills()->pluck('name');
            $professional_details_data = [
                'id' => $professional_details->id,
                'total_work_exp_months' => $professional_details->exp_month ? $professional_details->exp_month->name : '',
                'total_work_exp_years' => $professional_details->exp_year ? $professional_details->exp_year->name : '',
                'industry' => $professional_details->industry ? $professional_details->industry->name : '',
                'functional_area' => $professional_details->functional_area ? $professional_details->functional_area->name : '',
                'work_level' => $professional_details->work_level ? $professional_details->work_level->name : '',
                'current_ctc' => $professional_details->current_ctc,
                'work_mode' => $professional_details->work_mode->name,
                'job_type' => $professional_details->job_type->name,
                'joining_availability' => $professional_details->joining_availability ? $professional_details->joining_availability->name : '',
                'skills' => $skills,
            ];
        }

        return response()->json(data_res(200, Config::get('api_messages.professional_details_update'), $professional_details_data), 200);
    } catch (Exception $e) {
        Log::error('An exception occurred while updating the job seeker professional details: ' . $e->getMessage());
        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
    }
}

}
