<?php

namespace App\Http\Controllers\Api\V1\Recruiter;

use DateTime;
use Exception;
use Carbon\Carbon;
use App\Models\TempEntity;
use Illuminate\Http\Request;
use App\Models\Common\Status;
use Illuminate\Http\Response;
use App\Models\Job\JobApplication;
use App\Models\Job\JobBasicDetail;
use Illuminate\Support\Facades\DB;
use App\Models\JobSeeker\JobSeeker;
use App\Models\Recruiter\Recruiter;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;
use App\Notifications\AppliedJobsNotification;
use App\Models\JobSeeker\JobSeekerPreferredJob;
use App\Models\Recruiter\RecruiterCompanyDetail;
use App\Notifications\RecruiterActivityNotification;

use App\Models\Quiz\QuizJobTagged;
use App\Models\Quiz\QuizUserResponse;

use Illuminate\Support\Facades\Mail;

class ManageCandidatesController extends Controller
{

     public function all_candidates(Request $request)
{
    try {
        $validator = Validator::make($request->all(), [
            'job_id' => 'required|numeric|exists:wa_job_basic_details,id',
            'stage' => 'nullable|in:Apply,Shortlist',
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $jobBasicDetails = JobBasicDetail::with([
            'quizJobTagged' => function ($query) use ($request) {
                $query->select('id', 'job_id', 'quiz_id', 'stage');
                if (!empty($request->stage)) {
                    $query->where('stage', $request->stage);
                }
            },
            'quizJobTagged.quiz' => function ($query) {
                $query->select('id', 'job_id','name', 'stage', 'about', 'image', 'duration', 'category_id', 'sub_category_id')
                      ->withCount('quiz_question')
                      ->with([
                          'category:id,category_name',
                          'quizSubCategory:id,sub_category_name'
                      ]);
            },
            'RecruiterCompanyDetail:id,recruiter_id,company_name,company_logo,website_url',
            'jobLocation:id,city_name',
            'minExperience:id,type,min,max',
            'maxExperience:id,type,min,max',
            'status:id,type,name,short_code',
            'primaryResponsibilityDetail.jobType:id,type,name,short_code'
        ])->where('id', $request->job_id)->first();

        $query = JobApplication::with([
            'applicationStatus:id,type,name,short_code',
            'jobseeker:id,first_name,middle_name,last_name,status_id,created_at,updated_at,last_login_at',
            'jobseeker.profileImage:id,job_seeker_id,profile_image',
            'jobseeker.professionalDetails:id,job_seeker_id,total_work_exp_months_id,total_work_exp_years_id,joining_availability_id,current_ctc',
            'jobseeker.professionalDetails.skills:id,type,name',
            'jobseeker.personalDetails.state:id,state_name',
            'jobseeker.personalDetails.city:id,city_name',
            'jobseeker.professionalDetails.joining_availability:id,name',
            'jobseeker.professionalDetails.exp_year:id,name',
            'jobseeker.professionalDetails.exp_month:id,name',
            'jobseeker.resume',
            'jobseeker.personalDetails:id,job_seeker_id,city_id,state_id',
            'jobseeker.educationQualification:id,job_seeker_id,qualification_id,course_id,specialization_id',
            'jobseeker.educationQualification.course:id,name',
            'jobseeker.educationQualification.qualification:id,name',
            'jobseeker.educationQualification.specialization:id,name',
            'userResponsAns:id,application_id,answer,question_id',
            'userResponsAns.questions:id,question'
        ])->select(
            'id',
            'job_seeker_id',
            'job_id',
            'application_status_id',
            'read_at_by_recruiter',
            'created_at'
        )->where("job_id", $request->job_id)->orderBy('created_at', 'desc');

        if ($request->has('new_candidates') && $request->new_candidates == '1') {
            $newcandidates = $request->new_candidates;
            $query->whereNull('read_at_by_recruiter');
        }
        if ($request->has('status_name')) {
            $query->whereHas('applicationStatus', function ($subQuery) use ($request) {
                $subQuery->where('name', $request->input('status_name'));
            });
        }

        $allJobApplications = $query->orderBy('updated_at', 'desc')->get();
        $jobApplication = $query->orderBy('updated_at', 'desc')->paginate(10);

        // Fetch quiz IDs and stages for the job
        $quizJobTagged = $jobBasicDetails->quizJobTagged->pluck('stage', 'quiz_id')->toArray();
        $quizIds = array_keys($quizJobTagged);

        // Get quiz responses for job seekers, grouped by user_id
        $quizResponses = QuizUserResponse::whereIn('quiz_id', $quizIds)
            ->where('user_type', 'job_seeker')
            ->select('user_id', 'quiz_id')
            ->get()
            ->groupBy('user_id')
            ->map(function ($responses) use ($quizJobTagged) {
                return $responses->pluck('quiz_id')->map(function ($quizId) use ($quizJobTagged) {
                    return [
                        'quiz_id' => $quizId,
                        'stage' => $quizJobTagged[$quizId] ?? null
                    ];
                })->filter(function ($item) {
                    return !is_null($item['stage']);
                })->values()->toArray();
            })
            ->toArray();

        // Add has_taken_quiz and quizzes to each job application
        $jobApplication->getCollection()->each(function ($application) use ($quizResponses) {
            $application->has_taken_quiz = isset($quizResponses[$application->job_seeker_id]);
            $application->quizzes = $quizResponses[$application->job_seeker_id] ?? [];
        });

        if (rec_package_details()) {
            $unlocks_allowed = rec_package_details()->subscriptionPackage->candidate_unlocks;
            $allJobApplications = $allJobApplications->sortBy('updated_at');
            $oldest_profile_ids = $allJobApplications->take($unlocks_allowed)->pluck('id');
            $jobApplication->getCollection()->each(function ($application) use ($oldest_profile_ids) {
                $application->profile_visibility = $oldest_profile_ids->contains($application->id);
            });
        } else {
            $jobApplication->getCollection()->each(function ($application) {
                $application->profile_visibility = true;
            });
        }

        if ($request->has('new_candidates') && $request->new_candidates == '1') {
            JobApplication::where("job_id", $request->job_id)->update(['read_at_by_recruiter' => Carbon::now()]);
        }

        // Initialize arrays to store counts
        $formattedJobPostsCount = [];

        $jobApplicationCount = JobApplication::where("job_id", $request->job_id);
        $all_candidates = $jobApplicationCount->count();
        $jobApplicationCount = JobApplication::where("job_id", $request->job_id);
        $new_candidates_count = $jobApplicationCount->where('read_at_by_recruiter', null)->count();
        $jobApplicationCount = JobApplication::where("job_id", $request->job_id);
        $hired_candidates_Count = $jobApplicationCount->where('application_status_id', 42)->count();
        $jobApplicationCount = JobApplication::where("job_id", $request->job_id);
        $rejected_candidates_Count = $jobApplicationCount->where('application_status_id', 16)->count();
        $jobApplicationCount = JobApplication::where("job_id", $request->job_id);
        $hold_candidates_Count = $jobApplicationCount->where('application_status_id', 17)->count();
        $jobApplicationCount = JobApplication::where("job_id", $request->job_id);
        $shortlist_candidates_Count = $jobApplicationCount->where('application_status_id', 19)->count();

        $formattedJobPostsCount[] = [
            "all_candidates_count" => $all_candidates,
            "new_candidates_count" => $new_candidates_count,
            "shortlist_candidates_Count" => $shortlist_candidates_Count,
            "hold_candidates_Count" => $hold_candidates_Count,
            "rejected_candidates_Count" => $rejected_candidates_Count,
            "hired_candidates_Count" => $hired_candidates_Count,
        ];

        $currentPage = $jobApplication->currentPage();
        $lastPage = $jobApplication->lastPage();
        $paginationLinks = [];

        $paginationLinks[] = [
            'url' => $jobApplication->previousPageUrl(),
            'label' => '&laquo; Previous',
            'active' => false
        ];

        for ($i = 1; $i <= min(3, $lastPage); $i++) {
            $paginationLinks[] = [
                'url' => $jobApplication->url($i),
                'label' => $i,
                'active' => $i == $currentPage
            ];
        }

        if ($currentPage > 4) {
            $paginationLinks[] = [
                'url' => null,
                'label' => '...',
                'active' => false
            ];
        }

        if ($currentPage > 3 && $currentPage < $lastPage - 2) {
            $paginationLinks[] = [
                'url' => $jobApplication->url($currentPage),
                'label' => $currentPage,
                'active' => true
            ];
        }

        if ($currentPage < $lastPage - 2) {
            $paginationLinks[] = [
                'url' => null,
                'label' => '...',
                'active' => false
            ];
        }

        for ($i = max(4, $lastPage - 1); $i <= $lastPage; $i++) {
            $paginationLinks[] = [
                'url' => $jobApplication->url($i),
                'label' => $i,
                'active' => $i == $currentPage
            ];
        }

        $paginationLinks[] = [
            'url' => $jobApplication->nextPageUrl(),
            'label' => 'Next &raquo;',
            'active' => false
        ];

        $combineData = [
            "jobBasicDetails" => $jobBasicDetails,
            "candidates_Counts" => $formattedJobPostsCount,
            "job_Application" => ['data' => $jobApplication->items(), 'links' => $paginationLinks],
        ];

        return response()->json(data_res(200, Config::get('api_messages.all_candidates'), $combineData), 200);
    } catch (QueryException $e) {
        Log::error('Database error: ' . $e->getMessage());
        return response()->json(['message' => 'Database error.'], Response::HTTP_INTERNAL_SERVER_ERROR);
    } catch (Exception $e) {
        Log::error('An error occurred: ' . $e->getMessage());
        return response()->json(['message' => 'An error occurred.'], Response::HTTP_INTERNAL_SERVER_ERROR);
    }
}
    public function all_candidates_on_recruiter_post(Request $request)
    {
        try {

            $job_basic_detail = JobBasicDetail::where(['recruiter_id' => AuthUser()->id])->get();
            $jobIds = [];
            foreach ($job_basic_detail as $jobDetail) {
                $jobIds[] = $jobDetail->id;
            }

            $query = JobApplication::with(
                'applicationStatus:id,type,name,short_code',
                'jobBasicDetail:id,job_title,recruiter_id',
                'jobseeker',
                'jobseeker.profileImage',
                'jobseeker.professionalDetails:id,job_seeker_id,total_work_exp_months_id,total_work_exp_years_id,joining_availability_id,current_ctc',
                'jobseeker.professionalDetails.skills:id,type,name',
                'jobseeker.personalDetails.state:id,state_name',
                'jobseeker.personalDetails.city:id,city_name',
                'jobseeker.professionalDetails.joining_availability:id,name',
                'jobseeker.professionalDetails.exp_year:id,name',
                'jobseeker.professionalDetails.exp_month:id,name',
                'jobseeker.resume',
                'jobseeker.personalDetails:id,job_seeker_id,city_id,state_id',
                'jobseeker.educationQualification:id,job_seeker_id,qualification_id,course_id,specialization_id',
                'jobseeker.educationQualification.course:id,name',
                'jobseeker.educationQualification.qualification',
                'jobseeker.educationQualification.specialization:id,name',
                'jobseeker.preferredJobs:id,job_seeker_id,industry_id',
                'jobseeker.preferredJobs.jobRoles',
                'jobseeker.preferredJobs.industry'
            )
                ->select(
                    'id',
                    'job_seeker_id',
                    'job_id',
                    'application_status_id',
                    'read_at_by_recruiter',
                    'created_at',
                )->whereIn("job_id", $jobIds);

            if ($request->has('application_status_id')) {
                $statusId = $request->application_status_id;

                // Add a where clause based on the provided status_id
                $query->where('application_status_id', $statusId);
            }
            if ($request->has('job_title')) {

                $job_title = $request->job_title;
                $query->whereHas('jobBasicDetail', function ($jobDetailQuery) use ($job_title) {
                    $jobDetailQuery->where('job_title', 'like', '%' . $job_title . '%');
                });
            }
            if ($request->has('job_id')) {

                $query->where('job_id', $request->job_id);
            }

            if ($request->has('work_experience')) {
                $work_experience = $request->work_experience;

                $query->whereHas('jobseeker', function ($jobDetailQuery) use ($work_experience) {
                    $jobDetailQuery->where('work_experience', '=', $work_experience);
                });
            }
            if ($request->has('status_name')) {
                $query->whereHas('applicationStatus', function ($subQuery) use ($request) {
                    $subQuery->where('name', $request->input('status_name'));
                });
            }
            if ($request->has('new_candidates')) {
                $newcandidates = $request->new_candidates;

                // Add a where clause based on the provided status_id
                $query->where('read_at_by_recruiter', null);
            }

            if ($request->has('orderby')) {
                $orderby = $request->input('orderby');
                $query->orderBy('created_at', $orderby);
            } else {
                // Default order by 'created_at' in descending order if orderby parameter is not provided
                $query->orderBy('created_at', 'desc');
            }

            $jobApplication = $query->paginate(10);

            if ($request->has('new_candidates') && $request->new_candidates == '1') {

                JobApplication::where("job_id", $jobIds)->update(['read_at_by_recruiter' => Carbon::now()]);
            }

            $jobApplicationCount = JobApplication::whereIn("job_id", $jobIds);
            $all_candidates = $jobApplicationCount->count();
            $new_candidates_count = JobApplication::whereIn("job_id", $jobIds)->where('read_at_by_recruiter', null)->count();
            $hired_candidates_Count = JobApplication::whereIn("job_id", $jobIds)->where('application_status_id', 42)->count();
            $rejected_candidates_Count = JobApplication::whereIn("job_id", $jobIds)->where('application_status_id', 16)->count();
            $hold_candidates_Count = JobApplication::whereIn("job_id", $jobIds)->where('application_status_id', 17)->count();
            $shortlist_candidates_Count = JobApplication::whereIn("job_id", $jobIds)->where('application_status_id', 19)->count();


            $formattedJobPostsCount[] = [
                "all_candidates_count" => $all_candidates,
                "new_candidates_count" => $new_candidates_count,
                "shortlist_candidates_Count" => $shortlist_candidates_Count,
                "hold_candidates_Count" => $hold_candidates_Count,
                "rejected_candidates_Count" => $rejected_candidates_Count,
                "hired_candidates_Count" => $hired_candidates_Count,
            ];
            $currentPage = $jobApplication->currentPage();
            $lastPage = $jobApplication->lastPage();
            $paginationLinks = [];

            $paginationLinks[] = [
                'url' => $jobApplication->previousPageUrl(),
                'label' => '&laquo; Previous',
                'active' => false
            ];

            // Always show the first 3 pages
            for ($i = 1; $i <= min(3, $lastPage); $i++) {
                $paginationLinks[] = [
                    'url' => $jobApplication->url($i),
                    'label' => $i,
                    'active' => $i == $currentPage
                ];
            }

            // Add ellipsis if needed
            if ($currentPage > 4) {
                $paginationLinks[] = [
                    'url' => null,
                    'label' => '...',
                    'active' => false
                ];
            }

            // Add the current page if it's between the first 3 and last 2 pages
            if ($currentPage > 3 && $currentPage < $lastPage - 2) {
                $paginationLinks[] = [
                    'url' => $jobApplication->url($currentPage),
                    'label' => $currentPage,
                    'active' => true
                ];
            }

            // Add ellipsis if needed
            if ($currentPage < $lastPage - 2) {
                $paginationLinks[] = [
                    'url' => null,
                    'label' => '...',
                    'active' => false
                ];
            }

            // Always show the last 2 pages
            for ($i = max(4, $lastPage - 1); $i <= $lastPage; $i++) {
                $paginationLinks[] = [
                    'url' => $jobApplication->url($i),
                    'label' => $i,
                    'active' => $i == $currentPage
                ];
            }

            $paginationLinks[] = [
                'url' => $jobApplication->nextPageUrl(),
                'label' => 'Next &raquo;',
                'active' => false
            ];

            $combineData = [
                "candidates_Counts" => $formattedJobPostsCount,
                "job_Application" => ['data' => $jobApplication->items(), 'links' => $paginationLinks],
            ];

            return response()->json(data_res(200, Config::get('api_messages.all_candidates'), $combineData), 200);
        } catch (QueryException $e) {
            // Handle database query exceptions
            Log::error('Database error: ' . $e->getMessage());
            return response()->json(['message' => 'Database error.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (Exception $e) {
            // Handle other exceptions
            Log::error('An error occurred: ' . $e->getMessage());
            return response()->json(['message' => 'An error occurred.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }


    public function candidates_preview(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'job_seeker_id' => 'required|numeric|exists:wa_job_seekers,id',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $job_seeker_details = JobSeeker::with([
                'profileImage' => function ($query) {
                    $query->select('id', 'job_seeker_id', 'profile_image');
                },
                'resume' => function ($query) {
                    $query->select('id', 'job_seeker_id', 'resume');
                },
                'professionalDetails:id,job_seeker_id,industry_id,functional_area_id,current_ctc,joining_availability_id',
                'professionalDetails.industry:id,name',
                'professionalDetails.functional_area:id,name',
                'professionalDetails.joining_availability:id,name',
                'professionalDetails.skills:id,type,name',
                'personalDetails:id,city_id,job_seeker_id',
                'personalDetails.languages:id,type,name',
                'personalDetails.city:id,city_name',
                'employment' => function ($query) {
                    $query->with('company:id,name', 'jobRole:id,name', 'workingSinceMonth:id,name', 'workingToYear:id,name');
                }
            ])
                ->select('id', 'first_name', 'middle_name', 'last_name', 'email', 'country_code', 'mobile_number', 'last_login_at', 'updated_at', 'created_at')
                ->where('id', $request->job_seeker_id)
                ->first();

            if ($job_seeker_details->resume) {
                $filenameWithTimestamp = basename($job_seeker_details->resume->resume); // Get the filename with timestamp
                $parts = explode("**", $filenameWithTimestamp); // Split the filename by "**"
                $filename = end($parts); // Get the last part which is the filename
                $job_seeker_details->resume->file_name = $filename;
            }

            if ($job_seeker_details) {
                $job_seeker_details->last_login_at = \Carbon\Carbon::parse($job_seeker_details->last_login_at)->diffForHumans();

                // Load preferred jobs separately and append to the response
                $preferred_jobs = JobSeekerPreferredJob::where('job_seeker_id', $request->job_seeker_id)
                    ->with('industry:id,name', 'functionalArea:id,name')
                    ->first();

                $job_seeker_details->preferred_jobs = $preferred_jobs;

                // last update
                $progressBarData = JobSeeker::with('profileImage', 'summary', 'resume', 'educationQualification', 'certification', 'employment', 'personalDetails', 'professionalDetails', 'preferredJobs')
                    ->where('id', $request->job_seeker_id)
                    ->first();
                if ($progressBarData) {
                    $lastUpdatedAt = Carbon::parse($progressBarData->updated_at);
                    $relatedModels = [
                        $progressBarData->profileImage,
                        $progressBarData->summary,
                        $progressBarData->resume,
                        $progressBarData->educationQualification,
                        $progressBarData->certification,
                        $progressBarData->employment,
                        $progressBarData->personalDetails,
                        $progressBarData->professionalDetails,
                        $progressBarData->preferredJobs
                    ];
                    $a = 0;
                    foreach ($relatedModels as $relatedModel) {
                        if ($relatedModel) {
                            // If the related model is a collection (hasMany relationship), loop through each item
                            if ($relatedModel instanceof \Illuminate\Database\Eloquent\Collection) {
                                foreach ($relatedModel as $item) {
                                    if ($item && isset($item->updated_at)) {
                                        $lastUpdatedAt = max($lastUpdatedAt, $item->updated_at);
                                    }
                                }
                            } else {
                                // If the related model is not a collection, check its updated_at directly
                                if ($relatedModel && isset($relatedModel->updated_at)) {
                                    $lastUpdatedAt = max($lastUpdatedAt, $relatedModel->updated_at);
                                }
                            }
                        }
                    }
                    $daysSinceLastUpdate = $lastUpdatedAt->diffForHumans();
                }
                $job_seeker_details->updatedAt = $daysSinceLastUpdate;

                // Check for 'Other' skills, company name, and job role and add respective 'other' values
                if ($job_seeker_details->professionalDetails) {
                    foreach ($job_seeker_details->professionalDetails->skills as $skill) {
                        if ($skill->name === 'Other') {
                            $skills_other_entity = TempEntity::where('via_user_id', $request->job_seeker_id)
                                ->where('key_type', 'skills_other')
                                ->where('row_id', $job_seeker_details->professionalDetails->id) // Ensure it matches the specific skill record
                                ->latest()
                                ->first();
                            $skill->skills_other = $skills_other_entity ? $skills_other_entity->key : '';
                        } else {
                            $skill->skills_other = '';
                        }
                    }
                }
                if (isset($job_seeker_details->professionalDetails)) {
                    $functionalArea = $job_seeker_details->professionalDetails->functional_area ?? '';
                    $industry = $job_seeker_details->professionalDetails->industry ?? '';

                    if ($functionalArea && is_object($functionalArea) && $functionalArea->name === 'Other') {
                        $functional_area_entity = TempEntity::where('via_user_id', $request->job_seeker_id)
                            ->where('key_type', 'functional_area_other')
                            ->latest()
                            ->first();
                        if ($functional_area_entity) {
                            $job_seeker_details->professionalDetails->functional_area_other = $functional_area_entity->key;
                        } else {
                            $job_seeker_details->professionalDetails->functional_area_other = '';
                        }
                    } else {
                        $job_seeker_details->professionalDetails->functional_area_other = '';
                    }

                    if ($industry && is_object($industry) && $industry->name === 'Other') {
                        $industry_other_entity = TempEntity::where('via_user_id', $request->job_seeker_id)
                            ->where('key_type', 'industry_other')
                            ->latest()
                            ->first();
                        if ($industry_other_entity) {
                            $job_seeker_details->professionalDetails->industry_other = $industry_other_entity->key;
                        } else {
                            $job_seeker_details->professionalDetails->industry_other = '';
                        }
                    } else {
                        $job_seeker_details->professionalDetails->industry_other = '';
                    }
                } else {
                    $functionalArea = '';
                    $industry = '';
                }


                if ($job_seeker_details->employment) {
                    foreach ($job_seeker_details->employment as $employment) {
                        if ($employment->company->name === 'Other') {
                            $company_other_entity = TempEntity::where('via_user_id', $request->job_seeker_id)
                                ->where('key_type', 'company_other')
                                ->where('row_id', $employment->id) // Ensure it matches the specific employment record
                                ->latest()
                                ->first();
                            $employment->company_other = $company_other_entity ? $company_other_entity->key : '';
                        } else {
                            $employment->company_other = '';
                        }

                        if ($employment->jobRole->name === 'Other') {
                            $job_role_other_entity = TempEntity::where('via_user_id', $request->job_seeker_id)
                                ->where('key_type', 'job_role_other')
                                ->where('row_id', $employment->id) // Ensure it matches the specific employment record
                                ->latest()
                                ->first();
                            $employment->job_role_other = $job_role_other_entity ? $job_role_other_entity->key : '';
                        } else {
                            $employment->job_role_other = '';
                        }
                    }
                }
            }

            // Portal Notification Recruiter Activity
            $jobSeeker = JobSeeker::where('id', $request->job_seeker_id)->first();
            $recruiter = Recruiter::where('id', AuthUser()->id)->first();
            $notification = new RecruiterActivityNotification($recruiter);
            $notificationData = $notification->toDatabase($jobSeeker);
            $notificationData = array_merge($notificationData, [
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('wa_portal_notifications')->insert($notificationData);
            return response()->json(data_res(200, Config::get('api_messages.job_seeker_summary'), $job_seeker_details), 200);
        } catch (QueryException $e) {
            // Handle database query exceptions
            Log::error('Database error: ' . $e->getMessage());
            return response()->json(['message' => 'Database error.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (Exception $e) {
            // Handle other exceptions
            Log::error('An error occurred: ' . $e->getMessage());
            return response()->json(['message' => 'An error occurred.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }


    public function change_application_status(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'job_seeker_id' => 'required|numeric|exists:wa_job_seekers,id',
            'job_id' => 'required|numeric|exists:wa_job_basic_details,id',
            'application_status_id' => 'required|numeric',
        ]);
        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }


        try {
            $application = JobApplication::where('job_id', $request->job_id)
                ->where('job_seeker_id', $request->job_seeker_id)
                ->update(['application_status_id' => $request->application_status_id]);
            if ($application) {
                $data = true;
                // bell Notification
                $job_details = JobBasicDetail::where('id', $request->job_id)->select('id', 'job_title', 'slug')->first();
                $cur_status = Status::where('id', $request->application_status_id)->select('id', 'name')->first();
                $authUser =  Recruiter::with('companyDetails')->where('id', AuthUser()->id)->first();
                $companyDetails = RecruiterCompanyDetail::where('recruiter_id', $authUser->id)->first();

                $rec_message = 'Your application for the "' . $job_details->job_title . '" has been change to ' . $cur_status->name;

                // Recruiter Bell Notification
                $rec_receiver_type = 'job_seeker';
                $rec_sender_type = 'recruiter';
                $rec_profile_image = $authUser->companyDetails ? $authUser->companyDetails->company_logo : '';
                $rec_from_id = $authUser->id;
                $rec_to_id = $request->job_seeker_id;
                $rec_url = "job-details/" . $job_details->slug;
                $rec_message =  $rec_message;
                bellNotification($rec_sender_type, $rec_receiver_type, $rec_profile_image, $rec_message, $rec_from_id, $rec_to_id, $rec_url);

                // Portal Notification Job application status change
                $jobSeeker = JobSeeker::where('id', $request->job_seeker_id)->first();
                $jobSeeker->notify(new AppliedJobsNotification($job_details, $cur_status->name, $companyDetails->company_logo));
                $notification = new AppliedJobsNotification($job_details, $cur_status->name, $companyDetails->company_logo);
                $notificationData = $notification->toDatabase($jobSeeker);
                $notificationData = array_merge($notificationData, [
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('wa_portal_notifications')->insert($notificationData);

                if ($request->application_status_id == 19 && $job_details->quizJobTagged->isNotEmpty()) {
                    $shortlistStageQuizzes = $job_details->quizJobTagged->where('stage', 'Shortlist');

                    if ($shortlistStageQuizzes->isNotEmpty()) {
                        $quizData = [];

                        foreach ($shortlistStageQuizzes as $quizTagged) {
                            $quiz = \App\Models\Quiz\Quiz::find($quizTagged->quiz_id);
                            if ($quiz) {
                                $quizData[] = [
                                    'title' => $quiz->name,
                                    'url'   => 'https://www.workassist.in/assessment/' . $quiz->slug
                                ];
                            }
                        }

                        if (!empty($quizData)) {
                            Mail::to($jobSeeker->email)
                                ->send(new \App\Mail\CandidateShortlistQuizMail($quizData));
                        }
                    }
                }
            } else {
                $data = false;
            }


            return response()->json(data_res(200, Config::get('api_messages.application_status'), $data), 200);
        } catch (QueryException $e) {
            // Handle database query exceptions
            Log::error('Database error: ' . $e->getMessage());
            return response()->json(['message' => 'Database error.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (Exception $e) {
            // Handle other exceptions
            Log::error('An error occurred: ' . $e->getMessage());
            return response()->json(['message' => 'An error occurred.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
