<?php

namespace App\Http\Controllers\Api\V1\Recruiter;

use Exception;
use Illuminate\Http\Request;
use App\Models\Common\Entity;
use Illuminate\Support\Carbon;
use App\Models\Common\LoginOtp;
use App\Models\Job\JobApplication;
use App\Models\Job\JobBasicDetail;
use App\Models\Recruiter\Recruiter;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Mail\Common\EmailOTP;
use Illuminate\Support\Facades\Mail;
use App\Models\Recruiter\AboutCompany;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\Common\EmailOtpVerification;
use App\Models\Recruiter\RecruiterCompanyDetail;
use App\Models\Recruiter\RecruiterManageCommunication;
use App\Models\Recruiter\RecruiterManageAccountInformation;

class RecruiterSettingsController extends Controller
{

    public function manage_communication_index()
    {
        $RecruiterManageCommunication = RecruiterManageCommunication::where('recruiter_id', AuthUser()->id)
            ->select(
                'recruiter_id',
                'is_communication_preferences',
                'new_blog_update',
                'draft_job_post_reminder',
                'new_application_updates'
            )
            ->first();
        if ($RecruiterManageCommunication) {
            return response()->json(data_res(200, Config::get('api_messages.rs_manage_communication'), $RecruiterManageCommunication), 200);

        }
        return response()->json(data_res(200, Config::get('api_messages.rs_manage_communication'), []), 200);

    }
    public function manage_communication_update(Request $request)
{
    try {
        $validator = Validator::make($request->all(), [
            'is_communication_preferences' => 'nullable|numeric|in:0,1',
            'new_blog_update' => 'nullable|numeric|in:0,1',
            'draft_job_post_reminder' => 'nullable|numeric|in:0,1',
            'new_application_updates' => 'nullable|numeric|in:0,1'
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        // Check if the record already exists for the recruiter
        $existingRecord = RecruiterManageCommunication::where('recruiter_id', AuthUser()->id)->first();
        $data = [];

        if ($existingRecord && $request->is_communication_preferences != 0) {
            // If the record exists and the preference is not set to 0, update it
            $existingRecord->update($request->all());
            $data = $existingRecord;
        }elseif($existingRecord && $request->is_communication_preferences == 0){
            $record = [
                "is_communication_preferences" => "0",
                "new_blog_update" => "0",
                "draft_job_post_reminder" => "0",
                "new_application_updates" => "0",
                "recruiter_id" => AuthUser()->id,
            ];
             $existingRecord->update($record);
            $data = $existingRecord;
        } else {
            // If the record doesn't exist or the preference is set to 0, create a new record
            $record = [
                "is_communication_preferences" => "1",
                "new_blog_update" => "1",
                "draft_job_post_reminder" => "1",
                "new_application_updates" => "1",
                "recruiter_id" => AuthUser()->id,
            ];
            $data = RecruiterManageCommunication::create($record);
        }

        return response()->json(data_res(200, Config::get('api_messages.js_profile_visibility_update'), $data), 200);
    } catch (Exception $e) {
        Log::error('An exception occurred while storing job seeker manage communication details: ' . $e->getMessage());
        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
    }
}



    public function generate_otp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'mobile_number' => 'required|numeric|unique:wa_recruiters,mobile_number',
            ]);


            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $otp = random_int(100000, 999999);
            // $otp = '123456';

            LoginOtp::create([
                'country_code' => '+91',
                'mobile_number' => $request->mobile_number,
                'type' => 'recruiter',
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

            $latestOtp = LoginOtp::where(['country_code' => '+91', 'mobile_number' => $request->mobile_number, 'type' => 'recruiter'])
                ->latest()
                ->first();

            if ($latestOtp && $latestOtp->otp == $request->otp && $latestOtp->expires_at > Carbon::now()) {

                $latestOtp->delete();

                Recruiter::where('id', AuthUser()->id)->update(['mobile_number' => $request->mobile_number, 'mobile_verified_at' => Carbon::now()]);

                $data = Recruiter::where('id', AuthUser()->id)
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
                'email' => 'required|email|unique:wa_recruiters,email,'.AuthUser()->id,
            ]);


            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $otp = random_int(100000, 999999);
            // $otp = '123456';

            EmailOtpVerification::create([
                'email' => $request->email,
                'type' => 'recruiter',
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
            return response()->json(data_res(200,  "We've sent an OTP to your email address. " . $request->email, $request->email), 200);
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

            $latestOtp = EmailOtpVerification::where(['email' => $request->email, 'type' => 'recruiter'])
                ->latest()
                ->first();

            if ($latestOtp && $latestOtp->otp == $request->otp && $latestOtp->expires_at > Carbon::now()) {

                $latestOtp->delete();

                Recruiter::where('id', AuthUser()->id)->update(['email' => $request->email, 'email_verified_at' => Carbon::now()]);

                $data = Recruiter::where('id', AuthUser()->id)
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
