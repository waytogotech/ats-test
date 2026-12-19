<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Models\Common\LoginOtp;
use App\Mail\Common\EmailOTP;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\Common\EmailOtpVerification;
use App\Models\JobSeeker\JobSeeker;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeekerBlockCompany;
use App\Models\JobSeeker\JobSeekerProfileVisibility;
use App\Models\JobSeeker\JobSeekerManageCommunication;

class JobSeekerSettingsController extends Controller
{
    
    public function email_mobile()
   {
        $contacts = JobSeeker::where('id', AuthUser()->id)
            ->select(
                'id',
                'email',
                'mobile_number'
            )
            ->first();
        return response()->json(data_res(200, Config::get('api_messages.js_profile_visibility'), $contacts), 200);
    }
    public function profile_visibility_index()
    {
        $jobSeekerProfileVisibility = JobSeekerProfileVisibility::with('visibilityStatus')
            ->where('job_seeker_id', AuthUser()->id)
            ->select(
                'id',
                'visibility_status_id'
            )
            ->first();
        $data = [];
        if ($jobSeekerProfileVisibility) {
            $data = [
                'visibility_status_id' => $jobSeekerProfileVisibility->visibility_status_id,
                'visibility_status' => $jobSeekerProfileVisibility->visibilityStatus->name
            ];
        }
        return response()->json(data_res(200, Config::get('api_messages.js_profile_visibility'), $data), 200);
    }
    public function profile_visibility_update(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'visibility_status_id' => 'required|numeric|exists:wa_master_statuses,id',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $jobSeekerProfileVisibility = JobSeekerProfileVisibility::updateOrCreate(
                ['job_seeker_id' => AuthUser()->id],
                request()->all()
            );

            $jobSeekerProfileVisibility = JobSeekerProfileVisibility::with('visibilityStatus')
                ->where('job_seeker_id', AuthUser()->id)
                ->select(
                    'id',
                    'visibility_status_id'
                )
                ->first();
            $data = [];
            if ($jobSeekerProfileVisibility) {
                $data = [
                    'visibility_status_id' => $jobSeekerProfileVisibility->visibility_status_id,
                    'visibility_status' => $jobSeekerProfileVisibility->visibilityStatus->name
                ];
            }
            return response()->json(data_res(200, Config::get('api_messages.js_profile_visibility_update'), $data), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while storing job seeker profile visibility details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function manage_communication_index()
    {
        $jobSeekerManageCommunication = JobSeekerManageCommunication::where('job_seeker_id', AuthUser()->id)
            ->select(
                'is_job_notification',
                'is_career_notification',
                'is_application_update_notification',
                'is_sms_notification',
                'is_email_notification',
                'is_whatsapp_notification',
            )
            ->first();
        return response()->json(data_res(200, Config::get('api_messages.js_manage_communication'), $jobSeekerManageCommunication), 200);
    }
    public function manage_communication_update(Request $request)
    {
        try {
            
            $validator = Validator::make($request->all(), [
                'is_job_notification' => 'required|numeric|in:0,1',
                'is_career_notification' => 'required|numeric|in:0,1',
                'is_application_update_notification' => 'required|numeric|in:0,1',
                'is_sms_notification' => 'required|numeric|in:0,1',
                'is_email_notification' => 'required|numeric|in:0,1',
                'is_whatsapp_notification' => 'required|numeric|in:0,1',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
          
            
           $jobSeekerManageCommunication = JobSeekerManageCommunication::firstOrNew(
        ['job_seeker_id' => AuthUser()->id]
    );

    // Update the communication preferences, setting defaults where not provided
    $jobSeekerManageCommunication->is_job_notification = $request->has('is_job_notification') ? $request->is_job_notification : 0;
    $jobSeekerManageCommunication->is_career_notification = $request->has('is_career_notification') ? $request->is_career_notification : 0;
    $jobSeekerManageCommunication->is_application_update_notification = $request->has('is_application_update_notification') ? $request->is_application_update_notification : 0;
    $jobSeekerManageCommunication->is_sms_notification = $request->has('is_sms_notification') ? $request->is_sms_notification : 0;
    $jobSeekerManageCommunication->is_email_notification = $request->has('is_email_notification') ? $request->is_email_notification : 0;
    $jobSeekerManageCommunication->is_whatsapp_notification = $request->has('is_whatsapp_notification') ? $request->is_whatsapp_notification : 0;

    // Save the communication preferences
    $jobSeekerManageCommunication->save();
            $data = JobSeekerManageCommunication::where('job_seeker_id', AuthUser()->id)
                ->select(
                    'is_job_notification',
                    'is_career_notification',
                    'is_application_update_notification',
                    'is_sms_notification',
                    'is_email_notification',
                    'is_whatsapp_notification',
                )
                ->first();
            return response()->json(data_res(200, Config::get('api_messages.js_profile_visibility_update'), $data), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while storing job seeker manage communication details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function block_company_index()
    {
        $jobSeekerBlockCompanies = JobSeekerBlockCompany::with('companyName')
            ->where('job_seeker_id', AuthUser()->id)
            ->select(
                'id',
                'company_id',
            )
            ->orderByDesc('created_at')
            ->get();

        $data = [];

        foreach ($jobSeekerBlockCompanies as $blockCompany) {
            $data[] = [
                'id' => $blockCompany->id,
                'company_id' => $blockCompany->company_id,
                'company_name' => $blockCompany->companyName->name,
            ];
        }
        return response()->json(data_res(200, Config::get('api_messages.js_block_company'), $data), 200);
    }
    public function block_company_store(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'company_id' => 'required|numeric|exists:wa_master_entities,id',
                Rule::unique('wa_job_seeker_block_companies', 'company_id')
                    ->where(function ($query) {
                        $query->where('job_seeker_id', AuthUser()->id);
                    }),
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $jobSeekerId = AuthUser()->id;
            $companyId = $request->company_id;

            $isCompanyTaken = JobSeekerBlockCompany::where('job_seeker_id', $jobSeekerId)
                ->where('company_id', $companyId)
                ->exists();

            if ($isCompanyTaken) {
                $validator->errors()->add('company_id', 'This company has already been taken by this job seeker.');
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            } else {
                $jobSeekerBlockCompany = JobSeekerBlockCompany::create(array_merge(request()->all(), [
                    'job_seeker_id' => $jobSeekerId,
                ]));
            }

            $jobSeekerBlockCompany = JobSeekerBlockCompany::with('companyName')
                ->where('job_seeker_id', AuthUser()->id)
                ->select(
                    'id',
                    'company_id',
                )
                ->latest('created_at')
                ->first();
                $data =[];
            if ($jobSeekerBlockCompany) {
                $data = [
                    'id' => $jobSeekerBlockCompany->id,
                    'company_id' => $jobSeekerBlockCompany->company_id,
                    'company_name' => $jobSeekerBlockCompany->companyName->name,
                ];
            }
            return response()->json(data_res(200, Config::get('api_messages.js_block_company_store'), $data), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while storing job seeker block company details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function block_company_destroy(Request $request)
    {
       try {
            $jobSeekerBlockCompany = JobSeekerBlockCompany::find($request->id);
        
            if ($jobSeekerBlockCompany) {
                $jobSeekerBlockCompany->delete();
                return response()->json(data_res(200, Config::get('api_messages.js_block_company_destroy'), $jobSeekerBlockCompany), 200);
            } else {
                return response()->json(data_res(404, Config::get('company not found'), ''), 404);
            }
        } catch (\Exception $e) {
            Log::error('An exception occurred while deleting job seeker block company details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.failed_to_delete'), ''), 500);
        }
    }

    // this is for mobile number update
    public function generate_otp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'mobile_number' => 'required|numeric|digits:10|unique:wa_job_seekers,mobile_number,'. AuthUser()->id,
            ]);


            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            
           

            $otp = random_int(100000, 999999);
            // $otp = '123456';

            LoginOtp::create([
                'country_code' => '+91',
                'mobile_number' => $request->mobile_number,
                'type' => 'job_seeker',
                'otp' => $otp,
                'expires_at' => Carbon::now()->addMinutes(5),
            ]);
                // send otp by mobile
                $numberList = json_encode(array("" . $request->mobile_number . ""));
                $message = json_encode("Dear , Your verification code is " . $otp . ". PLEASE DO NOT SHARE IT WITH ANYONE. Thank you. Team Workassist. WRKAST");
                $senderId = json_encode("WRKAST");
                //$apikey = json_encode("ck6ci95ss0003pmqogw2edijw");
                $apikey = json_encode("cllaptv9a0001i1qx6opdeupw");
                $templateId = json_encode("1707165303280010923");
                $startProcess = curl_init();
                curl_setopt($startProcess, CURLOPT_URL, "https://smsapi.edumarcsms.com/api/v1/sendsms");
                curl_setopt($startProcess, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($startProcess, CURLOPT_MAXREDIRS, 10);
                curl_setopt($startProcess, CURLOPT_TIMEOUT, 30);
                curl_setopt($startProcess, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
                curl_setopt($startProcess, CURLOPT_POST, true);
                curl_setopt($startProcess, CURLOPT_POSTFIELDS, "{\n\"apikey\":$apikey ,\n\"number\":$numberList,\n\"message\":$message,\n\"templateId\":$templateId,\n\"senderId\": $senderId\n}");
                curl_setopt($startProcess, CURLOPT_HTTPHEADER, array("content-type: application/json"));
                $receiveData = curl_exec($startProcess);
                $finalResponse = json_decode($receiveData, true);

                // send otp by mobile //
            return response()->json(data_res(200, Config::get('api_messages.otp_send') . ' ' . $request->mobile_number, $request->mobile_number), 200);
        } catch (\Exception $e) {

            Log::error('An exception occurred while sending OTP: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function verify_otp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'mobile_number' => 'required|numeric',
                'otp' => 'required|digits:6',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $latestOtp = LoginOtp::where(['country_code' => '+91', 'mobile_number' => $request->mobile_number, 'type' => 'job_seeker'])
                ->latest()
                ->first();

            if ($latestOtp && $latestOtp->otp == $request->otp && $latestOtp->expires_at > Carbon::now()) {

                $latestOtp->delete();

                JobSeeker::where('id', AuthUser()->id)->update(['mobile_number' => $request->mobile_number, 'mobile_verified_at' => Carbon::now()]);

                $data = JobSeeker::where('id', AuthUser()->id)
                    ->select(
                        'mobile_number',
                    )
                    ->first();
                return response()->json(data_res(200, Config::get('api_messages.otp_verified'), $data));
            } else {
                return response()->json(data_res(201, Config::get('api_messages.otp_incorrect'), ''), 201);
            }
        } catch (Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    // this is for email number update
    public function email_generate_otp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email|unique:wa_job_seekers,email,'. AuthUser()->id,
            ]);


            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $otp = random_int(100000, 999999);
            // $otp = '123456';
            

            EmailOtpVerification::create([
                'email' => $request->email,
                'type' => 'job_seeker',
                'otp' => $otp,
                'expires_at' => Carbon::now()->addMinutes(5),
            ]);
            $details = [
                'first_name' => AuthUser()->first_name,
                'otp' => $otp,
                'subject' => 'OTP for update email id'
            ];
            if ($details) {
                Mail::to($request->email)->send(new EmailOTP($details));
            }
            return response()->json(data_res(200, Config::get('api_messages.email_otp_send') . ' ' . $request->email, $request->email), 200);
        } catch (\Exception $e) {

            Log::error('An exception occurred while sending OTP: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function email_verify_otp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email',
                'otp' => 'required|digits:6',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $latestOtp = EmailOtpVerification::where(['email' => $request->email, 'type' => 'job_seeker'])
                ->latest()
                ->first();

            if ($latestOtp && $latestOtp->otp == $request->otp && $latestOtp->expires_at > Carbon::now()) {

                $latestOtp->delete();

                JobSeeker::where('id', AuthUser()->id)->update(['email' => $request->email, 'email_verified_at' => Carbon::now()]);

                $data = JobSeeker::where('id', AuthUser()->id)
                    ->select(
                        'email',
                    )
                    ->first();
                return response()->json(data_res(200, Config::get('api_messages.otp_verified'), $data));
            } else {
                return response()->json(data_res(201, Config::get('api_messages.otp_incorrect'), ''), 201);
            }
        } catch (Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
}
