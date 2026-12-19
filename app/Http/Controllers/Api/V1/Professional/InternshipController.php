<?php

namespace App\Http\Controllers\Api\V1\Professional;

use Exception;
use Illuminate\Http\Request;
use App\Models\Job\JobBasicDetail;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\Partner\InternshipContactUs;
use Illuminate\Support\Facades\DB;



class InternshipController extends Controller
{

    public function internship_contact_us(Request $request)
    {
        try {
            // Validate the request
            $validator = Validator::make($request->all(), [
                'full_name'     => 'required|string|max:255',
                'email'         => 'required|email|max:255',
                'mobile_number' => 'required|string|regex:/^[0-9]{10,15}$/',
                'message'       => 'nullable|string|max:2000',
                'college_name'  => 'nullable|string|max:255',
                'course'        => 'nullable|string|max:255',
                'semester'      => 'nullable|string|max:50',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Check if the same mobile_number and email combination already exists
            $internshipContactUs = InternshipContactUs::where('email', $request->email)
                ->where('mobile_number', $request->mobile_number)
                ->first();

            if ($internshipContactUs) {
                return response()->json(data_res(200, 'You have already shared a query with this contact information.', [
                    'email' => $request->email,
                    'mobile_number' => $request->mobile_number,
                ]), 200);
            }

            // Create a new record
            $contact = InternshipContactUs::create([
                'user_id' => AuthUser() ? AuthUser()->id : 0,
                'full_name' => $request->full_name,
                'email' => $request->email, // Changed from 'full_name' to 'name'
                'mobile_number' => $request->mobile_number,
                'message' => $request->message,
                'college_name' => $request->college_name,
                'course' => $request->course,
                'semester' => $request->semester,
            ]);

            return response()->json(data_res(200, Config::get('api_messages.contact_stored_and_email_sent'), [
                'email' => $request->email,
                'mobile_number' => $request->mobile_number,
            ]), 200);
        } catch (Exception $e) {
            Log::error('Exception in internship contact us: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }


    public function internship_list(Request $request)
    {
        try {
            $job_basic_details = JobBasicDetail::with([
                'recruiter.companyDetails:id,recruiter_id,company_name,company_logo,company_id',
                'status:id,name',
                'primaryResponsibilityDetail.jobType:id,type,name',
                'jobLocation' => function ($query) {
                    $query->select('job_location_id', 'city_name');
                }
            ])
                ->select('id', 'recruiter_id', 'job_title', 'slug')
                ->where('status_id', 26)   // Active status
                ->where('is_published', 2) // Published
                ->whereHas('primaryResponsibilityDetail.jobType', function ($query) {
                    $query->where('wa_job_types.job_type_id', 3780);
                })
                ->orderByDesc('job_post_date')
                ->take(3)
                ->get();

            $formattedData = $job_basic_details->map(function ($job) {
                return [
                    'slug' => $job->slug,
                    'job_title' => $job->job_title,
                    'company_name' => optional(optional($job->recruiter)->companyDetails)->company_name,
                    'locations' => $job->jobLocation->pluck('city_name')->implode(', '),
                    'internship_duration' => optional($job->primaryResponsibilityDetail)->internship_duration,
                    'internship_type' => optional($job->primaryResponsibilityDetail)->internship_type,
                    'job_types' => optional($job->primaryResponsibilityDetail)->jobType->map(function ($type) {
                        return [
                            'id' => $type->id,
                            'name' => $type->name,
                        ];
                    })->values(),
                ];
            });

            return response()->json(data_res(200, 'Internship List', $formattedData), 200);
        } catch (\Exception $e) {
            Log::error('Exception in internship list: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'code' => 500,
                'message' => 'Something went wrong.',
                'data' => null,
            ], 500);
        }
    }
}
