<?php

namespace App\Http\Controllers\Api;

use Exception;
use App\Http\Controllers\Controller;
use App\Mail\AtsEmailOtpMail;
use App\Models\AtsCommon\AtsOtpVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;

class OtpVerificationController extends Controller
{
    public function generateEmailOtp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email',
                'first_name' => 'nullable|string',
                'type' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                    201
                );
            }

            // $otp = random_int(100000, 999999);
            $otp = '123456';

            AtsOtpVerification::create([
                'email' => $request->email,
                'type' => $request->type ?? 'recruiter',
                'otp' => $otp,
                'purpose' => 'email',
                'expires_at' => Carbon::now()->addMinutes(5),
            ]);

            // Mail::to($request->email)->send(new AtsEmailOtpMail([
            //     'first_name' => $request->first_name ?? 'User',
            //     'otp' => $otp,
            //     'subject' => 'OTP Verification',
            // ]));

            return response()->json(data_res(200, 'OTP sent successfully to email.', [
                'email' => $request->email,
                'type' => $request->type ?? 'recruiter',
            ]), 200);

        } catch (Exception $e) {
            Log::error('ATS email OTP error: ' . $e->getMessage());

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

    public function verifyEmailOtp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email',
                'otp' => 'required|digits:6',
                'type' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                    201
                );
            }

            $otpRecord = AtsOtpVerification::where('email', $request->email)
                ->where('type', $request->type ?? 'recruiter')
                ->where('purpose', 'email')
                ->whereNull('verified_at')
                ->latest()
                ->first();

            if (! $otpRecord || $otpRecord->otp != $request->otp || $otpRecord->expires_at->isPast()) {
                return response()->json(
                    data_res(201, 'Invalid or expired OTP.', null),
                    201
                );
            }

            $otpRecord->update([
                'verified_at' => now(),
            ]);

            return response()->json(data_res(200, 'Email OTP verified successfully.', [
                'email' => $request->email,
                'email_verified_at' => now(),
            ]), 200);

        } catch (Exception $e) {
            Log::error('ATS email OTP verify error: ' . $e->getMessage());

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

    public function generateMobileOtp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'mobile_number' => 'required|digits:10',
                'mobile_country_code' => 'nullable|string',
                'type' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                    201
                );
            }

            // $otp = random_int(100000, 999999);
            $otp = '123456';

            AtsOtpVerification::create([
                'mobile_country_code' => $request->mobile_country_code ?? '+91',
                'mobile_number' => $request->mobile_number,
                'type' => $request->type ?? 'recruiter',
                'otp' => $otp,
                'purpose' => 'mobile',
                'expires_at' => Carbon::now()->addMinutes(5),
            ]);

            // $numberList = json_encode([$request->mobile_number]);
            // $message = json_encode("Dear User, Your verification code is " . $otp . ". PLEASE DO NOT SHARE IT WITH ANYONE. Thank you. Team Workassist. WRKAST");
            // $senderId = json_encode("WRKAST");
            // $apikey = json_encode("cllaptv9a0001i1qx6opdeupw");
            // $templateId = json_encode("1707165303280010923");

            // $curl = curl_init();

            // curl_setopt($curl, CURLOPT_URL, "https://smsapi.edumarcsms.com/api/v1/sendsms");
            // curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            // curl_setopt($curl, CURLOPT_TIMEOUT, 30);
            // curl_setopt($curl, CURLOPT_POST, true);
            // curl_setopt($curl, CURLOPT_POSTFIELDS, "{
            //     \"apikey\":$apikey,
            //     \"number\":$numberList,
            //     \"message\":$message,
            //     \"templateId\":$templateId,
            //     \"senderId\":$senderId
            // }");
            // curl_setopt($curl, CURLOPT_HTTPHEADER, ["content-type: application/json"]);

            // curl_exec($curl);
            // curl_close($curl);

            return response()->json(data_res(200, 'OTP sent successfully to mobile.', [
                'mobile_number' => $request->mobile_number,
                'type' => $request->type ?? 'recruiter',
            ]), 200);

        } catch (Exception $e) {
            Log::error('ATS mobile OTP error: ' . $e->getMessage());

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

    public function verifyMobileOtp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'mobile_number' => 'required|digits:10',
                'otp' => 'required|digits:6',
                'mobile_country_code' => 'nullable|string',
                'type' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                    201
                );
            }

            $otpRecord = AtsOtpVerification::where('mobile_number', $request->mobile_number)
                ->where('mobile_country_code', $request->mobile_country_code ?? '+91')
                ->where('type', $request->type ?? 'recruiter')
                ->where('purpose', 'mobile')
                ->whereNull('verified_at')
                ->latest()
                ->first();

            if (! $otpRecord || $otpRecord->otp != $request->otp || $otpRecord->expires_at->isPast()) {
                return response()->json(
                    data_res(201, 'Invalid or expired OTP.', null),
                    201
                );
            }

            $otpRecord->update([
                'verified_at' => now(),
            ]);

            return response()->json(data_res(200, 'Mobile OTP verified successfully.', [
                'mobile_number' => $request->mobile_number,
                'mobile_verified_at' => now(),
            ]), 200);

        } catch (Exception $e) {
            Log::error('ATS mobile OTP verify error: ' . $e->getMessage());

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }
}
