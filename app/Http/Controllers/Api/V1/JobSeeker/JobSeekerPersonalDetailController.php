<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeeker;
use App\Models\JobSeeker\JobSeekerPersonalDetail;
use App\Models\User\RolePermission;
use App\Models\User;

class JobSeekerPersonalDetailController extends Controller
{
    public function index()
    {
        $jobSeekerPersonalDetail = JobSeekerPersonalDetail::with('languages', 'levels', 'gender', 'marital_status', 'nationality', 'city', 'state', 'country')
            ->where('job_seeker_id', AuthUser()->id)
            ->select(
                'id',
                'date_of_birth',
                'gender_id',
                'marital_status_id',
                'nationality_id',
                'address_line_1',
                'address_line_2',
                'pincode',
                'city_id',
                'state_id',
                'country_id',
                'aadhar_number',
                'pan_number',
                'alternate_email',
                'alternate_mobile_number',
                'linkedin',
            )
            ->first();
        $personal_details = [];
        if ($jobSeekerPersonalDetail) {
         $languages = $jobSeekerPersonalDetail->languages()->get(['language_id', 'name']);
                $languages = $jobSeekerPersonalDetail->languages()->get(['language_id', 'name','level_id']);
                $levels = $jobSeekerPersonalDetail->levels()->get(['level_id','name']);      
                $languagesResponse = [];

                foreach ($languages as $language) {
                    $level = $levels->where('level_id', $language->level_id)->first();
                
                    $languageObject = [
                        'language_id' => $language->language_id,
                        'name' => $language->name,
                        'level_id' => $language->level_id,
                        'level' => $level->name,
                    ];
                
                    array_push($languagesResponse, $languageObject);
                }
            $personal_details = [
                'date_of_birth' => $jobSeekerPersonalDetail->date_of_birth,
                'gender_id' => $jobSeekerPersonalDetail->gender_id ?? '',
                'gender_name' => $jobSeekerPersonalDetail->gender ? $jobSeekerPersonalDetail->gender->name : '',
                'marital_status_id' => $jobSeekerPersonalDetail->marital_status_id ?? '',
                'marital_status' => $jobSeekerPersonalDetail->marital_status ? $jobSeekerPersonalDetail->marital_status->name : '',
                'nationality_id' => $jobSeekerPersonalDetail->nationality_id ?? '',
                'nationality' => $jobSeekerPersonalDetail->nationality ? $jobSeekerPersonalDetail->nationality->name : '',
                'address_line_1' => $jobSeekerPersonalDetail->address_line_1 ?? '',
                'address_line_2' => $jobSeekerPersonalDetail->address_line_2 ?? '',
                'pincode' => $jobSeekerPersonalDetail->pincode ?? '',
                'city_id' => $jobSeekerPersonalDetail->city_id ?? '',
                'city_name' => $jobSeekerPersonalDetail->city ? $jobSeekerPersonalDetail->city->city_name : '',
                'state_id' => $jobSeekerPersonalDetail->state_id ?? '',
                'state_name' => $jobSeekerPersonalDetail->state ? $jobSeekerPersonalDetail->state->state_name : '',
                'country_id' => $jobSeekerPersonalDetail->country_id ?? '',
                'country_name' => $jobSeekerPersonalDetail->country ? $jobSeekerPersonalDetail->country->country_name : '',
                'aadhar_number' => $jobSeekerPersonalDetail->aadhar_number ?? '',
                'pan_number' => $jobSeekerPersonalDetail->pan_number ?? '',
                'alternate_email' => $jobSeekerPersonalDetail->alternate_email ?? '',
                'alternate_mobile_number' => $jobSeekerPersonalDetail->alternate_mobile_number ?? '',
                'linkedin' => $jobSeekerPersonalDetail->linkedin ?? '',
                'languages' => $languagesResponse,
            ];
        }
        return response()->json(data_res(200, Config::get('api_messages.personal_details'), $personal_details), 200);
    }
    public function update(Request $request)
    {
        try {
                 $customMessages = [
                'languages.array' => 'The language data must be an array.',
                'languages.*.required_with' => 'Each language must be provided when languages are present.',
                'languages.*.integer' => 'Each language must be an integer.',
                'languages.*.exists' => 'Each language must exist in the database.',
                'levels.array' => 'The levels data must be an array.',
                'levels.*.required_with' => 'Each level must be provided when levels are present.',
                'levels.*.integer' => 'Each level must be an integer.',
                'levels.*.exists' => 'Each level must exist in the database.',
            ];

            
            $validator = Validator::make($request->all(), [
                'date_of_birth' => 'required|date',
                'gender_id' => 'required|exists:wa_master_entities,id',
                'marital_status_id' => 'nullable|exists:wa_master_entities,id',
                'nationality_id' => 'required|exists:wa_master_entities,id',
                'address_line_1' => 'required|string|max:255',
                'address_line_2' => 'nullable|string|max:255',
                'pincode' => 'required|numeric|digits:6',
                'city_id' => 'required|exists:wa_master_cities,id',
                'state_id' => 'required|exists:wa_master_states,id',
                'country_id' => 'required|exists:wa_master_countries,id',
                'aadhar_number' => 'nullable|numeric|digits:12',
                'pan_number' => 'nullable|string|max:10',
                'alternate_email' => 'nullable|email|max:255',
                'alternate_mobile_number' => 'nullable|string|max:20',
                'linkedin' => 'nullable|url|max:255',

                'languages' => 'nullable|array',
                'levels' => 'nullable|array',
                'languages.*' => 'required_with:languages|integer|exists:wa_master_entities,id',
                'levels.*' => 'required_with:levels|integer|exists:wa_master_entities,id',
            ],$customMessages);

            $validator->setCustomMessages($customMessages);
            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $data = [
                'date_of_birth' => $request->date_of_birth,
                'gender_id' => $request->gender_id,
                'marital_status_id' => $request->marital_status_id,
                'nationality_id' => $request->nationality_id,
                'address_line_1' => $request->address_line_1,
                'address_line_2' => $request->address_line_2,
                'pincode' => $request->pincode,
                'city_id' => $request->city_id,
                'state_id' => $request->state_id,
                'country_id' => $request->country_id,
                'aadhar_number' => $request->aadhar_number,
                'pan_number' => $request->pan_number,
                'alternate_email' => $request->alternate_email,
                'alternate_mobile_number' => $request->alternate_mobile_number,
                'linkedin' => $request->linkedin,
            ];

            $jobSeekerId = AuthUser()->id;

            $jobSeekerPersonalDetail = JobSeekerPersonalDetail::where('job_seeker_id', $jobSeekerId)->first();

            if ($jobSeekerPersonalDetail) {
                $jobSeekerPersonalDetail->update($data);
            } else {
                $data['job_seeker_id'] = $jobSeekerId;
                $jobSeekerPersonalDetail = JobSeekerPersonalDetail::create($data);
            }

            $languages = $request->languages ?? [];
            $levels = $request->levels ?? [];
            $syncData = [];
            foreach ($languages as $index => $languageId) {
                if (isset($levels[$index])) {
                    $syncData[$languageId] = ['level_id' => $levels[$index]];
                }
            }

            // Use sync method to synchronize languages and levels
            $jobSeekerPersonalDetail->languages()->sync($syncData);



            $jobSeekerPersonalDetail = JobSeekerPersonalDetail::with('languages', 'levels', 'gender', 'marital_status', 'nationality', 'city', 'state', 'country')
                ->where('job_seeker_id', AuthUser()->id)
                ->select(
                    'id',
                    'date_of_birth',
                    'gender_id',
                    'marital_status_id',
                    'nationality_id',
                    'address_line_1',
                    'address_line_2',
                    'pincode',
                    'city_id',
                    'state_id',
                    'country_id',
                    'aadhar_number',
                    'pan_number',
                    'alternate_email',
                    'alternate_mobile_number',
                    'linkedin',
                )
                ->first();
            $personal_details = [];
            if ($jobSeekerPersonalDetail) {
                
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
                    
                    
                    
               $languages = $jobSeekerPersonalDetail->languages()->get(['language_id', 'name','level_id']);
                $levels = $jobSeekerPersonalDetail->levels()->get(['level_id','name']);      
                $languagesResponse = [];

                foreach ($languages as $language) {
                    $level = $levels->where('level_id', $language->level_id)->first();
                
                    $languageObject = [
                        'language_id' => $language->language_id,
                        'name' => $language->name,
                        'level_id' => $language->level_id,
                        'level' => $level->name,
                    ];
                
                    array_push($languagesResponse, $languageObject);
                }
                $personal_details = [
                    'date_of_birth' => $jobSeekerPersonalDetail->date_of_birth,
                    'gender_name' => $jobSeekerPersonalDetail->gender ? $jobSeekerPersonalDetail->gender->name : '',
                    'marital_status' => $jobSeekerPersonalDetail->marital_status ? $jobSeekerPersonalDetail->marital_status->name : '',
                    'nationality' => $jobSeekerPersonalDetail->nationality ? $jobSeekerPersonalDetail->nationality->name : '',
                    'address_line_1' => $jobSeekerPersonalDetail->address_line_1 ?? '',
                    'address_line_2' => $jobSeekerPersonalDetail->address_line_2 ?? '',
                    'pincode' => $jobSeekerPersonalDetail->pincode ?? '',
                    'city_name' => $jobSeekerPersonalDetail->city ? $jobSeekerPersonalDetail->city->city_name : '',
                    'state_name' => $jobSeekerPersonalDetail->state ? $jobSeekerPersonalDetail->state->state_name : '',
                    'country_name' => $jobSeekerPersonalDetail->country ? $jobSeekerPersonalDetail->country->country_name : '',
                    'aadhar_number' => $jobSeekerPersonalDetail->aadhar_number ?? '',
                    'pan_number' => $jobSeekerPersonalDetail->pan_number ?? '',
                    'alternate_email' => $jobSeekerPersonalDetail->alternate_email ?? '',
                    'alternate_mobile_number' => $jobSeekerPersonalDetail->alternate_mobile_number ?? '',
                    'linkedin' => $jobSeekerPersonalDetail->linkedin ?? '',
                    'languages' => $languagesResponse,
                ];
            }
            return response()->json(data_res(200, Config::get('api_messages.personal_details_update'), $personal_details), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the job seeker personal details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
}
