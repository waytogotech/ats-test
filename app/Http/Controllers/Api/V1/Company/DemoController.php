<?php

namespace App\Http\Controllers\Api\V1\Company;


use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Models\Company\BasicDetails;

use Illuminate\Support\Facades\Config;
use App\Models\Company\Demo\DemoSchedule;
use Illuminate\Support\Facades\Validator;

class DemoController extends Controller
{
    
    public function demo_schedule(Request $request)
{
    try {
        // Validate incoming request data
        $validator = Validator::make($request->all(), [
            'full_name' => 'required|string|max:255',
            'contact_number' => 'required|digits:10|numeric',
            'email' => 'required|email',
            'subject' => 'required|string|max:255',
            'preferred_date' => 'required|date|after_or_equal:today',
            'preferred_time' => 'required|string',
            'message' => 'nullable|string|max:200',
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        // Check if record with same email and contact number already exists
        $existingSchedule = DemoSchedule::where('email', $request->email)
                                        ->where('contact_number', $request->contact_number)
                                        ->first();

        if ($existingSchedule) {
             return response()->json(data_res(201, Config::get('api_messages.already_contacted_admin'), null), 201);
        }

        // Create new schedule entry
        $schedule = DemoSchedule::create($request->all());

        return response()->json(data_res(200, "Your demo request has been submitted. We'll be in touch soon.", $schedule), 200);

    } catch (Exception $e) {
        // Log exception and return error response
        Log::error('An exception occurred while scheduling a demo: ' . $e->getMessage());
        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
    }
}
public function demo_company_logo(Request $request)
{
    try {
        $companyIds = ["2607", "3375", "3432", "1213", "3115", "2155", "3114", "3367","3394","3192","3124"];

        $companyLogo = BasicDetails::with('company:id,name')->select('company_id', 
    DB::raw('MAX(company_logo) as company_logo'))
    ->whereNotNull('company_id')
    ->whereNotNull('company_logo')
    ->whereIn('company_id', $companyIds)
    ->groupBy('company_id')  // Ensures only one record per company_id
    ->get();

        if ($companyLogo->isNotEmpty()) {
            return response()->json(data_res(201, Config::get('api_messages.already_contactedd'), $companyLogo), 201);
        }

        return response()->json(data_res(200, "Schedule created successfully.", []), 200);

    } catch (Exception $e) {
        // Log exception and return error response
        Log::error('An exception occurred while scheduling a demo: ' . $e->getMessage());
        return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
    }
}


}
