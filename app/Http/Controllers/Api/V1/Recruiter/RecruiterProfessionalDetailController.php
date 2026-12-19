<?php

namespace App\Http\Controllers\Api\V1\Recruiter;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Recruiter\Recruiter;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use App\Models\Recruiter\RecruiterProfessionalDetail;
use App\Notifications\Recruiter\GeneralAccountUpdateNotification;

class RecruiterProfessionalDetailController extends Controller
{
    public function index()
    {
        $professional_details = Recruiter::with('status','accountType','professionalDetails', 'professionalDetails.city', 'professionalDetails.state', 'professionalDetails.country')->select(
            'id',
            'first_name',
            'middle_name',
            'last_name',
            'email',
            'mobile_number',
            'account_type_id',
            'status_id',
        )->where('id', AuthUser()->id)->first();
        $data = [];
        if ($professional_details) {
            $data = [
                'first_name' => $professional_details->first_name ?? '',
                'middle_name' => $professional_details->middle_name ?? '',
                'last_name' => $professional_details->last_name ?? '',
                'email' => $professional_details->email ?? '',
                'mobile_number' => $professional_details->mobile_number,
                'account_type_id' => $professional_details->account_type_id,
                'account_type_name' => $professional_details->accountType->name,
                'job_role' => $professional_details->professionalDetails ? $professional_details->professionalDetails->job_role : '',
                'address_line_1' => $professional_details->professionalDetails ? $professional_details->professionalDetails->address_line_1 : '',
                'address_line_2' => $professional_details->professionalDetails ? $professional_details->professionalDetails->address_line_2 : '',
                'pincode' => $professional_details->professionalDetails ? $professional_details->professionalDetails->pincode : '',
                'city_id' => $professional_details->professionalDetails ? $professional_details->professionalDetails->city_id : '',
                'city_name' => $professional_details->professionalDetails ? $professional_details->professionalDetails->city->city_name : '',
                'state_id' => $professional_details->professionalDetails ? $professional_details->professionalDetails->state_id : '',
                'state_name' => $professional_details->professionalDetails ? $professional_details->professionalDetails->state->state_name : '',
                'country_id' => $professional_details->professionalDetails ? $professional_details->professionalDetails->country_id : '',
                'country_name' => $professional_details->professionalDetails ? $professional_details->professionalDetails->country->country_name : '',
                'profile_summary' => $professional_details->professionalDetails ? $professional_details->professionalDetails->profile_summary : '',
                'profile_image' => $professional_details->professionalDetails ? $professional_details->professionalDetails->profile_image : '',
                'status_id' => $professional_details->status_id,
                'status_name' => $professional_details->status ? $professional_details->status->name : '',
                'same_as_profile' => $professional_details->professionalDetails ?$professional_details->professionalDetails->same_as_profile : 0, // Convert to boolean
            ];
        }
        return response()->json(data_res(200, Config::get('api_messages.rec_professional_details'), $data), 200);
    }

