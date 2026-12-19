<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeeker;
use App\Models\JobSeeker\JobSeekerCertification;
use App\Models\User\RolePermission;
use App\Models\User;

class JobSeekerCertificationController extends Controller
{

    public function index()
    {
        $jobSeekerCertifications = JobSeekerCertification::with('issueMonth', 'issueYear', 'expirationMonth', 'expirationYear')
            ->where('job_seeker_id', AuthUser()->id)
            ->select(
                'id',
                'certification_name',
                'issue_by',
                'does_expire',
                'certification_url',
                'issue_month_id',
                'issue_year_id',
                'expiration_month_id',
                'expiration_year_id',
            )
            ->orderByDesc('created_at')
            ->get();

        $data = [];

        foreach ($jobSeekerCertifications as $jobSeekerCertification) {
            $data[] = [
                'id' => $jobSeekerCertification->id ?? '',
                'certification_name' => $jobSeekerCertification->certification_name ?? '',
                'issue_by' => $jobSeekerCertification->issue_by ?? '',
                'does_expire' => $jobSeekerCertification->does_expire ?? '',
                'certification_url' => $jobSeekerCertification->certification_url ?? '',
                'issue_month_id' => $jobSeekerCertification->issue_month_id,
                'issue_month' => $jobSeekerCertification->issueMonth ? $jobSeekerCertification->issueMonth->name : '',
                'issue_year_id' => $jobSeekerCertification->issue_year_id,
                'issue_year' => $jobSeekerCertification->issueYear ? $jobSeekerCertification->issueYear->name : '',
                'expiration_month_id' => $jobSeekerCertification->expiration_month_id,
                'expiration_month' => $jobSeekerCertification->expirationMonth ? $jobSeekerCertification->expirationMonth->name : '',
                'expiration_year_id' => $jobSeekerCertification->expiration_year_id,
                'expiration_year' => $jobSeekerCertification->expirationYear ? $jobSeekerCertification->expirationYear->name : '',
            ];
        }
        return response()->json(data_res(200, Config::get('api_messages.js_certification'), $data), 200);
    }

