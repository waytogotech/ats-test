<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use App\Models\JobSeeker\JobSeeker;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use App\Models\ResumeBuilder\JobSeekerSkills;
use App\Models\ResumeBuilder\JobSeekerProjects;
use App\Models\ResumeBuilder\JobSeekerCompetency;
use App\Models\ResumeBuilder\JobSeekerInternships;
use App\Models\JobSeeker\JobSeekerEmploymentDetail;
use App\Models\ResumeBuilder\JobSeekerAchievements;
use App\Models\ResumeBuilder\JobSeekerRoleSpecific;
use App\Models\JobSeeker\JobSeekerEducationalDetail;
use App\Models\JobSeeker\JobSeekerProfessionalDetail;
use App\Models\ResumeBuilder\JobSeekerProfileSummary;
use App\Models\ResumeBuilder\JobSeekerPersonalDetails;
use App\Models\ResumeBuilder\JobSeekerEmploymentDetails;
use App\Models\ResumeBuilder\JobSeekerEducationalDetails;
use App\Models\ResumeBuilder\JobSeekerProfessionalDetails;
use App\Models\TempEntity;




class JobSeekerResumeBuilderConttroller extends Controller
{
    public function job_seeker_profiledata()
    {
        // Fetch personal details
        $personsalDetails = JobSeeker::with(
            'profileImage:id,job_seeker_id,profile_image',
            'personalDetails:id,job_seeker_id,city_id',
            'personalDetails.city:id,city_name',
            'summary:id,job_seeker_id,profile_summary',
            'workLevel:id,job_seeker_id,work_level_competency_id',
            'workLevel.workLevel:id,name',
            'coreCompetency:id,name',
            'leadershipCompetency:id,name',
            'roleSpecificdetails:id,role_specific,job_seeker_id'
        )
            ->select(
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'mobile_number',
                'country_code'
            )->where('id', AuthUser()->id)->first();

        // Fetch professional details
        $professional_details = JobSeekerProfessionalDetail::with('skills', 'exp_month', 'exp_year', 'industry', 'functional_area', 'joining_availability')
            ->where('job_seeker_id', AuthUser()->id)
            ->select(
                'id',
                'total_work_exp_months_id',
                'total_work_exp_years_id',
                'industry_id',
                'functional_area_id',
                'current_ctc',
                'joining_availability_id'
            )
            ->first();

        $professionalData = [];
        if ($professional_details) {
            // Retrieve skills
            $skills = $professional_details->skills()->pluck('name');

            // Fetch 'Other' values for skills, industry, and functional area using the optimized function
            $skills_other = $this->getOtherValue(AuthUser()->id, $professional_details->id, 'skills_other');
            $industry_other = $this->getOtherValue(AuthUser()->id, $professional_details->id, 'industry_other', strtolower($professional_details->industry->name ?? '') === 'other');
            $functional_area_other = $this->getOtherValue(AuthUser()->id, $professional_details->id, 'functional_area_other', strtolower($professional_details->functional_area->name ?? '') === 'other');

            // Prepare the professional data array
            $professionalData = [
                'id' => $professional_details->id,
                'total_work_exp_months_id' => $professional_details->total_work_exp_months_id,
                'total_work_exp_months' => $professional_details->exp_month->name ?? '',
                'total_work_exp_years_id' => $professional_details->total_work_exp_years_id,
                'total_work_exp_years' => $professional_details->exp_year->name ?? '',
                'industry_id' => $professional_details->industry_id,
                'industry' => $professional_details->industry->name ?? '',
                'industry_other' => $industry_other,
                'functional_area_id' => $professional_details->functional_area_id,
                'functional_area' => $professional_details->functional_area->name ?? '',
                'functional_area_other' => $functional_area_other,
                'current_ctc' => $professional_details->current_ctc,
                'joining_availability_id' => $professional_details->joining_availability_id,
                'joining_availability' => $professional_details->joining_availability->name ?? '',
                'skills' => $skills,
                'skills_other' => $skills_other,
            ];
        }

        // Fetch employment details
        $employmentData = JobSeekerEmploymentDetail::with(
            'jobRole:id,name',
            'company:id,name',
            'companyState:id,state_name',
            'companyCity:id,city_name',
            'workingSinceMonth:id,name',
            'workingSinceYear:id,name',
            'workingToMonth:id,name',
            'workingToYear:id,name'
        )
            ->where('job_seeker_id', AuthUser()->id)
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
            ->get();

        // Optimize fetching of job_role_other and company_other
        foreach ($employmentData as $details) {
            $details->job_role_other = $this->getOtherValue(AuthUser()->id, $details->id, 'job_role_other', strtolower($details->jobRole->name ?? '') === 'other');
            $details->company_other = $this->getOtherValue(AuthUser()->id, $details->id, 'company_other', strtolower($details->company->name ?? '') === 'other');
        }

        // Fetch educational details
        $jobSeekerEducationalDetails = JobSeekerEducationalDetail::with(
            'qualification:id,name',
            'course:id,name',
            'specialization:id,name',
            'institute:id,name',
            'passingYear:id,name',
            'board:id,name',
            'school:id,name'
        )
            ->where('job_seeker_id', AuthUser()->id)
            ->select(
                'id',
                'job_seeker_id',
                'qualification_id',
                'course_id',
                'specialization_id',
                'institute_id',
                'passing_year_id',
                'does_current_pursuing',
                'board_id',
                'school_id'
            )
            ->orderByDesc('created_at')
            ->get();

        // Optimize fetching 'other' values for educational details
        foreach ($jobSeekerEducationalDetails as $details) {
            $details->qualification_other = $this->getOtherValue($details->job_seeker_id, $details->id, 'qualification_other', strtolower($details->qualification->name ?? '') === 'other');
            $details->course_other = $this->getOtherValue($details->job_seeker_id, $details->id, 'course_other', strtolower($details->course->name ?? '') === 'other');
            $details->specialization_other = $this->getOtherValue($details->job_seeker_id, $details->id, 'specialization_other', strtolower($details->specialization->name ?? '') === 'other');
            $details->school_other = $this->getOtherValue($details->job_seeker_id, $details->id, 'school_other', strtolower($details->school->name ?? '') === 'other');
            $details->board_other = $this->getOtherValue($details->job_seeker_id, $details->id, 'board_other', strtolower($details->board->name ?? '') === 'other');
            $details->institute_other = $this->getOtherValue($details->job_seeker_id, $details->id, 'institute_other', strtolower($details->institute->name ?? '') === 'other');
        }

        // Prepare the response
        $response = [
            'personalData' => $personsalDetails,
            'professionalData' => $professionalData,
            'employmentData' => $employmentData,
            'educationalData' => $jobSeekerEducationalDetails
        ];

        return response()->json(data_res(200, Config::get('api_messages.js_profile_visibility'), $response), 200);
    }

    // Optimized method to fetch 'Other' value
    public function getOtherValue($via_user_id, $row_id, $key_type, $isOther = true)
    {
        if (!$isOther) {
            return null; // No need to query if not 'Other'
        }

        $entity = TempEntity::where('via_user_id', $via_user_id)
            ->where('key_type', $key_type)
            ->where('row_id', $row_id)
            ->latest()
            ->first();

        return $entity ? $entity->key : null;
    }


    public function get_data_resume_builder()
    {

        $basic_details = JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)
            ->select('id', 'job_seeker_id', 'first_name', 'middle_name', 'last_name', 'email', 'mobile_number', 'profile_image', 'country_name', 'city_name', 'active_index', 'step_count')
            ->latest()
            ->first();
        if (!$basic_details) {
            // Handle scenario where basic details are not found
            $data = ["active_index" => 1];
            return response()->json(data_res(200, Config::get('api_messages.basic_details_update'), $data), 200);
        }

