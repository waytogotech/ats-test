<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use Illuminate\Support\MessageBag;
use App\Models\TempEntity;
use Illuminate\Http\Request;
use App\Models\JobSeeker\JobSeeker;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeekerCompetency;
use App\Models\JobSeeker\JobSeekerRoleSpecific;
use App\Models\JobSeeker\JobSeekerResponsibility;
use App\Models\JobSeeker\JobSeekerEmploymentDetail;
use App\Models\JobSeeker\JobSeekerEducationalDetail;
use App\Models\JobSeeker\JobSeekerProfessionalDetail;
use App\Models\User\RolePermission;
use App\Models\User;

class JobSeekerMandatoryController extends Controller
{
    public function index(Request $request)
    {
        try {
            $messages = [
                'jobdata.required' => 'The job data is required.',
                'jobdata.array' => 'The job data must be an array.',

                'jobdata.*.job_role_id.required' => 'The job role is required.',
                'jobdata.*.job_role_id.exists' => 'The selected job role is invalid.',

                'jobdata.*.job_responsibility.required' => 'The job responsibility is required.',
                'jobdata.*.job_responsibility.string' => 'The job responsibility must be a string.',

                'jobdata.*.company_id.required' => 'The company is required.',
                'jobdata.*.company_id.numeric' => 'The company must be a number.',

                'jobdata.*.working_since_month_id.required' => 'The working since month is required.',
                'jobdata.*.working_since_month_id.exists' => 'The selected working since month is invalid.',

                'jobdata.*.working_since_year_id.required' => 'The working since year is required.',
                'jobdata.*.working_since_year_id.exists' => 'The selected working since year is invalid.',

                'jobdata.*.working_to_month_id.required_without' => 'The working to month is required when not currently working.',
                'jobdata.*.working_to_month_id.exists' => 'The selected working to month is invalid.',

                'jobdata.*.working_to_year_id.required_without' => 'The working to year is required when not currently working.',
                'jobdata.*.working_to_year_id.exists' => 'The selected working to year is invalid.',

                'jobdata.*.company_state_id.required' => 'The company state is required.',
                'jobdata.*.company_state_id.exists' => 'The selected company state is invalid.',

                'jobdata.*.company_city_id.required' => 'The company city is required.',
                'jobdata.*.company_city_id.exists' => 'The selected company city is invalid.',

                'jobdata.*.is_currently_working.boolean' => 'The is currently working field must be a boolean.',
            ];
            $validator = Validator::make($request->all(), [
                'first_name' => 'required|string',
                'middle_name' => 'nullable|string',
                'last_name' => 'required|string',
                'mobile_number' => 'required|numeric|unique:wa_job_seekers,mobile_number,' . AuthUser()->id,

                //qualification
                'qualification_id' => 'required|exists:wa_master_entities,id',
                'course_id' => $request->qualification_id == 1435 || $request->qualification_id == 1436 ? 'nullable|exists:wa_master_entities,id' : 'required|exists:wa_master_entities,id',
                'specialization_id' => $request->qualification_id == 1435 || $request->qualification_id == 1436 ? 'nullable|exists:wa_master_entities,id' : 'required|exists:wa_master_entities,id',
                'institute_id' => $request->qualification_id == 1435 || $request->qualification_id == 1436 ? 'nullable|exists:wa_master_institutes,id' : 'required|exists:wa_master_institutes,id',

                'passing_year_id' => $request->does_current_pursuing == 1 ? 'nullable|exists:wa_master_entities,id' : 'required|exists:wa_master_entities,id',
                'does_current_pursuing' => 'nullable|boolean',
                'board_id' => in_array($request->qualification_id, [1435, 1436]) ? 'required|exists:wa_master_boards,id' : 'nullable|exists:wa_master_boards,id',
                'school_id' => in_array($request->qualification_id, [1435, 1436]) ? 'required|exists:wa_master_schools,id' : 'nullable|exists:wa_master_schools,id',
                // in case select other
                'qualification_other' => $request->qualification_id == '1991' ? 'required|string' : 'nullable|string',
                'course_other' => $request->course_id == '1431' ? 'required|string' : 'nullable|string',
                'specialization_other' => $request->specialization_id == '1992' ? 'required|string' : 'nullable|string',
                'institute_other' => $request->institute_id == '716' ? 'required|string' : 'nullable|string',
                'board_other' => $request->board_id == '127' ? 'required|string' : 'nullable|string',
                'school_other' => $request->school_id == '407' ? 'required|string' : 'nullable|string',

                'jobdata' => AuthUser()->work_experience == 'Experienced' ? 'required|array' : 'nullable|array',
                'jobdata.*.job_role_id' => 'required|exists:wa_master_entities,id',
                'jobdata.*.job_responsibility' => 'required|string',
                'jobdata.*.company_id' => 'required|numeric',
                'jobdata.*.working_since_month_id' => 'required|exists:wa_master_entities,id',
                'jobdata.*.working_since_year_id' => 'required|exists:wa_master_entities,id',
                'jobdata.*.working_to_month_id' => 'nullable|required_without:jobdata.*.is_currently_working|required_if:jobdata.*.is_currently_working,0|exists:wa_master_entities,id',
                'jobdata.*.working_to_year_id' => 'nullable|required_without:jobdata.*.is_currently_working|required_if:jobdata.*.is_currently_working,0|exists:wa_master_entities,id',
                'jobdata.*.company_state_id' => 'required|exists:wa_master_states,id',
                'jobdata.*.company_city_id' => 'required|exists:wa_master_cities,id',
                'jobdata.*.is_currently_working' => 'nullable|boolean',

                'jobdata.*.company_other' => 'nullable|string|required_if:jobdata.*.company_id,1990',
                'jobdata.*.job_role_other' => 'nullable|string|required_if:jobdata.*.job_role_id,1986',

                //competency
                'work_level_competency_id' => AuthUser()->work_experience == 'Experienced' ? 'required|numeric|exists:wa_master_work_level_competency,id' : 'nullable|numeric|exists:wa_master_work_level_competency,id',
                'core_competency_id' => AuthUser()->work_experience == 'Experienced' ? 'required|array|exists:wa_master_core_competencies,id' : 'nullable|array|exists:wa_master_core_competencies,id',
                'core_competency_id.*' => 'numeric',
                'leadership_competency_id' => AuthUser()->work_experience == 'Experienced' ? 'required|array|exists:wa_master_leadership_competencies,id' : 'nullable|array|exists:wa_master_leadership_competencies,id',
                'leadership_competency_id.*' => 'numeric',
                'role_specific' => AuthUser()->work_experience == 'Experienced' ? 'required|array' : 'nullable|array',
                'role_specific.*' => 'string',

                //Experience
                'total_work_exp_months_id' => AuthUser()->work_experience == 'Experienced' ? 'required|exists:wa_master_entities,id' : 'nullable|exists:wa_master_entities,id',
                'total_work_exp_years_id' => AuthUser()->work_experience == 'Experienced' ? 'required|exists:wa_master_entities,id' : 'nullable|exists:wa_master_entities,id',

                'skills' => AuthUser()->work_experience == 'Experienced' ? 'required|array' : 'nullable|array',
                'skills.*' => 'exists:wa_master_entities,id',
            ], $messages);

            $validator->sometimes('skills_other', 'required|string', function ($input) {
                return in_array('1987', $input->skills ?? []);
            });

            if (AuthUser()->work_experience === 'Experienced') {
                $validator->sometimes('jobdata.*.job_role_id', 'required|exists:wa_master_entities,id', function ($input) {
                    return $input->work_experience === 'Experienced';
                });
            }
            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $ismandatoryCompleted = false;
            //personal detail
            $personaldata = [
                'first_name' => $request->first_name,
                'middle_name' => $request->middle_name,
                'last_name' => $request->last_name,
                'mobile_number' => $request->mobile_number
            ];

            $jobSeekerId = AuthUser()->id;

            $jobSeeker = JobSeeker::find($jobSeekerId);

            if ($jobSeeker) {
                $jobSeeker->update($personaldata);
            } else {
                $data['id'] = $jobSeekerId;
                $jobSeeker = JobSeeker::create($personaldata);
            }


            //qualification detail 
            $qualificationdata = [
                'qualification_id' => $request->qualification_id,
                'course_id' => $request->course_id,
                'specialization_id' => $request->specialization_id,
                'institute_id' => $request->institute_id,
                'passing_year_id' => $request->passing_year_id,
                'does_current_pursuing' => $request->does_current_pursuing ?? 0,
            ];

            $jobSeekerEducationalDetail = JobSeekerEducationalDetail::where('job_seeker_id', $jobSeekerId)->first();

            if ($jobSeekerEducationalDetail) {
                $jobSeekerEducationalDetail->update($qualificationdata);
            } else {
                $qualificationdata['job_seeker_id'] = $jobSeekerId;
                $jobSeekerEducationalDetail = JobSeekerEducationalDetail::create($qualificationdata);
            }

            $otherKeys = [
                'qualification_other',
                'course_other',
                'specialization_other',
                'institute_other',
                'board_other',
                'school_other',
            ];

            $tempData = [];
            foreach ($otherKeys as $key) {
                if (!empty($request->$key)) {
                    $existingRecord = TempEntity::where([
                        ['row_id', '=', $jobSeekerEducationalDetail->id],
                        ['via_user_type', '=', 'job_seeker'],
                        ['via_user_id', '=', AuthUser()->id],
                        ['model', '=', JobSeekerEducationalDetail::class],
                        ['key_type', '=', $key]
                    ])->first();

                    $data = [
                        'row_id' => $jobSeekerEducationalDetail->id,
                        'via_user_type' => 'job_seeker',
                        'via_user_id' => AuthUser()->id,
                        'model' => JobSeekerEducationalDetail::class,
                        'key' => $request->$key,
                        'key_type' => $key,
                    ];

                    if ($existingRecord) {
                        $existingRecord->update($data);  // Update the existing record
                        $tempData[] = $existingRecord;  // Collect the updated entity in the $tempData array
                    } else {
                        $tempData[] = TempEntity::create($data);  // Create a new entity and collect it in the $tempData array
                    }
                }
            }

            if (AuthUser()->work_experience == 'Experienced') {

                // competency data
                $job_seeker_competency = JobSeekerCompetency::where('job_seeker_id', AuthUser()->id)->first();

                if ($job_seeker_competency) {
                    // If record exists, update it
                    $job_seeker_competency->update(['work_level_competency_id' => $request->work_level_competency_id]);
                } else {
                    // If record doesn't exist, create a new one
                    $job_seeker_competency = JobSeekerCompetency::create([
                        'job_seeker_id' => AuthUser()->id,
                        'work_level_competency_id' => $request->work_level_competency_id,
                    ]);
                }
                // Sync core competency
                $jobSeeker->coreCompetency()->sync($request->core_competency_id);

                // Sync leadership competency
                $jobSeeker->leadershipCompetency()->sync($request->leadership_competency_id);

                // Sync role specific
                $jobSeeker->roleSpecific()->sync($request->role_specific);



                //employment detail
                $employmentArray = [];
                $jobDataArray = $request->jobdata;

                // Count the number of jobData objects with is_currently_working as 1
                $currentWorkingCount = 0;
                foreach ($jobDataArray as $jobData) {
                    if (($jobData['is_currently_working'] ?? 0) == 1) {
                        $currentWorkingCount++;
                    }
                }

                // Sort jobDataArray by working_since_year_id and working_since_month_id in descending order
                usort($jobDataArray, function ($a, $b) {
                    $yearComparison = ($b['working_since_year_id'] ?? 0) <=> ($a['working_since_year_id'] ?? 0);
                    if ($yearComparison === 0) {
                        return ($b['working_since_month_id'] ?? 0) <=> ($a['working_since_month_id'] ?? 0);
                    }
                    return $yearComparison;
                });

                // Adjust is_currently_working based on the conditions
                if (count($jobDataArray) > 1) {
                    if ($currentWorkingCount == 0) {
                        // If all is_currently_working are 0, set the first entry's is_currently_working to 1
                        $jobDataArray[0]['is_currently_working'] = 1;
                    } elseif ($currentWorkingCount == count($jobDataArray)) {
                        // If all is_currently_working are 1, set the first entry's is_currently_working to 1 and the rest to 0
                        foreach ($jobDataArray as $index => $jobData) {
                            $jobDataArray[$index]['is_currently_working'] = ($index == 0) ? 1 : 0;
                        }
                    } else {
                        // If there are mixed values, set the highest working_since_year_id's is_currently_working to 1 and the rest to 0
                        foreach ($jobDataArray as $index => $jobData) {
                            if ($index == 0) {
                                $jobDataArray[$index]['is_currently_working'] = 1;
                            } else {
                                $jobDataArray[$index]['is_currently_working'] = 0;
                            }
                        }
                    }
                }

                foreach ($jobDataArray as $index => $jobData) {
                    $jobData['is_currently_working'] = $jobData['is_currently_working'] ?? 0; // Set default value
                    $employmentdata = [
                        'job_role_id' => $jobData['job_role_id'],
                        'company_id' => $jobData['company_id'],
                        'working_since_month_id' => $jobData['working_since_month_id'],
                        'working_since_year_id' => $jobData['working_since_year_id'],
                        'working_to_month_id' => $jobData['working_to_month_id'] ?? null,
                        'working_to_year_id' => $jobData['working_to_year_id'] ?? null,
                        'company_state_id' => $jobData['company_state_id'],
                        'company_city_id' => $jobData['company_city_id'],
                        'is_currently_working' => $jobData['is_currently_working'],
                        'job_seeker_id' => AuthUser()->id,
                    ];

                    $conditions = [
                        'job_seeker_id' => AuthUser()->id,
                        'job_role_id' => $jobData['job_role_id'],
                    ];

                    $jobSeekerEmploymentDetails = JobSeekerEmploymentDetail::updateOrCreate($conditions, $employmentdata);

                    $responsibilityData = [
                        'job_responsibility' => $jobData['job_responsibility'],
                        'job_seeker_employment_detail_id' => $jobSeekerEmploymentDetails->id,
                        'job_seeker_id' => AuthUser()->id,
                    ];

                    JobSeekerResponsibility::updateOrCreate([
                        'job_seeker_employment_detail_id' => $jobSeekerEmploymentDetails->id,
                        'job_seeker_id' => AuthUser()->id,
                    ], $responsibilityData);

                    $employmentOtherKeys = [
                        "job_role_other" => $jobData['job_role_other'] ?? null,
                        "company_other" => $jobData['company_other'] ?? null,
                    ];

                    foreach ($employmentOtherKeys as $key => $value) {
                        if (!empty($value)) {
                            $data = [
                                'row_id' => $jobSeekerEmploymentDetails->id,
                                'via_user_type' => 'job_seeker',
                                'via_user_id' => AuthUser()->id,
                                'model' => JobSeekerEmploymentDetail::class,
                                'key' => $value,
                                'key_type' => $key,
                            ];

                            TempEntity::updateOrCreate([
                                'row_id' => $jobSeekerEmploymentDetails->id,
                                'via_user_type' => 'job_seeker',
                                'via_user_id' => AuthUser()->id,
                                'model' => JobSeekerEmploymentDetail::class,
                                'key_type' => $key,
                            ], $data);
                        }
                    }

                    $employmentArray[] = $jobSeekerEmploymentDetails->toArray();
                }




                //Professional data

                $jobSeekerProfessionaldata = [
                    'total_work_exp_months_id' => $request->total_work_exp_months_id,
                    'total_work_exp_years_id' => $request->total_work_exp_years_id,
                ];

                $jobSeekerProfessionalDetail = JobSeekerProfessionalDetail::where('job_seeker_id', $jobSeekerId)->first();

                if ($jobSeekerProfessionalDetail) {
                    $jobSeekerProfessionalDetail->update($jobSeekerProfessionaldata);
                } else {
                    $jobSeekerProfessionaldata['job_seeker_id'] = $jobSeekerId;
                    $jobSeekerProfessionalDetail = JobSeekerProfessionalDetail::create($jobSeekerProfessionaldata);
                }

                $skills = $request->skills ?? [];
                $jobSeekerProfessionalDetail->skills()->sync($skills);

                $professionalOtherKeys = [
                    "skills_other" => $request->skills_other
                ];

                foreach ($professionalOtherKeys as $key => $value) {
                    if (!empty($value)) {
                        $data = [
                            'row_id' => $jobSeekerProfessionalDetail->id,
                            'via_user_type' => 'job_seeker',
                            'via_user_id' => AuthUser()->id,
                            'model' => JobSeekerProfessionalDetail::class,
                            'key' => $value,
                            'key_type' => $key,
                        ];

                        TempEntity::updateOrCreate(
                            [
                                'row_id' => $jobSeekerProfessionalDetail->id,
                                'via_user_type' => 'job_seeker',
                                'via_user_id' => AuthUser()->id,
                                'model' => JobSeekerProfessionalDetail::class,
                                'key_type' => $key,
                            ],
                            $data
                        );
                    }
                }

                $existJobSeekerRecord = JobSeeker::where('id', AuthUser()->id)->first();
                $existJobSeekerProfessionalRecord = JobSeekerProfessionalDetail::where('job_seeker_id', AuthUser()->id)->first();
                $existJobSeekerEmploymentRecord = JobSeekerEmploymentDetail::where('job_seeker_id', AuthUser()->id)->first();
                $existJobSeekerEducationalRecord = JobSeekerEducationalDetail::where('job_seeker_id', AuthUser()->id)->first();
                $existJobSeekerCompetencyRecord = JobSeekerCompetency::where('job_seeker_id', AuthUser()->id)->first();


                if ($existJobSeekerRecord && $existJobSeekerProfessionalRecord && $existJobSeekerEmploymentRecord && $existJobSeekerEducationalRecord && $existJobSeekerCompetencyRecord) {
                    $ismandatoryCompleted = true;
                    $jsManadatoryFieldUpdate = JobSeeker::where('id', AuthUser()->id)->update(['is_mandatory_completed' => 1]);

                    // bell notification
                    $roleIds = RolePermission::whereIn('element_id', [11, 12, 15, 16])->pluck('role_id')->unique()->all();
                    $permit_user_ids = User::whereHas('role', function ($query) use ($roleIds) {
                        $query->whereIn('role_id', $roleIds);
                    })->pluck('id')->toArray();

                    $authUser =  JobSeeker::where('id', AuthUser()->id)->first();
                    if (!empty($permit_user_ids)) {
                        foreach ($permit_user_ids as $user_id) {
                            $sender_type = 'job_seeker';
                            // $receiver_type = 'user';
                            $profile_image = '';
                            $message = $authUser->first_name . " " . $authUser->last_name . " (JobSeeker) has completed mandatory fields.";
                            $from_id = $authUser->id;
                            $to_id = $user_id; // Use the user_id from the loop iteration
                            $url = 'job-seeker-manage/view/' . base64_encode($authUser->id);

                            // bellNotification($sender_type, $receiver_type, $profile_image, $message, $from_id, $to_id, $url);
                        }
                    }
                }
            } else {
                $existJobSeekerRecord = JobSeeker::where('id', AuthUser()->id)->first();
                $existJobSeekerEducationalRecord = JobSeekerEducationalDetail::where('job_seeker_id', AuthUser()->id)->first();
                if ($existJobSeekerRecord   && $existJobSeekerEducationalRecord) {
                    $ismandatoryCompleted = true;
                    $jsManadatoryFieldUpdate = JobSeeker::where('id', AuthUser()->id)->update(['is_mandatory_completed' => 1]);

                    // bell notification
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
                            $message = $authUser->first_name . " " . $authUser->last_name . " (JobSeeker) has completed mandatory fields.";
                            $from_id = $authUser->id;
                            $to_id = $user_id; // Use the user_id from the loop iteration
                            $url = 'job-seeker-manage/view/' . base64_encode($authUser->id);

                            // bellNotification($sender_type, $receiver_type, $profile_image, $message, $from_id, $to_id, $url);
                        }
                    }
                }
            }

            return response()->json(data_res(200, Config::get('api_messages.basic_details'), $existJobSeekerRecord), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the job seeker professional details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    public function mandatory_get(Request $request)
    {
        try {

            $is_email_verified = false;
            $existJobSeekerRecord = JobSeeker::where('id', AuthUser()->id)->select(
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'mobile_number',
                'work_experience',
                'email_verified_at',
                'is_mandatory_completed'
            )->first();
            if (!$existJobSeekerRecord) {
                $existJobSeekerRecord = [];
            }
            if ($existJobSeekerRecord && $existJobSeekerRecord->email_verified_at) {
                $is_email_verified = true;
            }
            $existJobSeekerRecord['is_email_verified'] = $is_email_verified;

            return response()->json(data_res(200, Config::get('api_messages.job_details'), $existJobSeekerRecord), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the job seeker professional details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
}
