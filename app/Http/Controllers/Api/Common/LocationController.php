<?php

namespace App\Http\Controllers\Api\Common;

use App\Models\Common\City;
use App\Models\Common\State;
use Illuminate\Http\Request;
use App\Models\Common\Country;
use App\Models\Common\Pincode;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;

class LocationController extends Controller
{
    public function getLocationByPincode(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'pincode' => 'required|digits:6',
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $pincode = $request->pincode;

        $location = Pincode::with('country', 'state', 'city')->select('country_id','state_id','city_id','pincode')
            ->where('pincode', '=', $pincode)->where('status_id',90)
            ->first();
        $data =[];
        if ($location) {
            $data = [
                'country_id' =>$location->country->id,
                'country_name' =>$location->country->country_name,
                'state_id' =>$location->state->id,
                'state_name' =>$location->state->state_name,
                'city_id' =>$location->city->id,
                'city_name' =>$location->city->city_name,
                'pincode' =>$location->pincode,
            ];
            return response()->json(data_res(200, Config::get('api_messages.location_success'), $data), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.not_found'), null), 201);
        }
    }
    public function getAllState()
    {
        $states = State::select('id','state_name')->orderBy('state_name')->get();
        if ($states) {
            return response()->json(data_res(200, Config::get('api_messages.location_success'), $states), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.not_found'), null), 201);
        }
    }
   
public function getCityByState(Request $request)
{
    $state_id = $request->state_id;

    $cities = City::with('state')
        ->select('id', 'state_id', 'city_name')
        ->when($state_id, function ($query) use ($state_id) {
            $query->where('state_id', $state_id);
        })
        ->orderBy('city_name')
        ->get();

    if ($cities->isNotEmpty()) {

        $cities->transform(function ($city) {
            $city->state_name = $city->state?->state_name;
            $city->unsetRelation('state');

            return $city;
        });

        return response()->json(
            data_res(
                200,
                Config::get('api_messages.location_success'),
                $cities
            ),
            200
        );
    } else {
        return response()->json(
            data_res(
                201,
                Config::get('api_messages.not_found'),
                null
            ),
            201
        );
    }
}
    public function getStateByCountry(Request $request)
    {
        $country_id = 1;

        $states = State::select('id', 'country_id', 'state_name')
                    ->where('country_id', $country_id)
                    ->orderBy('state_name')
                    ->get();
        return response()->json(data_res(200, Config::get('api_messages.location_success'), $states), 200);
        if ($cities->isNotEmpty()) {
            
        } else {
            return response()->json(data_res(201, Config::get('api_messages.not_found'), null), 201);
        }
    }
    public function getAllCity(Request $request)
    {
         $term = $request->input('city_name');
            $query = City::with('state')->select('id', 'city_name')->orderBy('city_name');
            
            if ($term) {
                $cities = $query->where('city_name', 'like', "$term%")->limit(10)->get();
            } else {
                $cities = $query->get();
            }
        if ($cities) {
            return response()->json(data_res(200, Config::get('api_messages.location_success'), $cities), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.not_found'), null), 201);
        }
    }
}