        $Jobseeker_profile_summary_details = JobSeekerProfileSummary::where('job_seeker_id', AuthUser()->id)
            ->select('id', 'job_seeker_id', 'profile_summary')
            ->first();

        $competency_details = JobSeekerPersonalDetails::with([
            'workLevel.workLevel',
            'coreCompetency.core_competency',
            'leadershipCompetency.leadership_competency',
            'roleSpecifics'
        ])->where('job_seeker_id', AuthUser()->id)
            ->first();

        $professional_details = JobSeekerProfessionalDetails::with('skills')
            ->where('job_seeker_id', AuthUser()->id)
            ->select('id', 'total_work_exp_months', 'total_work_exp_years', 'industry_name', 'functional_area_name')
            ->first();

        $employmentData = JobSeekerEmploymentDetails::with([
            'workingSinceMonth',
            'workingSinceYear',
            'workingToMonth',
            'workingToYear'
        ])
            ->where('job_seeker_id', AuthUser()->id)
            ->select('id', 'job_role_name', 'company_name', 'company_state', 'company_city', 'working_since_month_id', 'working_since_year_id', 'working_to_month_id', 'working_to_year_id', 'job_description', 'is_currently_working')
            ->get();

        $empData = $employmentData->map(function ($employment) {
            return [
                'id' => $employment->id,
                'job_role_name' => $employment->job_role_name,
                'company_name' => $employment->company_name,
                'company_state' => $employment->company_state,
                'company_city' => $employment->company_city,
                'working_since_month' => $employment->workingSinceMonth ? ['id' => $employment->workingSinceMonth->id, 'name' => $employment->workingSinceMonth->name] : null,
                'working_since_year' => $employment->workingSinceYear ? ['id' => $employment->workingSinceYear->id, 'name' => $employment->workingSinceYear->name] : null,
                'working_to_month' => $employment->workingToMonth ? ['id' => $employment->workingToMonth->id, 'name' => $employment->workingToMonth->name] : null,
                'working_to_year' => $employment->workingToYear ? ['id' => $employment->workingToYear->id, 'name' => $employment->workingToYear->name] : null,
                'job_description' => $employment->job_description,
                'is_currently_working' => $employment->is_currently_working,
            ];
        });

        $jobSeekerEducationalDetails = JobSeekerEducationalDetails::with(
            'qualification:id,name'
        )
            ->where('job_seeker_id', AuthUser()->id)
            ->select(
                'id',
                'job_seeker_id',
                'qualification_id',
                'course_name',
                'specialization',
                'institute_name',
                'passing_year_id',
                'does_current_pursuing',
                'board_name',
                'school_name',
                'location',
            )
            ->orderByDesc('created_at')
            ->get();

        $jobSeekerAchievementsData = JobSeekerAchievements::where('job_seeker_id', AuthUser()->id)
            ->select('id', 'job_seeker_id', 'award_name', 'award_type', 'issue_date', 'issue_by', 'description')
            ->get()
            ->map(function ($achievement) {
                return [
                    'id' => $achievement->id,
                    'award_name' => $achievement->award_name,
                    'award_type' => $achievement->award_type,
                    'issue_date' => $achievement->issue_date,
                    'issue_by' => $achievement->issue_by,
                    'description' => $achievement->description,
                ];
            });

        $jobSeekerProjectsData = JobSeekerProjects::where('job_seeker_id', AuthUser()->id)
            ->select('id', 'job_seeker_id', 'project_name', 'project_description')
            ->get()
            ->map(function ($project) {
                return [
                    'id' => $project->id,
                    'project_name' => $project->project_name,
                    'project_description' => $project->project_description,
                ];
            });

        $jobSeekerInternshipsData = JobSeekerInternships::where('job_seeker_id', AuthUser()->id)->select(
            "id",
            "job_seeker_id",
            "company_name",
            "position",
            "duration",
            "location",
            "skill",
            "responsibility",
        )
            ->get();

        $jobSeekerData = [
            'personal_details' => [
                "first_name" => $basic_details->first_name,
                "middle_name" => $basic_details->middle_name,
                "last_name" => $basic_details->last_name,
                "email" => $basic_details->email,
                "mobile_number" => $basic_details->mobile_number,
                "profile_image" => $basic_details->profile_image,
                "country_name" => $basic_details->country_name,
                "city_name" => $basic_details->city_name,
                "active_index" => $basic_details->active_index,
                "step_count" => $basic_details->step_count,
            ],
            'Jobseeker_profile_summary_details' => $Jobseeker_profile_summary_details ? [
                'id' => $Jobseeker_profile_summary_details->id,
                'profile_summary' => $Jobseeker_profile_summary_details->profile_summary,
            ] : null,
            'competency_details' => [
                'work_level' => $competency_details->workLevel ? [
                    'work_level_competency_id' => $competency_details->workLevel->work_level_competency_id,
                    'name' => $competency_details->workLevel->workLevel ? $competency_details->workLevel->workLevel->name : null,
                ] : null,
                'core_competency' => $competency_details->coreCompetency ? $competency_details->coreCompetency->map(function ($core) {
                    return [
                        'id' => $core->core_competency_id,
                        'name' => $core->core_competency->name, // Adjust the path according to your actual relationship
                    ];
                }) : [],
                'leadership_competency' => $competency_details->leadershipCompetency ? $competency_details->leadershipCompetency->map(function ($leadership) {
                    return [
                        'id' => $leadership->leadership_competency_id,
                        'name' => $leadership->leadership_competency->name,
                    ];
                })->toArray() : [],
                'role_specifics' => $competency_details->roleSpecifics ? $competency_details->roleSpecifics->map(function ($role) {
                    return [
                        'id' => $role->id,
                        'role_specific' => $role->role_specific,
                    ];
                }) : [],
            ],
            'professional_details' => $professional_details ? [
                'id' => $professional_details->id,
                'total_work_exp_months' => $professional_details->total_work_exp_months,
                'total_work_exp_years' => $professional_details->total_work_exp_years,
                'industry_name' => $professional_details->industry_name,
                'functional_area_name' => $professional_details->functional_area_name,
                'skills' => $professional_details->skills->map(function ($skill) {
                    return [
                        'skills_name' => $skill->skills_name,
                    ];
                }),
            ] : null,
            'employment_details' => $empData->toArray(),
            'educational_details' => $jobSeekerEducationalDetails->toArray(),
            'achievements_details' => $jobSeekerAchievementsData->toArray(),
            'projects_details' => $jobSeekerProjectsData->toArray(),
            'Internships_details' => $jobSeekerInternshipsData,
        ];

