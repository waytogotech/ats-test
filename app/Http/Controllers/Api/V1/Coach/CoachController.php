<?php

namespace App\Http\Controllers\Api\V1\Coach;

use Exception;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\Coach\Training;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;


class CoachController extends Controller
{
    public function training_list(Request $request)
    
    {
       
        try {
            $perPage = $request->input('per_page', 10);
            $searchTitle = $request->input('title');
            $professionCategory = $request->input('profession_category'); // pass name or partial string
            $orderBy = $request->input('order_by', 'created_at'); // default order by created_at
            $orderDirection = $request->input('order_direction', 'desc'); // default desc

            $trainingQuery = Training::with([
                'coach' => function ($query) {
                    $query->select('id', 'partner_id', 'first_name', 'middle_name', 'last_name', 'profession_id', 'profession_category_id', 'profession_sub_category_id', 'profile_photo');
                },
                'coach.professionCategory',
                'coach.professionSubCategory'
            ])
                ->where('status', 'published');

            // Filter by title
            if ($searchTitle) {
                $trainingQuery->where('title', 'like', "%{$searchTitle}%");
            }


            // Filter by coach.professionCategory.name
            if ($professionCategory) {
                $trainingQuery->whereHas('coach.professionCategory', function ($q) use ($professionCategory) {
                    $q->where('name', 'like', "%{$professionCategory}%");
                });
            }

            // Apply orderBy
            $trainingQuery->orderBy($orderBy, $orderDirection);

            // Paginate results
            $training = $trainingQuery->paginate($perPage);

            return response()->json([
                'status' => 200,
                'message' => 'Coach training list fetched successfully',
                'data' => $training,
            ], 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while fetching coach training list: ' . $e->getMessage());
            return response()->json([
                'status' => 500,
                'message' => Config::get('api_messages.went_wrong'),
                'data' => '',
            ], 500);
        }
    }
     public function training_view(Request $request)
    {
        try {
            $traingingId = $request->input('training_id');
            $trainingQuery = Training::with([
                'contentCovers',
                'coach' => function ($query) {
                    $query->select('id', 'partner_id', 'first_name', 'middle_name', 'last_name', 'profession_id', 'profession_category_id', 'profession_sub_category_id', 'profile_photo');
                },
                'coach.professionCategory',
                'coach.professionSubCategory'
            ])
                ->where('status', 'published')
                ->where('id', $traingingId);
            $training = $trainingQuery->first();

            return response()->json([
                'status' => 200,
                'message' => 'Coach training view fetched successfully',
                'data' => $training,
            ], 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while fetching coach training view: ' . $e->getMessage());
            return response()->json([
                'status' => 500,
                'message' => Config::get('api_messages.went_wrong'),
                'data' => '',
            ], 500);
        }
    }
}
