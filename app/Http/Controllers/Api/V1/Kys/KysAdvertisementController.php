<?php

namespace App\Http\Controllers\Api\V1\Kys;

use Exception;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\KYS\KysAdvertisement;

class KysAdvertisementController extends Controller
{

    public function advertisement_list(Request $request)
    {

        try {
            $kysAdvertisement = KysAdvertisement::with([
                'category:id,name',
                'subCategory:id,name,page_location'
            ])->select('id', 'desktop_image', 'mobile_image', 'redirect_url', 'category_id', 'sub_category_id')->where('status', 'active')->where(['category_id'=>$request->category_id, 'sub_category_id'=>$request->sub_category_id])->first();

            return response()->json([
                'status' => 200,
                'message' => 'Kys Advertisement List',
                'data' => $kysAdvertisement
            ], 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while adding quiz category details: ' . $e->getMessage());
            return response()->json([
                'status' => 500,
                'message' => Config::get('api_messages.went_wrong'),
                'data' => '',
            ], 500);
        }
    }
    public function incrementView(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ad_id' => 'required|exists:wa_kys_advertisements,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 201,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 201);
        }
        try {
            $ad = KysAdvertisement::findOrFail($request->ad_id);
            $ad->increment('view_counts');

            return response()->json([
                'status' => 200,
                'message' => 'View count incremented',
            ]);
        } catch (\Exception $e) {
            Log::error('Increment View Error: ' . $e->getMessage());
            return response()->json([
                'status' => 500,
                'message' => 'Something went wrong',
            ], 500);
        }
    }
    public function incrementClick(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ad_id' => 'required|exists:wa_kys_advertisements,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 201,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 201);
        }

        try {
            $ad = KysAdvertisement::findOrFail($request->ad_id);
            $ad->increment('click_counts');

            return response()->json([
                'status' => 200,
                'message' => 'Click count incremented',
            ]);
        } catch (\Exception $e) {
            Log::error('Increment Click Error: ' . $e->getMessage());
            return response()->json([
                'status' => 500,
                'message' => 'Something went wrong',
            ], 500);
        }
    }
}
