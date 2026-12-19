<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use App\Models\TempEntity;
use App\Models\Common\Entity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\JobSeeker\JobSeeker;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeekerEmploymentDetail;
use App\Models\User\RolePermission;
use App\Models\User;

class JobSeekerEmploymentDetailController extends Controller
{
  public function index()
{
    $employementDetails = JobSeekerEmploymentDetail::with('jobRole', 'company', 'companyState', 'companyCity', 'workingSinceMonth', 'workingSinceYear', 'workingToMonth', 'workingToYear')
        ->where('job_seeker_id', AuthUser()->id)
        ->orderByRaw('is_currently_working DESC')
        ->orderByDesc('created_at')
        ->get();

    $data = [];
    foreach ($employementDetails as $index => $employementDetail) {
        $company_name = $employementDetail->company ? $employementDetail->company->name : '';
        $company_other = [];
        if ($company_name === 'Other') {
            $company_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                ->where('key_type', 'company_other')
                ->where('row_id', $employementDetail->id)
                ->latest()
                ->first();
            $company_other[] = $company_other_entity ? $company_other_entity->key : '';
        }

        $job_role_name = $employementDetail->jobRole ? $employementDetail->jobRole->name : '';
        $job_role_other = [];
        if ($job_role_name === 'Other') {
            $job_role_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                ->where('key_type', 'job_role_other')
                ->where('row_id', $employementDetail->id)
                ->latest()
                ->first();
            $job_role_other[] = $job_role_other_entity ? $job_role_other_entity->key : '';
        }

        $data[] = [
            'id' => $employementDetail->id ?? '',
            'job_role_id' => $employementDetail->job_role_id ?? '',
            'job_role_name' => $job_role_name, // No need to fetch again
            'job_role_other' => $job_role_other?$job_role_other[0]:'',
            'company_id' => $employementDetail->company_id ?? '',
            'company_name' => $company_name,
            'company_other' => $company_other?$company_other[0]:'',
            'company_state_id' => $employementDetail->company_state_id ?? '',
            'company_state' => $employementDetail->companyState ? $employementDetail->companyState->state_name : '',
            'company_city_id' => $employementDetail->company_city_id ?? '',
            'company_city' => $employementDetail->companyCity ? $employementDetail->companyCity->city_name : '',
            'working_since_month_id' => $employementDetail->working_since_month_id ?? '',
            'working_since_month' => $employementDetail->workingSinceMonth ? $employementDetail->workingSinceMonth->name : '',
            'working_since_year_id' => $employementDetail->working_since_year_id ?? '',
            'working_since_year' => $employementDetail->workingSinceYear ? $employementDetail->workingSinceYear->name : '',
            'working_to_month_id' => $employementDetail->working_to_month_id ?? '',
            'working_to_month' => $employementDetail->workingToMonth ? $employementDetail->workingToMonth->name : '',
            'working_to_year_id' => $employementDetail->working_to_year_id ?? '',
            'working_to_year' => $employementDetail->workingToYear ? $employementDetail->workingToYear->name : '',
            'is_currently_working' => $employementDetail->is_currently_working ?? '',
        ];
    }
    return response()->json(data_res(200, Config::get('api_messages.employment_details'), $data), 200);
}


