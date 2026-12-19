<?php

namespace App\Http\Controllers\Api\V1\Quiz;

use Exception;
use Carbon\Carbon;
use App\Models\User;
use App\Models\Quiz\Quiz;
use App\Models\Quiz\AssessmentSeries\Series;
use App\Models\Quiz\AssessmentSeries\AssessmentSeries;
use App\Models\Quiz\AssessmentSeries\AssessmentSeriesCategory;
use App\Models\Quiz\AssessmentSeries\AssessmentSeriesResponse;
use App\Models\Quiz\AssessmentSeries\AssessmentSeriesSubCategory;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Models\Quiz\QuizCategory;
use App\Models\Job\JobBasicDetail;
use App\Models\Recruiter\Recruiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\Quiz\QuizSubCategory;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Models\Quiz\AssessmentSeries\AssessmentSeriesCategoryResponse;

use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Validators\ValidationException;



class QuizSeriesController extends Controller
{

public function quiz_series_list(Request $request)
{
    try {
        // Base query
        $query = Series::with([
            'seriesName:id,name',
            'assessmentSeries',
            'recruiter.companyDetails:id,recruiter_id,company_id'
        ])->whereNotNull('series_id');

        // ✅ Filter by series_id
        if ($request->filled('series_id')) {
            $query->where('series_id', $request->series_id);
        }

        // ✅ Filter by company_id
        if ($request->filled('company_id')) {
            $query->whereHas('recruiter.companyDetails', function ($q) use ($request) {
                $q->where('company_id', $request->company_id);
            });
        }

        // ✅ Search filter
        if ($request->filled('search')) {
            $searchTerm = $request->search;
            $query->where(function ($q) use ($searchTerm) {
                $q->where('series_title', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('short_description', 'LIKE', "%{$searchTerm}%");
            });
        }

        // ✅ Filter by series_slug (if not "all_series")
        if ($request->filled('series_slug') && $request->series_slug !== 'all_series') {
            $query->where('series_slug', $request->series_slug);
        }

        // ✅ Sorting logic
        $sortBy = $request->get('sort_by', 'desc'); // default: latest first
        if (in_array($sortBy, ['asc', 'desc'])) {
            $query->orderBy('created_at', $sortBy);
        } elseif ($sortBy === 'a_to_z') {
            $query->orderBy('series_title', 'asc');
        } elseif ($sortBy === 'z_to_a') {
            $query->orderBy('series_title', 'desc');
        } else {
            $query->orderBy('created_at', 'desc');
        }

        // ✅ Pagination
        $perPage = $request->get('per_page', 10);
        $seriesPaginated = $query->paginate($perPage);

        // ✅ Unique Series List
        $uniqueSeries = Series::with('seriesName:id,name')
            ->get()
            ->unique('series_id')
            ->map(fn($item) => [
                'series_id' => $item->series_id,
                'series_name' => $item->seriesName->name ?? null,
            ])->values();

        // ✅ Transform paginated series into simple list
        $seriesList = $seriesPaginated->getCollection()->map(function ($series) {
            return [
                'id' => $series->id,
                'series_title' => $series->series_title,
                'series_id' => $series->series_id,
                'series_slug' => $series->series_slug,
                'short_description' => $series->short_description,
                'image' => $series->image,
                'actual_price' => $series->actual_price,
                'discounted_price' => $series->discounted_price,
                'created_at' => Carbon::parse($series->created_at)->format('d M Y'),
                'total_assessment' => $series->assessmentSeries->count(),
                'created_by' => $series->created_by_info,
            ];
        })->values();

        // ✅ Unique Companies (only company_id and company_name)
        $uniqueCompanies = $seriesList->pluck('created_by')
            ->filter()
            ->unique('company_id')
            ->map(fn($c) => [
                'company_id' => $c['company_id'] ?? null,
                'company_name' => $c['company_name'] ?? null,
            ])
            ->values();

        // ✅ Final Response
        return response()->json([
            'status' => true,
            'unique_series' => $uniqueSeries,
            'unique_companies' => $uniqueCompanies,
            'series_list' => $seriesList,
            'pagination' => [
                'current_page' => $seriesPaginated->currentPage(),
                'per_page' => $seriesPaginated->perPage(),
                'total' => $seriesPaginated->total(),
                'last_page' => $seriesPaginated->lastPage(),
            ]
        ], 200);

    } catch (\Exception $e) {
        \Log::error('Error in quiz_series_list: ' . $e->getMessage());
        return response()->json([
            'status' => false,
            'message' => $e->getMessage(),
        ], 500);
    }
}



public function quiz_series_overview(Request $request)
{
    $request->validate([
        'series_slug' => 'required|string'
    ]);

    try {
        $series = \App\Models\Quiz\AssessmentSeries\Series::with([
            'assessmentSeries.categories.subCategories.subCategory',
        ])
        ->where('series_slug', $request->series_slug)
        ->where('status_id', 126)
        ->first();

        if (!$series) {
            return response()->json([
                'status' => 404,
                'message' => 'Series not found.',
                'data' => []
            ], 404);
        }

        $overallTotalQuestions = 0;
        $user = AuthUser();
        $userId = $user ? $user->id : null;

        $assessmentData = $series->assessmentSeries->map(function ($assessment) use (&$overallTotalQuestions, $userId) {
            $assessmentTotalQuestions = 0;

            // ✅ Map categories
            $categories = $assessment->categories->map(function ($category) use (&$assessmentTotalQuestions, $userId, $assessment) {
                $subCategories = $category->subCategories->map(function ($sub) use (&$assessmentTotalQuestions, $userId, $assessment, $category) {
                    $beginner = (int)($sub->beginner ?? 0);
                    $intermediate = (int)($sub->intermediate ?? 0);
                    $advanced = (int)($sub->advanced ?? 0);
                    $totalQuestions = $beginner + $intermediate + $advanced;

                    $assessmentTotalQuestions += $totalQuestions;

                    // ✅ Check if user attempted this subcategory (for full test progress)
                    $attempted = false;
                    if ($userId) {
                        $existingSeriesResponse = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesResponse::where('assessment_series_id', $assessment->id)
                            ->where('user_id', $userId)
                            ->first();

                        if ($existingSeriesResponse) {
                            $existingCategoryAttempt = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesCategoryResponse::where('assessment_series_response_id', $existingSeriesResponse->id)
                                ->where('assessment_series_id', $assessment->id)
                                ->where('category_id', $category->category_id)
                                ->where('sub_category_id', $sub->sub_category_id)
                                ->first();

                            if ($existingCategoryAttempt) {
                                $attempted = true;
                            }
                        }
                    }

                    return [
                        'sub_category_id' => $sub->subCategory?->id,
                        'sub_category_name' => $sub->subCategory?->sub_category_name,
                        'questions' => $totalQuestions,
                        'attempted' => $attempted ? 'Yes' : 'No'
                    ];
                });

                $duration = null;
                if (
                    (int)($category->subject_wise_time_option ?? 0) === 1 &&
                    !empty($category->subject_wise_time) &&
                    $category->subject_wise_time > 0
                ) {
                    $duration = (int)$category->subject_wise_time;
                }

                return [
                    'category_id' => $category->category?->id,
                    'category_name' => $category->category?->category_name,
                    'title' => $category->title,
                    'about' => $category->about,
                    ...(isset($duration) ? ['duration' => $duration] : []),
                    'sub_categories' => $subCategories
                ];
            });

            $overallTotalQuestions += $assessmentTotalQuestions;

            $totalTime = (!empty($assessment->total_time) && $assessment->total_time > 0)
                ? (int)$assessment->total_time
                : null;

            // ✅ Completion flags logic
            $completedFlag = false;
            $completedCount = 0;
            $pendingCount = 0;

            if ($assessment->series_type === 'subject_specific') {
                // Only one response for this series
                if ($userId) {
                    $existingSeriesResponse = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesResponse::where('assessment_series_id', $assessment->id)
                        ->where('user_id', $userId)
                        ->first();

                    $completedFlag = $existingSeriesResponse ? true : false;
                }
            } else {
                // Full test — count all subcategory attempts
                $totalSections = 0;
                foreach ($categories as $cat) {
                    foreach ($cat['sub_categories'] as $sub) {
                        $totalSections++;
                        if ($sub['attempted'] === 'Yes') {
                            $completedCount++;
                        }
                    }
                }

                $pendingCount = $totalSections - $completedCount;
                $completedFlag = ($pendingCount === 0 && $totalSections > 0);
            }

            $formattedCategories = $categories;
            if ($assessment->series_type === 'subject_specific') {
                $formattedCategories = $categories->first() ?? null;
            }

            return [
                'id' => $assessment->id,
                'series_name' => $assessment->series_name,
                'slug' => $assessment->slug,
                'series_type' => $assessment->series_type,
                'image' => $assessment->image,
                'total_questions' => $assessmentTotalQuestions,
                ...(isset($totalTime) ? ['duration' => $totalTime] : []),
                'categories' => $formattedCategories,
                // ✅ Added flags
                'completed' => $completedFlag,
                ...( $assessment->series_type === 'full_test'
                    ? ['completed_count' => $completedCount, 'pending_count' => $pendingCount]
                    : [] ),
            ];
        });

        $groupedAssessments = [
            'subject_specific' => $assessmentData->where('series_type', 'subject_specific')->values(),
            'full_test' => $assessmentData->where('series_type', 'full_test')->values(),
        ];

        return response()->json([
            'status' => 200,
            'message' => 'Assessment series overview retrieved successfully.',
            'data' => [
                'series_id' => $series->series_id,
                'series_title' => $series->series_title,
                'series_slug' => $series->series_slug,
                'short_description' => $series->short_description,
                'image' => $series->image,
                'overall_total_questions' => $overallTotalQuestions,
                'assessments' => $groupedAssessments
            ]
        ]);

    } catch (\Exception $e) {
        \Log::error('Error in quiz_series_overview: ' . $e->getMessage());
        return response()->json([
            'status' => 500,
            'message' => 'Something went wrong while retrieving assessment series overview.',
            'data' => []
        ], 500);
    }
}



public function quiz_series_questions(Request $request)
{
    $rules = [
        'assessment_series_id' => 'required|integer',
        'series_type' => 'required|in:subject_specific,full_test',
    ];

    if ($request->series_type === 'subject_specific') {
        $rules += [
            'category_id' => 'required|integer',
            'sub_category_id' => 'required|integer',
        ];
    } else {
        $rules += [
            'categories' => 'required|array',
            'categories.*.category_id' => 'required|integer',
            'categories.*.sub_categories' => 'required|array',
            'categories.*.sub_categories.*' => 'required|integer',
        ];
    }

    $validator = Validator::make($request->all(), $rules);
    if ($validator->fails()) {
        return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
    }

    try {
        $series = AssessmentSeries::with([
            'categories.category',
            'categories.subCategories.subCategory'
        ])->findOrFail($request->assessment_series_id);

        if ($series->series_type !== $request->series_type) {
            return response()->json(['status' => 400, 'message' => 'Series type mismatch.'], 400);
        }

        $overallTotalQuestions = 0;
        $responseData = [
            'assessment_series_id' => $series->id,
            'series_name' => $series->series_name,
            'slug' => $series->slug,
            'series_type' => $series->series_type,
            'total_questions' => 0,
            'duration' => $series->total_time > 0 ? (int)$series->total_time : null,
            'categories' => []
        ];

        // ——————————————————————
        // 1. SUBJECT SPECIFIC → FLAT + COUNT
        // ——————————————————————
        if ($series->series_type === 'subject_specific') {
            $categoryId = $request->category_id;
            $subCategoryId = $request->sub_category_id;

            $catSeries = $series->categories->where('category_id', $categoryId)->first();
            $subCatConfig = $catSeries?->subCategories->where('sub_category_id', $subCategoryId)->first();

            if (!$catSeries || !$subCatConfig) {
                return response()->json(['status' => 404, 'message' => 'Not found.'], 404);
            }

            $questions = $this->fetchQuestionsFromConfig($series->id, $categoryId, $subCategoryId, $subCatConfig);
            $subCatModel = \App\Models\Quiz\QuizSubCategory::find($subCategoryId);
           

            $responseData = [
                'assessment_series_id' => $series->id,
                'series_name' => $series->series_name,
                'slug' => $series->slug,
                'series_type' => 'subject_specific',
                'total_questions' => $questions->counts['total_count'],
                'category_id'  => $catSeries->category?->id,
                'category_name'  => $catSeries->category?->category_name,
                'sub_category_id' =>$subCategoryId,
                'sub_category_name' => $subCatModel->sub_category_name ?? 'Unknown',
                'questions' => $questions->values()->toArray()
            ];

            if ((int)($catSeries->subject_wise_time_option ?? 0) === 1 && $catSeries->subject_wise_time > 0) {
                $responseData['duration'] = (int)$catSeries->subject_wise_time;
            } elseif ($series->total_time > 0) {
                $responseData['duration'] = (int)$series->total_time;
            }

            return response()->json([
                'status' => 200,
                'message' => 'Questions retrieved successfully.',
                'data' => $responseData
            ]);
        }

        // ——————————————————————
        // 2. FULL TEST → FLAT + PER-CATEGORY COUNT
        // ——————————————————————
        $flatCategories = [];

        foreach ($request->categories as $catRequest) {
            $categoryId = $catRequest['category_id'];
            $subCategoryIds = $catRequest['sub_categories'];

            $catSeries = $series->categories->where('category_id', $categoryId)->first();
            if (!$catSeries) continue;

            foreach ($subCategoryIds as $subCategoryId) {
                $subCatConfig = $catSeries->subCategories->where('sub_category_id', $subCategoryId)->first();
                if (!$subCatConfig) continue;

                $questions = $this->fetchQuestionsFromConfig($series->id, $categoryId, $subCategoryId, $subCatConfig);
                if ($questions->isEmpty()) continue;

                $subCatModel = \App\Models\Quiz\QuizSubCategory::find($subCategoryId);
                

               // ✅ Check if user already attempted this section
            $attemptedSection = 'No';
            $userId = AuthUser()->id;
            
            if ($userId) {
                $existingSeriesResponse = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesResponse::where('assessment_series_id', $series->id)
                    ->where('user_id', $userId)
                    ->first();
            
                if ($existingSeriesResponse) {
                    $existingCategoryAttempt = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesCategoryResponse::where('assessment_series_response_id', $existingSeriesResponse->id)
                        ->where('assessment_series_id', $series->id)
                        ->where('category_id', $categoryId)
                        ->where('sub_category_id', $subCategoryId)
                        ->first();
            
                    if ($existingCategoryAttempt) {
                        $attemptedSection = 'Yes';
                    }
                }
            }
            
            // ✅ Add to category response array
            $flatCategories[] = [
                'category_id'       => $catSeries->category?->id,
                'category_name'     => $catSeries->category?->category_name,
                'sub_category_name' => $subCatModel->sub_category_name ?? 'Unknown',
                'sub_category_id'   => $subCategoryId,
                'total_questions'   => $questions->counts['total_count'],
                'attempted_section' => $attemptedSection, // 👈 New flag
                'questions'         => $questions->values()->toArray()
            ];


                $overallTotalQuestions += $questions->counts['total_count'];
            }
        }

      $responseData['categories'] = $flatCategories;
        $responseData['total_questions'] = $overallTotalQuestions;
        
        // ✅ Count completed/attempted sections for this user and series
        $sectionCompleteCount = 0;
        $userId = AuthUser()->id;
        
        if ($userId) {
            $existingSeriesResponse = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesResponse::where('assessment_series_id', $series->id)
                ->where('user_id', $userId)
                ->first();
        
            if ($existingSeriesResponse) {
                $sectionCompleteCount = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesCategoryResponse::where('assessment_series_response_id', $existingSeriesResponse->id)
                    ->where('assessment_series_id', $series->id)
                    ->distinct()
                    ->count('sub_category_id');
            }
        }
        
        // ✅ Add count to final response
        $responseData['section_complete'] = $sectionCompleteCount;
        
        return response()->json([
            'status' => 200,
            'message' => 'Questions retrieved successfully.',
            'data' => $responseData
        ]);
        

    } catch (\Exception $e) {
        \Log::error('Error: ' . $e->getMessage());
        return response()->json(['status' => 500, 'message' => 'Server error.'], 500);
    }
}
// ——————————————————————
// HELPER (Keep as-is)
// ——————————————————————
private function fetchQuestionsFromConfig($seriesId, $categoryId, $subCategoryId, $config)
{
    $questions = collect();
    $counts = [
        'beginner_count' => 0,
        'intermediate_count' => 0,
        'advanced_count' => 0,
        'total_count' => 0
    ];

    foreach (['beginner', 'intermediate', 'advanced'] as $level) {
        $count = (int)($config->{$level} ?? 0);
        if ($count <= 0) continue;

        $levelQuestions = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesQuestions::with([
            'questionBank.answers:id,question_id,answer'
        ])
            ->where('series_id', $seriesId)
            ->whereHas('questionBank', function ($q) use ($categoryId, $subCategoryId, $level) {
                $q->where('category_id', $categoryId)
                  ->where('sub_category_id', $subCategoryId)
                  ->where('qb_question_level', $level);
            })
            ->inRandomOrder()
            ->take($count)
            ->get()
            ->map(fn($item) => [
                'id' => $item->questionBank->id,
                'question' => $item->questionBank->question,
                'qb_question_level' => $item->questionBank->qb_question_level,
                'answers' => $item->questionBank->answers->map(fn($a) => [
                    'id' => $a->id,
                    'answer' => $a->answer
                ])->values()
            ])
            ->filter();

        $actualCount = $levelQuestions->count();
        $questions = $questions->merge($levelQuestions);

        // Update counts
        $counts["{$level}_count"] = $actualCount;
        $counts['total_count'] += $actualCount;
    }

    // Attach counts to the collection
    $questions->counts = $counts;

    return $questions;
}


public function assessment_series_response_add(Request $request)
{
    try {
        // ---------------------------------
        // ✅ Step 1: Validation
        // ---------------------------------
        $rules = [
            'assessment_series_id' => 'required|exists:wa_assessment_series,id',
            'series_type' => 'required|in:subject_specific,full_test',
            'category_id' => 'required|integer',
            'sub_category_id' => 'required|integer',
            'total_questions' => 'required|numeric|min:1',
            'total_time' => 'required|numeric|min:1',
            'start_time' => 'required|date_format:Y-m-d H:i:s',
            'submission_time' => 'required|date_format:Y-m-d H:i:s|after_or_equal:start_time',
            'question_list' => 'required|array|min:1',
            'attempted_question' => 'required|array|min:1',
        ];
        $rules += [ 'category_id' => [ 'required', 'integer', Rule::exists('wa_assessment_series_categories', 'category_id') ->where(function ($query) use ($request) { $query->where('assessment_series_id', $request->assessment_series_id); }), ], 'sub_category_id' => [ 'required', 'integer', Rule::exists('wa_assessment_series_sub_categories', 'sub_category_id') ->whereIn('assessment_series_category_id', function ($query) use ($request) { $query->select('id') ->from('wa_assessment_series_categories') ->where('assessment_series_id', $request->assessment_series_id) ->where('category_id', $request->category_id); }), ], ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        // ---------------------------------
        // ✅ Step 2: User Info
        // ---------------------------------
        $user = AuthUser();
        $userId = $user->id ?? null;
        $userName = trim("{$user->first_name} {$user->middle_name} {$user->last_name}");
        $userEmail = $user->email ?? null;

        $seriesId = $request->assessment_series_id;
        $seriesType = $request->series_type;

        // ---------------------------------
        // ✅ Step 3: Check for main response existence
        // ---------------------------------
        $mainResponse = AssessmentSeriesResponse::where('user_id', $userId)
            ->where('assessment_series_id', $seriesId)
            ->where('series_type', $seriesType)
            ->first();

        if (!$mainResponse) {
            $mainResponse = AssessmentSeriesResponse::create([
                'user_id' => $userId,
                'user_type' => 'job_seeker',
                'name' => $userName,
                'email' => $userEmail,
                'assessment_series_id' => $seriesId,
                'series_type' => $seriesType,
            ]);
        }

        // ---------------------------------
        // ✅ Step 4: Check duplicate category entry
        // ---------------------------------
        $alreadyAttempted = AssessmentSeriesCategoryResponse::where('assessment_series_response_id', $mainResponse->id)
            ->where('assessment_series_id', $seriesId)
            ->where('category_id', $request->category_id)
            ->where('sub_category_id', $request->sub_category_id)
            ->exists();

        if ($alreadyAttempted) {
            $msg = $seriesType === 'subject_specific'
                ? 'You have already attempted this Series Assessment.'
                : 'You have already attempted this section of the Full Test.';
            return response()->json([
                'status' => 200,
                'message' => $msg
            ]);
        }

        // ---------------------------------
        // ✅ Step 5: Calculate correct answers
        // ---------------------------------
        $correctCount = 0;
        foreach ($request->attempted_question as $attempt) {
            if (isset($attempt['question_id'], $attempt['selected_answer'])) {
                $isCorrect = \App\Models\Quiz\QuestionBankAnswer::where('question_id', $attempt['question_id'])
                    ->where('id', $attempt['selected_answer'])
                    ->where('is_correct', 1)
                    ->exists();
                if ($isCorrect) $correctCount++;
            }
        }

        // ---------------------------------
        // ✅ Step 6: Create category response
        // ---------------------------------
        AssessmentSeriesCategoryResponse::create([
            'assessment_series_response_id' => $mainResponse->id,
            'assessment_series_id' => $seriesId,
            'category_id' => $request->category_id,
            'sub_category_id' => $request->sub_category_id,
            'total_questions' => $request->total_questions,
            'attempted_question' => $request->attempted_question,
            'question_list' => $request->question_list,
            'correct_answers' => $correctCount,
            'start_time' => $request->start_time,
            'total_time' => $request->total_time,
            'submission_time' => $request->submission_time,
        ]);

         $sectionCompleteCount = AssessmentSeriesCategoryResponse::where('assessment_series_response_id', $mainResponse->id)
            ->where('assessment_series_id', $seriesId)
            ->distinct()
            ->count('sub_category_id');

        // ---------------------------------
        // ✅ Step 7: Response
        // ---------------------------------
        return response()->json([
            'status' => 200,
            'message' => ucfirst(str_replace('_', ' ', $seriesType)) . ' response saved successfully.',
            'series_response_id' => $mainResponse->id,
            'section_complete' => $sectionCompleteCount
        ]);
    } catch (\Exception $e) {
        \Log::error('Error in assessment_series_response_add: ' . $e->getMessage());
        return response()->json([
            'status' => 500,
            'message' => 'Something went wrong.',
            'error' => $e->getMessage(),
        ], 500);
    }
}

public function assessment_series_result_question(Request $request)
{
    try {
        // ✅ Step 1: Validation rules
        $rules = [
            'assessment_series_id' => 'required|exists:wa_assessment_series,id',
            'series_type' => 'required|in:subject_specific,full_test',
        ];

        if ($request->series_type === 'subject_specific') {
            $rules['category_id'] = [
                'required',
                'integer',
                Rule::exists('wa_assessment_series_categories', 'category_id')
                    ->where(fn($q) => $q->where('assessment_series_id', $request->assessment_series_id)),
            ];

            $rules['sub_category_id'] = [
                'required',
                'integer',
                Rule::exists('wa_assessment_series_sub_categories', 'sub_category_id')
                    ->whereIn('assessment_series_category_id', function ($query) use ($request) {
                        $query->select('id')
                            ->from('wa_assessment_series_categories')
                            ->where('assessment_series_id', $request->assessment_series_id)
                            ->where('category_id', $request->category_id);
                    }),
            ];
        }

        // ✅ Validate
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        // ✅ Step 2: Authenticated User
        $user = AuthUser();
        if (!$user) {
            return response()->json(data_res(401, 'User not authenticated'), 401);
        }

        // ✅ Step 3: Fetch main response
        $mainResponse = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesResponse::where([
            'user_id' => $user->id,
            'assessment_series_id' => $request->assessment_series_id,
            'series_type' => $request->series_type,
        ])->first();

        if (!$mainResponse) {
            return response()->json(data_res(404, 'Assessment response not found'), 404);
        }

        // ✅ Step 4: Fetch category/subcategory responses
        $categoryResponsesQuery = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesCategoryResponse::where([
            'assessment_series_response_id' => $mainResponse->id,
            'assessment_series_id' => $request->assessment_series_id,
        ]);

        if ($request->series_type === 'subject_specific') {
            $categoryResponsesQuery->where('category_id', $request->category_id)
                ->where('sub_category_id', $request->sub_category_id);
        }

        $categoryResponses = $categoryResponsesQuery->get();

        if ($categoryResponses->isEmpty()) {
            return response()->json(data_res(404, 'No section responses found'), 404);
        }

        $data = [];

        // ✅ Step 5: Build structured JSON
        foreach ($categoryResponses as $response) {
            // Safe decoding for both array or string
            $attemptedQuestions = is_string($response->attempted_question)
                ? json_decode($response->attempted_question, true)
                : (is_array($response->attempted_question) ? $response->attempted_question : []);

            $questionList = is_string($response->question_list)
                ? json_decode($response->question_list, true)
                : (is_array($response->question_list) ? $response->question_list : []);

            // Extract all question IDs
            $questionIds = [];
            foreach ($questionList as $list) {
                if (!empty($list['questions'])) {
                    foreach ($list['questions'] as $q) {
                        if (isset($q['id'])) {
                            $questionIds[] = $q['id'];
                        }
                    }
                }
            }

            if (empty($questionIds)) continue;

            // Fetch all questions with answers
            $questions = \App\Models\Quiz\QuestionBank::with(['answers:id,question_id,answer,is_correct'])
                ->whereIn('id', $questionIds)
                ->get();

            $categoryName = QuizCategory::find($response->category_id)->category_name ?? 'N/A';
            $subCategoryName = QuizSubCategory::find($response->sub_category_id)->sub_category_name ?? 'N/A';

            $sectionData = [
                'category_name' => $categoryName,
                'sub_category_name' => $subCategoryName,
                'questions' => [],
            ];

           foreach ($questions as $question) {
    $userAnswerId = $this->getUserAnswerId($attemptedQuestions, $question->id);
    $userAnswer = $this->getAnswerTextById($question->answers, $userAnswerId);
    $correctAnswer = $this->getCorrectAnswerText($question->answers);

    // ✅ Build options with accurate flags
    $options = [];
    foreach ($question->answers as $opt) {
        $options[] = [
            'id' => $opt->id,
            'answer' => $opt->answer,
            'is_correct' => (bool)$opt->is_correct,
            'user_attempted' => ($userAnswer && $opt->answer === $userAnswer), // true only if this option was chosen
            'user_correct' => ($opt->answer === $correctAnswer && $userAnswer === $correctAnswer), // true only if correct one selected
        ];
    }

    $sectionData['questions'][] = [
        'id' => $question->id,
        'question' => $question->question,
        'options' => $options,
    ];
}



            $data[] = $sectionData;
        }

        return response()->json(data_res(200, 'Assessment questions retrieved successfully', $data));

    } catch (\Exception $e) {
        \Log::error('Error in assessment_series_result_question: ' . $e->getMessage());
        return response()->json(data_res(500, 'Error occurred', ['error' => $e->getMessage()]), 500);
    }
}



private function getUserAnswerId($attemptedQuestions, $questionId)
{
    if (!is_array($attemptedQuestions)) return null;
    foreach ($attemptedQuestions as $attempt) {
        if (isset($attempt['question_id']) && $attempt['question_id'] == $questionId) {
            return $attempt['selected_answer'] ?? null;
        }
    }
    return null;
}

private function getAnswerTextById($quizAnswers, $answerId)
{
    foreach ($quizAnswers as $answer) {
        if ($answer->id == $answerId) {
            return $answer->answer;
        }
    }
    return null;
}

private function getCorrectAnswerText($quizAnswers)
{
    foreach ($quizAnswers as $answer) {
        if ($answer->is_correct) {
            return $answer->answer;
        }
    }
    return 'No correct answer available';
}


// public function assessment_series_result(Request $request)
// {
//     try {
//         $request->validate([
//             'assessment_series_id' => 'required|exists:wa_assessment_series,id',
//             'category_id' => 'nullable|exists:wa_assessment_series_categories,category_id',
//             'sub_category_id' => 'nullable|exists:wa_assessment_series_sub_categories,sub_category_id'
//         ]);

//         $userId = AuthUser()->id;

//         // ✅ Main response
//         $mainResponse = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesResponse::where('assessment_series_id', $request->assessment_series_id)
//             ->where('user_id', $userId)
//             ->latest()
//             ->first();

//         if (!$mainResponse) {
//             return response()->json(['status' => 404, 'message' => 'No assessment response found.']);
//         }

//         // ✅ Category responses
//         $categoryResponses = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesCategoryResponse::where('assessment_series_response_id', $mainResponse->id)
//             ->when($request->category_id, fn($q) => $q->where('category_id', $request->category_id))
//             ->when($request->sub_category_id, fn($q) => $q->where('sub_category_id', $request->sub_category_id))
//             ->get();

//         if ($categoryResponses->isEmpty()) {
//             return response()->json(['status' => 404, 'message' => 'No category responses found.']);
//         }

//         $totalQuestions = 0;
//         $attemptedQuestions = 0;
//         $trueAttempts = 0;
//         $incorrectAttempts = 0;

//         foreach ($categoryResponses as $response) {
//             $totalQuestions += (int)$response->total_questions;

//             $correctAnswers = is_array($response->correct_answers)
//                 ? $response->correct_answers
//                 : json_decode($response->correct_answers, true);

//             $attempted = is_array($response->attempted_question)
//                 ? $response->attempted_question
//                 : json_decode($response->attempted_question, true);

//             if (!empty($attempted)) {
//                 $attemptedQuestions += count($attempted);
//             }

//             // ✅ Evaluate correct/incorrect
//             foreach ($attempted ?? [] as $attempt) {
//                 $qid = $attempt['question_id'] ?? null;
//                 $selected = $attempt['selected_answer'] ?? null;
//                 $correct = collect($correctAnswers)->firstWhere('question_id', $qid)['correct_answer_id'] ?? null;

//                 if ($qid && $selected) {
//                     if ($selected == $correct) {
//                         $trueAttempts++;
//                     } else {
//                         $incorrectAttempts++;
//                     }
//                 }
//             }
//         }

//         $skippedQuestions = $totalQuestions - $attemptedQuestions;
//         $score = $trueAttempts;

//         // ✅ Time difference
//         $startTime = new \DateTime($categoryResponses->first()->start_time);
//         $endTime = new \DateTime($categoryResponses->first()->submission_time);
//         $interval = $startTime->diff($endTime);
//         $timeDifference = $interval->format('%H:%I:%S');

//         return response()->json([
//             'status' => 200,
//             'message' => 'Assessment result fetched successfully.',
//             'data' => [
//                 'total_questions' => $totalQuestions,
//                 'total_attempted' => $attemptedQuestions,
//                 'total_skipped' => $skippedQuestions,
//                 'true_attempts' => $trueAttempts,
//                 'incorrect_attempts' => $incorrectAttempts,
//                 'timeDifference' => $timeDifference,
//                 'score' => $score,
//                 'created_at' => $mainResponse->created_at,
//             ]
//         ]);

//     } catch (\Exception $e) {
//         return response()->json([
//             'status' => 500,
//             'message' => 'Error fetching assessment result.',
//             'error' => $e->getMessage()
//         ]);
//     }
// }

public function assessment_series_result(Request $request)
{
    try {
      

        // ✅ Advanced validation (handles both types)
        $rules = [
            'assessment_series_id' => 'required|exists:wa_assessment_series,id',
            'series_type' => 'required|in:subject_specific,full_test',
        ];

        if ($request->series_type === 'subject_specific') {
            $rules['category_id'] = [
                'required',
                'integer',
                Rule::exists('wa_assessment_series_categories', 'category_id')
                    ->where(fn($q) => $q->where('assessment_series_id', $request->assessment_series_id)),
            ];

            $rules['sub_category_id'] = [
                'required',
                'integer',
                Rule::exists('wa_assessment_series_sub_categories', 'sub_category_id')
                    ->whereIn('assessment_series_category_id', function ($query) use ($request) {
                        $query->select('id')
                            ->from('wa_assessment_series_categories')
                            ->where('assessment_series_id', $request->assessment_series_id)
                            ->where('category_id', $request->category_id);
                    }),
            ];
        }

        // ✅ Run the validator
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(
                data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                201
            );
        }

        $userId = AuthUser()->id;

        // ✅ Fetch assessment series
        $assessmentSeries = \App\Models\Quiz\AssessmentSeries\AssessmentSeries::with([
            'categories.category',
            'categories.subCategories.subCategory'
        ])->find($request->assessment_series_id);

        if (!$assessmentSeries) {
            return response()->json(['status' => 404, 'message' => 'Assessment series not found.']);
        }

        // ✅ SUBJECT SPECIFIC
        if ($request->series_type === 'subject_specific') {
            return $this->subjectSpecificResult($request, $userId);
        }

        // ✅ FULL TEST
        $mainResponse = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesResponse::where('assessment_series_id', $request->assessment_series_id)
            ->where('user_id', $userId)
            ->where('series_type', $request->series_type)
            ->latest()
            ->first();

        if (!$mainResponse) {
            return response()->json(['status' => 404, 'message' => 'No assessment response found.']);
        }

        $categories = $assessmentSeries->categories ?? collect();
        $allCategorySubcats = [];

        foreach ($categories as $cat) {
            foreach ($cat->subCategories ?? [] as $sub) {
                $allCategorySubcats[] = [
                    'category_id' => $cat->category_id,
                    'category_name' => optional($cat->category)->category_name ?? '',
                    'sub_category_id' => $sub->sub_category_id,
                    'sub_category_name' => optional($sub->subCategory)->sub_category_name ?? ''
                ];
            }
        }

        if (empty($allCategorySubcats)) {
            return response()->json(['status' => 404, 'message' => 'No categories or subcategories found for this assessment.']);
        }

        $categoryResults = [];
        $attemptedSections = 0;

        foreach ($allCategorySubcats as $pair) {
            $categoryResponse = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesCategoryResponse::where('assessment_series_response_id', $mainResponse->id)
                ->where('assessment_series_id', $request->assessment_series_id)
                ->where('category_id', $pair['category_id'])
                ->where('sub_category_id', $pair['sub_category_id'])
                ->first();

            if (!$categoryResponse) {
                continue;
            }

            $attemptedSections++;

            $correctAnswers = is_array($categoryResponse->correct_answers)
                ? $categoryResponse->correct_answers
                : json_decode($categoryResponse->correct_answers, true);

            $attempted = is_array($categoryResponse->attempted_question)
                ? $categoryResponse->attempted_question
                : json_decode($categoryResponse->attempted_question, true);

            $totalQuestions = (int)$categoryResponse->total_questions;
            $attemptedQuestions = !empty($attempted) ? count($attempted) : 0;
            $trueAttempts = 0;
            $incorrectAttempts = 0;

            foreach ($attempted ?? [] as $attempt) {
                $qid = $attempt['question_id'] ?? null;
                $selected = $attempt['selected_answer'] ?? null;
                $correct = collect($correctAnswers)->firstWhere('question_id', $qid)['correct_answer_id'] ?? null;

                if ($qid && $selected) {
                    if ($selected == $correct) {
                        $trueAttempts++;
                    } else {
                        $incorrectAttempts++;
                    }
                }
            }

            $skippedQuestions = $totalQuestions - $attemptedQuestions;
            $score = $trueAttempts;

            $startTime = new \DateTime($categoryResponse->start_time);
            $endTime = new \DateTime($categoryResponse->submission_time);
            $interval = $startTime->diff($endTime);
            $timeDifference = $interval->format('%H:%I:%S');

            $categoryResults[] = [
                'category_id' => $pair['category_id'],
                'category_name' => $pair['category_name'],
                'sub_category_id' => $pair['sub_category_id'],
                'sub_category_name' => $pair['sub_category_name'],
                'total_questions' => $totalQuestions,
                'total_attempted' => $attemptedQuestions,
                'total_skipped' => $skippedQuestions,
                'true_attempts' => $trueAttempts,
                'incorrect_attempts' => $incorrectAttempts,
                'timeDifference' => $timeDifference,
                'score' => $score,
                'created_at' => $categoryResponse->created_at,
            ];
        }

        $totalSections = count($allCategorySubcats);

        if ($attemptedSections < $totalSections) {
            return response()->json([
                'status' => 200,
                'message' => 'You have not attempted all sections yet.',
                'data' => [
                    'attempted_sections' => $attemptedSections,
                    'total_sections' => $totalSections,
                    'completed' => false,
                    'results' => $categoryResults
                ]
            ]);
        }

        return response()->json([
            'status' => 200,
            'message' => 'Full test result fetched successfully.',
            'data' => [
                'attempted_sections' => $attemptedSections,
                'total_sections' => $totalSections,
                'completed' => true,
                'results' => $categoryResults
            ]
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'status' => 500,
            'message' => 'Error fetching assessment result.',
            'error' => $e->getMessage()
        ]);
    }
}

/**
 * ✅ Handles subject-specific result (original logic)
 */
private function subjectSpecificResult($request, $userId)
{
    $mainResponse = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesResponse::where('assessment_series_id', $request->assessment_series_id)
        ->where('user_id', $userId)
        ->latest()
        ->first();

    if (!$mainResponse) {
        return response()->json(['status' => 404, 'message' => 'No assessment response found.']);
    }

    $categoryResponses = \App\Models\Quiz\AssessmentSeries\AssessmentSeriesCategoryResponse::where('assessment_series_response_id', $mainResponse->id)
        ->when($request->category_id, fn($q) => $q->where('category_id', $request->category_id))
        ->when($request->sub_category_id, fn($q) => $q->where('sub_category_id', $request->sub_category_id))
        ->get();

    if ($categoryResponses->isEmpty()) {
        return response()->json(['status' => 404, 'message' => 'No category responses found.']);
    }

    $totalQuestions = 0;
    $attemptedQuestions = 0;
    $trueAttempts = 0;
    $incorrectAttempts = 0;

    foreach ($categoryResponses as $response) {
        $totalQuestions += (int)$response->total_questions;

        $correctAnswers = is_array($response->correct_answers)
            ? $response->correct_answers
            : json_decode($response->correct_answers, true);

        $attempted = is_array($response->attempted_question)
            ? $response->attempted_question
            : json_decode($response->attempted_question, true);

        if (!empty($attempted)) {
            $attemptedQuestions += count($attempted);
        }

        foreach ($attempted ?? [] as $attempt) {
            $qid = $attempt['question_id'] ?? null;
            $selected = $attempt['selected_answer'] ?? null;
            $correct = collect($correctAnswers)->firstWhere('question_id', $qid)['correct_answer_id'] ?? null;

            if ($qid && $selected) {
                if ($selected == $correct) {
                    $trueAttempts++;
                } else {
                    $incorrectAttempts++;
                }
            }
        }
    }

    $skippedQuestions = $totalQuestions - $attemptedQuestions;
    $score = $trueAttempts;

    $startTime = new \DateTime($categoryResponses->first()->start_time);
    $endTime = new \DateTime($categoryResponses->first()->submission_time);
    $interval = $startTime->diff($endTime);
    $timeDifference = $interval->format('%H:%I:%S');

    // ✅ Get category & subcategory names
    $category = \App\Models\Quiz\QuizCategory::find($request->category_id);
    $subCategory = \App\Models\Quiz\QuizSubCategory::find($request->sub_category_id);

    return response()->json([
        'status' => 200,
        'message' => 'Assessment result fetched successfully.',
        'data' => [
            'category_id' => $request->category_id,
            'category_name' => optional($category)->category_name ?? '',
            'sub_category_id' => $request->sub_category_id,
            'sub_category_name' => optional($subCategory)->sub_category_name ?? '',
            'total_questions' => $totalQuestions,
            'total_attempted' => $attemptedQuestions,
            'total_skipped' => $skippedQuestions,
            'true_attempts' => $trueAttempts,
            'incorrect_attempts' => $incorrectAttempts,
            'timeDifference' => $timeDifference,
            'score' => $score,
            'created_at' => $mainResponse->created_at,
        ]
    ]);
}



   
}
