<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Illuminate\Http\Request;
use App\Models\Job\JobBasicDetail;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;

class JobSeekerJobListController extends Controller
{
    public function index(Request $request)
    {
         $reportJobID = getReportJobIDs();
        $query = JobBasicDetail::with('preferredSkill', 'primaryResponsibilityDetail.jobType', 'primaryResponsibilityDetail.preferredShift', 'primaryResponsibilityDetail.WorkPlaceType', 'primaryResponsibilityDetail.preferredGender')
            ->select(
                'id',
                'job_title',
                'slug',
                'ctc_type',
                'fixed_ctc',
                'min_ctc',
                'max_ctc',
                'functional_area_id',
                'min_experience_id',
                'max_experience_id',
            );
        $query->with(['jobLocation:id,city_name']);
        $query->with(['functionalArea:id,name']);
        $query->with(['minExperience:id,min']);
        $query->with(['maxExperience:id,max']);
        if ($request->has('skills')) {
            $skills = $request->input('skills');

            $query->whereHas('preferredSkill', function ($skillQuery) use ($skills) {
                $skillQuery->where(function ($innerSkillQuery) use ($skills) {
                    foreach ($skills as $skill) {
                        $innerSkillQuery->orWhere('name', 'like', '%' . $skill . '%');
                        $innerSkillQuery->orWhere('job_title', 'like', '%' . $skill . '%');
                    }
                });
            });
        }
        if ($request->has('locations')) {
            $locations = $request->input('locations');

            $query->whereHas('jobLocation', function ($locationQuery) use ($locations) {
                $locationQuery->where(function ($inneLocationQuery) use ($locations) {
                    foreach ($locations as $location) {
                        $inneLocationQuery->orWhere('city_name', 'like', '%' . $location . '%');
                    }
                });
            });
        }
        if ($request->has('categories')) {
            $categories = $request->input('categories');

            $query->whereHas('functionalArea', function ($categoryQuery) use ($categories) {
                $categoryQuery->where(function ($inneCategoryQuery) use ($categories) {
                    foreach ($categories as $category) {
                        $inneCategoryQuery->orWhere('name', 'like', '%' . $category . '%');
                    }
                });
            });
        }
         if (!empty($reportJobID)) {
             $query->whereNotIn('id', $reportJobID); // Exclude jobs present in $reportJobID
        }
        
        $job_details = $query->paginate(10);
        $job_details->each(function ($detail) {
            $formattedJobLocation = [];
            $formattedPreferredSkills = [];

            foreach ($detail->jobLocation as $location) {
                $formattedJobLocation[] = [
                    'id' => $location->id,
                    'city_name' => $location->city_name,
                ];
            }

            foreach ($detail->preferredSkill as $skill) {
                $formattedPreferredSkills[] = [
                    'id' => $skill->id,
                    'name' => $skill->name,
                ];
            }

            $detail->job_location = $formattedJobLocation;
            unset($detail->jobLocation);

            $detail->preferred_skill = $formattedPreferredSkills;
            unset($detail->preferredSkill);
        });

        return response()->json(data_res(200, Config::get('api_messages.job_list'), $job_details), 200);
    }
    public function view(Request $request)
    {
         $reportJobID = getReportJobIDs();
        $validator = Validator::make($request->all(), [
            'slug' => 'required|string|exists:wa_job_basic_details,slug',
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $job_detail = JobBasicDetail::with('recruiter', 'industry', 'functionalArea', 'minExperience', 'maxExperience', 'educationalQualification', 'jobLocation', 'preferredSkill')->where('slug', $request->slug)
            ->select(
                'id',
                'job_title',
                'slug',
                'industry_id',
                'functional_area_id',
                'min_experience_id',
                'max_experience_id',
                'ctc_type',
                'fixed_ctc',
                'min_ctc',
                'max_ctc',
                'educational_qualification_id',
                'num_open_position',
                'job_post_stage',
                'view_count',
            );
             if (!empty($reportJobID)) {
             $job_detail->whereNotIn('id', $reportJobID); // Exclude jobs present in $reportJobID
        }
        
            $job_detail->first();

        if ($job_detail) {
            $data =  [
                'id' => $job_detail->id ?? '',
                'slug' => $job_detail->slug ?? '',
                'job_title' => $job_detail->job_title ?? '',
                'industry_id' => $job_detail->industry_id ?? '',
                'industry_name' => $job_detail->industry ? $job_detail->industry->name : '',
                'functional_area_id' => $job_detail->functional_area_id ?? '',
                'functional_area' => $job_detail->functionalArea ? $job_detail->functionalArea->name : '',
                'min_experience_id' => $job_detail->min_experience_id ?? '',
                'min_experience' => $job_detail->minExperience ? $job_detail->minExperience->min : '',
                'max_experience_id' => $job_detail->max_experience_id ?? '',
                'max_experience' => $job_detail->maxExperience ? $job_detail->maxExperience->max : '',
                'ctc_type' => $job_detail->ctc_type ?? '',
                'fixed_ctc' => $job_detail->fixed_ctc ?? '',
                'min_ctc' => $job_detail->min_ctc ?? '',
                'max_ctc' => $job_detail->max_ctc ?? '',
                'educational_qualification_id' => $job_detail->educational_qualification_id ?? '',
                'educational_qualification' => $job_detail->educationalQualification ? $job_detail->educationalQualification->name : '',
                'num_open_position' => $job_detail->num_open_position ?? '',
                'job_post_stage' => $job_detail->job_post_stage ?? '',
                'view_count' => $job_detail->view_count ?? '',
            ];
        }
        if ($job_detail) {
            $job_detail->view_count += 1;
            $job_detail->save();
        }
        return response()->json(data_res(200, Config::get('api_messages.job_single_view'), $data), 200);
    }
}