   public function store(Request $request)
{
    try {
        $validator = Validator::make($request->all(), [
            'job_role_id' => 'required|exists:wa_master_entities,id',
            'company_id' => 'required|exists:wa_master_entities,id',
            'company_state_id' => 'required|exists:wa_master_states,id',
            'company_city_id' => 'required|exists:wa_master_cities,id',
            'working_since_month_id' => 'required|exists:wa_master_entities,id',
            'working_since_year_id' => 'required|exists:wa_master_entities,id',
            'working_to_month_id' => 'nullable|required_without:is_currently_working|required_if:is_currently_working,0|exists:wa_master_entities,id',
            'working_to_year_id' => 'nullable|required_without:is_currently_working|required_if:is_currently_working,0|exists:wa_master_entities,id',
            'is_currently_working' => 'nullable|boolean',
            // in case other option
            'company_other' => $request->company_id == '1990' ? 'required|string' : 'nullable|string',
            'job_role_other' => $request->job_role_id == '1986' ? 'required|string' : 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        // Check if there is any existing record with is_currently_working = 1
        if ($request->is_currently_working == 1) {
            $existingEmploymentDetail = JobSeekerEmploymentDetail::where('job_seeker_id', AuthUser()->id)
                ->where('is_currently_working', 1)
                ->latest()
                ->first();

            if ($existingEmploymentDetail) {
              $since_month = Entity::where('id',$request->working_since_month_id)->select('name')->first();
              $since_year =  Entity::where('id',$request->working_since_year_id)->select('name')->first();
                
               $to_month_id = Entity::where(['name'=>$since_month->name,'type'=>'working_to_month'])->select('id','name')->first();
               $to_year_id = Entity::where(['name'=>$since_year->name,'type'=>'working_to_year'])->select('id','name')->first();
                $existingEmploymentDetail->update([
                    'is_currently_working' => 0,
                    'working_to_month_id' => $to_month_id->id,
                    'working_to_year_id' => $to_year_id->id,
                ]);
            }
        }

        $jobSeekerEmploymentDetails = JobSeekerEmploymentDetail::create(array_merge($request->all(), [
            'job_seeker_id' => AuthUser()->id,
        ]));

        if ($jobSeekerEmploymentDetails) {
            if (AuthUser()->work_experience == 'Fresher') {
                $jobSeeker = JobSeeker::find(AuthUser()->id);
                if ($jobSeeker) {
                    $jobSeeker->update(['work_experience' => '1']);
                }
            }
        }

        $otherKeys = [
            'job_role_other',
            'company_other',
        ];

        foreach ($otherKeys as $key) {
            if (!empty($request->$key)) {
                // Create a new TempEntity
                $data = [
                    'row_id' => $jobSeekerEmploymentDetails->id,
                    'via_user_type' => 'job_seeker',
                    'via_user_id' => AuthUser()->id,
                    'model' => JobSeekerEmploymentDetail::class,
                    'key' => $request->$key,
                    'key_type' => $key,
                ];
                TempEntity::create($data);
            }
        }

        $employmentData = JobSeekerEmploymentDetail::with('jobRole', 'company', 'companyState', 'companyCity', 'workingSinceMonth', 'workingSinceYear', 'workingToMonth', 'workingToYear')
            ->where(['job_seeker_id' => AuthUser()->id, 'id' => $jobSeekerEmploymentDetails->id])
            ->select(
                'id',
                'job_role_id',
                'company_id',
                'company_state_id',
                'company_city_id',
                'working_since_month_id',
                'working_since_year_id',
                'working_to_month_id',
                'working_to_year_id',
                'is_currently_working',
            )
            ->latest('created_at')
            ->first();

        $employment_data = [];
        if ($employmentData) {
            //bell notification
            $roleIds = RolePermission::whereIn('element_id', [11, 12, 15, 16])->pluck('role_id')->unique()->all();
            $permit_user_ids = User::whereHas('role', function ($query) use ($roleIds) {
                $query->whereIn('role_id', $roleIds);
            })->pluck('id')->toArray();

            $authUser = JobSeeker::where('id', AuthUser()->id)->first();
            if (!empty($permit_user_ids)) {
                foreach ($permit_user_ids as $user_id) {
                    $sender_type = 'job_seeker';
                    $receiver_type = 'user';
                    $profile_image = '';
                    $message = $authUser->first_name . " " . $authUser->last_name . " has updated their profile information.";
                    $from_id = $authUser->id;
                    $to_id = $user_id; // Use the user_id from the loop iteration
                    $url = 'job-seeker-manage/view/' . base64_encode($authUser->id);

                    bellNotification($sender_type, $receiver_type, $profile_image, $message, $from_id, $to_id, $url);
                }
            }

            $employment_data = [
                'id' => $employmentData->id ?? '',
                'job_role_name' => $employmentData->jobRole ? $employmentData->jobRole->name : '',
                'company_name' => $employmentData->company ? $employmentData->company->name : '',
                'company_state' => $employmentData->companyState ? $employmentData->companyState->state_name : '',
                'companyCity' => $employmentData->companyCity ? $employmentData->companyCity->city_name : '',
                'working_since_month' => $employmentData->workingSinceMonth ? $employmentData->workingSinceMonth->name : '',
                'working_since_year' => $employmentData->workingSinceYear ? $employmentData->workingSinceYear->name : '',
                'working_to_month' => $employmentData->workingToMonth ? $employmentData->workingToMonth->name : '',
                'working_to_year' => $employmentData->workingToYear ? $employmentData->workingToYear->name : '',
                'is_currently_working' => $employmentData->is_currently_working ?? '',
            ];
        }
        return response()->json(data_res(200, Config::get('api_messages.employment_details_store'), $employment_data), 200);
    } catch (Exception $e) {
        Log::error('An exception occurred while storing job seeker employment details: ' . $e->getMessage());
        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
    }
}


   public function update(Request $request)
{
    try {
        $validator = Validator::make($request->all(), [
            'id' => 'required|exists:wa_job_seeker_employment_details,id',
            'job_role_id' => 'required|exists:wa_master_entities,id',
            'company_id' => 'required|exists:wa_master_entities,id',
            'company_state_id' => 'required|exists:wa_master_states,id',
            'company_city_id' => 'required|exists:wa_master_cities,id',
            'working_since_month_id' => 'required|exists:wa_master_entities,id',
            'working_since_year_id' => 'required|exists:wa_master_entities,id',
            'working_to_month_id' => 'nullable|required_without:is_currently_working|required_if:is_currently_working,0|exists:wa_master_entities,id',
            'working_to_year_id' => 'nullable|required_without:is_currently_working|required_if:is_currently_working,0|exists:wa_master_entities,id',
            'is_currently_working' => 'nullable|boolean',
            'company_other' => $request->company_id == '1990' ? 'required|string' : 'nullable|string',
            'job_role_other' => $request->job_role_id == '1986' ? 'required|string' : 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $jobSeekerEmploymentDetails = JobSeekerEmploymentDetail::find($request->id);

        // Check if there is any existing record with is_currently_working = 1
        if ($request->is_currently_working == 1) {
            $existingEmploymentDetail = JobSeekerEmploymentDetail::where('job_seeker_id', AuthUser()->id)
                ->where('is_currently_working', 1)
                ->where('id', '!=', $jobSeekerEmploymentDetails->id) // Exclude the current record
                ->latest()
                ->first();

            if ($existingEmploymentDetail) {
                $since_month = Entity::where('id',$request->working_since_month_id)->select('name')->first();
                $since_year =  Entity::where('id',$request->working_since_year_id)->select('name')->first();
                
               $to_month_id = Entity::where(['name'=>$since_month->name,'type'=>'working_to_month'])->select('id','name')->first();
               $to_year_id = Entity::where(['name'=>$since_year->name,'type'=>'working_to_year'])->select('id','name')->first();
                $existingEmploymentDetail->update([
                    'is_currently_working' => 0,
                    'working_to_month_id' => $to_month_id->id,
                    'working_to_year_id' => $to_year_id->id,
                ]);
            }
        }

        // Update the current record
        $jobSeekerEmploymentDetails->update([
            'job_role_id' => $request->job_role_id,
            'company_id' => $request->company_id,
            'company_state_id' => $request->company_state_id,
            'company_city_id' => $request->company_city_id,
            'working_since_month_id' => $request->working_since_month_id,
            'working_since_year_id' => $request->working_since_year_id,
            'working_to_month_id' => $request->working_to_month_id,
            'working_to_year_id' => $request->working_to_year_id,
            'is_currently_working' => $request->is_currently_working,
        ]);

        // Handle TempEntity creation for other fields
        $otherKeys = [
            'job_role_other',
            'company_other',
        ];

        foreach ($otherKeys as $key) {
            if (!empty($request->$key)) {
                $data = [
                    'row_id' => $jobSeekerEmploymentDetails->id,
                    'via_user_type' => 'job_seeker',
                    'via_user_id' => AuthUser()->id,
                    'model' => JobSeekerEmploymentDetail::class,
                    'key' => $request->$key,
                    'key_type' => $key,
                ];
                TempEntity::create($data);
            }
        }

        // Fetch updated employment data
        $employmentData = JobSeekerEmploymentDetail::with('jobRole', 'company', 'companyState', 'companyCity', 'workingSinceMonth', 'workingSinceYear', 'workingToMonth', 'workingToYear')
            ->where(['job_seeker_id' => AuthUser()->id, 'id' => $jobSeekerEmploymentDetails->id])
            ->select(
                'id',
                'job_role_id',
                'company_id',
                'company_state_id',
                'company_city_id',
                'working_since_month_id',
                'working_since_year_id',
                'working_to_month_id',
                'working_to_year_id',
                'is_currently_working'
            )
            ->latest('created_at')
            ->first();

        // Prepare employment data response
        $employment_data = [];
        if ($employmentData) {
            // Send bell notifications
            $roleIds = RolePermission::whereIn('element_id', [11, 12, 15, 16])->pluck('role_id')->unique()->all();
            $permit_user_ids = User::whereHas('role', function ($query) use ($roleIds) {
                $query->whereIn('role_id', $roleIds);
            })->pluck('id')->toArray();

            $authUser = JobSeeker::where('id', AuthUser()->id)->first();
            if (!empty($permit_user_ids)) {
                foreach ($permit_user_ids as $user_id) {
                    $sender_type = 'job_seeker';
                    $receiver_type = 'user';
                    $profile_image = '';
                    $message = $authUser->first_name . " " . $authUser->last_name . " has updated their profile information.";
                    $from_id = $authUser->id;
                    $to_id = $user_id; // Use the user_id from the loop iteration
                    $url = 'job-seeker-manage/view/' . base64_encode($authUser->id);

                    bellNotification($sender_type, $receiver_type, $profile_image, $message, $from_id, $to_id, $url);
                }
            }

            $employment_data = [
                'id' => $employmentData->id ?? '',
                'job_role_name' => $employmentData->jobRole ? $employmentData->jobRole->name : '',
                'company_name' => $employmentData->company ? $employmentData->company->name : '',
                'company_state' => $employmentData->companyState ? $employmentData->companyState->state_name : '',
                'companyCity' => $employmentData->companyCity ? $employmentData->companyCity->city_name : '',
                'working_since_month' => $employmentData->workingSinceMonth ? $employmentData->workingSinceMonth->name : '',
                'working_since_year' => $employmentData->workingSinceYear ? $employmentData->workingSinceYear->name : '',
                'working_to_month' => $employmentData->workingToMonth ? $employmentData->workingToMonth->name : '',
                'working_to_year' => $employmentData->workingToYear ? $employmentData->workingToYear->name : '',
                'is_currently_working' => $employmentData->is_currently_working ?? '',
            ];
        }
        return response()->json(data_res(200, Config::get('api_messages.employment_details_update'), $employment_data), 200);
    } catch (\Exception $e) {
        Log::error('An exception occurred while updating job seeker employment details: ' . $e->getMessage());
        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
    }
}


    public function destroy(Request $request)
    {
        try {
            $jobSeekerEmploymentDetails = JobSeekerEmploymentDetail::findOrFail($request->employment_detail_id);
            $jobSeekerEmploymentDetails->delete();

            return response()->json(data_res(200, Config::get('api_messages.employment_details_destroy'), ''), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while deleting job seeker employment details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.failed_to_delete'), ''), 500);
        }
    }
}
