<?php

namespace App\Http\Controllers\Api\Common;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Common\CoreCompetency;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\Common\WorkLevelCompetency;
use App\Models\Common\LeadershipCompetency;

class CompetencyMasterDataController extends Controller
{
    public function all_work_level_competencies()
    {
     
        $work_level_Competency_Data = WorkLevelCompetency::select('id','name')->get();

        if($work_level_Competency_Data)
        { 
            return response()->json(data_res(200, Config::get('api_messages.competency_success'), $work_level_Competency_Data), 200);
        }else{
            return response()->json(data_res(201, Config::get('api_messages.competency_not_found'), null), 201);
        }
    }
    public function all_core_competencies(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'work_level_competency_id' => 'required|exists:ats_master_work_level_competency,id',
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }
        $work_level_competency_id  = $request->work_level_competency_id;
        $core_Competency_Data = CoreCompetency::select('id','work_level_competency_id','name','slug')->where('work_level_competency_id', '=',$work_level_competency_id )->where('status_id',84)->get();

        if($core_Competency_Data)
        { 
            return response()->json(data_res(200, Config::get('api_messages.competency_success'), $core_Competency_Data), 200);
        }else{
            return response()->json(data_res(201, Config::get('api_messages.competency_not_found'), null), 201);
        }
    }
    public function all_leadership_competencies(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'work_level_competency_id' => 'required|exists:ats_master_work_level_competency,id',
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }
        $work_level_competency_id  = $request->work_level_competency_id;
        $leader_Competency_Data = LeadershipCompetency::select('id','work_level_competency_id','name','slug')->where('work_level_competency_id', '=',$work_level_competency_id )->where('status_id',86)->get();

        if($leader_Competency_Data)
        { 
            return response()->json(data_res(200, Config::get('api_messages.competency_success'), $leader_Competency_Data), 200);
        }else{
            return response()->json(data_res(201, Config::get('api_messages.competency_not_found'), null), 201);
        }
    }

}
