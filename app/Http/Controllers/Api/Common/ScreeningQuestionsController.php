<?php

namespace App\Http\Controllers\Api\Common;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Config;
use App\Models\Common\ScreeningQuestion;
use Illuminate\Support\Facades\Validator;

class ScreeningQuestionsController extends Controller
{
    protected $typesWithOptions = ['multiple_choice', 'radio'];

    public function index()
    {
        $screeningQuestions = ScreeningQuestion::with('industry','options')->where('status_id',88)->get();
        return response()->json(data_res(200, Config::get('api_messages.screening_questions'), $screeningQuestions), 200);
    }
    public function store(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                'industry_id' => 'required|exists:wa_master_entities,id',
                'question' => 'required|string|max:300',
                'type' => 'required|in:multiple_choice,radio,text,numeric,date,email,file',
                'options' => 'nullable|array',
                'options.*' => 'string',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $validatedData = $validator->validated();
            $question = ScreeningQuestion::create($validatedData);
    
            if (in_array($request->input('type'), $this->typesWithOptions) && $request->has('options')) {
                $options = array_map(function ($option) {
                    return ['option' => $option];
                }, $request->input('options'));
                $question->options()->createMany($options);
            }

            return response()->json(data_res(200, Config::get('api_messages.screening_question_store'), $question), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while storing screening question: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    public function update(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                'question_id' => 'required',
                'industry_id' => 'required|exists:wa_master_,id',
                'question' => 'required|string|max:300',
                'type' => 'required|in:multiple_choice,radio,text,numeric,date,email,file',
                'options' => 'nullable|array',
                'options.*' => 'string',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $validatedData = $validator->validated();

            $screeningQuestion = ScreeningQuestion::find($request->question_id);
            $screeningQuestion->update($validatedData);

            if (in_array($request->input('type'), $this->typesWithOptions) && $request->has('options')) {
                $screeningQuestion->options()->delete();
                $options = array_map(function ($option) {
                    return ['option' => $option];
                }, $request->input('options'));
                $screeningQuestion->options()->createMany($options);
            }

            
            return response()->json(data_res(200, Config::get('api_messages.screening_question_update'), $screeningQuestion), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while storing screening question: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
        
    }
    public function destroy(Request $request)
    {
        try {
            $screeningQuestion = ScreeningQuestion::findOrFail($request->question_id);
            $screeningQuestion->delete();

            return response()->json(data_res(200, Config::get('api_messages.screening_question_destroy'), null), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while deleting screening question: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.failed_to_delete'), null), 500);
        }
    }
}
