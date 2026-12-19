<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeekerProfileSummary;

class JobSeekerProfileSummaryController extends Controller
{
    public function index()
    {
        $summary = JobSeekerProfileSummary::where('job_seeker_id', AuthUser()->id)
            ->select(
                'id',
                'profile_summary'

            )
            ->first();
        return response()->json(data_res(200, Config::get('api_messages.job_seeker_summary'), $summary), 200);
    }

    public function update(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'profile_summary' => 'required|min:50|max:1000',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $data = [
                'job_seeker_id' => AuthUser()->id,
                'profile_summary' => $request->profile_summary,
            ];

            JobSeekerProfileSummary::updateOrCreate(
                ['job_seeker_id' => AuthUser()->id],
                $data
            );

            return response()->json(data_res(200, Config::get('api_messages.job_seeker_summary_update'), $data), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the profile summary: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
}