    public function store(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'certification_name' => 'required|string',
                'issue_by' => 'required|string',
                'does_expire' => 'boolean',
                'certification_url' => 'nullable|url',
                'issue_month_id' => 'required|exists:wa_master_entities,id',
                'issue_year_id' => 'required|exists:wa_master_entities,id',
                'expiration_month_id' =>  $request->does_expire == 0?'required|exists:wa_master_entities,id':'nullable|exists:wa_master_entities,id',
                'expiration_year_id' =>  $request->does_expire == 0?'required|exists:wa_master_entities,id':'nullable|exists:wa_master_entities,id',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $job_seeker_certification = JobSeekerCertification::create(array_merge(request()->all(), [
                'job_seeker_id' => AuthUser()->id,
            ]));

            $jobSeekerCertification = JobSeekerCertification::with('issueMonth', 'issueYear', 'expirationMonth', 'expirationYear')
                ->where(['job_seeker_id' => AuthUser()->id, 'id' => $job_seeker_certification->id])
                ->select(
                    'id',
                    'certification_name',
                    'issue_by',
                    'does_expire',
                    'certification_url',
                    'issue_month_id',
                    'issue_year_id',
                    'expiration_month_id',
                    'expiration_year_id',
                )
                ->orderByDesc('created_at')
                ->first();
            $data = [];
            if ($jobSeekerCertification) {
                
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
                
                $data = [
                    'id' => $jobSeekerCertification->id ?? '',
                    'certification_name' => $jobSeekerCertification->certification_name ?? '',
                    'issue_by' => $jobSeekerCertification->issue_by ?? '',
                    'does_expire' => $jobSeekerCertification->does_expire ?? '',
                    'certification_url' => $jobSeekerCertification->certification_url ?? '',
                    'issue_month' => $jobSeekerCertification->issueMonth ? $jobSeekerCertification->issueMonth->name : '',
                    'issue_year' => $jobSeekerCertification->issueYear ? $jobSeekerCertification->issueYear->name : '',
                    'expiration_month' => $jobSeekerCertification->expirationMonth ? $jobSeekerCertification->expirationMonth->name : '',
                    'expiration_year' => $jobSeekerCertification->expirationYear ? $jobSeekerCertification->expirationYear->name : '',
                ];
            }
            return response()->json(data_res(200, Config::get('api_messages.js_certification_store'), $data), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while storing job seeker certification details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function update(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'id' => 'required|exists:wa_job_seeker_certifications,id',
                'certification_name' => 'required|string',
                'issue_by' => 'required|string',
                'does_expire' => 'boolean',
                'certification_url' => 'nullable|url',
                'issue_month_id' => 'required|exists:wa_master_entities,id',
                'issue_year_id' => 'required|exists:wa_master_entities,id',
                'expiration_month_id' =>  $request->does_expire == 0?'required|exists:wa_master_entities,id':'nullable|exists:wa_master_entities,id',
                'expiration_year_id' =>  $request->does_expire == 0?'required|exists:wa_master_entities,id':'nullable|exists:wa_master_entities,id',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            try {
                $jobSeekerCertification = JobSeekerCertification::find($request->id);
                $jobSeekerCertification->certification_name = $request->certification_name;
                $jobSeekerCertification->issue_by = $request->issue_by;
                $jobSeekerCertification->issue_month_id = $request->issue_month_id;
                $jobSeekerCertification->issue_year_id = $request->issue_year_id;
                $jobSeekerCertification->does_expire = $request->does_expire;
                $jobSeekerCertification->expiration_month_id = $request->expiration_month_id;
                $jobSeekerCertification->expiration_year_id = $request->expiration_year_id;
                $jobSeekerCertification->job_seeker_id = AuthUser()->id;
                $jobSeekerCertification->save();
            } catch (\Exception $e) {
                return response()->json(data_res(500, Config::get('api_messages.id_not_find'), ''), 500);
            }
            $jobSeekerCertificationData = JobSeekerCertification::with('issueMonth', 'issueYear', 'expirationMonth', 'expirationYear')
                ->where(['job_seeker_id' => AuthUser()->id, 'id' => $jobSeekerCertification->id])
                ->select(
                    'id',
                    'certification_name',
                    'issue_by',
                    'does_expire',
                    'certification_url',
                    'issue_month_id',
                    'issue_year_id',
                    'expiration_month_id',
                    'expiration_year_id',
                )
                ->orderByDesc('created_at')
                ->first();
            $data = [];
            if ($jobSeekerCertificationData) {
                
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
                    
                    
                $data = [
                    'id' => $jobSeekerCertificationData->id ?? '',
                    'certification_name' => $jobSeekerCertificationData->certification_name ?? '',
                    'issue_by' => $jobSeekerCertificationData->issue_by ?? '',
                    'does_expire' => $jobSeekerCertificationData->does_expire ?? '',
                    'certification_url' => $jobSeekerCertificationData->certification_url ?? '',
                    'issue_month' => $jobSeekerCertificationData->issueMonth ? $jobSeekerCertificationData->issueMonth->name : '',
                    'issue_year' => $jobSeekerCertificationData->issueYear ? $jobSeekerCertificationData->issueYear->name : '',
                    'expiration_month' => $jobSeekerCertificationData->expirationMonth ? $jobSeekerCertificationData->expirationMonth->name : '',
                    'expiration_year' => $jobSeekerCertificationData->expirationYear ? $jobSeekerCertificationData->expirationYear->name : '',
                ];
            }
            return response()->json(data_res(200, Config::get('api_messages.js_certification_update'), $data), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while updating job seeker certification details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function destroy(Request $request)
    {
        try {
            $jobSeekerCertification = JobSeekerCertification::findOrFail($request->certification_detail_id);
            $jobSeekerCertification->delete();

            return response()->json(data_res(200, Config::get('api_messages.js_certification_destroy'), ''), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while deleting job seeker certification details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.failed_to_delete'), ''), 500);
        }
    }
}