        return response()->json(data_res(200, Config::get('api_messages.basic_details_update'), $jobSeekerData), 200);
    }



    public function resume_builder_personalDetail(Request $request)
    {
        if ($request->personal_details['active_index'] == '1') {

            try {
                $jobSeekerId = AuthUser()->id;
                $validator = Validator::make($request->all(), [
                    'personal_details.first_name' => 'required|string|regex:/^[a-zA-Z\s]+$/',
                    'personal_details.middle_name' => 'nullable|string|regex:/^[a-zA-Z\s]+$/',
                    'personal_details.last_name' => 'required|string|regex:/^[a-zA-Z\s]+$/',
                    'personal_details.mobile_number' => 'required|numeric|digits:10',
                    'personal_details.email' => 'required|email|email:rfc,dns',
                    'personal_details.profile_image' => [
                        'nullable',
                        'image',
                        'mimes:jpeg,png,jpg,webp',
                        'max:3072',
                        function ($attribute, $value, $fail) {
                            if ($value && !in_array($value->getClientOriginalExtension(), ['jpeg', 'png', 'jpg', 'webp'])) {
                                $fail('The ' . $attribute . ' must be a file of type: jpeg, png, jpg, webp.');
                            }
                        },
                    ],
                    'personal_details.city_name' => 'required|string|regex:/^[a-zA-Z\s]+$/',
                    'personal_details.country_name' => 'required|string|regex:/^[a-zA-Z\s]+$/',
                ], [
                    'personal_details.first_name.required' => 'The first name is required.',
                    'personal_details.first_name.string' => 'The first name must be a string.',
                    'personal_details.first_name.regex' => 'The first name may only contain letters and spaces.',

                    'personal_details.middle_name.string' => 'The middle name must be a string.',
                    'personal_details.middle_name.regex' => 'The middle name may only contain letters and spaces.',

                    'personal_details.last_name.required' => 'The last name is required.',
                    'personal_details.last_name.string' => 'The last name must be a string.',
                    'personal_details.last_name.regex' => 'The last name may only contain letters and spaces.',

                    'personal_details.mobile_number.required' => 'The mobile number is required.',
                    'personal_details.mobile_number.numeric' => 'The mobile number must be numeric.',
                    'personal_details.mobile_number.digits' => 'The mobile number must be 10 digits.',

                    'personal_details.email.required' => 'The email address is required.',
                    'personal_details.email.email' => 'The email address must be a valid email.',
                    'personal_details.profile_image.image' => 'The profile image must be an image.',
                    'personal_details.profile_image.mimes' => 'The profile image must be a file of type: jpeg, png, jpg, webp.',
                    'personal_details.profile_image.max' => 'The profile image may not be greater than 3 MB.',
                    'personal_details.city_name.required' => 'The city name is required.',
                    'personal_details.city_name.string' => 'The city name must be a string.',
                    'personal_details.city_name.regex' => 'The city name may only contain letters and spaces.',
                    'personal_details.country_name.required' => 'The country name is required.',
                    'personal_details.country_name.string' => 'The country name must be a string.',
                    'personal_details.country_name.regex' => 'The country name may only contain letters and spaces.',
                ]);
                if ($validator->fails()) {
                    $errors = $validator->errors()->toArray();
                    $formattedErrors = [];
                    foreach ($errors as $field => $errorMessages) {
                        $field = str_replace('personal_details.', '', $field);
                        $formattedErrors[$field] = $errorMessages[0];
                    }
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $formattedErrors), 201);
                }
                // Handle profile image file if exists
                $profileFilePath = null;
                if ($request->hasFile('personal_details.profile_image')) {
                    
                $path = Storage::disk('s3')->put('c_services', $request->file('personal_details.profile_image'));
                    $profileFilePath = Storage::disk('s3')->url($path);
                }
                // Extract the validated data
                $personalDetails = $request->input('personal_details');
                $data = [
                    'first_name' => $personalDetails['first_name'],
                    'middle_name' => $personalDetails['middle_name'] ?? '',
                    'last_name' => $personalDetails['last_name'],
                    'mobile_number' => $personalDetails['mobile_number'],
                    'email' => $personalDetails['email'],
                    'city_name' => $personalDetails['city_name'],
                    'country_name' => $personalDetails['country_name'],
                    'active_index' => 2,
                ];

                if ($profileFilePath) {
                    $data['profile_image'] = $profileFilePath;
                }
                // Update or create JobSeekerPersonalDetails record

                $jobSeeker = JobSeekerPersonalDetails::where('job_seeker_id', $jobSeekerId)->first();
                if ($jobSeeker) {
                    $jobSeeker->update($data);
                } else {
                    $data['job_seeker_id'] = $jobSeekerId;
                    $jobSeeker = JobSeekerPersonalDetails::create($data);
                }
                return response()->json([
                    'status' => '200',
                    'message' => 'Basic details updated successfully'
                ], 200);
            } catch (Exception $e) {
                Log::error('An exception occurred while updating the job seeker basic details: ' . $e->getMessage());
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
        } else if ($request->personal_details['active_index'] == '2') {
            try {
                $validator = Validator::make($request->all(), [
                    'Jobseeker_profile_summary_details.profile_summary' => 'required|string|min:50',
                ], [
                    'Jobseeker_profile_summary_details.profile_summary.required' => 'The profile summary is required.',
                    'Jobseeker_profile_summary_details.profile_summary.string' => 'The profile summary must be a string.',
                    'Jobseeker_profile_summary_details.profile_summary.min' => 'The profile summary must be at least 50 characters long.',
                ]);

                if ($validator->fails()) {
                    // Return validation errors in JSON response
                    $errors = $validator->errors()->toArray();

                    $formattedErrors = [];
                    foreach ($errors['Jobseeker_profile_summary_details.profile_summary'] as $error) {
                        $formattedErrors[] = $error;
                    }

                    return response()->json([
                        'status' => 'error',
                        'message' => 'Validation failed',
                        'data' => $formattedErrors,
                    ], 201);
                }
                $Jobseeker_profile_summary_details = $request->input('Jobseeker_profile_summary_details');
                $data = [
                    'profile_summary' => $Jobseeker_profile_summary_details['profile_summary'],
                ];
                $jobSeekerId = AuthUser()->id;
                $jobSeeker = JobSeekerProfileSummary::where('job_seeker_id', $jobSeekerId)->first();
                if ($jobSeeker) {
                    $jobSeeker->update($data);
                } else {
                    $data['job_seeker_id'] = $jobSeekerId;
                    $jobSeeker = JobSeekerProfileSummary::create($data);
                }
                $basic_details = JobSeekerProfileSummary::where('job_seeker_id', AuthUser()->id)->first();
                if ($basic_details) {
                    JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)->update(["active_index" => 3]);
                    $jobSeekerPersonalDetails = JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)->first();
                    if ($jobSeekerPersonalDetails->step_count == 1) {
                        $jobSeekerPersonalDetails->update(["step_count" => 2]);
                    }
                }
                return response()->json([
                    'status' => '200',
                    'message' => 'Profile summary updated successfully'
                ], 200);
            } catch (Exception $e) {
                Log::error('An exception occurred while updating the job seeker basic details: ' . $e->getMessage());
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
        } else if ($request->personal_details['active_index'] == '3') {
            try {
                // Validate the incoming request
                $validator = Validator::make($request->all(), [
                    'competency_details.work_level.work_level_competency_id' =>
                    AuthUser()->work_experience == "Fresher"
                        ? 'nullable|numeric|exists:wa_master_work_level_competency,id'
                        : 'required|numeric|exists:wa_master_work_level_competency,id',

                    'competency_details.core_competency' =>
                    AuthUser()->work_experience == "Fresher" && $request->input('competency_details.work_level.work_level_competency_id')
                        ? 'required|array'
                        : 'nullable|array',

                    'competency_details.core_competency.*.id' =>
                    AuthUser()->work_experience == "Fresher" && $request->input('competency_details.work_level.work_level_competency_id')
                        ? 'required|numeric|exists:wa_master_core_competencies,id'
                        : 'nullable|numeric|exists:wa_master_core_competencies,id',

                    'competency_details.leadership_competency' =>
                    AuthUser()->work_experience == "Fresher" && $request->input('competency_details.work_level.work_level_competency_id')
                        ? 'required|array'
                        : 'nullable|array',

                    'competency_details.leadership_competency.*.id' =>
                    AuthUser()->work_experience == "Fresher" && $request->input('competency_details.work_level.work_level_competency_id')
                        ? 'required|numeric|exists:wa_master_leadership_competencies,id'
                        : 'nullable|numeric|exists:wa_master_leadership_competencies,id',

                    'competency_details.role_specifics' =>
                    AuthUser()->work_experience == "Fresher" && $request->input('competency_details.work_level.work_level_competency_id')
                        ? 'required|array'
                        : 'nullable|array',

                    'competency_details.role_specifics.*.role_specific' =>
                    AuthUser()->work_experience == "Fresher" && $request->input('competency_details.work_level.work_level_competency_id')
                        ? 'required|string'
                        : 'nullable|string',
                ], [
                    // Custom validation messages
                    'competency_details.work_level.work_level_competency_id.required' => 'The work level competency is required.',
                    'competency_details.work_level.work_level_competency_id.numeric' => 'The work level competency must be a number.',
                    'competency_details.work_level.work_level_competency_id.exists' => 'The selected work level competency is invalid.',

                    'competency_details.core_competency.required' => 'The core competency are required.',
                    'competency_details.core_competency.array' => 'The core competency must be an array.',
                    'competency_details.core_competency.*.id.required' => 'Each core competency is required.',
                    'competency_details.core_competency.*.id.numeric' => 'Each core competency must be a number.',
                    'competency_details.core_competency.*.id.exists' => 'One of the selected core competency is invalid.',

                    'competency_details.leadership_competency.required' => 'The leadership competency are required.',
                    'competency_details.leadership_competency.array' => 'The leadership competency must be an array.',
                    'competency_details.leadership_competency.*.id.required' => 'Each leadership competency is required.',
                    'competency_details.leadership_competency.*.id.numeric' => 'Each leadership competency must be a number.',
                    'competency_details.leadership_competency.*.id.exists' => 'One of the selected leadership competency is invalid.',

                    'competency_details.role_specifics.required' => 'The role-specific competencies are required.',
                    'competency_details.role_specifics.array' => 'The role-specific competencies must be an array.',
                    'competency_details.role_specifics.*.role_specific.required' => 'Each role-specific competency is required.',
                    'competency_details.role_specifics.*.role_specific.string' => 'Each role-specific competency must be a string.',
                ]);

                if ($validator->fails()) {
                    // Return validation errors in JSON response
                    $errors = $validator->errors()->toArray();

                    $formattedErrors = [];
                    foreach ($errors as $field => $errorMessages) {
                        $field = str_replace('competency_details.', '', $field);
                        $formattedErrors[$field] = $errorMessages[0];
                    }

                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $formattedErrors), 201);
                }
                try {
                    // Extract and prepare data for database update
                    $competencyDetails = $request->input('competency_details');
                    $jobSeekerId = AuthUser()->id;

                    // Update work level competency
                    $workLevelCompetencyId = $competencyDetails['work_level']['work_level_competency_id'] ?? null;
                    if ($workLevelCompetencyId === null) {
                        // Check if there are existing records for this job seeker
                        $existingWorkLevel = JobSeekerCompetency::where('job_seeker_id', $jobSeekerId)->first();
                        $existingCoreCompetencies = DB::table('wa_rs_job_seeker_core_competencies')->where('job_seeker_id', $jobSeekerId)->exists();
                        $existingLeadershipCompetencies = DB::table('wa_rs_job_seeker_leadership_competencies')->where('job_seeker_id', $jobSeekerId)->exists();
                        $existingRoleSpecifics = JobSeekerRoleSpecific::where('job_seeker_id', $jobSeekerId)->exists();

                        // If any record exists, delete them
                        if ($existingWorkLevel || $existingCoreCompetencies || $existingLeadershipCompetencies || $existingRoleSpecifics) {
                            if ($existingWorkLevel) {
                                JobSeekerCompetency::where('job_seeker_id', $jobSeekerId)->delete();
                            }
                            if ($existingCoreCompetencies) {
                                DB::table('wa_rs_job_seeker_core_competencies')->where('job_seeker_id', $jobSeekerId)->delete();
                            }
                            if ($existingLeadershipCompetencies) {
                                DB::table('wa_rs_job_seeker_leadership_competencies')->where('job_seeker_id', $jobSeekerId)->delete();
                            }
                            if ($existingRoleSpecifics) {
                                JobSeekerRoleSpecific::where('job_seeker_id', $jobSeekerId)->delete();
                            }
                        }
                    }

                    if ($workLevelCompetencyId !== null) {
                        JobSeekerCompetency::updateOrCreate(
                            ['job_seeker_id' => $jobSeekerId],
                            ['work_level_competency_id' => $workLevelCompetencyId]
                        );
                    }

                    // Update core competencies
                    if (!empty($competencyDetails['core_competency'])) {
                        DB::table('wa_rs_job_seeker_core_competencies')->where('job_seeker_id', $jobSeekerId)->delete();
                        foreach ($competencyDetails['core_competency'] as $coreCompetency) {
                            if (isset($coreCompetency['id'])) {
                                DB::table('wa_rs_job_seeker_core_competencies')->insert([
                                    'job_seeker_id' => $jobSeekerId,
                                    'core_competency_id' => $coreCompetency['id'],
                                ]);
                            }
                        }
                    }

                    // Update leadership competencies
                    if (!empty($competencyDetails['leadership_competency'])) {
                        DB::table('wa_rs_job_seeker_leadership_competencies')->where('job_seeker_id', $jobSeekerId)->delete();
                        foreach ($competencyDetails['leadership_competency'] as $leadershipCompetency) {
                            if (isset($leadershipCompetency['id'])) {
                                DB::table('wa_rs_job_seeker_leadership_competencies')->insert([
                                    'job_seeker_id' => $jobSeekerId,
                                    'leadership_competency_id' => $leadershipCompetency['id'],
                                ]);
                            }
                        }
                    }

                    // Update role-specific competencies
                    if (!empty($competencyDetails['role_specifics'])) {
                        JobSeekerRoleSpecific::where('job_seeker_id', $jobSeekerId)->delete();
                        foreach ($competencyDetails['role_specifics'] as $roleSpecific) {
                            if (isset($roleSpecific['role_specific'])) {
                                JobSeekerRoleSpecific::create([
                                    'job_seeker_id' => $jobSeekerId,
                                    'role_specific' => $roleSpecific['role_specific'],
                                ]);
                            }
                        }
                    }
                    $jobSeeker = JobSeeker::find($jobSeekerId);
                    $response = [];

                    JobSeekerPersonalDetails::where('job_seeker_id', $jobSeekerId)
                        ->update(["active_index" => 4]);
                    $jobSeekerPersonalDetails = JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)->first();
                    if ($jobSeekerPersonalDetails->step_count == 2) {
                        $jobSeekerPersonalDetails->update(["step_count" => 3]);
                    }

                    return response()->json(data_res(200, Config::get('api_messages.job_details_store'), $response), 200);
                } catch (\Exception $e) {
                    return response()->json(data_res(201, Config::get('api_messages.error'), $e->getMessage()), 201);
                }
            } catch (\Exception $e) {
                return response()->json(data_res(201, Config::get('api_messages.error'), $e->getMessage()), 201);
            }
        } else if ($request->personal_details['active_index'] == '4') {
            try {
                $validator = Validator::make($request->all(), [
                    'professional_details.total_work_exp_months' => 'nullable|string',
                    'professional_details.total_work_exp_years' => 'nullable|string',
                    'professional_details.industry_name' => 'nullable|string',
                    'professional_details.functional_area_name' => 'nullable|string',
                    'professional_details.skills' => 'required|array',
                    'professional_details.skills.*.skills_name' => 'required|string',
                ], [
                    'professional_details.total_work_exp_months.string' => 'Total work experience in months must be a string.',
                    'professional_details.total_work_exp_years.string' => 'Total work experience in years must be a string.',
                    'professional_details.industry_name.string' => 'Industry name must be a string.',
                    'professional_details.functional_area_name.string' => 'Functional area name must be a string.',
                    'professional_details.skills.required' => 'Skills are required.',
                    'professional_details.skills.array' => 'Skills must be an array.',
                    'professional_details.skills.*.skills_name.required' => 'Skill name is required.',
                    'professional_details.skills.*.skills_name.string' => 'Skill name must be a string.',
                ]);

                if ($validator->fails()) {
                    $errors = $validator->errors()->toArray();
                    $formattedErrors = [];
                    foreach ($errors as $field => $errorMessages) {
                        $field = str_replace('professional_details.', '', $field);
                        $formattedErrors[$field] = $errorMessages[0];
                    }
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $formattedErrors), 201);
                }
                $professionalDetails = $request->input('professional_details');
                $data = [
                    'total_work_exp_months' => $professionalDetails['total_work_exp_months'] ?? null,
                    'total_work_exp_years' => $professionalDetails['total_work_exp_years'] ?? null,
                    'industry_name' => $professionalDetails['industry_name'] ?? null,
                    'functional_area_name' => $professionalDetails['functional_area_name'] ?? null,
                ];
                $jobSeekerId = AuthUser()->id;
                $jobSeekerProfessionalDetail = JobSeekerProfessionalDetails::updateOrCreate(
                    ['job_seeker_id' => $jobSeekerId],
                    $data
                );
                $skills = $professionalDetails['skills'] ?? [];
                $existingSkills = $jobSeekerProfessionalDetail->skills()->pluck('skills_name')->toArray();
                foreach ($existingSkills as $existingSkill) {
                    if (!in_array($existingSkill, array_column($skills, 'skills_name'))) {
                        $jobSeekerProfessionalDetail->skills()->where('skills_name', $existingSkill)->delete();
                    }
                }
                foreach ($skills as $skill) {
                    $jobSeekerProfessionalDetail->skills()->updateOrCreate(
                        ['skills_name' => $skill['skills_name']],
                        ['rs_js_professional_detail_id' => $jobSeekerProfessionalDetail->id]
                    );
                }
                $professional_details = JobSeekerProfessionalDetails::with('skills')
                    ->where('job_seeker_id', $jobSeekerId)
                    ->first();
                $professional_details_data = $professional_details ? $professional_details->toArray() : [];
                if ($professional_details) {
                    JobSeekerPersonalDetails::where('job_seeker_id', $jobSeekerId)
                        ->update(["active_index" => 5]);
                }
                $jobSeekerPersonalDetails = JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)->first();
                if ($jobSeekerPersonalDetails->step_count == 3) {
                    $jobSeekerPersonalDetails->update(["step_count" => 4]);
                }
                return response()->json(data_res(200, Config::get('api_messages.professional_details_update'), $professional_details_data), 200);
            } catch (Exception $e) {
                Log::error('An exception occurred while updating the job seeker professional details: ' . $e->getMessage());
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
        } else if ($request->personal_details['active_index'] == '5') {

            try {
                if (!empty($request->input('employment_details'))) {
                    $validator = Validator::make($request->all(), [
                        'employment_details' => 'required|array',
                        'employment_details.*.id' => 'nullable|exists:wa_rs_job_seeker_employment_details,id',
                        'employment_details.*.job_role_name' => 'required|string',
                        'employment_details.*.company_name' => 'required|string',
                        'employment_details.*.company_state' => 'required|string',
                        'employment_details.*.company_city' => 'required|string',
                        'employment_details.*.job_description' => 'required|string',
                        'employment_details.*.working_since_month.id' => 'required|exists:wa_master_entities,id',
                        'employment_details.*.working_since_year.id' => 'required|exists:wa_master_entities,id',
                        'employment_details.*.working_to_month.id' => 'nullable|required_without:employment_details.*.is_currently_working|required_if:employment_details.*.is_currently_working,0|exists:wa_master_entities,id',
                        'employment_details.*.working_to_year.id' => 'nullable|required_without:employment_details.*.is_currently_working|required_if:employment_details.*.is_currently_working,0|exists:wa_master_entities,id',
                        'employment_details.*.is_currently_working' => 'nullable|boolean',
                    ], [
                        'employment_details.required' => 'Employment details are required.',
                        'employment_details.*.id.exists' => 'The selected employment details ID is invalid.',
                        'employment_details.*.job_role_name.required' => 'Job role name is required.',
                        'employment_details.*.job_role_name.string' => 'Job role name must be a string.',
                        'employment_details.*.company_name.required' => 'Company name is required.',
                        'employment_details.*.company_name.string' => 'Company name must be a string.',
                        'employment_details.*.company_state.required' => 'Company state is required.',
                        'employment_details.*.company_state.string' => 'Company state must be a string.',
                        'employment_details.*.company_city.required' => 'Company city is required.',
                        'employment_details.*.company_city.string' => 'Company city must be a string.',
                        'employment_details.*.job_description.required' => 'Job description is required.',
                        'employment_details.*.job_description.string' => 'Job description must be a string.',
                        'employment_details.*.working_since_month.id.required' => 'Working since month is required.',
                        'employment_details.*.working_since_month.id.exists' => 'Working since month is invalid.',
                        'employment_details.*.working_since_year.id.required' => 'Working since year is required.',
                        'employment_details.*.working_since_year.id.exists' => 'Working since year is invalid.',
                        'employment_details.*.working_to_month.id.required_without' => 'Working to month is required.',
                        'employment_details.*.working_to_month.id.required_if' => 'Working to month is required.',
                        'employment_details.*.working_to_month.id.exists' => 'Working to month is invalid.',
                        'employment_details.*.working_to_year.id.required_without' => 'Working to year is required.',
                        'employment_details.*.working_to_year.id.required_if' => 'Working to year is required.',
                        'employment_details.*.working_to_year.id.exists' => 'Working to year is invalid.',
                    ]);

                    if ($validator->fails()) {
                        $errors = $validator->errors()->toArray();
                        $formattedErrors = [];

                        foreach ($errors as $field => $errorMessages) {
                            $field = str_replace('employment_details.*.', '', $field);
                            $formattedErrors[$field] = $errorMessages[0];
                        }

                        return response()->json([
                            'status' => '201',
                            'message' => Config::get('api_messages.invalid'),
                            'errors' => $formattedErrors,
                        ], 201);
                    }

                    // Check if there are multiple records with is_currently_working = 1
                    $currentlyWorkingCount = collect($request->employment_details)->where('is_currently_working', 1)->count();
                    if ($currentlyWorkingCount > 1) {
                        return response()->json(data_res(201, 'Only one record can have is_currently_working set to 1.', null), 201);
                    }

                    $employmentDetails = $request->input('employment_details', []);

                    // Check for existing record with is_currently_working = 1
                    $existingCurrentlyWorking = JobSeekerEmploymentDetails::where('job_seeker_id', AuthUser()->id)
                        ->where('is_currently_working', 1)
                        ->first();

                    if ($existingCurrentlyWorking) {
                        $existingCurrentlyWorking->is_currently_working = 0;
                        $existingCurrentlyWorking->save();
                    }

                    foreach ($employmentDetails as $employmentDetail) {
                        if (isset($employmentDetail['id'])) {
                            $jobSeekerEmploymentDetails = JobSeekerEmploymentDetails::findOrFail($employmentDetail['id']);
                        } else {
                            $jobSeekerEmploymentDetails = new JobSeekerEmploymentDetails();
                            $jobSeekerEmploymentDetails->job_seeker_id = AuthUser()->id;
                        }

                        $jobSeekerEmploymentDetails->job_role_name = $employmentDetail['job_role_name'];
                        $jobSeekerEmploymentDetails->company_name = $employmentDetail['company_name'];
                        $jobSeekerEmploymentDetails->company_state = $employmentDetail['company_state'];
                        $jobSeekerEmploymentDetails->company_city = $employmentDetail['company_city'];
                        $jobSeekerEmploymentDetails->job_description = $employmentDetail['job_description'] ?? null;
                        $jobSeekerEmploymentDetails->working_since_month_id = $employmentDetail['working_since_month']['id'];
                        $jobSeekerEmploymentDetails->working_since_year_id = $employmentDetail['working_since_year']['id'];
                        $jobSeekerEmploymentDetails->working_to_month_id = $employmentDetail['working_to_month']['id'] ?? null;
                        $jobSeekerEmploymentDetails->working_to_year_id = $employmentDetail['working_to_year']['id'] ?? null;
                        $jobSeekerEmploymentDetails->is_currently_working = $employmentDetail['is_currently_working'] ?? 0;

                        $jobSeekerEmploymentDetails->save();
                    }

                    JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)
                        ->update(['active_index' => 6]);

                    $jobSeekerPersonalDetails = JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)->first();
                    if ($jobSeekerPersonalDetails->step_count == 4) {
                        $jobSeekerPersonalDetails->update(["step_count" => 5]);
                    }
                    return response()->json(data_res(200, Config::get('api_messages.employment_details_update'), []), 200);
                }
                JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)
                    ->update(['active_index' => 6]);

                $jobSeekerPersonalDetails = JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)->first();
                if ($jobSeekerPersonalDetails->step_count == 4) {
                    $jobSeekerPersonalDetails->update(["step_count" => 5]);
                }

                return response()->json(data_res(200, Config::get('api_messages.employment_details_update'), []), 200);
            } catch (\Exception $e) {
                Log::error('An exception occurred while updating job seeker employment details: ' . $e->getMessage());
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
        } else if ($request->personal_details['active_index'] == '6') {
            try {
                $qualificationIds = array_column($request->input('educational_details'), 'qualification.id');
                $validator = Validator::make($request->all(), [
                    'educational_details' => 'required|array',
                    'educational_details.*.id' => 'nullable|exists:wa_rs_job_seeker_educational_details,id',
                    'educational_details.*.qualification.id' => 'required|exists:wa_master_entities,id',
                    'educational_details.*.course_name' => 'required_if:educational_details.*.qualification.id,1432,1433,1434',
                    'educational_details.*.school_name' => 'required_if:educational_details.*.qualification.id,1435,1436',
                    'educational_details.*.board_name' => 'required_if:educational_details.*.qualification.id,1435,1436',
                    'educational_details.*.specialization' => 'required_if:educational_details.*.qualification.id,1432,1433,1434',
                    'educational_details.*.institute_name' => 'required_if:educational_details.*.qualification.id,1432,1433,1434',
                    'educational_details.*.passing_year_id' => [
                        'required_if:educational_details.*.does_current_pursuing,false',
                        'nullable',
                        'exists:wa_master_entities,id',
                    ],
                    'educational_details.*.does_current_pursuing' => 'nullable|boolean',
                    'educational_details.*.location' => 'nullable|string',
                ], [
                    'educational_details.required' => 'Educational details are required.',
                    'educational_details.*.id.exists' => 'The selected educational details ID is invalid.',
                    'educational_details.*.qualification.id.required' => 'Qualification ID is required.',
                    'educational_details.*.qualification.id.exists' => 'The selected qualification ID is invalid.',
                    'educational_details.*.course_name.required_if' => 'Course name is required when qualification is not 12th or 10th',
                    'educational_details.*.board_name.required_if' => 'Board name is required for this qualification.',
                    'educational_details.*.school_name.required_if' => 'School name is required for this qualification.',
                    'educational_details.*.specialization.required_if' => 'Specialization is required for this qualification.',
                    'educational_details.*.institute_name.required_if' => 'Institute name is required for this qualification.',
                    'educational_details.*.passing_year_id.required_if' => 'Passing year is required for this qualification.',
                    'educational_details.*.passing_year_id.exists' => 'The selected passing year is invalid.',
                    'educational_details.*.location.string' => 'Location must be a string.',
                ]);

                if ($validator->fails()) {
                    $errors = $validator->errors()->toArray();
                    $formattedErrors = [];
                    foreach ($errors as $field => $errorMessages) {
                        $field = str_replace('educational_details.*.', '', $field);
                        $formattedErrors[$field] = $errorMessages[0];
                    }
                    return response()->json([
                        'status' => '201',
                        'message' => Config::get('api_messages.educational_required'),
                        'errors' => $formattedErrors,
                    ], 201);
                }

                $jobSeekerEducationalDetails = [];
                foreach ($request->input('educational_details') as $detail) {
                    $existingDetail = null;
                    if (isset($detail['id']) && !empty($detail['id'])) {
                        $existingDetail = JobSeekerEducationalDetails::where('job_seeker_id', AuthUser()->id)
                            ->where('id', $detail['id'])
                            ->first();
                    }
                    $data = [
                        'qualification_id' => $detail['qualification']['id'],
                        'course_name' => $detail['course_name'] ?? null,
                        'specialization' => $detail['specialization'] ?? null,
                        'institute_name' => $detail['institute_name'] ?? null,
                        'passing_year_id' => $detail['passing_year_id'] ?? null,
                        'does_current_pursuing' => !empty($detail['does_current_pursuing']) ?? 0,
                        'location' => $detail['location'] ?? null,
                        'board_name' => $detail['board_name'] ?? null,
                        'school_name' => $detail['school_name'] ?? null,
                    ];

                    if ($existingDetail) {
                        $existingDetail->update($data);
                        $jobSeekerEducationalDetails[] = $existingDetail;
                    } else {
                        // Create a new JobSeekerEducationalDetails instance and save the details
                        $newDetail = new JobSeekerEducationalDetails($data + ['job_seeker_id' => AuthUser()->id]);
                        $newDetail->save();
                        $jobSeekerEducationalDetails[] = $newDetail;
                    }
                }


                // Update active_index in JobSeekerPersonalDetails
                if (!empty($request->input('educational_details'))) {
                    JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)
                        ->update(['active_index' => 7]);
                    $jobSeekerPersonalDetails = JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)->first();
                    if ($jobSeekerPersonalDetails->step_count == 5) {
                        $jobSeekerPersonalDetails->update(["step_count" => 6]);
                    }
                }


                // Return success response with updated educational details
                return response()->json(data_res(200, Config::get('api_messages.educational_details_update'), $jobSeekerEducationalDetails), 200);
            } catch (\Exception $e) {
                Log::error('An exception occurred while updating job seeker educational details: ' . $e->getMessage());
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
            }
        } else if ($request->personal_details['active_index'] == '7') {
            try {
                $jobSeekerId = AuthUser()->id;
                $achievementsDetails = $request->input('achievements_details', []);
                $projectsDetails = $request->input('projects_details', []);

                if (!empty($achievementsDetails) || !empty($projectsDetails)) {
                    $rules = [];
                    if (!empty($achievementsDetails)) {
                        $rules = array_merge($rules, [
                            'achievements_details' => 'required|array',
                            'achievements_details.*.id' => 'nullable|exists:wa_rb_job_seeker_achivements,id',
                            'achievements_details.*.award_name' => 'required|string',
                            'achievements_details.*.award_type' => 'required|string',
                            'achievements_details.*.issue_date' => 'required|date',
                            'achievements_details.*.issue_by' => 'required|string',
                            'achievements_details.*.description' => 'required|string',
                        ]);
                    }
                    if (!empty($projectsDetails)) {
                        $rules = array_merge($rules, [
                            'projects_details' => 'required|array',
                            'projects_details.*.id' => 'nullable|exists:wa_rb_job_seeker_projects,id',
                            'projects_details.*.project_name' => 'required|string',
                            'projects_details.*.project_description' => 'required|string',
                        ]);
                    }

                    $validator = Validator::make($request->all(), $rules, [
                        'achievements_details.required' => 'Achievements details are required.',
                        'achievements_details.*.id.exists' => 'The selected achievement ID is invalid.',
                        'achievements_details.*.award_name.required' => 'Award name is required.',
                        'achievements_details.*.award_name.string' => 'Award name must be a string.',
                        'achievements_details.*.award_type.required' => 'Award type is required.',
                        'achievements_details.*.award_type.string' => 'Award type must be a string.',
                        'achievements_details.*.issue_date.required' => 'Issue date is required.',
                        'achievements_details.*.issue_date.date' => 'Issue date must be a valid date.',
                        'achievements_details.*.issue_by.required' => 'Issue by is required.',
                        'achievements_details.*.issue_by.string' => 'Issue by must be a string.',
                        'achievements_details.*.description.required' => 'Description is required.',
                        'achievements_details.*.description.string' => 'Description must be a string.',
                        'projects_details.required' => 'Projects details are required.',
                        'projects_details.*.id.exists' => 'The selected project  is invalid.',
                        'projects_details.*.project_name.required' => 'Project name is required.',
                        'projects_details.*.project_name.string' => 'Project name must be a string.',
                        'projects_details.*.project_description.required' => 'Project description is required.',
                        'projects_details.*.project_description.string' => 'Project description must be a string.',
                    ]);

                    if ($validator->fails()) {
                        $errors = $validator->errors()->toArray();
                        $formattedErrors = [];
                        foreach ($errors as $field => $errorMessages) {
                            $field = str_replace(['achievements_details.*.', 'projects_details.*.'], '', $field);
                            $formattedErrors[$field] = $errorMessages[0];
                        }
                        return response()->json([
                            'status' => '201',
                            'message' => Config::get('api_messages.invalid'),
                            'errors' => $formattedErrors,
                        ], 201);
                    }
                    $jobSeekerAchievementsDetails = [];
                    foreach ($achievementsDetails as $detail) {
                        $achievementData = [
                            'job_seeker_id' => $jobSeekerId,
                            'award_name' => $detail['award_name'],
                            'award_type' => $detail['award_type'],
                            'issue_date' => $detail['issue_date'],
                            'issue_by' => $detail['issue_by'],
                            'description' => $detail['description'],
                        ];

                        if (!empty($detail['id'])) {
                            $existingDetail = JobSeekerAchievements::where('job_seeker_id', $jobSeekerId)->where('id', $detail['id'])->first();
                            if ($existingDetail) {
                                $existingDetail->update($achievementData);
                                $jobSeekerAchievementsDetails[] = $existingDetail;
                            }
                        } else {
                            $newDetail = JobSeekerAchievements::create($achievementData);
                            $jobSeekerAchievementsDetails[] = $newDetail;
                        }
                    }
                    $jobSeekerProjectsDetails = [];
                    foreach ($projectsDetails as $pdetail) {
                        $projectData = [
                            'job_seeker_id' => $jobSeekerId,
                            'project_name' => $pdetail['project_name'],
                            'project_description' => $pdetail['project_description'],
                        ];

                        if (!empty($pdetail['id'])) {
                            $existingDetail = JobSeekerProjects::where('job_seeker_id', $jobSeekerId)->where('id', $pdetail['id'])->first();
                            if ($existingDetail) {
                                $existingDetail->update($projectData);
                                $jobSeekerProjectsDetails[] = $existingDetail;
                            }
                        } else {
                            $newDetail = JobSeekerProjects::create($projectData);
                            $jobSeekerProjectsDetails[] = $newDetail;
                        }
                    }
                    if (!empty($jobSeekerAchievementsDetails) || !empty($jobSeekerProjectsDetails)) {
                        JobSeekerPersonalDetails::where('job_seeker_id', $jobSeekerId)->update(["active_index" => 8, "step_count" => 7]);
                    }

                    $response = [
                        "jobSeekerAchievementsDetails" => $jobSeekerAchievementsDetails,
                        "jobSeekerProjectsDetails" => $jobSeekerProjectsDetails,
                    ];

                    $jobSeekerPersonalDetails = JobSeekerPersonalDetails::where('job_seeker_id', $jobSeekerId)->first();
                    if ($jobSeekerPersonalDetails && $jobSeekerPersonalDetails->step_count == 6) {
                        $jobSeekerPersonalDetails->update(["step_count" => 7]);
                    }

                    return response()->json(data_res(200, Config::get('api_messages.achievements_details_update'), $response), 200);
                } else {
                    JobSeekerPersonalDetails::where('job_seeker_id', $jobSeekerId)->update(["active_index" => 8, "step_count" => 7]);
                    return response()->json(data_res(200, Config::get('api_messages.achievements_details_update'), []), 200);
                }
            } catch (Exception $e) {
                return response()->json([
                    'status' => '500',
                    'message' => 'An error occurred: ' . $e->getMessage(),
                ], 500);
            }
        } else if ($request->personal_details['active_index'] == '8') {
            try {
                $jobSeekerId = AuthUser()->id;

                if (!empty($request->input('Internships_details'))) {
                    $validator = Validator::make($request->all(), [
                        'Internships_details' => 'required|array',
                        'Internships_details.*.id' => 'nullable|exists:wa_rb_job_seeker_internships,id',
                        'Internships_details.*.company_name' => 'required|string',
                        'Internships_details.*.position' => 'required|string',
                        'Internships_details.*.duration' => 'required|string',
                        'Internships_details.*.location' => 'required|string',
                        'Internships_details.*.skill' => 'required|string',
                        'Internships_details.*.responsibility' => 'required|string|min:50|max:500',
                    ], [
                        'Internships_details.required' => 'Internship details are required.',
                        'Internships_details.*.id.exists' => 'The selected internship ID is invalid.',
                        'Internships_details.*.company_name.required' => 'Company name is required.',
                        'Internships_details.*.company_name.string' => 'Company name must be a string.',
                        'Internships_details.*.position.required' => 'Position is required.',
                        'Internships_details.*.position.string' => 'Position must be a string.',
                        'Internships_details.*.duration.required' => 'Duration is required.',
                        'Internships_details.*.duration.string' => 'Duration must be a string.',
                        'Internships_details.*.location.required' => 'Location is required.',
                        'Internships_details.*.location.string' => 'Location must be a string.',
                        'Internships_details.*.skill.required' => 'Skill is required.',
                        'Internships_details.*.skill.string' => 'Skill must be a string.',
                        'Internships_details.*.responsibility.required' => 'Responsibility is required.',
                        'Internships_details.*.responsibility.string' => 'Responsibility must be a string.',
                        'Internships_details.*.responsibility.min' => 'Responsibility must be at least 50 characters.',
                        'Internships_details.*.responsibility.max' => 'Responsibility should not be greater than 500 characters.',
                    ]);


                    if ($validator->fails()) {
                        $errors = $validator->errors()->toArray();
                        $formattedErrors = [];
                        foreach ($errors as $field => $errorMessages) {
                            $field = str_replace('Internships_details.*.', '', $field);
                            $formattedErrors[$field] = $errorMessages[0];
                        }
                        return response()->json([
                            'status' => '201',
                            'message' => Config::get('api_messages.internships_required'),
                            'errors' => $formattedErrors,
                        ], 201);
                        // return response()->json(data_res(201, Config::get('api_messages.invalid'), $formattedErrors), 201);
                    }

                    $jobSeekerInternshipsDetails = [];
                    foreach ($request->input('Internships_details') as $detail) {
                        if (isset($detail['id']) && !empty($detail['id'])) {
                            // Find the existing record and update it
                            $existingDetail = JobSeekerInternships::where('job_seeker_id', AuthUser()->id)
                                ->where('id', $detail['id'])
                                ->first();

                            if ($existingDetail) {
                                $existingDetail->update([
                                    'company_name' => $detail['company_name'],
                                    'position' => $detail['position'],
                                    'duration' => $detail['duration'],
                                    'location' => $detail['location'],
                                    'skill' => $detail['skill'],
                                    'responsibility' => $detail['responsibility'],
                                ]);
                                $jobSeekerInternshipsDetails[] = $existingDetail;
                            }
                        } else {
                            // Create a new JobSeekerInternships instance and save the details
                            $newDetail = new JobSeekerInternships([
                                'job_seeker_id' => AuthUser()->id,
                                'company_name' => $detail['company_name'],
                                'position' => $detail['position'],
                                'duration' => $detail['duration'],
                                'location' => $detail['location'],
                                'skill' => $detail['skill'],
                                'responsibility' => $detail['responsibility'],
                            ]);
                            $newDetail->save();
                            $jobSeekerInternshipsDetails[] = $newDetail;
                        }
                    }

                    $jobSeekerPersonalDetails = JobSeekerPersonalDetails::where('job_seeker_id', AuthUser()->id)->first();
                    if ($jobSeekerPersonalDetails) {
                        if ($jobSeekerPersonalDetails->step_count == 7) {
                            $jobSeekerPersonalDetails->update(["step_count" => 8]);
                        }
                    } else {
                        // Handle the case where personal details are missing
                        JobSeekerPersonalDetails::create([
                            'job_seeker_id' => AuthUser()->id,
                            'step_count' => 8,
                            'active_index' => 8
                        ]);
                    }

                    return response()->json(data_res(200, Config::get('api_messages.internships_details_update'), $jobSeekerInternshipsDetails), 200);
                } else {
                    JobSeekerPersonalDetails::where('job_seeker_id', $jobSeekerId)->update(["active_index" => 8, "step_count" => 8]);
                    return response()->json(data_res(200, Config::get('api_messages.achievements_details_update'), []), 200);
                }
            } catch (\Exception $e) {
                Log::error('An exception occurred while updating job seeker internships details: ' . $e->getMessage());
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
            }
        } else {
            return response()->json(data_res(200, Config::get('api_messages.projects_details_update'), []), 200);
        }
    }

    public function remove_data_resume_builder(Request $request)
    {

        if ($request->input('active_index') == '5') {
            try {
                // Validate the request inputs for multiple records
                $validator = Validator::make($request->all(), [
                    'id' => 'required|exists:wa_rs_job_seeker_employment_details,id',
                ]);

                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }

                $employmentDetails = JobSeekerEmploymentDetails::where([
                    'job_seeker_id' => AuthUser()->id,
                    'id' => $request->id
                ])->first();

                if ($employmentDetails) {
                    $employmentDetails->delete();
                    return response()->json(data_res(200, Config::get('api_messages.delete_success'), []), 200);
                } else {
                    return response()->json(data_res(200, Config::get('api_messages.delete_fail'), []), 200);
                }
            } catch (\Exception $e) {
                Log::error('An exception occurred while updating job seeker employment details: ' . $e->getMessage());
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
        } else if ($request->input('active_index') == '6') {
            try {
                // Validate the request inputs for multiple records
                $validator = Validator::make($request->all(), [
                    'id' => 'required|exists:wa_rs_job_seeker_educational_details,id',
                ]);

                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }

                $educationalDetails = JobSeekerEducationalDetails::where([
                    'job_seeker_id' => AuthUser()->id,
                    'id' => $request->id
                ])->first();

                if ($educationalDetails) {
                    $educationalDetails->delete();

                    $jobSeekerId = AuthUser()->id;

                    // Fetch the first educational detail for the authenticated job seeker
                    $educationalData = JobSeekerEducationalDetails::where('job_seeker_id', $jobSeekerId)->first();

                    // Check if no educational details are found and if active_index is '7'
                    if ($educationalData == null) {
                        JobSeekerPersonalDetails::where('job_seeker_id', $jobSeekerId)
                            ->update(['active_index' => 6]);
                    }
                    return response()->json(data_res(200, Config::get('api_messages.delete_success'), []), 200);
                } else {
                    return response()->json(data_res(200, Config::get('api_messages.delete_fail'), []), 200);
                }
            } catch (\Exception $e) {
                Log::error('An exception occurred while updating job seeker employment details: ' . $e->getMessage());
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
        } else if ($request->input('active_index') == '7') {
            try {
                if ($request->input('achievements_details_id')) {
                    $validator = Validator::make($request->all(), [
                        'achievements_details_id' => 'nullable|exists:wa_rb_job_seeker_achivements,id',
                    ]);

                    if ($validator->fails()) {
                        return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                    }

                    $achievementsDetails = JobSeekerAchievements::where([
                        'job_seeker_id' => AuthUser()->id,
                        'id' => $request->achievements_details_id
                    ])->first();

                    if ($achievementsDetails) {
                        $achievementsDetails->delete();
                        $jobSeekerId = AuthUser()->id;

                        // Fetch the first educational detail for the authenticated job seeker
                        $achievementData = JobSeekerAchievements::where('job_seeker_id', $jobSeekerId)->first();

                        // Check if no educational details are found and if active_index is '7'
                        if ($achievementData == null) {
                            JobSeekerPersonalDetails::where('job_seeker_id', $jobSeekerId)
                                ->update(['active_index' => 7]);
                        }
                        return response()->json(data_res(200, Config::get('api_messages.delete_success'), []), 200);
                    } else {
                        return response()->json(data_res(200, Config::get('api_messages.delete_fail'), []), 200);
                    }
                } elseif ($request->input('projects_details_id')) {
                    $validator = Validator::make($request->all(), [
                        'projects_details_id' => 'nullable|exists:wa_rb_job_seeker_projects,id',
                    ]);

                    if ($validator->fails()) {
                        return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                    }

                    $projectsDetails = JobSeekerProjects::where([
                        'job_seeker_id' => AuthUser()->id,
                        'id' => $request->projects_details_id
                    ])->first();

                    if ($projectsDetails) {
                        $projectsDetails->delete();
                        $jobSeekerId = AuthUser()->id;

                        // Fetch the first educational detail for the authenticated job seeker
                        $projectData = JobSeekerProjects::where('job_seeker_id', $jobSeekerId)->first();

                        // Check if no educational details are found and if active_index is '7'
                        if ($projectData == null) {
                            JobSeekerPersonalDetails::where('job_seeker_id', $jobSeekerId)
                                ->update(['active_index' => 7]);
                        }
                        return response()->json(data_res(200, Config::get('api_messages.delete_success'), []), 200);
                    } else {
                        return response()->json(data_res(200, Config::get('api_messages.delete_fail'), []), 200);
                    }
                } else {
                    return response()->json(data_res(201, Config::get('api_messages.invalid_request'), []), 201);
                }
            } catch (\Exception $e) {
                Log::error('An exception occurred while updating job seeker employment details: ' . $e->getMessage());
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
        } else if ($request->input('active_index') == '8') {
            try {
                // Validate the request inputs for multiple records
                $validator = Validator::make($request->all(), [
                    'id' => 'nullable|exists:wa_rb_job_seeker_internships,id',
                ]);

                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }

                $internshipsDetails = JobSeekerInternships::where([
                    'job_seeker_id' => AuthUser()->id,
                    'id' => $request->id
                ])->first();

                if ($internshipsDetails) {
                    $internshipsDetails->delete();
                    return response()->json(data_res(200, Config::get('api_messages.delete_success'), []), 200);
                } else {
                    return response()->json(data_res(200, Config::get('api_messages.delete_fail'), []), 200);
                }
            } catch (\Exception $e) {
                Log::error('An exception occurred while updating job seeker employment details: ' . $e->getMessage());
                return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
            }
        }
    }
}
