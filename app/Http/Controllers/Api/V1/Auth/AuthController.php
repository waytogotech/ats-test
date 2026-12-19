<?php

namespace App\Http\Controllers\Api\V1\Auth;

use Exception;
use Carbon\Carbon;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Mail\Common\EmailOTP;
use App\Models\Common\LoginOtp;
use App\Models\Common\AuthToken;
use Illuminate\Support\Facades\DB;
use App\Mail\Common\AccountCreated;
use App\Models\JobSeeker\JobSeeker;
use App\Models\Recruiter\Recruiter;
use App\Models\User\RolePermission;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Mail;
use App\Models\Common\SysNotification;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use App\Models\JobSeeker\JobSeekerResume;
use Illuminate\Support\Facades\Validator;
use App\Models\Common\EmailOtpVerification;
use App\Models\Recruiter\RecruiterCompanyDetail;
use App\Models\Recruiter\RecruiterManageCommunication;
use App\Mail\Frontend\JobSeeker\JobSeekerEmailVerification;
use App\Models\Common\Entity;
use App\Models\TempEntity;
use App\Mail\CompanyContactMail;
use App\Models\Company\CompanyContact;

// Home
use App\Models\Job\JobBasicDetail;
use App\Models\User\Blog;
use App\Models\User\BlogCategory;
use App\Models\Job\JobLocation;
use App\Models\Job\JobPreferredSkill;
use Illuminate\Support\Facades\Request as FacadesReq;
use App\Models\Common\SearchQuery;
use App\Models\Company\BasicDetails;


class AuthController extends Controller
{
    public function generate_otp(Request $request)
    {
        try {
            // ✅ Validation
            $validator = Validator::make($request->all(), [
                'mobile_number' => 'required|digits:10',
                'type' => 'required|string|in:job_seeker,recruiter',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                    201
                );
            }


            // ✅ Generate OTP (random + secure) 
            if ($request->mobile_number == "9795605833" || $request->mobile_number == "6387401298" || $request->mobile_number == "6387401297") {
                $otp = 123456;// long expiry for review
            } else {
                $otp = random_int(100000, 999999);
            }
            $country_code = '+91';

            // ✅ Response data for frontend
            $data = [
                '0' => "We've sent an OTP",
                '1' => 'to mobile number',
                'mobile_number' => $request->mobile_number
            ];

            // ✅ Save OTP in DB
            LoginOtp::create([
                'country_code'   => $country_code,
                'mobile_number'  => $request->mobile_number,
                'type'           => $request->type,
                'otp'            => $otp,
                'expires_at'     => Carbon::now()->addMinutes(5),
            ]);

            // ✅ Prepare SMS API payload
            $payload = [
                "apikey"     => "cllaptv9a0001i1qx6opdeupw",   // keep secure in .env
                "number"     => [$request->mobile_number],
                "message"    => "Dear User, Your verification code is {$otp}. PLEASE DO NOT SHARE IT WITH ANYONE. Thank you. Team Workassist. WRKAST",
                "templateId" => "1707165303280010923",
                "senderId"   => "WRKAST"
            ];

            // ✅ Send OTP using cURL
            $ch = curl_init("https://smsapi.edumarcsms.com/api/v1/sendsms");
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_MAXREDIRS      => 10,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode($payload),
                CURLOPT_HTTPHEADER     => ["Content-Type: application/json"],
            ]);

            $response = curl_exec($ch);
            $error    = curl_error($ch);
            curl_close($ch);

            // ✅ Handle API response safely
            if ($error) {
                Log::error("OTP SMS sending failed: " . $error);
            } else {
                $finalResponse = json_decode($response, true);
                Log::info("OTP SMS API response: ", $finalResponse ?? []);
            }

            return response()->json(data_res(200, Config::get('api_messages.otp_send'), $data), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while sending OTP: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }


