<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Illuminate\Http\Request;
use App\Models\JobSeeker\JobSeeker;
use App\Http\Controllers\Controller;
use App\Models\TempEntity;
use App\Models\JobSeeker\JobSeekerPreferredJob;
use Illuminate\Support\Facades\Config;
use Carbon\Carbon;

class JobSeekerPublicProfileController extends Controller
{
public function index()
{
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
    ->where('id', AuthUser()->id)
    ->first();

    if ($job_seeker_details->resume) {
        $filenameWithTimestamp = basename($job_seeker_details->resume->resume);
        $parts = explode("**", $filenameWithTimestamp);
        $filename = end($parts);
        $job_seeker_details->resume->file_name = $filename;
    }

    if ($job_seeker_details) {
        $job_seeker_details->last_login_at = \Carbon\Carbon::parse($job_seeker_details->last_login_at)->diffForHumans();
        
        // Load preferred jobs separately and append to the response
        $preferred_jobs = JobSeekerPreferredJob::where('job_seeker_id', AuthUser()->id)
            ->with('industry:id,name', 'functionalArea:id,name')
            ->first();

        $job_seeker_details->preferred_jobs = $preferred_jobs;
        
        // last login
        $progressBarData = JobSeeker::with('profileImage', 'summary','resume', 'educationQualification', 'certification', 'employment', 'personalDetails', 'professionalDetails', 'preferredJobs')
                ->where('id', AuthUser()->id)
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
            $functionalArea = $job_seeker_details->professionalDetails->functional_area;
            $industry = $job_seeker_details->professionalDetails->industry;
            
            if ($functionalArea && $functionalArea->name === 'Other') {
                $functional_area_entity = TempEntity::where('via_user_id', AuthUser()->id)
                    ->where('key_type', 'functional_area_other')
                    // ->where('row_id', $job_seeker_details->professionalDetails->id) // Ensure it matches the specific professional details record
                    ->latest()
                    ->first();
                $job_seeker_details->professionalDetails->functional_area_other = $functional_area_entity ? $functional_area_entity->key : '';
            } else {
                $job_seeker_details->professionalDetails->functional_area_other = '';
            }

            if ($industry && $industry->name === 'Other') {
                $industry_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                    ->where('key_type', 'industry_other')
                    // ->where('row_id', $job_seeker_details->professionalDetails->id) // Ensure it matches the specific professional details record
                    ->latest()
                    ->first();
                $job_seeker_details->professionalDetails->industry_other = $industry_other_entity ? $industry_other_entity->key : '';
            } else {
                $job_seeker_details->professionalDetails->industry_other = '';
            }

            foreach ($job_seeker_details->professionalDetails->skills as $skill) {
                if ($skill->name === 'Other') {
                    $skills_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                        ->where('key_type', 'skills_other')
                        ->where('row_id', $job_seeker_details->professionalDetails->id) // Ensure it matches the specific professional details record
                        ->latest()
                        ->first();
                    $skill->skills_other = $skills_other_entity ? $skills_other_entity->key : '';
                } else {
                    $skill->skills_other = '';
                }
            }
        }

        if ($job_seeker_details->employment) {
            foreach ($job_seeker_details->employment as $employment) {
                if ($employment->company && $employment->company->name === 'Other') {
                    $company_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                        ->where('key_type', 'company_other')
                        ->where('row_id', $employment->id) // Ensure it matches the specific employment record
                        ->latest()
                        ->first();
                    $employment->company_other = $company_other_entity ? $company_other_entity->key : '';
                } else {
                    $employment->company_other = '';
                }

                if ($employment->jobRole && $employment->jobRole->name === 'Other') {
                    $job_role_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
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

    return response()->json(data_res(200, Config::get('api_messages.job_seeker_summary'), $job_seeker_details), 200);
}



}
