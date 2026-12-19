<?php

namespace App\Http\Controllers\Api\Common;

use App\Models\Common\Board;
use Illuminate\Http\Request;
use App\Models\Common\Entity;
use App\Models\Common\RangeEntity;
use App\Models\Common\Status;
use App\Http\Controllers\Controller;
use App\Models\Common\Country;
use App\Models\Common\FunctionalArea;
use App\Models\Common\Nationality;
use App\Models\Common\Institute;
use App\Models\Common\School;
use App\Models\Common\Report;
use Illuminate\Support\Facades\Config;

class MasterDataController extends Controller
{
    public function entity(Request $request)
    {
        $type = $request->type;

        $entities = Entity::select('id', 'type', 'name')
            ->where(['type' => $type, 'status_id' => 73]);

        if (in_array($type, ['total_work_exp_years', 'total_work_exp_months', 'working_since_year', 'working_since_month', 'working_to_year', 'working_to_month', 'passing_years'])) {
            $entities->orderBy('id', 'asc');
        }
        if ($type === 'qualification') {
            $entities->orderByRaw("CASE 
        WHEN id IN (1434, 1433, 1432, 1435, 1436, 1991) THEN 0 
        ELSE 1 
        END, FIELD(id, 1434, 1432, 1433, 1436, 1435, 1991)");
        }
        if ($type === 'company') {
            $entities->orderByRaw("id = '1990', id DESC");
        }
        if (in_array($type, ['expiration_month', 'issue_month'])) {
            $entities->orderByRaw("FIELD(name, 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December')");
        }
        if ($type === 'joining_availability') {
            $entities->orderByRaw("CASE 
        WHEN id IN (1299, 1300, 1301, 1302, 1303, 1304,2081) THEN 0 
        ELSE 1 
        END, FIELD(id, 1300,1301, 2081, 1302, 1303, 1304, 1299,2067)");
        }

        if ($request->has('order_by') && $request->has('order')) {
            $order_by = $request->input('order_by');
            $order = $request->input('order');
            $entities->orderBy($order_by, $order);
        } else {
            $entities->orderBy('name')
                ->orderByRaw("CASE WHEN name = 'Other' THEN 1 ELSE 0 END")
                ->orderBy('id');
        }

        $entities = $entities->get();

        if ($entities->isNotEmpty()) {
            return response()->json(data_res(200, Config::get('api_messages.entity_success'), $entities), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.entity_not_found'), null), 201);
        }
    }

    public function country(Request $request)
    {

        $country = Country::select('id', 'country_name')->get();

        if ($country) {
            return response()->json(data_res(200, Config::get('api_messages.entity_success'), $country), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.entity_not_found'), null), 201);
        }
    }
    public function report_reasons(Request $request)
    {
        $type = $request->type;
        $reportData = Report::select('id', 'type', 'reason')->where('type', $type)->get();

        if ($reportData) {
            return response()->json(data_res(200, Config::get('api_messages.entity_success'), $reportData), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.entity_not_found'), null), 201);
        }
    }
    public function range_entity(Request $request)
    {
        $type = $request->type;
        $entities = RangeEntity::select('id', 'type', 'min', 'max')->where('type', $type)->orderBy('max')->get();

        if ($entities) {
            return response()->json(data_res(200, Config::get('api_messages.entity_success'), $entities), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.entity_not_found'), null), 201);
        }
    }
    public function board()
    {
        $boards = Board::select('id', 'name')
            ->where('status_id', 76)
            ->orderByRaw("CASE WHEN name = 'Other' THEN 1 ELSE 0 END, name != 'Other', name")
            ->get();


        if ($boards) {
            return response()->json(data_res(200, Config::get('api_messages.board_success'), $boards), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.board_entity_not_found'), null), 201);
        }
    }
    public function institutes()
    {
        $institutes = Institute::select('id', 'name')
            ->where('status_id', 78)
            ->orderByRaw("CASE WHEN name = 'Other' THEN 1 ELSE 0 END, name != 'Other', name")
            ->get();

        if ($institutes) {
            return response()->json(data_res(200, Config::get('api_messages.institute_success'), $institutes), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.institute_entity_not_found'), null), 201);
        }
    }
    public function schools()
    {
        $schools = School::select('id', 'name')
            ->where('status_id', 80)
            ->orderByRaw("CASE WHEN name = 'Other' THEN 1 ELSE 0 END, name != 'Other', name")
            ->get();


        if ($schools) {
            return response()->json(data_res(200, Config::get('api_messages.school_success'), $schools), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.school_entity_not_found'), null), 201);
        }
    }
    public function status(Request $request)
    {
        $type = $request->type;
        $query = Status::select('id', 'type', 'name', 'short_code');
        if (in_array($type, ['job_application_status'])) {
            $query->orderByRaw("FIELD(id, '49', '19', '13', '16', '14', '15', '18', '42')");
        }
        $status =  $query->where(['type' => $type, 'status_type' => 'Active'])
            ->orderByRaw("CASE WHEN name = 'Other' THEN 1 ELSE 0 END, name != 'Other', name")
            ->get();

        if ($status) {
            return response()->json(data_res(200, Config::get('api_messages.status_success'), $status), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.status_entity_not_found'), null), 201);
        }
    }
    public function functional_areas()
    {

        $functional_areas = FunctionalArea::select('id', 'name')
            ->where('status_id', 88)
            ->orderByRaw("CASE WHEN name = 'Other' THEN 2 ELSE 1 END") // Order by name, putting 'Other' data at the end
            ->orderBy('name') // Then order by name
            ->get();
        if ($functional_areas) {
            return response()->json(data_res(200, Config::get('api_messages.status_success'), $functional_areas), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.status_entity_not_found'), null), 201);
        }
    }
    public function nationality()
    {
        $nationality = Nationality::select('id', 'name')
            ->orderByRaw("CASE WHEN name = 'Other' THEN 1 ELSE 0 END, name != 'Other', name")
            ->get();

        if ($nationality) {
            return response()->json(data_res(200, Config::get('api_messages.status_success'), $nationality), 200);
        } else {
            return response()->json(data_res(201, Config::get('api_messages.status_entity_not_found'), null), 201);
        }
    }
}