    public function email_check(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'user_type' => 'required|string|in:job_seeker,recruiter',
                'email' => 'required|email',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Check for job seeker
            if ($request->user_type == 'job_seeker') {
                $jobSeeker = JobSeeker::where(['email' => $request->email])->first();

                if ($jobSeeker) {
                    return response()->json(data_res(200, 'JobSeeker registered with us', $jobSeeker), 200);
                } else {
                    return response()->json(data_res(201, 'Mobile not registered with us', []), 201);
                }

                // Check for recruiter
            } elseif ($request->user_type == 'recruiter') {
                $recruiter = Recruiter::where(['email' => $request->email])->first();

                if ($recruiter) {
                    return response()->json(data_res(200, 'Recruiter registered with us', $recruiter), 200);
                } else {
                    return response()->json(data_res(201, 'Mobile not registered with us', []), 201);
                }
            } else {
                // In case user_type is neither job_seeker nor recruiter
                return response()->json(data_res(201, 'Incorrect Data', []), 201);
            }
        } catch (Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    public function email_check_kys(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'user_type' => 'required|string|in:job_seeker',
                'email' => 'required|email',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Check for job seeker
            if ($request->user_type == 'job_seeker') {
                $jobSeeker = JobSeeker::where(['email' => $request->email])->first();

                if ($jobSeeker) {
                    return response()->json(data_res(200, 'JobSeeker registered with us', $jobSeeker), 200);
                } else {
                    return response()->json(data_res(201, 'Email not registered with us', []), 201);
                }

                // Check for recruiter
            } else {
                // In case user_type is neither job_seeker nor recruiter
                return response()->json(data_res(201, 'Incorrect Data', []), 201);
            }
        } catch (Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    public function company_contact_email(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'company_id' => 'required|exists:wa_master_entities,id',
                'concern_area' => 'required|string',
                'full_name' => 'required|string',
                'email' => 'required|email',
                'mobile_number' => 'required|numeric|digits:10',
                'query' => 'nullable|string',
            ], [
                'concern_area.required' => 'Reason for contacting field is required.',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $recruiterEmail = RecruiterCompanyDetail::where('company_id', $request->company_id)
                ->whereHas('recruiter', function ($query) {
                    $query->where('is_company_admin', 1);
                })
                ->with(['recruiter' => function ($query) {
                    $query->select('id', 'email', 'first_name', 'middle_name', 'last_name')->where('is_company_admin', 1);
                }])
                ->select('id', 'company_id', 'recruiter_id', 'company_name')->first();
            $exists = CompanyContact::where('company_id', $request->company_id)
                ->where(function ($query) use ($request) {
                    $query->where('email', $request->email)
                        ->orWhere('mobile_number', $request->mobile_number);
                })
                ->exists();
            if ($exists) {
                return response()->json(data_res(201, Config::get('api_messages.already_contacted'), null), 201);
            }
            // Store data in database
            $contact = CompanyContact::create([
                'company_id' => $request->input('company_id'),
                'concern_area' => $request->input('concern_area'),
                'name' => $request->input('full_name'),
                'type' => "Company",
                'email' => $request->input('email'),
                'mobile_number' => $request->input('mobile_number'),
                'query' => $request->input('query'),
            ]);

            // Send mails


            if ($recruiterEmail->recruiter->email != null) {
                $mailData = [
                    'first_name' => $recruiterEmail->recruiter->first_name,
                    'middle_name' => $recruiterEmail->recruiter->middle_name,
                    'last_name' => $recruiterEmail->recruiter->last_name,
                    'company_name' => $recruiterEmail->company_name,
                    'concern_area' => $request->input('concern_area'),
                    'name' => $request->input('full_name'),
                    'email' => $request->input('email'),
                    'mobile_number' => $request->input('mobile_number'),
                    'query' => $request->input('query'), // Correctly fetch the query
                ];
                Mail::to($recruiterEmail->recruiter->email)->send(new CompanyContactMail($mailData));
            }
            return response()->json(data_res(200, Config::get('api_messages.contact_stored_and_email_sent'), [
                'email' => $request->email,
                'mobile_number' => $request->mobile_number,
            ]), 200);
        } catch (\Exception $e) {
            Log::error('Exception in company_contact_email: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    public function user_details(Request $request)
    {
        try {
            // ✅ Validation
            $validator = Validator::make($request->all(), [
                'user_type' => 'required|string|in:job_seeker,recruiter',
                'auth_key'  => $request->user_type == 'job_seeker'
                    ? 'required|string|exists:wa_job_seekers,auth_key'
                    : 'required|string|exists:wa_recruiters,auth_key',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                    201
                );
            }

            // ✅ Job Seeker flow
            if ($request->user_type === 'job_seeker') {
                $jobSeeker = JobSeeker::where('auth_key', $request->auth_key)->first();

                if ($jobSeeker) {
                    $data = [
                        'auth_key'              => $jobSeeker->auth_key,
                        'name'                  => trim($jobSeeker->first_name . ' ' . $jobSeeker->middle_name . ' ' . $jobSeeker->last_name),
                        'user_id'               => $jobSeeker->id,
                        'user_type'             => 'job_seeker',
                        'user_expereince'       => $jobSeeker->work_experience,
                        'is_mandatory_completed' => $jobSeeker->is_mandatory_completed,
                    ];
                    return response()->json(data_res(200, Config::get('api_messages.otp_verified'), $data), 200);
                }

                return response()->json(data_res(200, Config::get('api_messages.otp_verified'), []));
            }

            // ✅ Recruiter flow
            if ($request->user_type === 'recruiter') {
                $recruiter = Recruiter::with('subscription')->where('auth_key', $request->auth_key)->first();

                if ($recruiter) {
                    $data = [
                        'auth_key'              => $recruiter->auth_key,
                        'name'                  => trim($recruiter->first_name . ' ' . $recruiter->middle_name . ' ' . $recruiter->last_name),
                        'user_id'               => $recruiter->id,
                        'user_type'             => 'recruiter',
                        'is_mandatory_completed' => $recruiter->is_mandatory_completed,
                        "status_id"             => $recruiter->status_id,
                        "active_package"        => $recruiter->subscription->isNotEmpty(),
                    ];
                    return response()->json(data_res(200, Config::get('api_messages.otp_verified'), $data), 200);
                }

                return response()->json(data_res(200, Config::get('api_messages.otp_verified'), []));
            }

            // ✅ Fallback
            return response()->json(data_res(201, Config::get('api_messages.otp_incorrect'), null), 201);
        } catch (\Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }



    public function verify_otp(Request $request)
    {
        try {
            // ✅ Validation
            $validator = Validator::make($request->all(), [
                'mobile_number' => 'required|digits:10',
                'type'          => 'required|string|in:job_seeker,recruiter',
                'otp'           => 'required|digits:6',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $country_code = '+91';

            // ✅ Fetch latest OTP
            $latestOtp = LoginOtp::where([
                'country_code'  => $country_code,
                'mobile_number' => $request->mobile_number,
                'type'          => $request->type,
            ])->latest()->first();

            if (!$latestOtp || $latestOtp->otp != $request->otp || $latestOtp->expires_at <= Carbon::now()) {
                return response()->json(data_res(201, Config::get('api_messages.otp_incorrect'), $request->all()), 201);
            }

            // ✅ Mark OTP as verified
            LoginOtp::where('mobile_number', $latestOtp->mobile_number)
                ->where('otp', $request->otp)
                ->update(['is_verify' => 1]);

            // ✅ Common cleanup
            $cleanupOtp = function () use ($latestOtp) {
                $latestOtp->delete();
                LoginOtp::where([
                    'mobile_number' => $latestOtp->mobile_number,
                    'country_code'  => $latestOtp->country_code,
                ])->delete();
            };

            // ===============================
            //   CASE: Job Seeker
            // ===============================
            if ($request->type === 'job_seeker') {
                $jobSeeker = JobSeeker::where([
                    'country_code'  => $country_code,
                    'mobile_number' => $request->mobile_number,
                ])->first();

                if ($jobSeeker) {
                    $jobSeeker->timestamps = false;
                    $jobSeeker->update(['last_login_at' => Carbon::now()]);
                    $jobSeeker->timestamps = true;

                    $data = [
                        'auth_key'              => $jobSeeker->auth_key,
                        'name'                  => trim($jobSeeker->first_name . ' ' . $jobSeeker->middle_name . ' ' . $jobSeeker->last_name),
                        'user_id'               => $jobSeeker->id,
                        'user_type'             => 'job_seeker',
                        'user_expereince'       => $jobSeeker->work_experience,
                        'is_mandatory_completed' => $jobSeeker->is_mandatory_completed,
                    ];

                    $cleanupOtp();
                    return response()->json(data_res(200, Config::get('api_messages.otp_verified'), $data), 200);
                }

                // New user flow
                $data = [
                    "country_code"  => $country_code,
                    "mobile_number" => $request->mobile_number,
                    "type"          => $request->type,
                    "url"           => "https://workassist/register/Example",
                ];
                return response()->json(data_res(200, Config::get('api_messages.otp_verified'), $data));
            }

            // ===============================
            //   CASE: Recruiter
            // ===============================
            if ($request->type === 'recruiter') {
                $recruiter = Recruiter::with(['subscription' => function ($query) {
                    $query->where('status_id', 94)
                        ->where('end_date', '>=', Carbon::today());
                }])->where([
                    'country_code'  => $country_code,
                    'mobile_number' => $request->mobile_number,
                ])->first();

                if ($recruiter) {
                    $recruiter->timestamps = false;
                    $recruiter->update([
                        'last_login_at' => Carbon::now(),
                        'is_recruiter'  => 'Yes',
                    ]);
                    $recruiter->timestamps = true;

                    // ✅ Check assessment creation permission
                    $recruiterCompanyDetail = RecruiterCompanyDetail::where('recruiter_id', $recruiter->id)->select('company_id')->first();
                    $canCreateAssessment = $recruiterCompanyDetail &&
                        BasicDetails::where([
                            'company_id' => $recruiterCompanyDetail->company_id,
                            'status'     => 'Active',
                        ])->exists();

                    // ✅ Public domain check
                    $publicDomains   = ['gmail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'rediffmail.com'];
                    $emailDomain     = substr(strrchr($recruiter->email, "@"), 1);
                    $canSeeMandatory = true;

                    if (in_array($emailDomain, $publicDomains)) {
                        $canSeeMandatory = $recruiterCompanyDetail &&
                            BasicDetails::where([
                                'company_id' => $recruiterCompanyDetail->company_id,
                                'status'     => 'Active',
                            ])->exists();
                    }

                    $data = [
                        'auth_key'             => $recruiter->auth_key,
                        'name'                 => trim($recruiter->first_name . ' ' . $recruiter->middle_name . ' ' . $recruiter->last_name),
                        'user_id'              => $recruiter->id,
                        'user_type'            => 'recruiter',
                        'is_mandatory_completed' => $recruiter->is_mandatory_completed,
                        "status_id"            => $recruiter->status_id,
                        "active_package"       => $recruiter->subscription->isNotEmpty(),
                        "canSeeMandatoryForm"  => $canSeeMandatory,
                        "canCreateAssessment"  => $canCreateAssessment,
                    ];

                    $cleanupOtp();
                    return response()->json(data_res(200, Config::get('api_messages.otp_verified'), $data), 200);
                }

                // New recruiter flow
                $data = [
                    "country_code"  => $country_code,
                    "mobile_number" => $request->mobile_number,
                    "type"          => $request->type,
                    "url"           => "https://workassist/register/Example",
                ];
                return response()->json(data_res(200, Config::get('api_messages.otp_verified'), $data));
            }
        } catch (\Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }


    public function job_seeker_register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|max:100|regex:/^[a-zA-Z\s]+$/',
            'middle_name' => 'nullable|string|max:100|regex:/^[a-zA-Z\s]+$/',
            'last_name' => 'required|string|max:100|regex:/^[a-zA-Z\s]+$/',
            'email' => 'required|unique:wa_job_seekers,email|email|email:rfc,dns',
            'mobile_number' => 'required|digits:10|unique:wa_job_seekers,mobile_number',
            'work_experience' => 'required|in:0,1',
            'term_condition' => 'in:0,1',
            'is_mandatory_completed' => 'in:0,1',
            'resume' => 'mimetypes:application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/rtf,application/pdf|max:3000',
            'need_notification' => 'in:0,1',
        ]);
        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $data = $request->all();
        $data['country_code'] = '+91';
        $data['status_id'] = '1'; //Under Review Recruiter /recruiter status
        $data['auth_key'] = md5($request->mobile_number . Carbon::now());
        $data['login_ip'] = $request->ip();
        $data['last_login_at'] = Carbon::now();
        $data['mobile_verified_at'] = Carbon::now();
        $data['portal_type'] = $request->portal_type ?? 'self'; // Default to 'web' if not provided
        DB::beginTransaction();
        try {
            if (LoginOtp::where('mobile_number', $request->mobile_number)->where('is_verify', 1)->exists()) {
                LoginOtp::where(['mobile_number' => $request->mobile_number])->delete();
                $jobSeeker = JobSeeker::create($data);
                if ($request->hasFile('resume')) {
                    // $resume_file = $request->file('resume');
                    // $resume_path = $resume_file->store('public/resumes');

                    $path = Storage::disk('s3')->put('resumes', $request->file('resume'));
                    $resume_path = Storage::disk('s3')->url($path);

                    $resume_data = JobSeekerResume::create([
                        'job_seeker_id' => $jobSeeker->id,
                        'resume' => $resume_path,
                    ]);
                }
            } else {
                return response()->json(data_res(201, 'Please verify your mobile number first.', []), 201);
            }

            if ($jobSeeker) {
                if ($jobSeeker) {
                    $notification_details =  SysNotification::where('id', 2)->first();
                    $replacements = [
                        "[JobSeeker’s First Name]" => $jobSeeker->first_name,
                    ];
                    // $emailContent = str_replace(array_keys($replacements), array_values($replacements), $notification_details['notification_content']);
                    // Mail::to($jobSeeker->email)->send(new AccountCreated($notification_details, $emailContent));
                }
                $roleIds = RolePermission::whereIn('element_id', [11, 12, 15, 16])->pluck('role_id')->unique()->all();
                $permit_user_ids = User::whereHas('role', function ($query) use ($roleIds) {
                    $query->whereIn('role_id', $roleIds);
                })->pluck('id')->toArray();
                $authUser =  JobSeeker::with('profileImage')->where('id', $jobSeeker->id)->first();
                if (!empty($permit_user_ids)) {
                    foreach ($permit_user_ids as $user_id) {
                        $sender_type = 'job_seeker';
                        $receiver_type = 'user';
                        $profile_image = $authUser->profileImage ? $authUser->profileImage->profile_image : '';
                        $message = $authUser->first_name . " " . $authUser->last_name . " (Job Seeker) has been registered.";
                        $from_id = $authUser->id;
                        $to_id = $user_id; // Use the user_id from the loop iteration
                        $url = 'job-seeker-manage/view/' . base64_encode($authUser->id);
                        bellNotification($sender_type, $receiver_type, $profile_image, $message, $from_id, $to_id, $url);
                    }
                }
            }
            DB::commit();
            $jobSeekerData = JobSeeker::select(
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'work_experience',
                'auth_key',
                'is_mandatory_completed'
            )
                ->find($jobSeeker->id);
            $jobSeekerData['name'] = $jobSeekerData->first_name . '' . $jobSeekerData->middle_name . '' . $jobSeekerData->last_name;
            $jobSeekerData['user_type'] = 'job_seeker';
            $jobSeekerData['user_id'] = $jobSeekerData->id;
            return response()->json(data_res(200, Config::get('api_messages.registration_success'), $jobSeekerData), 200);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('An exception occurred during job_seeker_register: ' . $e->getMessage());
            if ($e instanceof \Illuminate\Database\QueryException) {
                return response()->json(data_res(500, Config::get('api_messages.db_error'), null), 500);
            } else {
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), $e), 500);
        }
    }
    public function job_seeker_register_kys(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|max:100|regex:/^[a-zA-Z\s]+$/',
            'middle_name' => 'nullable|string|max:100|regex:/^[a-zA-Z\s]+$/',
            'last_name' => 'required|string|max:100|regex:/^[a-zA-Z\s]+$/',
            'email' => 'required|unique:wa_job_seekers,email|email|email:rfc,dns',
            'mobile_number' => 'required|digits:10|unique:wa_job_seekers,mobile_number',
            'work_experience' => 'required|in:0,1',
            'term_condition' => 'in:0,1',
            'is_mandatory_completed' => 'in:0,1',
            'resume' => 'mimetypes:application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/rtf,application/pdf|max:3000',
            'need_notification' => 'in:0,1',
        ]);
        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $data = $request->all();
        $data['country_code'] = '+91';
        $data['status_id'] = '1'; //Under Review Recruiter /recruiter status
        $data['auth_key'] = md5($request->mobile_number . Carbon::now());
        $data['login_ip'] = $request->ip();
        $data['last_login_at'] = Carbon::now();
        $data['portal_type'] = $request->portal_type ?? 'self'; // Default to 'web' if not provided
        DB::beginTransaction();
        try {
            $jobSeeker = JobSeeker::create($data);
            DB::commit();
            $jobSeekerData = JobSeeker::select(
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'work_experience',
                'auth_key',
                'is_mandatory_completed'
            )
                ->find($jobSeeker->id);
            $jobSeekerData['name'] = $jobSeekerData->first_name . '' . $jobSeekerData->middle_name . '' . $jobSeekerData->last_name;
            $jobSeekerData['user_type'] = 'job_seeker';
            $jobSeekerData['user_id'] = $jobSeekerData->id;
            return response()->json(data_res(200, Config::get('api_messages.registration_success'), $jobSeekerData), 200);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('An exception occurred during job_seeker_register: ' . $e->getMessage());
            if ($e instanceof \Illuminate\Database\QueryException) {
                return response()->json(data_res(500, Config::get('api_messages.db_error'), null), 500);
            } else {
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), $e), 500);
        }
    }
    public function recruiter_register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|max:100|regex:/^[a-zA-Z\s]+$/',
            'middle_name' => 'nullable|string|max:100|regex:/^[a-zA-Z\s]+$/',
            'last_name' => 'required|string|max:100|regex:/^[a-zA-Z\s]+$/',
            'email' => 'required|company_email|unique:wa_recruiters,email|email',
            'company_id' => 'required|numeric|exists:wa_master_entities,id',
            'company_other' => $request->company_id != null && $request->company_id  == "1990" ? 'required|string' : 'nullable|string',
            'company_name' => 'nullable|string',
            'mobile_number' => 'required|digits:10|unique:wa_recruiters,mobile_number',
            'account_type_id' => 'required|exists:wa_master_entities,id',     //1=Company, 2=Individual,3=Consulatant	
            'term_condition' => 'in:0,1',
            'need_notification' => 'in:0,1',
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $data = $request->all();
        $data['country_code'] = '+91';
        $data['login_ip'] = $request->ip();
        $data['status_id'] = '7';
        $data['by_admin_status_id'] = '7';
        $data['slug'] = strtolower(str_replace(' ', '-', $request->first_name)) . '-' . rand(100, 999);
        $data['auth_key'] = md5($request->mobile_number . Carbon::now());
        $data['last_login_at'] = Carbon::now();
        $data['mobile_verified_at'] = Carbon::now();
        $data['is_recruiter'] = 'Yes';
        $data['is_partner'] = 'No';

