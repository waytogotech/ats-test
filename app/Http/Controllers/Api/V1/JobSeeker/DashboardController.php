<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;


use Exception;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use App\Models\Common\SearchQuery;
use App\Models\Common\BellNotification;
use App\Models\Job\JobApplication;
use App\Models\Job\JobBasicDetail;
use App\Models\JobSeeker\JobSeeker;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\Common\PortalNotification;
use Illuminate\Support\Facades\Config;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeekerPreferredJob;
use App\Models\JobSeeker\JobSeekerCreateJobAlert;
use App\Models\JobSeeker\JobSeekerPreferredJobRole;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Models\JobSeeker\JobSeekerNotificationByRecruiter;

class DashboardController extends Controller
{
    public function recommended_job_list()
    {
        try {

            $searchDataCollection = SearchQuery::where('user_id', AuthUser()->id)->orderByDesc('created_at')->get();

            if ($searchDataCollection->isEmpty()) {
                return response()->json(data_res(200, Config::get('api_messages.job_details'), []), 200);
            }

            $matchingJobs = [];
            $matchingJobs = [];
            $skills = [];
            $locations = [];
            $categories = [];

            foreach ($searchDataCollection as $searchData) {
                $queryParams = $searchData->query_parameters;

                // Extract the arrays from query parameters
                $skills = array_merge($skills, $queryParams['skills'] ?? []);
                $locations = array_merge($locations, $queryParams['locations'] ?? []);
                $categories = array_merge($categories, $queryParams['categories'] ?? []);
            }
            $uniqueSkills = array_unique($skills);
            $uniqueLocations = array_unique($locations);
            $uniqueCategories = array_unique($categories);
            $matchingJobs = JobBasicDetail::with([
                'functionalArea:id,name',
                'maxExperience:id,type,min,max',
                'jobLocation:id,city_name',
                'status:id,name',
                'minExperience:id,type,min,max',
                'industry:id,type,name',
                'primaryResponsibilityDetail.jobScreeningQuestions',
                'recruiter:id,first_name,middle_name,last_name',
                'recruiter.recruiterCompanyDetail:recruiter_id,company_name,company_logo',
                'jobApplications.applicationStatus:id,type,name,short_code,status_type',
            ])
                ->whereIn('status_id', [26])
                ->where('is_published', 2)
                ->where(function ($query) use ($uniqueSkills, $uniqueLocations, $uniqueCategories) {
                    // Match skills with job titles
                    foreach ($uniqueSkills as $skill) {
                        $query->orWhere('job_title', 'like', '%' . $skill . '%');
                        $query->orWhere('slug', 'like', '%' . $skill . '%');
                    }

                    // Match locations with job locations
                    if (!empty($uniqueLocations)) {
                        $query->orWhereHas('jobLocation', function ($q) use ($uniqueLocations) {
                            $q->whereIn('city_name', $uniqueLocations);
                        });
                    }

                    // Match categories with industry names
                    if (!empty($uniqueCategories)) {
                        $query->orWhereHas('industry', function ($q) use ($uniqueCategories) {
                            $q->whereIn('name', $uniqueCategories);
                        });
                    }
                })
                ->orderByDesc('job_post_date')
                ->distinct()
                ->paginate(10)
                ->toArray();


            return response()->json(data_res(200, Config::get('api_messages.job_details'), $matchingJobs), 200);
        } catch (ModelNotFoundException $e) {
            // Handle the case where a model (record) was not found
            Log::error('Model not found: ' . $e->getMessage());
            return response()->json(['message' => 'Resource not found.'], Response::HTTP_NOT_FOUND);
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


    public function preferred_job_list()
    {
        try {
            $jobSeekerId = AuthUser()->id;

            $jobSeekerPreferredJobs = JobSeekerPreferredJob::with('jobRoles:id,type,name,short_code')
                ->where('job_seeker_id', $jobSeekerId)
                ->get();

            $jobsQuery = JobBasicDetail::with([
                'functionalArea:id,name',
                'maxExperience:id,type,min,max',
                'jobLocation:id,city_name',
                'status:id,name',
                'minExperience:id,type,min,max',
                'industry:id,type,name',
                'primaryResponsibilityDetail.jobScreeningQuestions',
                'recruiter:id,first_name,middle_name,last_name',
                'recruiter.recruiterCompanyDetail:recruiter_id,company_name,company_logo',
                'jobApplications.applicationStatus:id,type,name,short_code,status_type',
            ])
                ->whereIn('status_id', [26])
                ->where('is_published', 2);

            if ($jobSeekerPreferredJobs->isNotEmpty()) {
                $jobsQuery->where(function ($query) use ($jobSeekerPreferredJobs) {
                    foreach ($jobSeekerPreferredJobs as $jobSeekerPreferredData) {
                        $industry_id = $jobSeekerPreferredData->industry_id ?? null;
                        $functional_area_id = $jobSeekerPreferredData->functional_area_id ?? null;
                        $expected_ctc = $jobSeekerPreferredData->expected_ctc ?? null;
                        $location_id = $jobSeekerPreferredData->location_id ?? null;

                        $query->orWhere(function ($query) use ($industry_id, $functional_area_id, $expected_ctc, $location_id) {
                            if ($expected_ctc !== null) {
                                $query->where(function ($query) use ($expected_ctc) {
                                    $query->where('min_ctc', '<=', $expected_ctc)
                                        ->orWhere('max_ctc', '>=', $expected_ctc);
                                });
                            }
                            if ($functional_area_id !== null) {
                                $query->orWhere('functional_area_id', $functional_area_id);
                            }
                            if ($industry_id !== null) {
                                $query->orWhere('industry_id', $industry_id);
                            }
                            if ($location_id !== null) {
                                $query->orWhereHas('jobLocation', function ($locationQuery) use ($location_id) {
                                    $locationQuery->where('job_location_id', '=', $location_id);
                                });
                            }
                        });
                    }
                });
            }

            $paginatedJobs = $jobsQuery->orderByDesc('job_post_date')->distinct()->paginate(10);

            return response()->json(data_res(200, Config::get('api_messages.job_details'), $paginatedJobs->toArray()), 200);
        } catch (ModelNotFoundException $e) {
            Log::error('Model not found: ' . $e->getMessage());
            return response()->json(['message' => 'Resource not found.'], Response::HTTP_NOT_FOUND);
        } catch (QueryException $e) {
            Log::error('Database error: ' . $e->getMessage());
            return response()->json(['message' => 'Database error.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (Exception $e) {
            Log::error('An error occurred: ' . $e->getMessage());
            return response()->json(['message' => 'An error occurred.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }


public function profile_based_job()
{
    try {
        $jobSeekerId = AuthUser()->id;
        $reportJobID = getReportJobIDs();
        $jobSeekerData = JobSeeker::with('employment', 'personalDetails:id,job_seeker_id,city_id', 'professionalDetails:id,job_seeker_id,industry_id,functional_area_id,current_ctc', 'educationQualification', 'roleSpecific')->where('id', $jobSeekerId)->first();

        // $matchingJobsArray = [];

        $location_id = $jobSeekerData->personalDetails->city_id??'';
        $matchingJobs = JobBasicDetail::with([
            'functionalArea:id,name',
            'maxExperience:id,type,min,max',
            'jobLocation:id,city_name',
            'status:id,name',
            'minExperience:id,type,min,max',
            'industry:id,type,name',
            'primaryResponsibilityDetail.jobScreeningQuestions',
            'recruiter:id,first_name,middle_name,last_name',
            'recruiter.recruiterCompanyDetail:recruiter_id,company_name,company_logo','jobApplications.applicationStatus:id,type,name,short_code,status_type',
        ])
        ->where(function ($query) use ($jobSeekerData, $reportJobID, $location_id) {
            $query->whereNotIn('id', $reportJobID)
                ->where('is_published', 2)
                ->where(function ($subQuery) use ($jobSeekerData) {
                    if (!is_null($jobSeekerData->professionalDetails)) {
                        if (!is_null($jobSeekerData->professionalDetails->industry_id)) {
                            $subQuery->orWhere('industry_id', $jobSeekerData->professionalDetails->industry_id);
                        }
                        if (!is_null($jobSeekerData->professionalDetails->functional_area_id)) {
                            $subQuery->orWhere('functional_area_id', $jobSeekerData->professionalDetails->functional_area_id);
                        }
                        if (!is_null($jobSeekerData->professionalDetails->current_ctc)) {
                            $subQuery->orWhere(function ($innerQuery) use ($jobSeekerData) {
                                $innerQuery->where('min_ctc', '<=', $jobSeekerData->professionalDetails->current_ctc)
                                    ->where('max_ctc', '>=', $jobSeekerData->professionalDetails->current_ctc);
                            });
                        }
                    }
                })
                ->orWhereHas('jobLocation', function ($subQuery) use ($location_id) {
                    $subQuery->where('job_location_id', '=', $location_id);
                });
        })->orderByDesc('job_post_date')
        ->whereIn('status_id',[26])
        ->distinct()
        ->paginate(10)
        ->toArray();

        if ($matchingJobs == null) {
            $matchingJobs = [];
        }

        return response()->json(data_res(200, Config::get('api_messages.job_details'), $matchingJobs), 200);
    } catch (ModelNotFoundException $e) {
        // Handle the case where a model (record) was not found
        Log::error('Model not found: ' . $e->getMessage());
        return response()->json(['message' => 'Resource not found.'], Response::HTTP_NOT_FOUND);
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
public function last_30_days_activity()
{
    try {
        $jobSeekerId = AuthUser()->id;
        $last30Days = Carbon::now()->subDays(30);

        // Using only the necessary fields for each query with count optimization

        // Count recruiter previews
        $recruiterPreview = JobApplication::select('id')
            ->where('job_seeker_id', $jobSeekerId)
            ->whereNotNull('read_at_by_recruiter')
            ->where('created_at', '>=', $last30Days)
            ->count();

        // Count recruiter actions (notifications)
        $recruiterActionCount = BellNotification::select('id')
            ->where([
                'to_id' => $jobSeekerId,
                'receiver_type' => 'job_seeker',
                'sender_type' => 'recruiter',
            ])
            ->where('created_at', '>=', $last30Days)
            ->count();

        // Count job applications by the job seeker
        $jobSeekerAppliedJobs = JobApplication::select('id')
            ->where('job_seeker_id', $jobSeekerId)
            ->where('created_at', '>=', $last30Days)
            ->count();

        // Count unread notifications
        $unReadNotification = PortalNotification::select('id')
            ->where('receiver_id', $jobSeekerId)
            ->where('receiver_type', 'job_seeker')
            ->whereNull('read_at')
            ->count();

        // Combine the data for response
        $combineData = [
            'recruiterActionCount' => $recruiterActionCount,
            'recruiterPreview' => $recruiterPreview,
            'jobSeekerAppliedJobs' => $jobSeekerAppliedJobs,
            'unReadNotification' => $unReadNotification,
        ];

        return response()->json(data_res(200, Config::get('api_messages.jobseeker_activity'), $combineData), 200);

    } catch (ModelNotFoundException $e) {
        Log::error('Model not found: ' . $e->getMessage());
        return response()->json(['message' => 'Resource not found.'], Response::HTTP_NOT_FOUND);
    } catch (QueryException $e) {
        Log::error('Database error: ' . $e->getMessage());
        return response()->json(['message' => 'Database error.'], Response::HTTP_INTERNAL_SERVER_ERROR);
    } 
}


  public function jobSeeker_job_alert(Request $request)
{
    try {
        $validator = Validator::make($request->all(), [
            'company_id' => 'required|numeric|exists:wa_master_entities,id',
            'job_role_id' => 'required|numeric|exists:wa_master_entities,id',
            'job_location_id' => 'required|array',
            'ctc' => 'nullable|numeric',
            'skill_id' => AuthUser()->work_experience == 'Experienced' ? 'required|array' : 'required|array',
            'work_level_competency_id' => AuthUser()->work_experience == 'Experienced' ? 'required|numeric' : 'nullable|numeric',
            'core_competency_id' => AuthUser()->work_experience == 'Experienced' ? 'required|array' : 'nullable|array',
            'leadership_competency_id' => AuthUser()->work_experience == 'Experienced' ? 'required|array' : 'nullable|array',
            'role_specific' => AuthUser()->work_experience == 'Experienced' ? 'required|array' : 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $jobSeekerId = AuthUser()->id;

        $existingJobAlert = JobSeekerCreateJobAlert::where(['job_seeker_id'=> $jobSeekerId,'company_id'=>$request->company_id,'job_role_id'=>$request->job_role_id])->first();

        if ($existingJobAlert) {
            $existingJobAlert->job_location_id = json_encode(array_unique(
                array_merge((array) json_decode($existingJobAlert->job_location_id), $request->job_location_id)
            ));

            if ($request->has('skill_id')) {
                $existingJobAlert->skill_id = json_encode(array_unique(
                    array_merge((array) json_decode($existingJobAlert->skill_id), $request->skill_id)
                ));
            }

            $existingJobAlert->ctc = $request->ctc;

            if(AuthUser()->work_experience == 'Experienced'){
                $existingJobAlert->work_level_competency_id = $request->work_level_competency_id;
                $existingJobAlert->core_competency_id = json_encode($request->core_competency_id);
                $existingJobAlert->leadership_competency_id = json_encode($request->leadership_competency_id);
                $existingJobAlert->role_specific = json_encode($request->role_specific);
            }

            $existingJobAlert->save();

            return response()->json(data_res(200, Config::get('api_messages.job_seeker_alert'), $existingJobAlert), 200);
        } else {
            $data = $validator->validated();
            $data['job_seeker_id'] = $jobSeekerId;

            $data['job_location_id'] = json_encode($data['job_location_id']);
            if(AuthUser()->work_experience == 'Experienced'){
                $data['work_level_competency_id'] = $request->work_level_competency_id;
                $data['role_specific'] = json_encode($data['role_specific']);
                $data['leadership_competency_id'] = json_encode($data['leadership_competency_id']);
                $data['core_competency_id'] = json_encode($data['core_competency_id']);
            }

            $data['skill_id'] = isset($data['skill_id']) ? json_encode($data['skill_id']) : null;

            $jobAlert = JobSeekerCreateJobAlert::create($data);

            return response()->json(data_res(200, Config::get('api_messages.job_seeker_alert'), $jobAlert), 200);
        }
    } catch (Exception $e) {
        Log::error('An exception occurred while creating or updating the job seeker job alert: ' . $e->getMessage());
        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
    }
}



    
}