    public function update(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'first_name' => 'required|string',
                'middle_name' => 'nullable|string',
                'last_name' => 'required|string',
                'email' => 'required|email|unique:wa_recruiters,email,' . AuthUser()->id,
                'mobile_number' => 'required|numeric|digits:10|unique:wa_recruiters,mobile_number,' . AuthUser()->id,
                'profile_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:3072',
                'job_role' => 'required|string',
                'address_line_1' => 'required|string',
                'address_line_2' => 'nullable|string',
                'pincode' => 'required|numeric|digits:6',
                'city_id' => 'required|exists:wa_master_cities,id',
                'state_id' => 'required|exists:wa_master_states,id',
                'country_id' => 'required|exists:wa_master_countries,id',
                'profile_summary' => 'nullable|string|min:50',
                'same_as_profile' => 'nullable|numeric',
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

            $recruiterId = AuthUser()->id;

            $recruiter = Recruiter::find($recruiterId);

            if ($recruiter) {
                $recruiter->update($data);
            } else {
                $data['id'] = $recruiterId;
                $recruiter = Recruiter::create($data);
            }
            $professional_data = [
                'job_role' => $request->job_role,
                'address_line_1' => $request->address_line_1,
                'address_line_2' => $request->address_line_2,
                'pincode' => $request->pincode,
                'city_id' => $request->city_id,
                'state_id' => $request->state_id,
                'country_id' => $request->country_id,
                'profile_summary' => $request->profile_summary,
                'same_as_profile' => $request->same_as_profile,
            ];
            $recruiterProfessionalDetail = RecruiterProfessionalDetail::where('recruiter_id', $recruiterId)->first();
            if ($recruiterProfessionalDetail) {
                $recruiterProfessionalDetail->update($professional_data);


            // portal notifications

             $recruiter = Recruiter::where('id', AuthUser()->id)->first();
             $extraData['notification_url'] = 'recruiter-profile';
             $notification = new GeneralAccountUpdateNotification('profile_modification', $extraData);
             $notificationData = $notification->toDatabase($recruiter);
             $notificationData = array_merge($notificationData, [
                 'created_at' => now(),
                 'updated_at' => now(),
             ]);
 
             DB::table('wa_portal_notifications')->insert($notificationData);
            } else {
                $professional_data['recruiter_id'] = $recruiterId;
                $recruiterProfessionalDetail = RecruiterProfessionalDetail::create($professional_data);
            }

            if ($request->hasFile('profile_image')) {
                $profileFile = $request->file('profile_image');
                $profileFilePath = $profileFile->store('public/profile_image');

                $path = Storage::disk('s3')->put('profile_image', $request->file('profile_image'));
                $profile_image_path = Storage::disk('s3')->url($path);



                RecruiterProfessionalDetail::updateOrCreate(
                    ['recruiter_id' => $recruiterId],
                    ['profile_image' => $profile_image_path]
                );
            }

            $professional_details = Recruiter::with('professionalDetails', 'professionalDetails.city', 'professionalDetails.state', 'professionalDetails.country')->select(
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'mobile_number'
            )->where('id', AuthUser()->id)->first();
            $professional_details_data = [];
            if ($professional_details) {
                $professional_details_data = [
                    'first_name' => $professional_details->first_name ?? '',
                    'middle_name' => $professional_details->middle_name ?? '',
                    'last_name' => $professional_details->last_name ?? '',
                    'email' => $professional_details->email ?? '',
                    'mobile_number' => $professional_details->mobile_number,
                    'job_role' => $professional_details->professionalDetails ? $professional_details->professionalDetails->job_role : '',
                    'address_line_1' => $professional_details->professionalDetails ? $professional_details->professionalDetails->address_line_1 : '',
                    'address_line_2' => $professional_details->professionalDetails ? $professional_details->professionalDetails->address_line_2 : '',
                    'pincode' => $professional_details->professionalDetails ? $professional_details->professionalDetails->pincode : '',
                    'city_name' => $professional_details->professionalDetails ? $professional_details->professionalDetails->city->city_name : '',
                    'state_name' => $professional_details->professionalDetails ? $professional_details->professionalDetails->state->state_name : '',
                    'country_name' => $professional_details->professionalDetails ? $professional_details->professionalDetails->country->country_name : '',
                    'profile_summary' => $professional_details->professionalDetails ? $professional_details->professionalDetails->profile_summary : '',
                    'profile_image' => $professional_details->professionalDetails ? $professional_details->professionalDetails->profile_image : '',
                    'same_as_profile' => $professional_details->professionalDetails ?$professional_details->professionalDetails->same_as_profile : 0, // Ensure it's boolean
                ];
            }
            return response()->json(data_res(200, Config::get('api_messages.rec_professional_details_update'), $professional_details_data), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the recruiter professional details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
}