        DB::beginTransaction();

        try {
            if (LoginOtp::where('mobile_number', $request->mobile_number)->where('is_verify', 1)->exists()) {
                LoginOtp::where(['mobile_number' => $request->mobile_number])->delete();
                $recruiter = Recruiter::create($data);
                $company_name = Entity::select('id', 'type', 'name')->where('id', $request->company_id)->first();
                if ($company_name) {
                    $recruiterCompanyDetail = RecruiterCompanyDetail::create([
                        'recruiter_id' => $recruiter->id,
                        'company_id' => $company_name->id,
                        'company_name' => $company_name->name,
                    ]);
                    if ($request->company_id == "1990" && $request->company_other != null) {
                        $data = [
                            'row_id' => $recruiterCompanyDetail->id,
                            'via_user_type' => 'recruiter',
                            'via_user_id' => $recruiter->id,
                            'model' => RecruiterCompanyDetail::class,
                            'key' => $request->company_other,
                            'key_type' => "company_other",
                        ];
                        TempEntity::create($data);
                    }
                }
                $communication_data = [
                    'is_communication_preferences' => 1,
                    'new_blog_update' => 1,
                    'draft_job_post_reminder' => 1,
                    'new_application_updates' => 1,
                ];
                $newRecord = new RecruiterManageCommunication();
                $newRecord->fill($communication_data);
                $newRecord->recruiter_id = $recruiter->id;
                $newRecord->save();
                $data = $newRecord;
            } else {
                return response()->json(data_res(201, 'Please verify your mobile number first.', []), 201);
            }

            if ($recruiter) {
                $notification_details =  SysNotification::where('id', 1)->first(); // Status Notification id 1
                $replacements = [
                    '[Recruiter’s First Name]' => $recruiter->first_name,
                ];
                $emailContent = str_replace(array_keys($replacements), array_values($replacements), $notification_details['notification_content']);
                Mail::to($recruiter->email)->send(new AccountCreated($notification_details, $emailContent));
            }

            $roleIds = RolePermission::whereIn('element_id', [11, 12, 15, 16])->pluck('role_id')->unique()->all();
            $permit_user_ids = User::whereHas('role', function ($query) use ($roleIds) {
                $query->whereIn('role_id', $roleIds);
            })->pluck('id')->toArray();

            $authUser =  Recruiter::where('id', $recruiter->id)->first();
            if (!empty($permit_user_ids)) {
                foreach ($permit_user_ids as $user_id) {
                    $sender_type = 'recruiter';
                    $receiver_type = 'user';
                    $profile_image = '';
                    $message = $authUser->first_name . " " . $authUser->last_name . " (Recruiter) has been registered.";
                    $from_id = $authUser->id;
                    $to_id = $user_id; // Use the user_id from the loop iteration
                    $url = 'recruiter-manage/view/' . base64_encode($authUser->id);

                    bellNotification($sender_type, $receiver_type, $profile_image, $message, $from_id, $to_id, $url);
                }
            }

            DB::commit();

            $recruiterData = Recruiter::select(
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'mobile_number',
                'auth_key',
                'is_mandatory_completed'
            )
                ->find($recruiter->id);
            $recruiterData['name'] = $recruiterData->first_name . ' ' . $recruiterData->middle_name . ' ' . $recruiterData->last_name;
            $recruiterData['user_type'] = 'recruiter';
            $recruiterData['user_id'] = $recruiterData->id;


            return response()->json(data_res(200, Config::get('api_messages.registration_success'), $recruiterData), 200);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('An exception occurred during job_seeker_register: ' . $e->getMessage());

            if ($e instanceof \Illuminate\Database\QueryException) {
                return response()->json(data_res(500, Config::get('api_messages.db_error'), null), 500);
            } else {
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), $e), 500);
        }
    }

    public function generate_email_otp(Request $request)
    {
        try {
            if ($request->type == 'job_seeker') {
                $validator = Validator::make($request->all(), [
                    'email' => 'required|email|exists:wa_job_seekers,email',
                ]);
                $name = JobSeeker::where('email', $request->email)->select('first_name')->first();
            } else {
                $validator = Validator::make($request->all(), [
                    'email' => 'required|email|exists:wa_recruiters,email',
                ]);
                $name = Recruiter::where('email', $request->email)->select('first_name')->first();
            }



            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $otp = random_int(100000, 999999);
            // $otp = '123456';

            EmailOtpVerification::create([
                'email' => $request->email,
                'type' => $request->type,
                'otp' => $otp,
                'expires_at' => Carbon::now()->addMinutes(5),
            ]);
            $data = [
                'email' => $request->email,
                'type' => $request->type
            ];
            $details = [
                'first_name' => $name->first_name,
                'otp' => $otp,
                'subject' => 'OTP for update mobile number'
            ];
            if ($data) {
                Mail::to($request->email)->send(new EmailOTP($details));
            }

            return response()->json(data_res(200, Config::get('api_messages.otp_send_email') . ' ' . $request->email, $data), 200);
        } catch (\Exception $e) {

            Log::error('An exception occurred while sending OTP: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function verify_email_otp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email',
                'otp' => 'required|digits:6',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $latestOtp = EmailOtpVerification::where(['email' => $request->email, 'type' => $request->type])
                ->latest()
                ->first();

            if ($latestOtp && $latestOtp->otp == $request->otp && $latestOtp->expires_at > Carbon::now()) {

                $latestOtp->delete();

                if ($request->type == 'job_seeker') {
                    $data = JobSeeker::where('email', $request->email)
                        ->select(
                            'email',
                        )
                        ->first();
                    if ($data) {
                        $data->type = 'job_seeker';
                    }
                } else {
                    $data = Recruiter::where('email', $request->email)
                        ->select(
                            'email',
                        )
                        ->first();
                    if ($data) {
                        $data->type = 'recruiter';
                    }
                }
                return response()->json(data_res(200, Config::get('api_messages.otp_verified'), $data));
            } else {
                return response()->json(data_res(201, Config::get('api_messages.otp_incorrect'), ''), 201);
            }
        } catch (Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function generate_mobile_otp(Request $request)
    {
        try {
            if ($request->type == 'job_seeker') {
                $validator = Validator::make($request->all(), [
                    'email' => 'required|email|exists:wa_job_seekers,email',
                    'mobile_number' => 'required|digits:10|unique:wa_job_seekers,mobile_number',
                ]);
            } else {
                $validator = Validator::make($request->all(), [
                    'email' => 'required|email|exists:wa_recruiters,email',
                    'mobile_number' => 'required|digits:10|unique:wa_recruiters,mobile_number',
                ]);
            }

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // $otp = 123456;
            $otp = random_int(100000, 999999);
            $country_code = '+91';
            $data = ['0' => "We've sent an OTP", '1' => 'to mobile number', 'mobile_number' => $request->mobile_number, 'email' => $request->email, 'type' => $request->type];
            LoginOtp::create([
                'country_code' => '+91',
                'mobile_number' => $request->mobile_number,
                'type' => $request->type,
                'otp' => $otp,
                'expires_at' => Carbon::now()->addMinutes(5),
            ]);
            // send otp by mobile
            $numberList = json_encode(array("" . $request->mobile_number . ""));
            $message = json_encode("Dear User, Your verification code is " . $otp . ". PLEASE DO NOT SHARE IT WITH ANYONE. Thank you. Team Workassist. WRKAST");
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
            return response()->json(data_res(200, Config::get('api_messages.otp_send'), $data));
        } catch (Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function verify_mobile_otp(Request $request)
    {
        try {
            if ($request->type == 'job_seeker') {
                $validator = Validator::make($request->all(), [
                    'email' => 'required|email',
                    'mobile_number' => 'required|digits:10|unique:wa_job_seekers,mobile_number',
                    'type' => 'required|string|in:job_seeker,recruiter',
                    'otp' => 'required|digits:6',
                ]);
            } else {
                $validator = Validator::make($request->all(), [
                    'email' => 'required|email',
                    'mobile_number' => 'required|digits:10|unique:wa_recruiters,mobile_number',
                    'type' => 'required|string|in:job_seeker,recruiter',
                    'otp' => 'required|digits:6',
                ]);
            }

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $country_code = '+91';
            $latestOtp = LoginOtp::where(['country_code' => $country_code, 'mobile_number' => $request->mobile_number, 'type' => $request->type])
                ->latest()
                ->first();

            if ($latestOtp && $latestOtp->otp == $request->otp && $latestOtp->expires_at > Carbon::now()) {

                $latestOtp->delete();
                LoginOtp::where(['mobile_number' => $request->mobile_number])->exist();

                if ($request->type == 'job_seeker') {
                    $jobSeeker = JobSeeker::where(['email' => $request->email])->first();

                    if ($jobSeeker) {
                        $jobSeeker->update(['updated_at' => Carbon::now(), 'mobile_number' => $request->mobile_number]);
                        $data = ['auth_key' => $jobSeeker->auth_key, 'name' => $jobSeeker->first_name, 'mobile_number' => $jobSeeker->mobile_number];
                        return response()->json(data_res(200,  Config::get('api_messages.update_mobile'), $data), 200);
                    } else {

                        return response()->json(data_res(201, Config::get('api_messages.otp_incorrect'), null), 201);
                    }
                } elseif ($request->type == 'recruiter') {
                    $recruiter = Recruiter::where(['email' => $request->email])->first();

                    if ($recruiter) {
                        $recruiter->update(['updated_at' => Carbon::now(), 'mobile_number' => $request->mobile_number]);
                        $data = ['auth_key' => $recruiter->auth_key, 'name' => $recruiter->first_name, 'mobile_number' => $recruiter->mobile_number];
                        return response()->json(data_res(200, Config::get('api_messages.update_mobile'), $data), 200);
                    } else {

                        return response()->json(data_res(201, Config::get('api_messages.otp_incorrect'), null), 201);
                    }
                }
            } else {
                return response()->json(data_res(201, Config::get('api_messages.otp_incorrect'), $request->all()), 201);
            }
        } catch (Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    public function send_email_otp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string'
        ]);
        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }
        $data['email'] = $request->email;
        $data['otp'] = random_int(100000, 999999);
        $data['type'] = AuthUser()->userType;
        $data['expires_at'] =  Carbon::now()->addMinutes(5);
        DB::beginTransaction();
        try {
            $notification_details =  SysNotification::where('id', 13)->first(); // Status Notification id 1
            $replacements = [
                '[User]' => AuthUser()->first_name,
                '[otp]' => $data['otp']
            ];
            $emailContent = str_replace(array_keys($replacements), array_values($replacements), $notification_details['notification_content']);
            Mail::to($request->email)->send(new JobSeekerEmailVerification($notification_details, $emailContent));
            $emailData = EmailOtpVerification::firstOrNew(['email' => $data['email']]);
            $emailData->fill($data);
            if ($emailData->exists) {
                $emailData->update($data);
            } else {
                $emailData->save();
            }
            JobSeeker::where('id', AuthUser()->id)->update(['email' => $data['email']]);
            DB::commit();
            return response()->json(data_res(200, Config::get('api_messages.email_otp_send') . ' ' . $request->email, null), 200);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('An exception occurred during job_seeker_register: ' . $e->getMessage());
            if ($e instanceof \Illuminate\Database\QueryException) {
                return response()->json(data_res(500, Config::get('api_messages.db_error'), null), 500);
            } else {
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
        }
    }
    public function email_verification(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string',
            'otp' => 'required|numeric'
        ]);
        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }
        try {
            $latestOtp = EmailOtpVerification::where(['email' => $request->email, 'otp' => $request->otp, 'type' => AuthUser()->userType])
                ->latest()
                ->first();
            if ($latestOtp && $latestOtp->otp == $request->otp && $latestOtp->expires_at > Carbon::now()) {
                $latestOtp->delete();
                if (AuthUser()->userType == 'job_seeker') {
                    $jobSeeker = JobSeeker::where(['email' => $request->email])->first();
                    if ($jobSeeker) {
                        $jobSeeker->update(['email_verified_at' => Carbon::now()]);
                        return response()->json(data_res(200,  Config::get('api_messages.otp_verified'), null), 200);
                    }
                } elseif (AuthUser()->userType == 'recruiter') {
                    $recruiter = Recruiter::where(['email' => $request->email])->first();
                    if ($recruiter) {
                        $recruiter->update(['email_verified_at' => Carbon::now()]);
                        return response()->json(data_res(200, Config::get('api_messages.otp_verified'), null), 200);
                    }
                }
            } else {
                return response()->json(data_res(201, Config::get('api_messages.otp_incorrect'), null), 201);
            }
        } catch (\Exception $e) {
            Log::error('An exception occurred during job_seeker_register: ' . $e->getMessage());
            if ($e instanceof \Illuminate\Database\QueryException) {
                return response()->json(data_res(500, Config::get('api_messages.db_error'), null), 500);
            } else {
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
        }
    }
    public function home_page(Request $request)
    {
        $fifteenDaysAgo = Carbon::now()->subDays(2);

        // Fetch paginated job details
        $job_basic_details = JobBasicDetail::with([
            'recruiter:id,first_name,middle_name,last_name',
            'recruiter.companyDetails:id,recruiter_id,company_name,company_logo',
            'jobApplications.applicationStatus:id,type,name,short_code,status_type',
            'primaryResponsibilityDetail.jobScreeningQuestions',
            'primaryResponsibilityDetail.WorkPlaceType:id,type,name,short_code',
            'primaryResponsibilityDetail.jobType:id,type,name,short_code',
            'preferredSkill:id,type,name,short_code',
            'status:id,name',
            'recruiterCompanyDetail' => function ($query) {
                $query->select('id', 'company_logo');
            },
            'jobLocation' => function ($query) {
                $query->select('job_location_id', 'city_name');
            },
            'minExperience' => function ($query) {
                $query->select('id', 'min');
            },
            'maxExperience' => function ($query) {
                $query->select('id', 'max');
            }
        ])
            ->select(
                'id',
                'recruiter_id',
                'job_title',
                'slug',
                'min_experience_id',
                'max_experience_id',
                'ctc_type',
                'fixed_ctc',
                'min_ctc',
                'max_ctc',
                'status_id',
                'view_count',
                'job_post_date',
            )
            ->where('status_id', 26)
            ->where('is_published', 2)
            ->where('job_post_date', '>=', $fifteenDaysAgo)
            ->orderByDesc('view_count')
            ->limit(10)
            ->get();

        // Fetch paginated blog details
        $blogQuery = Blog::with(['blogCategory:id,name', 'blogImage:blog_id,blog_image'])
            ->select(
                'id',
                'blog_title',
                'blog_slug',
                'blog_details',
                'created_at',
                'view_count',
                'blog_category_id',
                'status_id',
                'posted_by_id',
                'posted_date',
                'posted_by_type'
            )
            ->where(['status_id' => 37, 'is_post' => 2])
            ->orderBy('posted_date', 'desc');

        if ($request->has('blog_title')) {
            $blog_title = $request->input('blog_title');
            $blogQuery->where('blog_title', 'like', '%' . $blog_title . '%');
        }

        $blogList = $blogQuery->limit(5)->get();

        // Blog category
        $blogCategoryList = BlogCategory::select('id', 'name', 'blog_category_slug')->where('status_id', 96)->get();

        // Jobs By category
        $priorityIndustries = [1618, 1610, 1541, 1540];
        $job_details = JobBasicDetail::select(
            'industry_id',
            DB::raw('count(*) as job_count')
        )
            ->with(['industry' => function ($query) {
                $query->select('id', 'name');
            }])
            ->groupBy('industry_id')
            ->where(['status_id' => 26, 'is_published' => 2]) // status 26 - Active & published - 2 means published
            ->orderByRaw('FIELD(industry_id, ' . implode(',', $priorityIndustries) . ') DESC')
            ->get();

        // Category Suggestion Search

        if ($request->category_query) {

            $searchQuery = $request->input('category_query');

            $mergedData = [];
            $groupedData = [];

            if (!empty($searchQuery)) {

                $categories = JobBasicDetail::with('industry')
                    ->whereHas('industry', function ($query) use ($searchQuery) {
                        $query->where('name', 'like', '%' . $searchQuery . '%');
                    })
                    ->get();

                foreach ($categories as $category) {
                    $mergedData[] = [
                        'id' => $category->industry->id,
                        'name' => $category->industry->name,
                    ];
                }


                // // group by id
                $groupedData = collect($mergedData)->groupBy(function ($item) {
                    return $item['id'] . '-' . $item['name'];
                })->map(function ($group) {
                    return [
                        'id' => $group[0]['id'],
                        'name' => $group[0]['name'],
                        'count' => count($group),
                    ];
                })->values();
            }
        }

        // location Suggestion Search

        if ($request->location_query) {
            $searchQuery = $request->input('location_query');

            $mergedData = [];
            $groupedLocationData = [];

            if (!empty($searchQuery)) {
                $jobLocation = JobLocation::with('jobLocation')
                    ->whereHas('jobLocation', function ($query) use ($searchQuery) {
                        $query->where('city_name', 'like', '%' . $searchQuery . '%');
                    })
                    ->get();

                foreach ($jobLocation as $location) {
                    $mergedData[] = [
                        'id' => $location->jobLocation->id,
                        'city_name' => $location->jobLocation->city_name,
                    ];
                }


                // // group by id
                $groupedLocationData = collect($mergedData)->groupBy(function ($item) {
                    return $item['id'] . '-' . $item['city_name'];
                })->map(function ($group) {
                    return [
                        'id' => $group[0]['id'],
                        'city_name' => $group[0]['city_name'],
                        'count' => count($group),
                    ];
                })->values();
            }
        }
        // Job Suggestion Search

        if ($request->job_query) {
            $searchQuery = $request->input('job_query');

            $mergedData = [];
            $groupedJobData = [];

            if (!empty($searchQuery)) {
                $preferredSkills = JobPreferredSkill::with('preferredSkill')
                    ->whereHas('preferredSkill', function ($query) use ($searchQuery) {
                        $query->where('name', 'like', '%' . $searchQuery . '%');
                    })
                    ->get();

                $jobs = JobBasicDetail::select('id', 'job_title')
                    ->where('job_title', 'like', '%' . $searchQuery . '%')
                    ->get();

                foreach ($preferredSkills as $skill) {
                    $mergedData[] = [
                        'id' => $skill->preferredSkill->id,
                        'name' => $skill->preferredSkill->name,
                        'append' => ' in skills',
                    ];
                }

                foreach ($jobs as $job) {
                    $mergedData[] = [
                        'id' => $job->id,
                        'name' => $job->job_title,
                        'append' => ' in jobs',
                    ];
                }

                // group by id
                $uniqueData = collect($mergedData)->unique('name')->values();
                $groupedJobData = collect($uniqueData)->groupBy(function ($item) {
                    return $item['id'] . '-' . $item['name'];
                })->map(function ($group) {
                    return [
                        'id' => $group[0]['id'],
                        'name' => $group[0]['name'],
                        'append' => $group[0]['append'],
                        'count' => count($group),
                    ];
                })->values();
            }
        }

        // Recent Search
        $ipAddress = $request->ip();
        $latestSearchQueries = SearchQuery::latest()
            ->take(5)
            ->where('ip_address', $ipAddress)
            ->pluck('query_parameters');

        // Initialize an empty array to store the skills
        $skillsArray = [];

        // Loop through each query_parameters and extract skills
        foreach ($latestSearchQueries as $queryParameters) {

            if (isset($queryParameters['skills']) && is_array($queryParameters['skills'])) {
                $skillsArray = array_merge($skillsArray, $queryParameters['skills']);
            }
        }

        // Remove duplicate skills by converting the array to a unique set
        $uniqueSkills = array_values(array_unique($skillsArray));
        $perPage = 12;

        $companyDetails = BasicDetails::with([
            'company:id,name,short_code',
            'overview:id,company_id,state_id,city_id',
            'overview.state:id,state_name',
            'overview.city:id,city_name',
            'jobs:id,company_id,job_id', // Keep loading jobs if needed
            'rating' => function ($query) {
                $query->selectRaw('company_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                    ->groupBy('company_id');
            },
            'followers' => function ($query) {
                $query->selectRaw('company_id, COUNT(*) as followers_count')
                    ->groupBy('company_id');
            }
        ])
            ->withCount('jobs') // ✅ Ensure jobs_count is included
            ->select('id', 'company_id', 'company_logo', 'status', 'view_count')
            ->where('status', 'Active')
            ->limit($perPage)->get(); // ✅ Use paginate instead of limit()

        // Ensure default values are set if relationships are empty
        $companyDetails->each(function ($company) {
            if ($company->relationLoaded('rating') && $company->rating->isEmpty()) {
                $company->setRelation('rating', collect([
                    (object)[
                        'company_id' => $company->id,
                        'avg_rating' => "0",
                        'reviews' => 0,
                    ]
                ]));
            }

            if ($company->relationLoaded('followers') && $company->followers->isEmpty()) {
                $company->setRelation('followers', collect([
                    (object)[
                        'company_id' => $company->id,
                        'followers_count' => 0,
                    ]
                ]));
            }

            // ✅ Manually Add Jobs Count if Missing
            $company->jobs_count = $company->jobs->count();
        });

        return response()->json(data_res(200, Config::get('api_messages.home_page_data'), [
            'popularJobs' => $job_basic_details,
            'blogs' => $blogList,
            'blogCategoryList' => $blogCategoryList,
            'jobsByCategory' => $job_details,
            'categorySuggestionSeacrh' => $groupedData ?? [],
            'locationSuggestionSeacrh' => $groupedLocationData ?? [],
            'jobSuggestionSeacrh' => $groupedJobData ?? [],
            'recentSearch' => $uniqueSkills ?? [],
            'companyDetails' => $companyDetails ?? [],
        ]), 200);
    }
    public function mobile_check(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'user_type' => 'required|string|in:job_seeker,recruiter',
                'mobile_number' => 'required|digits:10',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Check for job seeker
            if ($request->user_type == 'job_seeker') {
                $jobSeeker = JobSeeker::where(['mobile_number' => $request->mobile_number])->first();

                if ($jobSeeker) {
                    return response()->json(data_res(200, 'JobSeeker registered with us', []), 200);
                } else {
                    return response()->json(data_res(201, 'Mobile not registered with us', []), 201);
                }

                // Check for recruiter
            } elseif ($request->user_type == 'recruiter') {
                $recruiter = Recruiter::where(['mobile_number' => $request->mobile_number])->first();

                if ($recruiter) {
                    return response()->json(data_res(200, 'Recruiter registered with us', []), 200);
                } else {
                    return response()->json(data_res(201, 'Mobile not registered with us', []), 201);
                }
            } else {
                // In case user_type is neither job_seeker nor recruiter
                return response()->json(data_res(201, 'Incorrect Data', []), 201);
            }
        } catch (Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    public function kys_mobile_check(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'user_type' => 'required|string|in:job_seeker,recruiter',
                'mobile_number' => 'required|digits:10',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Check for job seeker
            if ($request->user_type == 'job_seeker') {
                $jobSeeker = JobSeeker::where(['mobile_number' => $request->mobile_number])->first();

                if ($jobSeeker) {
                    return response()->json(data_res(200, 'JobSeeker registered with us', $jobSeeker), 200);
                } else {
                    return response()->json(data_res(201, 'Mobile not registered with us', []), 201);
                }

                // Check for recruiter
            } else {
                // In case user_type is neither job_seeker nor recruiter
                return response()->json(data_res(201, 'Incorrect Data', []), 201);
            }
        } catch (Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    public function kys_mobile_email_check(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'user_type' => 'required|string|in:job_seeker,recruiter',
                'mobile_number' => 'required|digits:10',
                'email' => 'required|email',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Check for job seeker
            if ($request->user_type == 'job_seeker') {
                $jobSeeker = JobSeeker::where(['mobile_number' => $request->mobile_number, 'email' => $request->email])->first();

                if ($jobSeeker) {
                    return response()->json(data_res(200, 'JobSeeker registered with us', $jobSeeker), 200);
                } else {
                    return response()->json(data_res(201, 'Mobile not registered with us', []), 201);
                }

                // Check for recruiter
            } else {
                // In case user_type is neither job_seeker nor recruiter
                return response()->json(data_res(201, 'Incorrect Data', []), 201);
            }
        } catch (Exception $e) {
            Log::error('An exception occurred during OTP verification: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
}
