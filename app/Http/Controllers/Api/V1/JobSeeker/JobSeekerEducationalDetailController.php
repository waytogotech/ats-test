<?php

namespace App\Http\Controllers\Api\V1\JobSeeker;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\JobSeeker\JobSeekerEducationalDetail;
use App\Models\JobSeeker\JobSeeker;
use App\Models\TempEntity;
use App\Models\User\RolePermission;
use App\Models\User;

class JobSeekerEducationalDetailController extends Controller
{
    public function index()
    {
        $jobSeekerEducationalDetails = JobSeekerEducationalDetail::with('jobSeeker', 'qualification', 'course', 'specialization', 'institute', 'passingYear', 'board', 'school')
            ->where('job_seeker_id', AuthUser()->id)
            ->select(
                'id',
                'qualification_id',
                'course_id',
                'specialization_id',
                'institute_id',
                'passing_year_id',
                'does_current_pursuing',
                'board_id',
                'school_id',
            )
            ->orderByDesc('created_at')
            ->get();
        $data = [];

        foreach ($jobSeekerEducationalDetails as $jobSeekerEducationalDetail) {
             $course_name = $jobSeekerEducationalDetail->course ? $jobSeekerEducationalDetail->course->name : '';
        $course_name_other = [];
        if ($course_name === 'Other') {
            $course_name_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                ->where('key_type', 'course_other')
                ->where('row_id', $jobSeekerEducationalDetail->id)
                ->latest()
                ->first();
            $course_name_other[] = $course_name_other_entity ? $course_name_other_entity->key : '';
        }
         $qualification_name = $jobSeekerEducationalDetail->qualification ? $jobSeekerEducationalDetail->qualification->name : '';
        $qualification_other = [];
        if ($qualification_name === 'Other') {
            $qualification_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                ->where('key_type', 'qualification_other')
                ->where('row_id', $jobSeekerEducationalDetail->id)
                ->latest()
                ->first();
            $qualification_other[] = $qualification_other_entity ? $qualification_other_entity->key : '';
        }

        $specialization_name = $jobSeekerEducationalDetail->specialization ? $jobSeekerEducationalDetail->specialization->name : '';
        $specialization_other = [];
        if ($specialization_name === 'Other') {
            $specialization_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                ->where('key_type', 'specialization_other')
                ->where('row_id', $jobSeekerEducationalDetail->id)
                ->latest()
                ->first();
            $specialization_other[] = $specialization_other_entity ? $specialization_other_entity->key : '';
        }

        $institute_name = $jobSeekerEducationalDetail->institute ? $jobSeekerEducationalDetail->institute->name : '';
        $institute_other = [];
        if ($institute_name === 'Other') {
            $institute_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                ->where('key_type', 'institute_other')
                ->where('row_id', $jobSeekerEducationalDetail->id)
                ->latest()
                ->first();
            $institute_other[] = $institute_other_entity ? $institute_other_entity->key : '';
        }
        $board_name = $jobSeekerEducationalDetail->board ? $jobSeekerEducationalDetail->board->name : '';
        $board_other = [];
        if ($board_name === 'Other') {
            $board_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                ->where('key_type', 'board_other')
                ->where('row_id', $jobSeekerEducationalDetail->id)
                ->latest()
                ->first();
            $board_other[] = $board_other_entity ? $board_other_entity->key : '';
        }
        $school_name = $jobSeekerEducationalDetail->school ? $jobSeekerEducationalDetail->school->name : '';
        $school_other = [];
        if ($school_name === 'Other') {
            $school_other_entity = TempEntity::where('via_user_id', AuthUser()->id)
                ->where('key_type', 'school_other')
                ->where('row_id', $jobSeekerEducationalDetail->id)
                ->latest()
                ->first();
            $school_other[] = $school_other_entity ? $school_other_entity->key : '';
        }
            $data[] = [
                'id' => $jobSeekerEducationalDetail->id ?? '',
                'qualification_id' => $jobSeekerEducationalDetail->qualification_id ?? '',
                'qualification_name' => $jobSeekerEducationalDetail->qualification ? $jobSeekerEducationalDetail->qualification->name : '',
                'qualification_other'=>$qualification_other?$qualification_other[0]:'',
                'course_id' => $jobSeekerEducationalDetail->course_id ?? '',
                'course_name' => $jobSeekerEducationalDetail->course ? $jobSeekerEducationalDetail->course->name : '',
                'course_other' => $course_name_other?$course_name_other[0]:'',
                'specialization_id' => $jobSeekerEducationalDetail->specialization_id ?? '',
                'specialization_name' => $jobSeekerEducationalDetail->specialization ? $jobSeekerEducationalDetail->specialization->name : '',
                'specialization_other'=>$specialization_other?$specialization_other[0]:'',
                'institute_id' => $jobSeekerEducationalDetail->institute_id ?? '',
                'institute_name' => $jobSeekerEducationalDetail->institute ? $jobSeekerEducationalDetail->institute->name : '',
                'institute_other'=>$institute_other?$institute_other[0]:'',
                'passing_year_id' => $jobSeekerEducationalDetail->passing_year_id ?? '',
                'passing_year' => $jobSeekerEducationalDetail->passingYear ? $jobSeekerEducationalDetail->passingYear->name : '',
                'does_current_pursuing' => $jobSeekerEducationalDetail->does_current_pursuing,
                'board_id' => $jobSeekerEducationalDetail->board_id ?? '',
                'board_name' => $jobSeekerEducationalDetail->board ? $jobSeekerEducationalDetail->board->name : '',
                'board_other'=>$board_other?$board_other[0]:'',
                'school_id' => $jobSeekerEducationalDetail->school_id ?? '',
                'school' => $jobSeekerEducationalDetail->school ? $jobSeekerEducationalDetail->school->name : '',
                'school_other'=>$school_other?$school_other[0]:'',
            ];
        }
        return response()->json(data_res(200, Config::get('api_messages.educational_details'), $data), 200);
    }
    public function store(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                'qualification_id' => 'required|exists:wa_master_entities,id',
                'course_id' => $request->qualification_id == 1435 || $request->qualification_id == 1436 ? 'nullable|exists:wa_master_entities,id' : 'required|exists:wa_master_entities,id',
                'specialization_id' => $request->qualification_id == 1435 || $request->qualification_id == 1436 ? 'nullable|exists:wa_master_entities,id' : 'required|exists:wa_master_entities,id',
               'institute_id' => $request->qualification_id == 1435 || $request->qualification_id == 1436 ? 'nullable|exists:wa_master_institutes,id' : 'required|exists:wa_master_institutes,id',
                
                'passing_year_id' => $request->does_current_pursuing == 1 ? 'nullable|exists:wa_master_entities,id' : 'required|exists:wa_master_entities,id',
                'does_current_pursuing' => 'nullable|boolean',
                'board_id' => in_array($request->qualification_id, [1435, 1436]) ? 'required|exists:wa_master_boards,id' : 'nullable|exists:wa_master_boards,id',
                'school_id' => in_array($request->qualification_id, [1435, 1436]) ? 'required|exists:wa_master_schools,id' : 'nullable|exists:wa_master_schools,id',
                // in case select other
                'qualification_other' => $request->qualification_id == '1991' ? 'required|string' : 'nullable|string',
                'course_other' => $request->course_id == '1431' ? 'required|string' : 'nullable|string',
                'specialization_other' => $request->specialization_id == '1992' ? 'required|string' : 'nullable|string',
                'institute_other' => $request->institute_id == '716' ? 'required|string' : 'nullable|string',
                'board_other' => $request->board_id == '127' ? 'required|string' : 'nullable|string',
                'school_other' => $request->school_id == '407' ? 'required|string' : 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $jobSeekerEducationalDetail = JobSeekerEducationalDetail::create(array_merge(request()->all(), [
                'job_seeker_id' => AuthUser()->id,
            ]));

            $otherKeys = [
                'qualification_other',
                'course_other',
                'specialization_other',
                'institute_other',
                'board_other',
                'school_other',
            ];

            foreach ($otherKeys as $key) {
                if (!empty($request->$key)) {
                    $data = [
                        'row_id' => $jobSeekerEducationalDetail->id,
                        'via_user_type' => 'job_seeker',
                        'via_user_id' => AuthUser()->id,
                        'model' => JobSeekerEducationalDetail::class,
                        'key' => $request->$key,
                        'key_type' => $key,
                    ];
                    TempEntity::create($data);
                }
            }

            $jobSeekerEducationalDetails = JobSeekerEducationalDetail::with('jobSeeker', 'qualification', 'course', 'specialization', 'institute', 'passingYear', 'board', 'school')
                ->where(['job_seeker_id' => AuthUser()->id, 'id' => $jobSeekerEducationalDetail->id])
                ->select(
                    'id',
                    'qualification_id',
                    'course_id',
                    'specialization_id',
                    'institute_id',
                    'passing_year_id',
                    'does_current_pursuing',
                    'board_id',
                    'school_id',
                )
                ->latest('created_at')
                ->first();
            $data = [];

            if ($jobSeekerEducationalDetails) {
                //bell notification
                    $roleIds = RolePermission::whereIn('element_id', [11, 12, 15, 16])->pluck('role_id')->unique()->all();
                     $permit_user_ids = User::whereHas('role', function ($query) use ($roleIds) {
                    $query->whereIn('role_id', $roleIds);
                     })->pluck('id')->toArray();
                    
                    $authUser =  JobSeeker::where('id', AuthUser()->id)->first();
                    if (!empty($permit_user_ids)) {
                            foreach ($permit_user_ids as $user_id) {
                                $sender_type = 'job_seeker';
                                $receiver_type = 'user';
                                $profile_image = '';
                                $message = $authUser->first_name . " " . $authUser->last_name . " has updated their profile information.";
                                $from_id = $authUser->id;
                                $to_id = $user_id; // Use the user_id from the loop iteration
                                $url = 'job-seeker-manage/view/'.base64_encode($authUser->id);
                        
                                bellNotification($sender_type, $receiver_type, $profile_image, $message, $from_id, $to_id, $url);
                            }
                    }
                    
                $data = [
                    'id' => $jobSeekerEducationalDetail->id ?? '',
                    'qualification_name' => $jobSeekerEducationalDetail->qualification ? $jobSeekerEducationalDetail->qualification->name : '',
                    'course_name' => $jobSeekerEducationalDetail->course ? $jobSeekerEducationalDetail->course->name : '',
                    'specialization_name' => $jobSeekerEducationalDetail->specialization ? $jobSeekerEducationalDetail->specialization->name : '',
                    'institute_name' => $jobSeekerEducationalDetail->institute ? $jobSeekerEducationalDetail->institute->name : '',
                    'passing_year' => $jobSeekerEducationalDetail->passingYear ? $jobSeekerEducationalDetail->passingYear->name : '',
                    'does_current_pursuing' => $jobSeekerEducationalDetail->does_current_pursuing ?? '',
                    'board_name' => $jobSeekerEducationalDetail->board ? $jobSeekerEducationalDetail->board->name : '',
                    'school' => $jobSeekerEducationalDetail->school ? $jobSeekerEducationalDetail->school->name : '',
                ];
            }
            return response()->json(data_res(200, Config::get('api_messages.educational_details_store'), $data), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while storing job seeker educational details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function update(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'id'=>'required|exists:wa_job_seeker_educational_details,id',
                'qualification_id' => 'required|exists:wa_master_entities,id',
                'course_id' => in_array($request->qualification_id, [1435, 1436])  ? 'nullable|exists:wa_master_entities,id' : 'required|exists:wa_master_entities,id',
                'specialization_id' => in_array($request->qualification_id, [1435, 1436])  ? 'nullable|exists:wa_master_entities,id' : 'required|exists:wa_master_entities,id',
                'institute_id' => in_array($request->qualification_id, [1435, 1436])  ? 'nullable|exists:wa_master_institutes,id' : 'required|exists:wa_master_institutes,id',
                'passing_year_id' => $request->does_current_pursuing == 1 ? 'nullable|exists:wa_master_entities,id' : 'required|exists:wa_master_entities,id',
                'does_current_pursuing' => 'nullable|boolean',
                'board_id' => in_array($request->qualification_id, [1435, 1436]) ? 'required|exists:wa_master_boards,id' : 'nullable|exists:wa_master_boards,id',
                'school_id' => in_array($request->qualification_id, [1435, 1436]) ? 'required|exists:wa_master_schools,id' : 'nullable|exists:wa_master_schools,id',
                // in case select other
                'qualification_other' => $request->qualification_id == '1991' ? 'required|string' : 'nullable|string',
                'course_other' => $request->course_id == '1431' ? 'required|string' : 'nullable|string',
                'specialization_other' => $request->specialization_id == '1992' ? 'required|string' : 'nullable|string',
                'institute_other' => $request->institute_id == '716' ? 'required|string' : 'nullable|string',
                'board_other' => $request->board_id == '127' ? 'required|string' : 'nullable|string',
                'school_other' => $request->school_id == '407' ? 'required|string' : 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            try {
                $jobSeekerEducationalDetail = JobSeekerEducationalDetail::findOrFail($request->id);
                $jobSeekerEducationalDetail->update(array_merge(request()->all(), [
                    'job_seeker_id' => AuthUser()->id,
                ]));


               $otherKeys = [
                'qualification_other',
                'course_other',
                'specialization_other',
                'institute_other',
                'board_other',
                'school_other',
            ];
            
            foreach ($otherKeys as $key) {
                if (!empty($request->$key)) {
                    $data = [
                        'row_id' => $jobSeekerEducationalDetail->id,
                        'via_user_type' => 'job_seeker',
                        'via_user_id' => AuthUser()->id,
                        'model' => JobSeekerEducationalDetail::class,
                        'key' => $request->$key,
                        'key_type' => $key,
                    ];
            
                    $existingEntity = TempEntity::where('key_type', $key)
                        ->where('via_user_id', AuthUser()->id)
                         ->latest()->first();
            
                    if ($existingEntity) {
                        // Update the existing TempEntity
                        $existingEntity->update([
                            'key' => $request->$key,
                        ]);
                    } else {
                        // Create a new TempEntity
                        TempEntity::create($data);
                    }
                }
            }

            } catch (\Exception $e) {
                return response()->json(data_res(500, Config::get('api_messages.id_not_find'), null), 500);
            }

            $jobSeekerEducationalDetails = JobSeekerEducationalDetail::with('jobSeeker', 'qualification', 'course', 'specialization', 'institute', 'passingYear', 'board', 'school')
                ->where(['job_seeker_id' => AuthUser()->id, 'id' => $jobSeekerEducationalDetail->id])
                ->select(
                    'id',
                    'qualification_id',
                    'course_id',
                    'specialization_id',
                    'institute_id',
                    'passing_year_id',
                    'does_current_pursuing',
                    'board_id',
                    'school_id',
                )
                ->latest('created_at')
                ->first();
            $data = [];

            if ($jobSeekerEducationalDetails) {
                
                //bell notification
                    $roleIds = RolePermission::whereIn('element_id', [11, 12, 15, 16])->pluck('role_id')->unique()->all();
                     $permit_user_ids = User::whereHas('role', function ($query) use ($roleIds) {
                    $query->whereIn('role_id', $roleIds);
                     })->pluck('id')->toArray();
                    
                    $authUser =  JobSeeker::where('id', AuthUser()->id)->first();
                    if (!empty($permit_user_ids)) {
                            foreach ($permit_user_ids as $user_id) {
                                $sender_type = 'job_seeker';
                                $receiver_type = 'user';
                                $profile_image = '';
                                $message = $authUser->first_name . " " . $authUser->last_name . " has updated their profile information.";
                                $from_id = $authUser->id;
                                $to_id = $user_id; // Use the user_id from the loop iteration
                                $url = 'job-seeker-manage/view/'.base64_encode($authUser->id);
                        
                                bellNotification($sender_type, $receiver_type, $profile_image, $message, $from_id, $to_id, $url);
                            }
                    }
                    
                    
                $data = [
                    'id' => $jobSeekerEducationalDetail->id ?? '',
                    'qualification_name' => $jobSeekerEducationalDetail->qualification ? $jobSeekerEducationalDetail->qualification->name : '',
                    'course_name' => $jobSeekerEducationalDetail->course ? $jobSeekerEducationalDetail->course->name : '',
                    'specialization_name' => $jobSeekerEducationalDetail->specialization ? $jobSeekerEducationalDetail->specialization->name : '',
                    'institute_name' => $jobSeekerEducationalDetail->institute ? $jobSeekerEducationalDetail->institute->name : '',
                    'passing_year' => $jobSeekerEducationalDetail->passingYear ? $jobSeekerEducationalDetail->passingYear->name : '',
                    'does_current_pursuing' => $jobSeekerEducationalDetail->does_current_pursuing ?? '',
                    'board_name' => $jobSeekerEducationalDetail->board ? $jobSeekerEducationalDetail->board->name : '',
                    'school' => $jobSeekerEducationalDetail->school ? $jobSeekerEducationalDetail->school->name : '',
                ];
            }
            return response()->json(data_res(200, Config::get('api_messages.educational_details_update'), $data), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while updating job seeker educational details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function destroy(Request $request)
    {
        try {
            $jobSeekerEducationalDetail = JobSeekerEducationalDetail::findOrFail($request->id);
            $jobSeekerEducationalDetail->delete();

            return response()->json(data_res(200, Config::get('api_messages.educational_details_destroy'), ''), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while deleting job seeker educational details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.failed_to_delete'), ''), 500);
        }
    }
}
