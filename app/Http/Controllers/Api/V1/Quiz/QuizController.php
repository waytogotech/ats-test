<?php

namespace App\Http\Controllers\Api\V1\Quiz;

use Exception;
use Carbon\Carbon;
use App\Models\User;
use App\Models\Quiz\Quiz;
use App\Models\User\Blog;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Mail\Common\QuizResult;
use App\Models\Quiz\QuizJobTagged;
use App\Models\Quiz\QuizCategory;
use App\Models\Recruiter\RecruiterCompanyDetail;
use App\Models\Job\JobBasicDetail;
use App\Models\Quiz\QuizAnswer;
use App\Models\Quiz\QuizQuestion;
use App\Models\Quiz\QuizWishlist;
use App\Models\Recruiter\Recruiter;
use App\Models\Quiz\QuizPendingList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\Quiz\QuizSubCategory;
use Illuminate\Support\Facades\Mail;
use App\Models\Quiz\QuizFormResponse;
use App\Models\Quiz\QuizUserResponse;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Imports\QuizQuestionsImport;
use App\Models\Job\JobApplication;

use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Validators\ValidationException;



class QuizController extends Controller
{
   public function quiz_list()
{
    try {
        // ✅ Define cache key for the quiz list
        $cacheKey = 'quiz_list';
        $cacheTTL = 3600; // 1 hour in seconds

        $responseData = Cache::remember($cacheKey, $cacheTTL, function () {
            // Calculate total active quizzes (all_assessment)
            $all_assessment = Cache::remember('quiz_list_total_assessment', 3600, function () {
                return Quiz::where('status_id', 125)
                    ->withCount(['quiz_question' => function ($query) {
                        $query->where('status_id', 125);
                    }])
                    ->having('quiz_question_count', '>', 0)
                    ->count();
            });

            $quiz_category = QuizCategory::with([
                'quiz' => function ($query) {
                    $query->select('id', 'category_id', 'sub_category_id', 'status_id','category_type')
                        ->where('status_id', 125)
                        ->where('category_type', 1)
                        ->withCount(['quiz_question' => function ($subQuery) {
                            $subQuery->where('status_id', 125);
                        }])
                        ->having('quiz_question_count', '>', 0); // Only include quizzes with active questions
                },
                'quizSubCategory:id,category_id,sub_category_name,slug'
            ])
                ->select('id', 'category_name', 'slug')
                ->where('status_id', '125')
                ->get();

            // Filter the categories that have quizzes with status_id = 125 and quiz_question_count > 0
            $filtered_categories = $quiz_category->filter(function ($category) {
                return $category->quiz->count() > 0; // Keep only categories with quizzes
            });

            // Format the filtered categories to match the required response structure
            $filtered_categories = $filtered_categories->map(function ($category) {
                // Get only the subcategories that are associated with quizzes where status_id = 125 and quiz_question_count > 0
                $filtered_subcategories = $category->quizSubCategory->filter(function ($subCategory) use ($category) {
                    return $category->quiz->where('sub_category_id', $subCategory->id)->count() > 0;
                });

                // Format the category with its filtered subcategories
                return [
                    'id' => $category->id,
                    'category_name' => $category->category_name,
                    'total_assessment' => $category->quiz->count(), // Count of quizzes with status_id = 125 and quiz_question_count > 0
                    'slug' => $category->slug,
                    'sub_categories' => $filtered_subcategories->map(function ($subCategory) use ($category) {
                        // Calculate total_assessment for subcategory
                        $subCategoryQuizCount = $category->quiz->where('sub_category_id', $subCategory->id)->count();
                        return [
                            'id' => $subCategory->id,
                            'sub_category_name' => $subCategory->sub_category_name,
                            'slug' => $subCategory->slug,
                            'total_assessment' => $subCategoryQuizCount
                        ];
                    })->toArray()
                ];
            });

            return [
                'total_assessment' => $all_assessment,
                'categories' => $filtered_categories->values()->toArray()
            ];
        });

        // Return the formatted response
        return response()->json([
            'status' => 200,
            'message' => Config::get('api_messages.quiz_category_added'),
            'data' => $responseData
        ], 200);
    } catch (Exception $e) {
        Log::error('An exception occurred while adding quiz category details: ' . $e->getMessage());
        return response()->json([
            'status' => 500,
            'message' => Config::get('api_messages.went_wrong'),
            'data' => ''
        ], 500);
    }
}


    // public function quiz_list_bycategory(Request $request)
    // {
    //     try {
    //         $isAllAssessment = $request->slug === 'all_assessment';


    //         if (!$isAllAssessment) {
    //             $validator = Validator::make($request->all(), [
    //                 'slug' => 'required|string|exists:wa_quiz_categories,slug',
    //                 'sub_category_slug' => 'nullable|string|exists:wa_quiz_sub_categories,slug',
    //             ]);

    //             if ($validator->fails()) {
    //                 return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
    //             }

    //             if ($request->sub_category_slug) {
    //                 $quiz_sub_category = QuizSubCategory::select('id', 'sub_category_name', 'slug')
    //                     ->where('slug', $request->sub_category_slug)
    //                     ->first();

    //                 if ($quiz_sub_category) {
    //                     $exitQuiz = Quiz::where(['sub_category_id' => $quiz_sub_category->id, 'status_id' => 125])
    //                         ->withCount(['quiz_question' => function ($query) {
    //                             $query->where('status_id', 125);
    //                         }])
    //                         ->having('quiz_question_count', '>', 0)
    //                         ->first();
    //                     if (!$exitQuiz) {
    //                         return response()->json(data_res(201, 'No Active Quiz with this sub category', []), 201);
    //                     }
    //                 }
    //             }
    //         }

    //         $quizQuery = Quiz::with([
    //             'category:id,category_name,slug',
    //             'quizSubCategory:id,sub_category_name,category_id',
    //         ])
    //             ->select(
    //                 'id',
    //                 'category_id',
    //                 'sub_category_id',
    //                 'assessment_sub_category_other_name',
    //                 'name',
    //                 'slug',
    //                 'about',
    //                 'image',
    //                 'duration',
    //                 'priority',
    //                 'status_id',
    //                 'login_required',
    //                 'premium_status',
    //                 'amount',
    //                 'discounted_price',
    //                 'reattempt_after',
    //                 'difficulty_level',
    //                 'create_by_id',
    //                 'question_to_attempt',
    //                 'user_view_answers',
    //                 'can_company_tag',
    //                 'quiz_keywords',
    //                 'created_at',
    //                 'job_id'
    //             )
    //             ->withCount([
    //                 'quiz_question as quiz_question_count' => function ($query) {
    //                     $query->where('status_id', 125);
    //                 }
    //             ])
    //             ->when(is_null($request->job_id), function ($query) {
    //                 return $query->where('status_id', 125)
    //                     ->having('quiz_question_count', '>', 0);
    //             })
    //              ->when($request->job_id && $request->author_id, function ($query) use ($request) {
    //                     return $query->where('job_id', $request->job_id)
    //                                  ->where('create_by_id', $request->author_id);
    //                 })

    //            ->when(is_null($request->author_id) && $request->job_id, function ($query) use ($request) {
    //             $taggedQuizIds = QuizJobTagged::query()
    //                 ->where('job_id', $request->job_id)
    //                 ->when($request->stage, function ($subQuery) use ($request) {
    //                     $subQuery->where('stage', $request->stage);
    //                 })
    //                 ->pluck('quiz_id');

    //             return $query->whereIn('id', $taggedQuizIds);
    //         })

    //             ->orderByDesc('created_at');

    //         // Filter by category/sub-category if needed
    //         if (!$isAllAssessment) {
    //             $quiz_category = QuizCategory::select('id', 'category_name', 'slug')
    //                 ->where('slug', $request->slug)
    //                 ->first();

    //             if ($quiz_category) {
    //                 $quizQuery->where('category_id', $quiz_category->id);
    //             }


    //             if ($request->sub_category_slug) {
    //                 $quiz_sub_category = QuizSubCategory::where('slug', $request->sub_category_slug)->first();
    //                 if ($quiz_sub_category) {
    //                     $quizQuery->where('sub_category_id', $quiz_sub_category->id);
    //                 }
    //             }
    //         }
    //         if ($request->job_id) {
    //             $quizQuery->where('job_id', $request->job_id);
    //         }

    //         // Fetch paginated data
    //         $total_assessment = $quizQuery->count();
    //         $quiz_list = $quizQuery->paginate(9);
    //         $total_assessment = $quiz_list->total(); // More accurate than count()

    //         // Add `isTagged` flag
    //         $quiz_list->getCollection()->transform(function ($quiz) use ($request) {

    //           $quiz->isTagged = false;
    //         $quiz->isOwnTaggedQuiz = false;

    //         if ($request->job_id) {
    //             $jobDetails = JobBasicDetail::where('id', $request->job_id)->select('id', 'recruiter_id')->first();
    //             if ($jobDetails) {
    //                 // Check if the quiz is created by the job's recruiter
    //                 $isOwnQuiz = $quiz->create_by_id == $jobDetails->recruiter_id && $quiz->job_id == $request->job_id;

    //                 if ($request->stage) {
    //                     $tagged = QuizJobTagged::where('quiz_id', $quiz->id)
    //                         ->where('job_id', $request->job_id)
    //                         ->where('stage', $request->stage)
    //                         ->select('stage')
    //                         ->first();

    //                     if ($tagged) {
    //                         $quiz->isTagged = !$isOwnQuiz; // isTagged is false if quiz is created by job's recruiter
    //                         $quiz->isOwnTaggedQuiz = $isOwnQuiz;
    //                         $quiz->stage = $tagged->stage;
    //                     } else {
    //                         $quiz->stage = null;
    //                     }
    //                 } elseif ($request->author_id) {
    //                     $tagged = Quiz::where('id', $quiz->id)
    //                         ->where('job_id', $request->job_id)
    //                         ->where('create_by_id', $request->author_id)
    //                         ->first();

    //                     if ($tagged) {
    //                         $quiz->isTagged = !$isOwnQuiz;
    //                         $quiz->isOwnTaggedQuiz = $isOwnQuiz;
    //                         $quiz->stage = $tagged->stage ?? null;
    //                     } else {
    //                         $quiz->stage = null;
    //                     }
    //                 } else {
    //                     $tagged = QuizJobTagged::where('quiz_id', $quiz->id)
    //                         ->where('job_id', $request->job_id)
    //                         ->select('stage')
    //                         ->first();

    //                     if ($tagged) {
    //                         $quiz->isTagged = !$isOwnQuiz;
    //                         $quiz->isOwnTaggedQuiz = $isOwnQuiz;
    //                         $quiz->stage = $tagged->stage;
    //                     } else {
    //                         $quiz->stage = null;
    //                     }
    //                 }
    //             }
    //         } else {
    //             // Check if quiz is tagged to any job other than its own job_id
    //             $tagged = QuizJobTagged::where('quiz_id', $quiz->id)
    //                 ->where('job_id', '!=', $quiz->job_id)
    //                 ->exists();
    //             $quiz->isTagged = $tagged;
    //             $quiz->stage = null;
    //         }

    //             return $quiz;
    //         });

    //         $quiz_list->getCollection()->transform(function ($quiz) {
    //             $quiz->sub_category_name = $quiz->quizSubCategory->sub_category_name ?? null;
    //             unset($quiz->quizSubCategory); // Remove the full relation object
    //             return $quiz;
    //         });
    //         $quiz_list->setCollection($quiz_list->getCollection()->shuffle());
    //         $quiz_list->withPath($request->url()); // Ensure correct base URL
    //         $quiz_list->appends($request->query()); // Preserve query parameters

    //         // Customize pagination links (adapted from index function)
    //         $currentPage = $quiz_list->currentPage();
    //         $lastPage = $quiz_list->lastPage();

    //         $paginationLinks = [];
    //         $paginationLinks[] = [
    //             'url' => $quiz_list->previousPageUrl(),
    //             'label' => '« Previous',
    //             'active' => false
    //         ];
    //         for ($i = 1; $i <= $lastPage; $i++) {
    //             if ($i == $currentPage) {
    //                 $paginationLinks[] = [
    //                     'url' => null,
    //                     'label' => (string) $i,
    //                     'active' => true
    //                 ];
    //             } elseif ($i == 1 || $i == $lastPage || ($i >= $currentPage - 2 && $i <= $currentPage + 2)) {
    //                 $paginationLinks[] = [
    //                     'url' => $quiz_list->url($i),
    //                     'label' => (string) $i,
    //                     'active' => false
    //                 ];
    //             } elseif ($i == $currentPage - 3 || $i == $currentPage + 3) {
    //                 $paginationLinks[] = [
    //                     'url' => null,
    //                     'label' => '...',
    //                     'active' => false
    //                 ];
    //             }
    //         }
    //         $paginationLinks[] = [
    //             'url' => $quiz_list->nextPageUrl(),
    //             'label' => 'Next »',
    //             'active' => false
    //         ];

    //         // Fetch creator information (User or Recruiter) for all quizzes
    //         $creatorIds = $quiz_list->pluck('create_by_id')->unique()->toArray();
    //         $users = User::whereIn('id', $creatorIds)
    //             ->select('id', 'first_name', 'middle_name', 'last_name')
    //             ->get()
    //             ->keyBy('id');
    //         $recruiters = Recruiter::whereIn('id', $creatorIds)->with('professionalDetails:id,recruiter_id,profile_image', 'companyDetails:id,recruiter_id,company_id,company_name,company_logo')
    //             ->select('id', 'first_name', 'middle_name', 'last_name')
    //             ->get()
    //             ->keyBy('id');

    //         // Post-process quiz_question_count and add createdByInfo
    //         $quiz_list->getCollection()->transform(function ($quiz) use ($users, $recruiters) {
    //             if ($quiz->question_to_attempt !== null && $quiz->question_to_attempt > 0) {
    //                 $quiz->quiz_question_count = min($quiz->quiz_question_count, $quiz->question_to_attempt);
    //             }

    //             // Add createdByInfo
    //             $creator = $users->get($quiz->create_by_id) ?? $recruiters->get($quiz->create_by_id);
    //             if ($creator) {
    //                 $quiz->createdByInfo = $creator;
    //                 if ($creator instanceof User && $creator->userImage && $creator->userImage->image) {
    //                     $quiz->createdByInfo->image = base_path_subdomain($creator->userImage->image);
    //                     unset($quiz->createdByInfo->userImage); // Remove userImage to avoid redundancy
    //                 } elseif ($creator instanceof Recruiter && $creator->image) {
    //                     $quiz->createdByInfo->image = base_path_subdomain($creator->image);
    //                 } else {
    //                     $quiz->createdByInfo->image = null;
    //                 }
    //             } else {
    //                 $quiz->createdByInfo = (object) ['image' => null];
    //             }

    //             return $quiz;
    //         });

    //         $userId = AuthUser() ? AuthUser()->id : null;
    //         if ($userId) {
    //             $quizIds = $quiz_list->pluck('id')->toArray();
    //             foreach ($quizIds as $quizId) {
    //                 $quizPendinglist = QuizPendingList::where(['quiz_id' => $quizId, 'user_id' => $userId])->first();
    //                 if (!$quizPendinglist) {
    //                     QuizPendingList::create([
    //                         'quiz_id' => $quizId,
    //                         'user_id' => $userId
    //                     ]);
    //                 }
    //             }
    //         }

    //         // Post-process quiz_question_count, createdByInfo, and add questions
    //         $quiz_list->getCollection()->transform(function ($quiz) use ($users, $recruiters, $userId) {
    //             if ($quiz->question_to_attempt !== null && $quiz->question_to_attempt > 0) {
    //                 $quiz->quiz_question_count = min($quiz->quiz_question_count, $quiz->question_to_attempt);
    //             }

    //             // Add createdByInfo
    //             $creator = $users->get($quiz->create_by_id) ?? $recruiters->get($quiz->create_by_id);
    //             if ($creator) {
    //                 $quiz->createdByInfo = $creator;
    //                 if ($creator instanceof User && $creator->userImage && $creator->userImage->image) {
    //                     $quiz->createdByInfo->image = base_path_subdomain($creator->userImage->image);
    //                     unset($quiz->createdByInfo->userImage);
    //                 } elseif ($creator instanceof Recruiter && $creator->image) {
    //                     $quiz->createdByInfo->image = base_path_subdomain($creator->image);
    //                 } else {
    //                     $quiz->createdByInfo->image = null;
    //                 }
    //             } else {
    //                 $quiz->createdByInfo = (object) ['image' => null];
    //             }

    //             // Add questions and answers if user is authenticated
    //             $quiz->questions = collect([]);
    //             // if ($userId) {
    //             $questionLimit = $quiz->question_to_attempt ?? PHP_INT_MAX;
    //             $quiz_questions = QuizQuestion::with('quizAnswer:id,question_id,answer,is_correct')
    //                 ->where(['quiz_id' => $quiz->id, 'status_id' => 125])
    //                 ->select('id', 'quiz_id', 'question', 'priority', 'status_id')
    //                 ->inRandomOrder()
    //                 ->take($questionLimit)
    //                 ->get()
    //                 ->shuffle();

    //             $quiz->questions = $quiz_questions->map(function ($question) {
    //                 return [
    //                     'id' => $question->id,
    //                     'question' => $question->question,
    //                     'answers' => $question->quizAnswer->map(function ($answer) {
    //                         return [
    //                             'id' => $answer->id,
    //                             'answer' => $answer->answer,
    //                             'is_correct' => $answer->is_correct,
    //                         ];
    //                     })->toArray(),
    //                 ];
    //             })->toArray();
    //             // }

    //             return $quiz;
    //         });

    //         $quizIds = $quiz_list->pluck('id')->toArray();

    //         $attemptedQuizzes = [];
    //         $attemptCount = [];

    //         if ($userId) {
    //             $attemptedData = QuizUserResponse::whereIn('quiz_id', $quizIds)
    //                 ->where('user_id', $userId)
    //                 ->select('quiz_id', \DB::raw('COUNT(*) as attempt_count'))
    //                 ->groupBy('quiz_id')
    //                 ->get();

    //             foreach ($attemptedData as $attempt) {
    //                 $attemptedQuizzes[] = $attempt->quiz_id;
    //                 $attemptCount[$attempt->quiz_id] = $attempt->attempt_count;
    //             }
    //         }

    //         $quiz_list->getCollection()->transform(function ($quiz) use ($userId, $attemptedQuizzes, $attemptCount) {
    //             if (!$userId) {
    //                 $quiz->quiz_attempted = false;
    //                 $quiz->days_left = 0;
    //                 $quiz->attempt_count = 0;
    //                 return $quiz;
    //             }

    //             if (in_array($quiz->id, $attemptedQuizzes)) {
    //                 if ($quiz->reattempt_after == 0) {
    //                     $quiz->quiz_attempted = true;
    //                     $quiz->days_left = 0;
    //                 } else {
    //                     $latestAttempt = QuizUserResponse::where('user_id', $userId)
    //                         ->where('quiz_id', $quiz->id)
    //                         ->latest('created_at')
    //                         ->first();

    //                     if ($latestAttempt) {
    //                         $allowedDate = Carbon::parse($latestAttempt->created_at)->addDays($quiz->reattempt_after);
    //                         $quiz->quiz_attempted = now()->lessThan($allowedDate);
    //                         $quiz->days_left = now()->lessThan($allowedDate) ? now()->diffInDays($allowedDate) : 0;
    //                     } else {
    //                         $quiz->quiz_attempted = false;
    //                         $quiz->days_left = 0;
    //                     }
    //                 }

    //                 $quiz->attempt_count = $attemptCount[$quiz->id] ?? 0;
    //             } else {
    //                 $quiz->quiz_attempted = false;
    //                 $quiz->days_left = 0;
    //                 $quiz->attempt_count = 0;
    //             }

    //             return $quiz;
    //         });

    //         // Return response with data and links, matching index function
    //         if ($quiz_list->isEmpty()) {
    //             return response()->json(data_res(201, Config::get('api_messages.quiz_list_not_found'), []), 201);
    //         }

    //         return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), [
    //             'data' => $quiz_list->items(),
    //             'links' => $paginationLinks,
    //             'total_assessment' => $total_assessment
    //         ]), 200);
    //     } catch (Exception $e) {
    //         Log::error('An exception occurred while fetching quiz list: ' . $e->getMessage());
    //         return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
    //     }
    // }

    public function quiz_list_bycategory(Request $request)
    {
        try {
            $isAllAssessment = $request->slug === 'all_assessment';

            if (!$isAllAssessment) {
                $validator = Validator::make($request->all(), [
                    'slug' => 'required|string|exists:wa_quiz_categories,slug',
                    'sub_category_slug' => 'nullable|string|exists:wa_quiz_sub_categories,slug',
                ]);

                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }

                if ($request->sub_category_slug) {
                    $quiz_sub_category = QuizSubCategory::select('id', 'sub_category_name', 'slug')
                        ->where('slug', $request->sub_category_slug)
                        ->first();

                    if ($quiz_sub_category) {
                        $exitQuiz = Quiz::where(['sub_category_id' => $quiz_sub_category->id, 'status_id' => 125])
                            ->withCount(['quiz_question' => function ($query) {
                                $query->where('status_id', 125);
                            }])
                            ->having('quiz_question_count', '>', 0)
                            ->first();
                        if (!$exitQuiz) {
                            return response()->json(data_res(201, 'No Active Quiz with this sub category', []), 201);
                        }
                    }
                }
            }

            $quizQuery = Quiz::with([
                'category:id,category_name,slug',
                'quizSubCategory:id,sub_category_name,category_id',
            ])
                ->select(
                    'id',
                    'category_id',
                    'sub_category_id',
                    'assessment_sub_category_other_name',
                    'name',
                    'slug',
                    'about',
                    'image',
                    'duration',
                    'priority',
                    'status_id',
                    'login_required',
                    'premium_status',
                    'amount',
                    'discounted_price',
                    'reattempt_after',
                    'difficulty_level',
                    'create_by_id',
                    'question_to_attempt',
                    'user_view_answers',
                    'can_company_tag',
                    'quiz_keywords',
                    'created_at',
                    'job_id'
                )
                ->withCount([
                    'quiz_question as quiz_question_count' => function ($query) {
                        $query->where('status_id', 125);
                    }
                ])
                ->when(is_null($request->job_id), function ($query) {
                    return $query->where('status_id', 125)
                        ->having('quiz_question_count', '>', 0);
                })
                ->when($request->job_id && $request->author_id, function ($query) use ($request) {
                    return $query->where('job_id', $request->job_id)
                        ->where('create_by_id', $request->author_id);
                })

                ->when(is_null($request->author_id) && $request->job_id, function ($query) use ($request) {
                    $taggedQuizIds = QuizJobTagged::query()
                        ->where('job_id', $request->job_id)
                        ->when($request->stage, function ($subQuery) use ($request) {
                            $subQuery->where('stage', $request->stage);
                        })
                        ->pluck('quiz_id');

                    return $query->whereIn('id', $taggedQuizIds);
                })


                ->orderByDesc('created_at');

            // Optional: Filter by category/sub-category
            if (!$isAllAssessment) {
                $quiz_category = QuizCategory::select('id','category_type')->where('category_type', 1)->where('slug', $request->slug)->first();
                if ($quiz_category) {
                    $quizQuery->where('category_id', $quiz_category->id);
                }

                if ($request->sub_category_slug) {
                    $quiz_sub_category = QuizSubCategory::select('id')->where('slug', $request->sub_category_slug)->first();
                    if ($quiz_sub_category) {
                        $quizQuery->where('sub_category_id', $quiz_sub_category->id);
                    }
                }
            }

            // Fetch paginated result
            $quiz_list = $quizQuery->paginate(9);
            $total_assessment = $quiz_list->total(); // More accurate than count()

            // Add `isTagged` flag
            $quiz_list->getCollection()->transform(function ($quiz) use ($request) {

                $quiz->isTagged = false;
                $quiz->isOwnTaggedQuiz = false;

                if ($request->job_id) {
                    $jobDetails = JobBasicDetail::where('id', $request->job_id)->select('id', 'recruiter_id')->first();
                    if ($jobDetails) {
                        // Check if the quiz is created by the job's recruiter
                        $isOwnQuiz = $quiz->create_by_id == $jobDetails->recruiter_id && $quiz->job_id == $request->job_id;

                        if ($request->stage) {
                            $tagged = QuizJobTagged::where('quiz_id', $quiz->id)
                                ->where('job_id', $request->job_id)
                                ->where('stage', $request->stage)
                                ->select('stage')
                                ->first();

                            if ($tagged) {
                                $quiz->isTagged = !$isOwnQuiz; // isTagged is false if quiz is created by job's recruiter
                                $quiz->isOwnTaggedQuiz = $isOwnQuiz;
                                $quiz->stage = $tagged->stage;
                            } else {
                                $quiz->stage = null;
                            }
                        } elseif ($request->author_id) {
                            $tagged = Quiz::where('id', $quiz->id)
                                ->where('job_id', $request->job_id)
                                ->where('create_by_id', $request->author_id)
                                ->first();

                            if ($tagged) {
                                $quiz->isTagged = !$isOwnQuiz;
                                $quiz->isOwnTaggedQuiz = $isOwnQuiz;
                                $quiz->stage = $tagged->stage ?? null;
                            } else {
                                $quiz->stage = null;
                            }
                        } else {
                            $tagged = QuizJobTagged::where('quiz_id', $quiz->id)
                                ->where('job_id', $request->job_id)
                                ->select('stage')
                                ->first();

                            if ($tagged) {
                                $quiz->isTagged = !$isOwnQuiz;
                                $quiz->isOwnTaggedQuiz = $isOwnQuiz;
                                $quiz->stage = $tagged->stage;
                            } else {
                                $quiz->stage = null;
                            }
                        }
                    }
                } else {
                    // Check if quiz is tagged to any job other than its own job_id
                    $tagged = QuizJobTagged::where('quiz_id', $quiz->id)
                        ->where('job_id', '!=', $quiz->job_id)
                        ->exists();
                    $quiz->isTagged = $tagged;
                    $quiz->stage = null;
                }

                return $quiz;
            });

            $quiz_list->getCollection()->transform(function ($quiz) {
                $quiz->sub_category_name = $quiz->quizSubCategory->sub_category_name ?? null;
                unset($quiz->quizSubCategory); // Remove the full relation object
                return $quiz;
            });

            $quiz_list->setCollection($quiz_list->getCollection()->shuffle());
            $quiz_list->withPath($request->url());
            $quiz_list->appends($request->query());

            // Customize pagination links
            $currentPage = $quiz_list->currentPage();
            $lastPage = $quiz_list->lastPage();

            $paginationLinks = [];
            $paginationLinks[] = [
                'url' => $quiz_list->previousPageUrl(),
                'label' => '« Previous',
                'active' => false
            ];
            for ($i = 1; $i <= $lastPage; $i++) {
                if ($i == $currentPage) {
                    $paginationLinks[] = [
                        'url' => null,
                        'label' => (string) $i,
                        'active' => true
                    ];
                } elseif ($i == 1 || $i == $lastPage || ($i >= $currentPage - 2 && $i <= $currentPage + 2)) {
                    $paginationLinks[] = [
                        'url' => $quiz_list->url($i),
                        'label' => (string) $i,
                        'active' => false
                    ];
                } elseif ($i == $currentPage - 3 || $i == $currentPage + 3) {
                    $paginationLinks[] = [
                        'url' => null,
                        'label' => '...',
                        'active' => false
                    ];
                }
            }
            $paginationLinks[] = [
                'url' => $quiz_list->nextPageUrl(),
                'label' => 'Next »',
                'active' => false
            ];

            // Fetch creator information
            $creatorIds = $quiz_list->pluck('create_by_id')->unique()->toArray();
            $users = User::whereIn('id', $creatorIds)
                ->select('id', 'first_name', 'middle_name', 'last_name')
                ->get()
                ->keyBy('id');
            $recruiters = Recruiter::whereIn('id', $creatorIds)->with('professionalDetails:id,recruiter_id,profile_image', 'companyDetails:id,recruiter_id,company_id,company_name,company_logo')
                ->select('id', 'first_name', 'middle_name', 'last_name')
                ->get()
                ->keyBy('id');
            $quiz_list->getCollection()->transform(function ($quiz) use ($users, $recruiters) {
                if ($quiz->question_to_attempt !== null && $quiz->question_to_attempt > 0) {
                    $quiz->quiz_question_count = min($quiz->quiz_question_count, $quiz->question_to_attempt);
                }

                // Add createdByInfo
                $creator = $users->get($quiz->create_by_id) ?? $recruiters->get($quiz->create_by_id);
                if ($creator) {
                    $quiz->createdByInfo = $creator;
                    if ($creator instanceof User && $creator->userImage && $creator->userImage->image) {
                        $quiz->createdByInfo->image = base_path_subdomain($creator->userImage->image);
                        unset($quiz->createdByInfo->userImage); // Remove userImage to avoid redundancy
                    } elseif ($creator instanceof Recruiter && $creator->image) {
                        $quiz->createdByInfo->image = base_path_subdomain($creator->image);
                    } else {
                        $quiz->createdByInfo->image = null;
                    }
                } else {
                    $quiz->createdByInfo = (object) ['image' => null];
                }

                return $quiz;
            });

            // Add questions and answers for authenticated users
            $userId = AuthUser() ? AuthUser()->id : null;
            if ($userId) {
                $quizIds = $quiz_list->pluck('id')->toArray();
                foreach ($quizIds as $quizId) {
                    $quizPendinglist = QuizPendingList::where(['quiz_id' => $quizId, 'user_id' => $userId])->first();
                    if (!$quizPendinglist) {
                        QuizPendingList::create([
                            'quiz_id' => $quizId,
                            'user_id' => $userId
                        ]);
                    }
                }
            }

            // Post-process quiz_question_count, createdByInfo, and add questions
            $quiz_list->getCollection()->transform(function ($quiz) use ($users, $recruiters, $userId) {
                if ($quiz->question_to_attempt !== null && $quiz->question_to_attempt > 0) {
                    $quiz->quiz_question_count = min($quiz->quiz_question_count, $quiz->question_to_attempt);
                }

                // Add createdByInfo
                $creator = $users->get($quiz->create_by_id) ?? $recruiters->get($quiz->create_by_id);
                if ($creator) {
                    $quiz->createdByInfo = $creator;
                    if ($creator instanceof User && $creator->userImage && $creator->userImage->image) {
                        $quiz->createdByInfo->image = base_path_subdomain($creator->userImage->image);
                        unset($quiz->createdByInfo->userImage);
                    } elseif ($creator instanceof Recruiter && $creator->image) {
                        $quiz->createdByInfo->image = base_path_subdomain($creator->image);
                    } else {
                        $quiz->createdByInfo->image = null;
                    }
                } else {
                    $quiz->createdByInfo = (object) ['image' => null];
                }

                // Add questions and answers if user is authenticated
                $quiz->questions = collect([]);
                // if ($userId) {
                $questionLimit = $quiz->question_to_attempt ?? PHP_INT_MAX;
                $quiz_questions = QuizQuestion::with('quizAnswer:id,question_id,answer,is_correct')
                    ->where(['quiz_id' => $quiz->id, 'status_id' => 125])
                    ->select('id', 'quiz_id', 'question', 'priority', 'status_id')
                    ->inRandomOrder()
                    ->take($questionLimit)
                    ->get()
                    ->shuffle();

                $quiz->questions = $quiz_questions->map(function ($question) {
                    return [
                        'id' => $question->id,
                        'question' => $question->question,
                        'answers' => $question->quizAnswer->map(function ($answer) {
                            return [
                                'id' => $answer->id,
                                'answer' => $answer->answer,
                                'is_correct' => $answer->is_correct,
                            ];
                        })->toArray(),
                    ];
                })->toArray();
                // }

                return $quiz;
            });

            $quizIds = $quiz_list->pluck('id')->toArray();
            $attemptedQuizzes = [];
            $attemptCount = [];

            if ($userId) {
                $attemptedData = QuizUserResponse::whereIn('quiz_id', $quizIds)
                    ->where('user_id', $userId)
                    ->select('quiz_id', \DB::raw('COUNT(*) as attempt_count'))
                    ->groupBy('quiz_id')
                    ->get();

                foreach ($attemptedData as $attempt) {
                    $attemptedQuizzes[] = $attempt->quiz_id;
                    $attemptCount[$attempt->quiz_id] = $attempt->attempt_count;
                }
            }

            $quiz_list->getCollection()->transform(function ($quiz) use ($userId, $attemptedQuizzes, $attemptCount) {
                if (!$userId) {
                    $quiz->quiz_attempted = false;
                    $quiz->days_left = 0;
                    $quiz->attempt_count = 0;
                    return $quiz;
                }

                if (in_array($quiz->id, $attemptedQuizzes)) {
                    if ($quiz->reattempt_after == 0) {
                        $quiz->quiz_attempted = true;
                        $quiz->days_left = 0;
                    } else {
                        $latestAttempt = QuizUserResponse::where('user_id', $userId)
                            ->where('quiz_id', $quiz->id)
                            ->latest('created_at')
                            ->first();

                        if ($latestAttempt) {
                            $allowedDate = Carbon::parse($latestAttempt->created_at)->addDays($quiz->reattempt_after);
                            $quiz->quiz_attempted = now()->lessThan($allowedDate);
                            $quiz->days_left = now()->lessThan($allowedDate) ? now()->diffInDays($allowedDate) : 0;
                        } else {
                            $quiz->quiz_attempted = false;
                            $quiz->days_left = 0;
                        }
                    }

                    $quiz->attempt_count = $attemptCount[$quiz->id] ?? 0;
                } else {
                    $quiz->quiz_attempted = false;
                    $quiz->days_left = 0;
                    $quiz->attempt_count = 0;
                }

                return $quiz;
            });

            if ($quiz_list->isEmpty()) {
                return response()->json(data_res(201, Config::get('api_messages.quiz_list_not_found'), []), 201);
            }

            return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), [
                'data' => $quiz_list->items(),
                'links' => $paginationLinks,
                'total_assessment' => $total_assessment
            ]), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while fetching quiz list: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    // 19 Nov
    public function latest_quiz(Request $request)
    {
        try {
            $categories = QuizCategory::select('id', 'category_name', 'slug','category_type')->withCount([
                'quiz' => function ($query) {
                    $query->where('status_id', 125);
                }
            ])
                ->whereHas('quiz', function ($query) {
                    $query->where('status_id', 125);
                })
                ->orderByDesc('quiz_count')
                ->where('category_type', 1)
                ->take(5)
                ->get();

            $latestQuizQuery = Quiz::with([
                'category:id,category_name,slug',
                'createdBy:id,first_name,middle_name,last_name'
            ])
                ->select(
                    'id',
                    'category_id',
                    'name',
                    'slug',
                    'about',
                    'image',
                    'duration',
                    'priority',
                    'status_id',
                    'login_required',
                    'premium_status',
                    'amount',
                    'discounted_price',
                    'difficulty_level',
                    'create_by_id',
                    'created_at'
                )
                ->withCount([
                    'quiz_question', // Count quiz questions
                    'user_response'  // Count user responses
                ])
                ->where('status_id', 125)
                ->whereHas('quiz_question') // Ensure only quizzes with questions
                ->orderByDesc('created_at')
                ->take(5)
                ->get();

            // Get unique creator IDs in a single query
            $creatorIds = Quiz::where('status_id', 125)
                ->whereHas('quiz_question') // Ensure only quizzes with questions
                ->pluck('create_by_id')
                ->unique();

            // Step 3: Fetch creator details
            $quizCreatorList = User::select('id', 'user_slug', 'first_name', 'middle_name', 'last_name')->withCount([
                'quiz' => function ($query) {
                    $query->where('status_id', 125); // Count only active quizzes
                }
            ])
                ->whereIn('id', $creatorIds)
                ->get();
            $response = [
                'latestQuiz' => $latestQuizQuery ?? [],
                'quizCreatorList' => $quizCreatorList,
                'categories' => $categories,
            ];
            return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), $response), 200);
        } catch (Exception $e) {
            // Log the error
            Log::error('An exception occurred while fetching quiz list: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function publisher_quiz(Request $request)
    {
        try {
            // Validation
            $validator = Validator::make($request->all(), [
                'create_by_id' => 'required|numeric|exists:wa_users,id'
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $publisherQuizQuery =
                $latestQuizQuery = Quiz::with(
                    'category:id,category_name,slug',
                    'createdBy:id,first_name,middle_name,last_name'
                )
                ->select(
                    'id',
                    'category_id',
                    'name',
                    'slug',
                    'about',
                    'image',
                    'duration',
                    'priority',
                    'status_id',
                    'login_required',
                    'premium_status',
                    'amount',
                    'discounted_price',
                    'difficulty_level',
                    'create_by_id',
                    'created_at'
                )
                ->withCount([
                    'quiz_question', // Ensure the quiz_question relationship is correctly defined
                    'user_response' // Count the number of user responses
                ])
                ->where('status_id', 125)
                ->having('quiz_question_count', '>', 0)
                ->orderByDesc('created_at');
            if ($request->create_by_id) {

                $publisherQuizQuery->where('create_by_id', $request->create_by_id);
            }
            $publisherQuizList = $publisherQuizQuery->take(5)->get();
            if ($publisherQuizList) {
                return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), $publisherQuizList), 200);
            }
            return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), []), 200);
        } catch (Exception $e) {
            // Log the error
            Log::error('An exception occurred while fetching quiz list: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function premium_quiz(Request $request)
    {
        try {

            $premiumQuizQuery = Quiz::with([
                'category:id,category_name,slug',
                'createdBy:id,first_name,middle_name,last_name'
            ])
                ->select(
                    'id',
                    'category_id',
                    'name',
                    'slug',
                    'about',
                    'image',
                    'duration',
                    'priority',
                    'status_id',
                    'login_required',
                    'premium_status',
                    'amount',
                    'discounted_price',
                    'difficulty_level',
                    'create_by_id',
                    'created_at'
                )
                ->withCount([
                    'quiz_question', // Count quiz questions
                    'user_response'  // Count user responses
                ])
                ->where('status_id', 125)
                ->whereHas('quiz_question') // Ensure only quizzes with questions
                ->orderByDesc('created_at')
                ->where('premium_status', 1);

            $premiumuQuizList = $premiumQuizQuery->take(5)->get();
            if ($premiumuQuizList) {
                return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), $premiumuQuizList), 200);
            }

            return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), []), 200);
        } catch (Exception $e) {
            // Log the error
            Log::error('An exception occurred while fetching quiz list: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    // 
    public function quiz_search(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'name' => 'nullable|string',
                'sort' => 'nullable|string|in:new_to_old,old_to_new,a_to_z,z_to_a',
                'category_id' => 'nullable|numeric|exists:wa_quiz_categories,id',
            ]);

            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 201);
            }

            $userId = AuthUser() ? AuthUser()->id : null;

            $quizQuery = Quiz::with([
                'category:id,category_name',
                'recruiter:id',
                'recruiter.companyDetails:id,recruiter_id,company_id'
            ])
                ->select(
                    'id',
                    'category_id',
                    'sub_category_id',
                    'assessment_sub_category_other_name',
                    'name',
                    'slug',
                    'about',
                    'image',
                    'duration',
                    'priority',
                    'status_id',
                    'login_required',
                    'premium_status',
                    'amount',
                    'discounted_price',
                    'reattempt_after',
                    'difficulty_level',
                    'question_to_attempt',
                    'create_by_id',
                    'created_at'
                )
                ->withCount([
                    'quiz_question as quiz_question_count' => function ($query) {
                        $query->where('status_id', 125);
                    }
                ])
                ->where(function ($query) use ($request) {
                    if ($request->filled('name')) {
                        $searchTerm = strtolower(str_replace(' ', '', $request->name));

                        $query->whereRaw('LOWER(REPLACE(name, " ", "")) LIKE ?', ["%{$searchTerm}%"])
                            ->orWhereHas('category', function ($query) use ($searchTerm) {
                                $query->whereRaw('LOWER(REPLACE(category_name, " ", "")) LIKE ?', ["%{$searchTerm}%"]);
                            })
                            ->orWhere(function ($query) use ($searchTerm) {
                                $query->whereExists(function ($subQuery) use ($searchTerm) {
                                    $subQuery->select(\DB::raw(1))
                                        ->from('wa_users')
                                        ->whereColumn('wa_users.id', 'wa_quizzes.create_by_id')
                                        ->where(function ($q) use ($searchTerm) {
                                            $q->whereRaw('LOWER(REPLACE(first_name, " ", "")) LIKE ?', ["%{$searchTerm}%"])
                                                ->orWhereRaw('LOWER(REPLACE(middle_name, " ", "")) LIKE ?', ["%{$searchTerm}%"])
                                                ->orWhereRaw('LOWER(REPLACE(last_name, " ", "")) LIKE ?', ["%{$searchTerm}%"]);
                                        });
                                })
                                    ->orWhereExists(function ($subQuery) use ($searchTerm) {
                                        $subQuery->select(\DB::raw(1))
                                            ->from('wa_recruiters')
                                            ->whereColumn('wa_recruiters.id', 'wa_quizzes.create_by_id')
                                            ->where(function ($q) use ($searchTerm) {
                                                $q->whereRaw('LOWER(REPLACE(first_name, " ", "")) LIKE ?', ["%{$searchTerm}%"])
                                                    ->orWhereRaw('LOWER(REPLACE(middle_name, " ", "")) LIKE ?', ["%{$searchTerm}%"])
                                                    ->orWhereRaw('LOWER(REPLACE(last_name, " ", "")) LIKE ?', ["%{$searchTerm}%"]);
                                            });
                                    });
                            })
                            ->orWhereRaw('JSON_SEARCH(LOWER(REPLACE(quiz_keywords, " ", "")), "one", ?) IS NOT NULL', ["%{$searchTerm}%"]);
                    }
                })
                ->where('status_id', 125)
                ->having('quiz_question_count', '>', 0);

            if ($request->filled('company_id')) {
                $quizQuery->whereHas('recruiter.companyDetails', function ($query) use ($request) {
                    $query->where('company_id', $request->company_id);
                });
            }

            if ($request->filled('category_id')) {
                $quizQuery->where('category_id', $request->category_id);
            }
            if ($request->filled('sub_category_id')) {
                $quizQuery->where('sub_category_id', $request->sub_category_id);
            }

            if ($request->filled('author_id')) {
                $quizQuery->where('create_by_id', $request->author_id);
            }

            $sort = $request->input('sort', 'new_to_old');
            switch ($sort) {
                case 'new_to_old':
                    $quizQuery->orderBy('created_at', 'desc');
                    break;
                case 'old_to_new':
                    $quizQuery->orderBy('created_at', 'asc');
                    break;
                case 'a_to_z':
                    $quizQuery->orderBy('name', 'asc');
                    break;
                case 'z_to_a':
                    $quizQuery->orderBy('name', 'desc');
                    break;
            }

            $total_assessment = $quizQuery->count();;
            $paginatedQuizList = $quizQuery->paginate(9);
            $paginatedQuizList->withPath($request->url());
            $paginatedQuizList->appends($request->query());

            $currentPage = $paginatedQuizList->currentPage();
            $lastPage = $paginatedQuizList->lastPage();

            $paginationLinks = [];
            $paginationLinks[] = [
                'url' => $paginatedQuizList->previousPageUrl(),
                'label' => '« Previous',
                'active' => false
            ];
            for ($i = 1; $i <= $lastPage; $i++) {
                if ($i == $currentPage) {
                    $paginationLinks[] = [
                        'url' => null,
                        'label' => (string) $i,
                        'active' => true
                    ];
                } elseif ($i == 1 || $i == $lastPage || ($i >= $currentPage - 2 && $i <= $currentPage + 2)) {
                    $paginationLinks[] = [
                        'url' => $paginatedQuizList->url($i),
                        'label' => (string) $i,
                        'active' => false
                    ];
                } elseif ($i == $currentPage - 3 || $i == $currentPage + 3) {
                    $paginationLinks[] = [
                        'url' => null,
                        'label' => '...',
                        'active' => false
                    ];
                }
            }
            $paginationLinks[] = [
                'url' => $paginatedQuizList->nextPageUrl(),
                'label' => 'Next »',
                'active' => false
            ];

            $creatorIds = $paginatedQuizList->pluck('create_by_id')->unique()->toArray();
            $users = User::whereIn('id', $creatorIds)
                ->select('id', 'first_name', 'middle_name', 'last_name')
                ->get()
                ->keyBy('id');
            $recruiters = Recruiter::whereIn('id', $creatorIds)
                ->with('professionalDetails:id,recruiter_id,profile_image', 'companyDetails:id,recruiter_id,company_id,company_name,company_logo')
                ->select('id', 'first_name', 'middle_name', 'last_name')
                ->get()
                ->keyBy('id');

            $paginatedQuizList->getCollection()->transform(function ($quiz) use ($users, $recruiters) {
                if ($quiz->question_to_attempt !== null && $quiz->question_to_attempt >= 0) {
                    $quiz->quiz_question_count = min($quiz->quiz_question_count, $quiz->question_to_attempt);
                }
                $creator = $users->get($quiz->create_by_id) ?? $recruiters->get($quiz->create_by_id);
                if ($creator) {
                    $quiz->createdByInfo = $creator;
                    if ($creator instanceof User && $creator->userImage && $creator->userImage->image) {
                        $quiz->createdByInfo->image = base_path_subdomain($creator->userImage->image);
                        unset($quiz->createdByInfo->userImage);
                    } elseif ($creator instanceof Recruiter && $creator->image) {
                        $quiz->createdByInfo->image = base_path_subdomain($creator->image);
                    } else {
                        $quiz->createdByInfo->image = null;
                    }
                } else {
                    $quiz->createdByInfo = (object) ['image' => null];
                }
                return $quiz;
            });

            $quizIds = $paginatedQuizList->pluck('id')->toArray();
            $attemptedQuizzes = $userId
                ? QuizUserResponse::whereIn('quiz_id', $quizIds)
                ->where('user_id', $userId)
                ->orderBy('created_at', 'desc')
                ->get()
                ->keyBy('quiz_id')
                : collect();

            $paginatedQuizList->getCollection()->transform(function ($quiz) use ($userId, $attemptedQuizzes) {
                if (!$userId) {
                    $quiz->quiz_attempted = false;
                    return $quiz;
                }
                $latestAttempt = $attemptedQuizzes->get($quiz->id);
                if ($latestAttempt) {
                    if ($quiz->reattempt_after == 0) {
                        $quiz->quiz_attempted = true;
                    } else {
                        $allowedDate = Carbon::parse($latestAttempt->created_at)->addDays($quiz->reattempt_after);
                        $quiz->quiz_attempted = now()->lessThan($allowedDate);
                    }
                } else {
                    $quiz->quiz_attempted = false;
                }
                return $quiz;
            });

            if ($paginatedQuizList->isEmpty()) {
                return response()->json(data_res(201, Config::get('api_messages.quiz_list_not_found'), []), 201);
            }

            return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), [
                'data' => $paginatedQuizList->items(),
                'links' => $paginationLinks,
                'total_assessment' => $total_assessment
            ]), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while searching quizzes: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function quiz_view(Request $request)
    {
        try {
            // Validate the request
            $validator = Validator::make($request->all(), [
                'slug' => 'required|string|exists:wa_quizzes,slug',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Fetch quiz with related data
            $quiz = Quiz::with([
                'quizForm',
                'quiz_question' => function ($query) {
                    $query->where('status_id', 125)
                        ->select('id', 'quiz_id', 'question', 'priority', 'status_id')
                        ->inRandomOrder();
                },
                'quiz_question.quizAnswer' => function ($query) {
                    $query->select('id', 'question_id', 'answer', 'is_correct');
                }
            ])
                ->withCount([
                    'quiz_question as quiz_question_count' => function ($query) {
                        $query->where('status_id', 125);
                    }
                ])
                ->where('slug', $request->slug)
                ->first();

            // Check if quiz exists
            if (!$quiz) {
                return response()->json(data_res(201, 'Quiz not found', []), 201);
            }

            // Check if quiz has active questions
            if ($quiz->quiz_question_count === 0) {
                return response()->json(data_res(201, Config::get('api_messages.no_questions') ?? 'No active questions for this quiz', []), 201);
            }

            // Cap quiz_question_count to question_to_attempt if applicable
            if ($quiz->question_to_attempt !== null && $quiz->question_to_attempt >= 0) {
                $quiz->quiz_question_count = min($quiz->quiz_question_count, $quiz->question_to_attempt);
            }

            // Structure quiz questions and answers
            $quiz->questions = $quiz->quiz_question->map(function ($question) {
                return [
                    'id' => $question->id,
                    'question' => $question->question,
                    'answers' => $question->quizAnswer->map(function ($answer) {
                        return [
                            'id' => $answer->id,
                            'answer' => $answer->answer,
                            'is_correct' => $answer->is_correct,
                        ];
                    })->toArray(),
                ];
            })->toArray();

            // Default flags
            $quiz_attempted = false;
            $quiz_at_cart = false;

            // Check if user is authenticated
            if ($user = AuthUser()) {
                $userId = $user->id;

                // Check if quiz exists in the wishlist/cart
                $quiz_at_cart = QuizWishlist::where('user_id', $userId)
                    ->where('quiz_id', $quiz->id)
                    ->exists();

                // Get latest quiz attempt
                $latestAttempt = QuizUserResponse::where('user_id', $userId)
                    ->where('quiz_id', $quiz->id)
                    ->latest('created_at')
                    ->first();

                if ($latestAttempt) {
                    Log::info("Latest attempt found: ", [
                        'user_id' => $userId,
                        'quiz_id' => $quiz->id,
                        'latest_attempt_created_at' => $latestAttempt->created_at,
                        'reattempt_after' => $quiz->reattempt_after
                    ]);

                    if ($quiz->reattempt_after == 0) {
                        // No reattempts allowed
                        $quiz_attempted = true;
                    } else {
                        // Calculate reattempt allowed date
                        $allowedDate = Carbon::parse($latestAttempt->created_at)
                            ->addDays($quiz->reattempt_after);

                        Log::info("Allowed reattempt date: ", [
                            'allowed_date' => $allowedDate->toDateTimeString(),
                            'current_time' => now()->toDateTimeString(),
                            'can_attempt_again' => now()->greaterThanOrEqualTo($allowedDate) ? 'YES' : 'NO'
                        ]);

                        // If the current date is less than the allowed date, the quiz has been attempted recently
                        $quiz_attempted = now()->lessThan($allowedDate);
                    }
                }
            }

            // Append flags to the response
            $quiz->quiz_attempted = $quiz_attempted;
            $quiz->quiz_at_cart = $quiz_at_cart;

            // Remove unnecessary relations to reduce payload
            unset($quiz->quiz_question);

            return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), $quiz), 200);
        } catch (Exception $e) {
            Log::error("Error fetching quiz details: {$e->getMessage()} at {$e->getFile()}:{$e->getLine()}");
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function quiz_authors(Request $request)
    {
        try {
            $creatorIds = Quiz::where('status_id', 125)
                ->distinct()
                ->pluck('create_by_id')
                ->toArray();

            $users = User::whereIn('id', $creatorIds)
                ->select('id', 'first_name', 'middle_name', 'last_name')
                ->get();

            $recruiters = Recruiter::whereIn('id', $creatorIds)
                ->select('id', 'first_name', 'middle_name', 'last_name')
                ->get();

            $authors = collect();

            foreach ($users as $user) {
                $fullName = trim($user->first_name . ' ' . ($user->middle_name ? $user->middle_name . ' ' : '') . $user->last_name);
                $authors->push([
                    'id' => $user->id,
                    'name' => $fullName,
                ]);
            }

            foreach ($recruiters as $recruiter) {
                $fullName = trim($recruiter->first_name . ' ' . ($recruiter->middle_name ? $recruiter->middle_name . ' ' : '') . $recruiter->last_name);
                $authors->push([
                    'id' => $recruiter->id,
                    'name' => $fullName,
                ]);
            }

            $authors = $authors->unique('id')->sortBy('name')->values();

            // ✅ Fetch unique company_id and company_name
            $companies = RecruiterCompanyDetail::whereIn('recruiter_id', $recruiters->pluck('id'))
                ->select('company_id', 'company_name')
                ->distinct('company_id')
                ->get()
                ->unique('company_id')
                ->values();

            if ($authors->isEmpty()) {
                return response()->json(data_res(201, 'No authors found for active quizzes', []), 200);
            }

            return response()->json(data_res(200, 'Authors retrieved successfully', [
                'authors' => $authors,
                'companies' => $companies,
            ]), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while fetching quiz authors: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }




    public function quiz_wishlist(Request $request)
    {
        try {
            // ✅ Validation for quiz_id
            $validator = Validator::make($request->all(), [
                'quiz_id' => 'required|exists:wa_quizzes,id'
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.validation_failed'), $validator->errors()), 201);
            }

            if (!AuthUser()) {
                return response()->json(data_res(401, 'Unauthorized access', []), 401);
            }

            $userId = AuthUser()->id; // ✅ Store user ID once

            // ✅ Check if the user has already attempted the quiz
            if (QuizUserResponse::where(['quiz_id' => $request->quiz_id, 'user_id' => $userId])->exists()) {
                return response()->json(data_res(200, 'You have already attempted this quiz. Wishlist not required.', []), 200);
            }

            // ✅ Check if the quiz is already in the wishlist
            $quizWishlist = QuizWishlist::where(['quiz_id' => $request->quiz_id, 'user_id' => $userId])->first();
            if ($quizWishlist) {
                return response()->json(data_res(200, 'Quiz already added to wishlist', []), 200);
            }

            // ✅ Add quiz to wishlist
            $quizWishlist = QuizWishlist::create([
                'quiz_id' => $request->quiz_id,
                'user_id' => $userId
            ]);

            return response()->json(data_res(200, 'Quiz added to wishlist', $quizWishlist), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while adding quiz to wishlist: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }


    public function questions_list(Request $request)
    {
        try {
            // Validate the request
            $validator = Validator::make($request->all(), [
                'quiz_id' => 'required|numeric|exists:wa_quizzes,id',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            if (AuthUser()) {
                $userId = AuthUser()->id; // Store user ID once

                // Check if the quiz is already in the pending list
                $quizPendinglist = QuizPendingList::where(['quiz_id' => $request->quiz_id, 'user_id' => $userId])->first();

                // If it does NOT exist, then create it
                if (!$quizPendinglist) {
                    QuizPendingList::create([
                        'quiz_id' => $request->quiz_id,
                        'user_id' => $userId
                    ]);
                }
            }

            // Fetch quiz details
            $quiz = Quiz::select('id', 'duration', 'slug', 'reattempt_after', 'question_to_attempt', 'quiz_live_date')
                ->find($request->quiz_id);

            if (!$quiz) {
                return response()->json(data_res(201, Config::get('api_messages.quiz_not_found'), ''), 201);
            }

            $quiz_attempted = false; // Default flag

            if (AuthUser()) {
                $userId = AuthUser()->id;

                // Fetch latest quiz attempt
                $latestAttempt = QuizUserResponse::where('user_id', $userId)
                    ->where('quiz_id', $quiz->id)
                    ->latest('created_at')
                    ->first();

                if ($latestAttempt) {
                    if ($quiz->reattempt_after == 0) {
                        // If reattempt_after is 0, user cannot reattempt
                        $quiz_attempted = false;
                    } else {
                        // Calculate reattempt date
                        $allowedDate = Carbon::parse($latestAttempt->created_at)->addDays($quiz->reattempt_after);
                        // Check if the user can reattempt
                        $quiz_attempted = now()->greaterThanOrEqualTo($allowedDate);
                    }
                }
            }

            // Calculate the question offset based on quiz_live_date and reattempt_after
            $questionLimit = $quiz->question_to_attempt ?? PHP_INT_MAX;

            // Fetch quiz questions with related answers, limited to question_to_attempt with offset
            $quiz_questions = QuizQuestion::with('quizAnswer:id,question_id,answer')
                ->where(['quiz_id' => $quiz->id, 'status_id' => 125])
                ->select('id', 'quiz_id', 'question', 'priority', 'status_id')
                ->inRandomOrder()
                ->take($questionLimit)
                ->get();

            // Randomize the selected questions
            $quiz_questions = $quiz_questions->shuffle();

            // Prepare response data
            $response_data = [
                'quiz_id' => $quiz->id,
                'quiz_slug' => $quiz->slug,
                'duration' => $quiz->duration,
                'question_count' => $quiz_questions->count(),
                'quiz_attempted' => $quiz_attempted,
                'questions' => $quiz_questions->map(function ($question) {
                    return [
                        'id' => $question->id,
                        'question' => $question->question,
                        'answers' => $question->quizAnswer->map(function ($answer) {
                            return [
                                'id' => $answer->id,
                                'answer' => $answer->answer,
                            ];
                        }),
                    ];
                }),
            ];

            // Return response
            return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), $response_data), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while fetching quiz questions: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    // Validation
    // $validator = Validator::make($request->all(), [
    //     'user_type' => 'required|string',
    //     'name' => AuthUser() ? 'nullable|string' : 'required|string',
    //     'email' => AuthUser() ? 'nullable|email:rfc,dns|string' : 'required|email:rfc,dns|string',
    //     'quiz_id' => 'required|exists:wa_quizzes,id',
    //     'total_questions' => 'required|numeric',
    //     'attempted_question' => 'nullable|array',
    //     'attempted_question.*.question_id' => 'nullable|numeric|exists:wa_quiz_questions,id',
    //     'attempted_question.*.answer_id' => 'nullable|numeric|exists:wa_quiz_answers,id',
    //     'total_time' => 'required|numeric',
    //     'start_time' => 'required|date_format:Y-m-d H:i:s',
    //     'submission_time' => 'required|date_format:Y-m-d H:i:s',
    // ]);

    // if ($validator->fails()) {
    //     return response()->json(data_res(201, Config::get('api_messages.validation_failed'), $validator->errors()), 201);
    // }

    // $userId = AuthUser() ? AuthUser()->id : 0;
    // $email = $request->email ?? AuthUser()->email;
    // $name = $request->name ?? AuthUser()->first_name . ' ' . AuthUser()->middle_name . ' ' . AuthUser()->last_name;


    // // Check if AuthUser is null, then check for existing record by email and quiz_id
    // if ($userId == 0) {
    //     QuizUserResponse::where('email', $email)
    //         ->where('quiz_id', $request->input('quiz_id'))
    //         ->delete(); // Delete existing record directly
    // } else {
    //     // Check if the quiz was already attempted by the user (for authenticated users only)
    //     if (QuizUserResponse::where('user_id', $userId)->where('quiz_id', $request->input('quiz_id'))->exists()) {
    //         return response()->json(data_res(201, 'Quiz already attempted by the user', []), 201);
    //     }
    // }

    // // Calculate the number of correct answers
    // $correctAnswers = 0;
    // if ($request->filled('attempted_question')) {
    //     $correctAnswers = collect($request->input('attempted_question'))->filter(function ($attempt) {
    //         return DB::table('wa_quiz_answers')
    //             ->where('id', $attempt['answer_id'])
    //             ->where('question_id', $attempt['question_id'])
    //             ->value('is_correct') == 1;
    //     })->count();
    // }

    // // Prepare data for insertion
    // $data = array_merge($request->only(['user_type', 'quiz_id', 'total_questions', 'total_time', 'start_time', 'submission_time']), [
    //     'user_id' => $userId,
    //     'name' => $name,
    //     'email' => $email,
    //     'correct_answers' => $correctAnswers,
    //     'attempted_question' => json_encode($request->input('attempted_question')),
    // ]);

    // // Create the quiz response
    // $quizResponse = QuizUserResponse::create($data);

    // if ($quizResponse) {
    //     // Prepare and send email
    //   if (AuthUser()) {
    //         $userId = AuthUser()->id; 
    //         QuizWishlist::where(['quiz_id' => $quizResponse->quiz_id, 'user_id' => $userId])->delete();
    //         QuizPendingList::where(['quiz_id' => $quizResponse->quiz_id, 'user_id' => $userId])->delete();

    //     }

    //     $emailContent = $this->quiz_result_question($email, $request->input('quiz_id'));
    //     // Mail::to($email)->send(new QuizResult($emailContent));
    // }

    // return response()->json(data_res(200, Config::get('api_messages.quiz_added'), $emailContent ?? ''), 200);
    public function quiz_user_response_add(Request $request)
    {
        try {


            $validator = Validator::make($request->all(), [
                'user_type' => 'required|string',
                'name' => AuthUser() ? 'nullable|string' : 'required|string',
                'email' => AuthUser() ? 'nullable|email:rfc,dns|string' : 'required|email:rfc,dns|string',
                'quiz_id' => 'required|exists:wa_quizzes,id',
                'total_questions' => 'required|numeric',
                'attempted_question' => 'nullable|array',
                'question_list' => 'required|array',
                'attempted_question.*.question_id' => 'nullable|numeric|exists:wa_quiz_questions,id',
                'attempted_question.*.answer_id' => 'nullable|numeric|exists:wa_quiz_answers,id',
                'total_time' => 'required|numeric',
                'start_time' => 'required|date_format:Y-m-d H:i:s',
                'submission_time' => 'required|date_format:Y-m-d H:i:s',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.validation_failed'), $validator->errors()), 201);
            }

            $userId = AuthUser() ? AuthUser()->id : 0;
            $email = $request->email ?? AuthUser()->email;
            $name = $request->name ?? AuthUser()->first_name . ' ' . AuthUser()->middle_name . ' ' . AuthUser()->last_name;

            $currentDateTime = now(); // Get current date and time

            // Check if the quiz allows reattempting
            $lastAttempt = QuizUserResponse::where(function ($query) use ($userId, $email, $request) {
                if ($userId == 0) {
                    $query->where('email', $email);
                } else {
                    $query->where('user_id', $userId);
                }
            })
                ->where('quiz_id', $request->quiz_id)
                ->orderBy('created_at', 'desc')
                ->first();

            if ($lastAttempt) {
                $quiz = Quiz::where('id', $request->quiz_id)->first();
                $reattemptAfter = optional($quiz)->reattempt_after; // Fetch reattempt_after in minutes

                if ($reattemptAfter) {
                    $allowedReattemptTime = $lastAttempt->created_at->addMinutes($reattemptAfter);

                    if ($currentDateTime->lessThan($allowedReattemptTime)) {
                        return response()->json(data_res(201, 'You can reattempt this quiz after ' . $reattemptAfter . ' minutes.', []), 201);
                    }
                }

                // Delete previous attempt for guest users (without Auth)
                if ($userId == 0) {
                    QuizUserResponse::where('email', $email)->where('quiz_id', $request->quiz_id)->delete();
                }
            }

            // Calculate the number of correct answers
            $correctAnswers = 0;
            if ($request->filled('attempted_question')) {
                $correctAnswers = collect($request->input('attempted_question'))->filter(function ($attempt) {
                    return DB::table('wa_quiz_answers')
                        ->where('id', $attempt['answer_id'])
                        ->where('question_id', $attempt['question_id'])
                        ->value('is_correct') == 1;
                })->count();
            }

            // Prepare data for insertion
            $data = array_merge($request->only(['user_type', 'quiz_id', 'total_questions', 'total_time', 'start_time', 'submission_time']), [
                'user_id' => $userId,
                'name' => $name,
                'email' => $email,
                'correct_answers' => $correctAnswers,
                'attempted_question' => json_encode($request->input('attempted_question')),
                'question_list' => json_encode($request->input('question_list')),
            ]);

            // Create the quiz response
            $quizResponse = QuizUserResponse::create($data);

            if ($quizResponse) {
                if (AuthUser()) {
                    QuizWishlist::where(['quiz_id' => $quizResponse->quiz_id, 'user_id' => $userId])->delete();
                    QuizPendingList::where(['quiz_id' => $quizResponse->quiz_id, 'user_id' => $userId])->delete();
                }

                // === NEW LOGIC START ===
                $jobSeekerId = AuthUser() ? AuthUser()->id : null;

                // Step 1: get all unique job_ids tagged with this quiz
                $quizJobTags = QuizJobTagged::where('quiz_id', $quizResponse->quiz_id)
                    ->select('job_id', 'create_by_id')
                    ->distinct()
                    ->get();

                if ($quizJobTags->count()) {
                    // Step 2: check applications for these jobs by this job_seeker
                    $appliedJobIds = JobApplication::whereIn('job_id', $quizJobTags->pluck('job_id'))
                        ->when($jobSeekerId, function ($q) use ($jobSeekerId) {
                            $q->where('job_seeker_id', $jobSeekerId);
                        })
                        ->pluck('job_id')
                        ->unique();

                    if ($appliedJobIds->count()) {
                        // Step 3: fetch job details with recruiter_id
                        $jobs = JobBasicDetail::whereIn('id', $appliedJobIds)->get(['id', 'job_title', 'slug', 'recruiter_id']);

                        foreach ($jobs as $job) {
                            // Step 4: find QuizJobTag row for this job
                            $tag = $quizJobTags->firstWhere('job_id', $job->id);

                            if ($tag && $job->recruiter_id == $tag->create_by_id) {
                                // Step 5: get recruiter details
                                $recruiter = Recruiter::where('id', $job->recruiter_id)->first();

                                if ($recruiter && $recruiter->email) {
                                    $jobSeekerName = $quizResponse->name ?? 'Guest';
                                    $attemptDate = \Carbon\Carbon::parse($quizResponse->submission_time)->format('d M Y');
                                    $attemptTime = \Carbon\Carbon::parse($quizResponse->submission_time)->format('H:i:s');

                                    $mailData = [
                                        'recruiter_name'   => $recruiter->name ?? '',
                                        'job_seeker_name'  => $jobSeekerName,
                                        'quiz_id'          => $quizResponse->quiz_id,
                                        'quiz_name'        => Quiz::where('id', $quizResponse->quiz_id)->value('name'),
                                        'job_id'           => $job->id,
                                        'job_title'        => $job->job_title,
                                        'job_slug'         => $job->slug,
                                        'date'             => $attemptDate,
                                        'time'             => $attemptTime,
                                        'correct_answers'  => $quizResponse->correct_answers,
                                        'total_questions'  => $quizResponse->total_questions,
                                    ];

                                    // $testEmail = "alok.kumar@workassist.in";
                                    Mail::to($recruiter->email)->send(new QuizCompletedNotification($mailData));
                                    // Mail::to($testEmail)->send(new \App\Mail\QuizCompletedNotification($mailData));
                                }
                            }
                        }
                    }
                }
                // === NEW LOGIC END ===

                $emailContent = $this->quiz_result_question($email, $request->input('quiz_id'));
                // Mail::to($email)->send(new QuizResult($emailContent));
            }

            return response()->json(data_res(200, Config::get('api_messages.quiz_added'), $emailContent ?? ''), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while adding quiz details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function quiz_result(Request $request)
    {
        try {
            // Retrieve the user's quiz response
            $validator = Validator::make($request->all(), [
                'email' => AuthUser() == null ? 'required|string' : 'nullable|string',
                'quiz_id' => 'required|exists:wa_quizzes,id',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.validation_failed'), $validator->errors()), 201);
            }

            // Fetch the quiz attempt either by user ID or email if AuthUser() is null
            if (AuthUser() && AuthUser()->id != null) {
                $existingAttempt = QuizUserResponse::with('quiz:id,name,category_id,slug,about,image', 'quiz.category:id,category_name')
                    ->where('user_id', AuthUser()->id)
                    ->where('quiz_id', $request->quiz_id)
                    ->select('id', 'user_id', 'quiz_id', 'attempted_question', 'question_list', 'submission_time', 'start_time', 'created_at')
                    ->latest()
                    ->first();
            } else {
                $existingAttempt = QuizUserResponse::with('quiz:id,name,category_id,slug,about,image', 'quiz.category:id,category_name')
                    ->where('email', $request->email)
                    ->where('quiz_id', $request->quiz_id)
                    ->select('id', 'user_id', 'quiz_id', 'attempted_question', 'question_list', 'submission_time', 'start_time', 'created_at', 'email')
                    ->latest()
                    ->first();
            }

            if (!$existingAttempt) {
                return response()->json(data_res(201, 'Quiz response not found', []), 201);
            }

            // Calculate time difference
            $timeDifference = null;
            if ($existingAttempt->submission_time && $existingAttempt->start_time) {
                $submissionTime = Carbon::parse($existingAttempt->submission_time);
                $startTime = Carbon::parse($existingAttempt->start_time);
                $differenceInSeconds = $submissionTime->diffInSeconds($startTime);
                $timeDifference = gmdate('H:i:s', $differenceInSeconds); // Format to HH:MM:SS
            }

            // Parse question_list and attempted_question
            $questionList = json_decode($existingAttempt->question_list, true) ?? [];
            $attemptedQuestions = json_decode($existingAttempt->attempted_question, true) ?? [];

            // Fetch correct answers from QuizAnswer to validate attempts
            $questionIds = array_column($questionList, 'id');
            $quizAnswers = QuizAnswer::whereIn('question_id', $questionIds)
                ->select('id', 'question_id', 'answer', 'is_correct')
                ->get()
                ->groupBy('question_id');

            // Initialize metrics
            $totalQuestions = count($questionList);
            $totalAttempted = 0;
            $trueAttemptsCount = 0;
            $incorrectAttemptsCount = 0;

            // Process questions from question_list
            $processedQuestions = collect($questionList)->map(function ($question) use ($attemptedQuestions, $quizAnswers, $request, &$totalAttempted, &$trueAttemptsCount, &$incorrectAttemptsCount) {
                $questionId = $question['id'];
                $attempt = collect($attemptedQuestions)->firstWhere('question_id', $questionId);

                // Format answers to match response structure
                $question['quiz_id'] = $request->quiz_id;
                $question['priority'] = $question['priority'] ?? 0; // Fallback if not in question_list
                $question['status_id'] = $question['status_id'] ?? 125; // Fallback to active status
                $question['quiz_answer'] = array_map(function ($answer) use ($attempt, $quizAnswers, $questionId) {
                    $dbAnswer = $quizAnswers->get($questionId, collect())->firstWhere('id', $answer['id']);
                    $answerData = [
                        'id' => $answer['id'],
                        'question_id' => $questionId,
                        'answer' => $answer['answer'],
                        'is_correct' => $dbAnswer ? $dbAnswer->is_correct : ($answer['is_correct'] ?? false),
                        'user_attempt' => $attempt && $attempt['answer_id'] == $answer['id'] ? true : false,
                    ];
                    return $answerData;
                }, $question['answers']);

                // Calculate attempt metrics
                if ($attempt) {
                    $totalAttempted++;
                    $dbAnswer = $quizAnswers->get($questionId, collect())->firstWhere('id', $attempt['answer_id']);
                    if ($dbAnswer && $dbAnswer->is_correct) {
                        $trueAttemptsCount++;
                    } else {
                        $incorrectAttemptsCount++;
                    }
                }

                // Return question with quiz_answer instead of answers
                return [
                    'id' => $question['id'],
                    'quiz_id' => $question['quiz_id'],
                    'question' => $question['question'],
                    'priority' => $question['priority'],
                    'status_id' => $question['status_id'],
                    'quiz_answer' => $question['quiz_answer'],
                ];
            })->values()->toArray();

            $totalSkipped = $totalQuestions - $totalAttempted;

            // Fetch all user scores for ranking
            $allUserAttempts = QuizUserResponse::where('quiz_id', $request->quiz_id)
                ->select('id', 'user_id', 'attempted_question', 'email', 'question_list')
                ->get();

            $userScores = $allUserAttempts->map(function ($attempt) use ($quizAnswers) {
                $attemptedQuestions = json_decode($attempt->attempted_question, true) ?? [];
                $questionList = json_decode($attempt->question_list, true) ?? [];
                $questionIds = array_column($questionList, 'id');
                $userTrueAttempts = 0;

                foreach ($attemptedQuestions as $attempted) {
                    $questionId = $attempted['question_id'];
                    if (in_array($questionId, $questionIds)) {
                        $dbAnswer = $quizAnswers->get($questionId, collect())->firstWhere('id', $attempted['answer_id']);
                        if ($dbAnswer && $dbAnswer->is_correct) {
                            $userTrueAttempts++;
                        }
                    }
                }

                return [
                    'user_id' => $attempt->user_id,
                    'email' => $attempt->email ?? null,
                    'true_attempts' => $userTrueAttempts,
                ];
            })->sortByDesc('true_attempts')->values()->toArray();

            $currentUserId = AuthUser() ? AuthUser()->id : null;
            $currentUserEmail = AuthUser() ? null : $request->email;

            // Calculate rank
            $rank = collect($userScores)->search(function ($score) use ($currentUserId, $currentUserEmail) {
                if ($currentUserId) {
                    return $score['user_id'] == $currentUserId;
                } else {
                    return $score['email'] == $currentUserEmail;
                }
            }) + 1;

            // Fetch latest blogs
            $blogList = Blog::with(['blogImage' => function ($query) {
                $query->select('blog_id', 'blog_image');
            }])
                ->select('id', 'blog_title', 'blog_slug', 'blog_details', 'status_id')
                ->where(['status_id' => 37, 'is_post' => 2])
                ->orderBy('created_at', 'desc')
                ->take(5)
                ->get();

            $quizDetails = Quiz::where('id', $request->quiz_id)
                ->select('id', 'name', 'slug', 'user_view_answers')
                ->first();

            $responseData = [
                'total_questions' => $totalQuestions,
                'total_attempted' => $totalAttempted,
                'total_skipped' => $totalSkipped,
                'true_attempts' => $trueAttemptsCount,
                'incorrect_attempts' => $incorrectAttemptsCount,
                'timeDifference' => $timeDifference,
                'rank' => $rank,
                'score' => $trueAttemptsCount,
                'created_at' => $existingAttempt->created_at,
                'questions' => $processedQuestions,
                'blogList' => $blogList,
                'quizDetails' => $quizDetails,
            ];

            return response()->json(data_res(200, 'Quiz result fetched successfully', $responseData), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while fetching quiz result: ' . $e->getMessage());
            return response()->json(data_res(500, 'Something went wrong', ''), 500);
        }
    }

    public function quiz_result_question($email, $quiz_id)
    {
        try {
            $result = AuthUser() == null
                ? QuizUserResponse::where('email', $email)->where('quiz_id', $quiz_id)->latest()->first()
                : QuizUserResponse::where('user_id', AuthUser()->id)->where('quiz_id', $quiz_id)->latest()->first();

            if (!$result) {
                return 'Quiz response not found'; // Handle no result found
            }

            $attemptedQuestions = json_decode($result->attempted_question, true);
            $quizQuestions = QuizQuestion::with(['quizAnswer' => function ($query) {
                $query->select('id', 'question_id', 'answer', 'is_correct');
            }])
                ->where(['quiz_id' => $quiz_id, 'status_id' => 125])
                ->get();

            $emailContent = '';  // Initialize email content variable
            foreach ($quizQuestions as $question) {
                $userAnswerId = $this->getUserAnswerId($attemptedQuestions, $question->id);
                $userAnswer = $this->getAnswerTextById($question->quizAnswer, $userAnswerId);
                $correctAnswer = $this->getCorrectAnswerText($question->quizAnswer);

                $emailContent .= '<h4 class="wtg-f700 border question p-3">' . $question->question . '</h4>';
                $emailContent .= '<p>Your Answer: ' . ($userAnswer ?: 'Not answered') . '</p>';
                $emailContent .= '<p>Correct Answer: ' . $correctAnswer . '</p>';
            }

            return $emailContent;
        } catch (\Exception $e) {
            Log::error('An exception occurred while fetching quiz result: ' . $e->getMessage());
            return 'Error occurred';
        }
    }

    private function getUserAnswerId($attemptedQuestions, $questionId)
    {
        foreach ($attemptedQuestions as $attempt) {
            if ($attempt['question_id'] == $questionId) {
                return $attempt['answer_id'];
            }
        }
        return null; // If not found, return null
    }

    private function getAnswerTextById($quizAnswers, $answerId)
    {
        foreach ($quizAnswers as $answer) {
            if ($answer->id == $answerId) {
                return $answer->answer;
            }
        }
        return null; // If not found, return null
    }

    private function getCorrectAnswerText($quizAnswers)
    {
        foreach ($quizAnswers as $answer) {
            if ($answer->is_correct) {
                return $answer->answer;
            }
        }
        return 'No correct answer available'; // If no correct answer is found
    }

    public function quiz_form_response(Request $request)
    {
        try {
            // Validation
            $validator = Validator::make($request->all(), [
                'user_id' => 'nullable|integer',
                'user_type' => 'required|in:job_seeker,recruiter,guest',
                'quiz_id' => 'required|integer|exists:wa_quizzes,id',
                'form_response' => 'required|array',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.validation_failed'), $validator->errors()), 201);
            }

            $quizFormResponse  = new QuizFormResponse();
            $quizFormResponse->user_id = $request->user_id;
            $quizFormResponse->user_type = $request->user_type;
            $quizFormResponse->quiz_id = $request->quiz_id;

            $fields = $request->input('form_response');
            $processedFields = [];

            foreach ($fields as $key => $value) {
                // Assume each field contains a key (name) and the value is the user's response
                $key = $key;
                $value = $value;  // This holds the user's response

                // Store key-value pair in the processed fields array
                $processedFields[$key] = $value;
            }

            // Store the processed fields in the form_response column (as JSON)
            $quizFormResponse->form_response = $processedFields;
            $quizFormResponse->save();

            return response()->json(data_res(200, Config::get('api_messages.quiz_form_response'), []), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while adding quiz from response: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function recommended_quiz(Request $request)
    {
        try {
            $userId = AuthUser()->id;
            $quizWishlistData = [];
            $attemptedResponse = [];
            $recommendedQuizzesData = [];
            $finalResponse = [];
            $attemptedQuizListDropdown = [];

            // Helper function to format duration consistently
            function formatDuration($seconds)
            {
                if ($seconds <= 0) return '0s';
                $hours = floor($seconds / 3600);
                $minutes = floor(($seconds % 3600) / 60);
                $seconds = $seconds % 60;
                $parts = [];
                if ($hours) $parts[] = "{$hours}h";
                if ($minutes) $parts[] = "{$minutes}m";
                if ($seconds || empty($parts)) $parts[] = "{$seconds}s";
                return implode(' ', $parts);
            }

            // Wishlist
            if (AuthUser()) {
                $userId = AuthUser()->id;
                $quizWishlist = QuizWishList::with([
                    'quiz' => fn($q) => $q->select('id', 'category_id', 'name', 'slug', 'difficulty_level')->where('status_id', 125),
                    'quiz.category:id,category_name'
                ])
                    ->where('user_id', $userId)
                    ->get();

                $quizWishlistData = [];
                foreach ($quizWishlist as $wishlist) {
                    if ($wishlist->quiz && $wishlist->quiz->category) {
                        $quizWishlistData[] = [
                            'id' => $wishlist->quiz->id,
                            'name' => $wishlist->quiz->name,
                            'slug' => $wishlist->quiz->slug,
                            'category_id' => $wishlist->quiz->category_id,
                            'category_name' => $wishlist->quiz->category->category_name ?? '',
                            'difficulty_level' => $wishlist->quiz->difficulty_level_text, // Fixed: Use accessor
                        ];
                    }
                }



                // Attempted Quizzes
                $existingAttempts = QuizUserResponse::with([
                    'quiz' => fn($q) => $q->select('id', 'category_id', 'name', 'slug', 'about', 'image'),
                    'quiz.category:id,category_name'
                ])
                    ->where('user_id', $userId)
                    ->select('id', 'user_id', 'quiz_id', 'created_at')
                    ->orderBy('created_at', 'desc')
                    ->get()
                    ->unique('quiz_id');
                foreach ($existingAttempts as $attempt) {
                    $attemptedResponse[] = [
                        'id' => $attempt->quiz->id,
                        'name' => $attempt->quiz->name,
                        'category_name' => $attempt->quiz->category->category_name,
                        'slug' => $attempt->quiz->slug,
                        'created_at' => $attempt->created_at,
                    ];

                    $attemptedQuizListDropdown[] = [
                        'id' => $attempt->quiz->id,
                        'name' => $attempt->quiz->name,
                    ];
                }

                // Recommended Quizzes
                $attemptedCategoryIds = $existingAttempts->pluck('quiz.category.id')->filter()->unique();
                $attemptedQuizIds = $existingAttempts->pluck('quiz_id')->filter()->unique();
                $wishlistQuizIds = QuizWishList::where('user_id', $userId)->pluck('quiz_id')->filter();

                $recommendedQuizzes = Quiz::with(['category' => fn($q) => $q->select('id', 'category_name')])
                    ->whereIn('category_id', $attemptedCategoryIds)
                    ->whereNotIn('id', $attemptedQuizIds)
                    ->whereNotIn('id', $wishlistQuizIds)
                    ->select('id', 'category_id', 'name', 'slug', 'about', 'image', 'difficulty_level')
                    ->where('status_id', '125')
                    ->limit(5)
                    ->get();

                if ($recommendedQuizzes->isEmpty()) {
                    $recommendedQuizzes = Quiz::with(['category' => fn($q) => $q->select('id', 'category_name')])
                        ->whereNotIn('id', $attemptedQuizIds)
                        ->whereNotIn('id', $wishlistQuizIds)
                        ->where('status_id', '125')
                        ->select('id', 'category_id', 'name', 'slug', 'about', 'image', 'difficulty_level')
                        ->orderBy('created_at', 'desc')
                        ->limit(5)
                        ->get();
                }

                $recommendedQuizzesData = $recommendedQuizzes->map(function ($quiz) {
                    return [
                        'id' => $quiz->id,
                        'name' => $quiz->name,
                        'slug' => $quiz->slug,
                        'difficulty_level' => $quiz->difficulty_level_text,
                        'category_name' => $quiz->category->category_name ?? null,
                        'category_id' => $quiz->category->id ?? null,
                    ];
                });

                // Overview
                $total_assessments = Quiz::where('status_id', '125')->count();
                $total_attempted = $existingAttempts->count();
                $totalQuizzes = Quiz::where('status_id', '125')->pluck('id')->toArray();
                $total_wishlist_quiz = QuizWishList::where('user_id', $userId)->count();
                $quizIds = $existingAttempts->pluck('quiz_id');
                $new_assessments = count(array_diff($totalQuizzes, $quizIds->toArray()));

                $finalResponse = [
                    'new_assessments' => $new_assessments,
                    'total_wishlist_quiz' => $total_wishlist_quiz,
                    'total_assessments' => $total_assessments,
                    'total_attempted' => $total_attempted

                ];

                // 
                $allQuizAttempts = [];

                // Base query for user's quiz attempts with status_id = 125
                $quizAttemptsQuery = QuizUserResponse::with([
                    'quiz' => fn($q) => $q->select('id', 'category_id', 'status_id', 'name', 'slug', 'about', 'image')
                        ->where('status_id', 125),
                    'quiz.category' => fn($q) => $q->select('id', 'category_name')
                ])
                    ->where('user_id', $userId)
                    ->whereHas('quiz', fn($q) => $q->where('status_id', 125))
                    ->select('id', 'user_id', 'quiz_id', 'attempted_question', 'created_at', 'start_time', 'submission_time', 'total_time')
                    ->orderBy('created_at', 'desc');

                // Apply category filter if provided
                if ($request->category_id) {
                    $quizAttemptsQuery->whereHas('quiz', fn($q) => $q->where('category_id', $request->category_id));
                }
                if ($request->sub_category_id) {
                    $quizAttemptsQuery->whereHas('quiz', fn($q) => $q->where('sub_category_id', $request->sub_category_id));
                }
                if ($request->difficulty_level) {
                    $quizAttemptsQuery->whereHas('quiz', fn($q) => $q->where('difficulty_level', $request->difficulty_level));
                }

                // Get total quiz attempts count
                $totalAttemptsCount = $quizAttemptsQuery->count();

                // Get total available quizzes count with status_id = 125
                $totalQuizzesCount = Quiz::where('status_id', 125)
                    ->when($request->category_id, fn($q) => $q->where('category_id', $request->category_id))
                    ->count();
                $unattemptedQuizzesCount = $totalQuizzesCount - $totalAttemptsCount;

                // Get 5 latest attempts
                $quizAttempts = $quizAttemptsQuery->limit(5)->get();

                // Get all users' attempts for ranking with status_id = 125
                $allUserAttempts = QuizUserResponse::whereHas('quiz', fn($q) => $q->where('status_id', 125))
                    ->when($request->category_id, fn($q) => $q->whereHas('quiz', fn($sq) => $sq->where('category_id', $request->category_id)))
                    ->select('id', 'user_id', 'quiz_id', 'attempted_question', 'start_time', 'submission_time')
                    ->get();

                // Calculate rankings
                $rankedUsers = $this->calculateRankings($allUserAttempts);

                // Process latest 5 attempts
                $processedAttempts = 0;

                foreach ($quizAttempts as $attempt) {
                    if (!$attempt->quiz || !$attempt->quiz->category) continue;

                    $stats = $this->calculateAttemptStats($attempt, $rankedUsers, $userId);
                    $allQuizAttempts[] = $stats;
                    $processedAttempts++;
                }

                // Calculate all users' averages for these quizzes
                $allUsersStats = $this->calculateAllUsersAverage($allUserAttempts, $quizAttempts->pluck('quiz_id')->toArray());

                // Format latest attempts with required fields
                $latestAttempts = array_map(function ($attempt) use ($allUsersStats) {
                    return [
                        'id' => $attempt['id'],
                        'name' => $attempt['name'],
                        'category_id' => $attempt['category_id'],
                        'category_name' => $attempt['category_name'],
                        'slug' => $attempt['slug'],
                        'login_user_average_score' => $attempt['score'],
                        'all_user_average_score' => $allUsersStats[$attempt['id']]['average_score'] ?? 0
                    ];
                }, $allQuizAttempts);

                $chartData = [
                    'pie_chart' => [
                        'total_attempts' => $totalAttemptsCount,
                        'unattempted_quizzes' => max(0, $unattemptedQuizzesCount),
                    ],
                    'bar_chart' => [
                        'latest_attempts' => $latestAttempts,
                    ],
                ];

                // 

                // Rank
                $rankResponse = [];
                if ($request->quiz_id) {
                    $quizSpecificAttempts = QuizUserResponse::where('quiz_id', $request->quiz_id)
                        ->whereHas('quiz', fn($q) => $q->where('status_id', 125))
                        ->select('id', 'user_id', 'quiz_id', 'name', 'attempted_question', 'start_time', 'submission_time')
                        ->get();

                    $quizRankings = [];
                    foreach ($quizSpecificAttempts as $attempt) {
                        $attemptedQuestions = json_decode($attempt->attempted_question, true) ?? [];
                        $questions = QuizQuestion::with(['quizAnswer' => fn($q) => $q->select('id', 'question_id', 'answer', 'is_correct')])
                            ->where('quiz_id', $attempt->quiz_id)
                            ->select('id', 'quiz_id', 'question', 'priority', 'score')
                            ->get();

                        $totalScore = 0;
                        foreach ($questions as $question) {
                            foreach ($attemptedQuestions as $userAnswer) {
                                foreach ($question->quizAnswer as $answer) {
                                    if (
                                        $userAnswer['question_id'] == $question->id &&
                                        $userAnswer['answer_id'] == $answer->id &&
                                        $answer->is_correct
                                    ) {
                                        $totalScore += $question->score;
                                    }
                                }
                            }
                        }

                        $timeTaken = max(0, strtotime($attempt->submission_time) - strtotime($attempt->start_time));

                        $quizRankings[] = [
                            'user_id' => $attempt->user_id,
                            'username' => $attempt->name ?? AuthUser()->first_name . ' ' . AuthUser()->last_name,
                            'score' => $totalScore,
                            'time_taken' => $timeTaken
                        ];
                    }

                    // Sort by score (descending) and time_taken (ascending) for same scores
                    usort(
                        $quizRankings,
                        fn($a, $b) =>
                        $b['score'] == $a['score'] ?
                            $a['time_taken'] <=> $b['time_taken'] :
                            $b['score'] <=> $a['score']
                    );

                    // Assign ranks
                    $rankedQuizUsers = [];
                    $currentRank = 0;
                    $lastScore = null;
                    $lastTime = null;
                    $sameRankCount = 1;

                    foreach ($quizRankings as $index => $user) {
                        if ($index === 0 || $user['score'] !== $lastScore || $user['time_taken'] !== $lastTime) {
                            $currentRank += $sameRankCount;
                            $sameRankCount = 1;
                        } else {
                            $sameRankCount++;
                        }

                        $rankedQuizUsers[] = [
                            'rank' => $currentRank,
                            'username' => $user['username'],
                            'score' => $user['score']
                        ];

                        $lastScore = $user['score'];
                        $lastTime = $user['time_taken'];
                    }

                    $rankResponse['quiz_ranking'] = $rankedQuizUsers;
                }

                // 
                $allQuizAttempts = [];

                if ($request->attempted_quiz_id) {
                    $quizAttempts = QuizUserResponse::with([
                        'quiz:id,category_id,name,slug,about,image',
                        'quiz.category:id,category_name'
                    ])
                        ->where('user_id', $userId)
                        ->where('quiz_id', $request->attempted_quiz_id)
                        ->select('id', 'user_id', 'quiz_id', 'attempted_question', 'created_at', 'start_time', 'submission_time', 'total_time')
                        ->orderBy('created_at', 'desc')
                        ->get();

                    // Get all attempts for ranking
                    $allUserAttempts = QuizUserResponse::where('quiz_id', $request->attempted_quiz_id)->get();
                    $rankedUsers = [];

                    foreach ($allUserAttempts as $userAttempt) {
                        $attemptedQuestions = json_decode($userAttempt->attempted_question, true);
                        $quizQuestions = QuizQuestion::with(['quizAnswer' => function ($query) {
                            $query->select('id', 'question_id', 'answer', 'is_correct');
                        }])
                            ->where('quiz_id', $userAttempt->quiz_id)
                            ->select('id', 'quiz_id', 'question', 'priority', 'score')
                            ->get();

                        $correctAnswers = 0;
                        $totalScore = 0;

                        foreach ($quizQuestions as $question) {
                            foreach ($question->quizAnswer as $answer) {
                                foreach ($attemptedQuestions as $userAnswer) {
                                    if ($userAnswer['question_id'] == $question->id && $userAnswer['answer_id'] == $answer->id && $answer->is_correct) {
                                        $correctAnswers++;
                                        $totalScore += $question->score;
                                    }
                                }
                            }
                        }

                        $timeTaken = strtotime($userAttempt->submission_time) - strtotime($userAttempt->start_time);

                        $rankedUsers[] = [
                            'user_id' => $userAttempt->user_id,
                            'correct_answers' => $correctAnswers,
                            'score' => $totalScore,
                            'time_taken' => $timeTaken
                        ];
                    }

                    // Rank users based on correct answers (desc) and time taken (asc)
                    usort($rankedUsers, function ($a, $b) {
                        if ($a['correct_answers'] == $b['correct_answers']) {
                            return $a['time_taken'] <=> $b['time_taken']; // Shorter time wins
                        }
                        return $b['correct_answers'] <=> $a['correct_answers']; // More correct answers win
                    });

                    foreach ($quizAttempts as $attempt) {
                        $attemptedQuestions = json_decode($attempt->attempted_question, true);
                        $quizQuestions = QuizQuestion::with(['quizAnswer' => function ($query) {
                            $query->select('id', 'question_id', 'answer', 'is_correct');
                        }])
                            ->where('quiz_id', $attempt->quiz_id)
                            ->select('id', 'quiz_id', 'question', 'priority', 'score')
                            ->get();

                        $correctAnswers = 0;
                        $totalScore = 0;

                        foreach ($quizQuestions as $question) {
                            foreach ($question->quizAnswer as $answer) {
                                foreach ($attemptedQuestions as $userAnswer) {
                                    if ($userAnswer['question_id'] == $question->id && $userAnswer['answer_id'] == $answer->id && $answer->is_correct) {
                                        $correctAnswers++;
                                        $totalScore += $question->score;
                                    }
                                }
                            }
                        }

                        $quizPercentage = count($quizQuestions) > 0 ? ($totalScore / $quizQuestions->sum('score')) * 100 : 0;

                        $formattedDate = Carbon::parse($attempt->created_at)->format('d F Y');
                        $formattedTime = Carbon::parse($attempt->created_at)->format('h:i A');

                        $startTime = strtotime($attempt->start_time);
                        $submissionTime = strtotime($attempt->submission_time);
                        $timeTakenSeconds = max(0, $submissionTime - $startTime);
                        $timeTakenFormatted = formatDuration($timeTakenSeconds);

                        // Determine rank of the current user attempt
                        $rank = array_search($userId, array_column($rankedUsers, 'user_id')) + 1;

                        $allQuizAttempts[] = [
                            'id' => $attempt->quiz->id,
                            'name' => $attempt->quiz->name,
                            'category_id' => $attempt->quiz->category->id,
                            'category_name' => $attempt->quiz->category->category_name,
                            'slug' => $attempt->quiz->slug,
                            'total_questions' => $quizQuestions->count(),
                            'correct_answers' => $correctAnswers,
                            'score' => $totalScore,
                            'total_quiz_marks' => $quizQuestions->sum('score'),
                            'time_taken' => $timeTakenFormatted,
                            'percentage' => round($quizPercentage, 2),
                            'created_date' => $formattedDate,
                            'created_time' => $formattedTime,
                            'rank' => $rank
                        ];
                    }
                }
            }


            return response()->json([
                'attemptedData' => $attemptedResponse,
                'quizWishlistData' => $quizWishlistData,
                'recommendedQuizzesData' => $recommendedQuizzesData,
                'overviewDetails' => $finalResponse,
                'chartData' => $chartData,
                'attemptedQuizListDropdown' => $attemptedQuizListDropdown,
                'rankResponse' => $rankResponse,
                'allQuizAttempts' => $allQuizAttempts ?? [],
            ]);
        } catch (Exception $e) {
            Log::error('Error in recommended_quiz: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            return response()->json([
                'status' => 500,
                'message' => Config::get('api_messages.went_wrong', 'Something went wrong'),
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function calculateRankings($allUserAttempts)
    {
        $rankedUsers = [];

        foreach ($allUserAttempts as $userAttempt) {
            $attemptedQuestions = json_decode($userAttempt->attempted_question, true) ?? [];
            $questions = QuizQuestion::with(['quizAnswer' => fn($q) => $q->select('id', 'question_id', 'answer', 'is_correct')])
                ->where('quiz_id', $userAttempt->quiz_id)
                ->select('id', 'quiz_id', 'question', 'priority', 'score')
                ->get();

            $correctAnswers = 0;
            $totalScore = 0;

            foreach ($questions as $question) {
                foreach ($attemptedQuestions as $userAnswer) {
                    foreach ($question->quizAnswer as $answer) {
                        if (
                            $userAnswer['question_id'] == $question->id &&
                            $userAnswer['answer_id'] == $answer->id &&
                            $answer->is_correct
                        ) {
                            $correctAnswers++;
                            $totalScore += $question->score;
                        }
                    }
                }
            }

            $timeTaken = max(0, strtotime($userAttempt->submission_time) - strtotime($userAttempt->start_time));

            $rankedUsers[] = [
                'user_id' => $userAttempt->user_id,
                'correct_answers' => $correctAnswers,
                'score' => $totalScore,
                'time_taken' => $timeTaken,
            ];
        }

        usort($rankedUsers, fn($a, $b) =>
        $b['correct_answers'] == $a['correct_answers'] ?
            $a['time_taken'] <=> $b['time_taken'] :
            $b['correct_answers'] <=> $a['correct_answers']);

        return $rankedUsers;
    }

    private function calculateAttemptStats($attempt, $rankedUsers, $userId)
    {
        $attemptedQuestions = json_decode($attempt->attempted_question, true) ?? [];
        $questions = QuizQuestion::with(['quizAnswer' => fn($q) => $q->select('id', 'question_id', 'answer', 'is_correct')])
            ->where('quiz_id', $attempt->quiz_id)
            ->select('id', 'quiz_id', 'question', 'priority', 'score')
            ->get();

        $correctAnswers = 0;
        $totalScore = 0;

        foreach ($questions as $question) {
            foreach ($attemptedQuestions as $userAnswer) {
                foreach ($question->quizAnswer as $answer) {
                    if (
                        $userAnswer['question_id'] == $question->id &&
                        $userAnswer['answer_id'] == $answer->id &&
                        $answer->is_correct
                    ) {
                        $correctAnswers++;
                        $totalScore += $question->score;
                    }
                }
            }
        }

        $quizPercentage = $questions->sum('score') > 0 ? ($totalScore / $questions->sum('score')) * 100 : 0;
        $timeTaken = $this->formatDuration(max(0, strtotime($attempt->submission_time) - strtotime($attempt->start_time)));
        $rank = array_search($userId, array_column($rankedUsers, 'user_id')) + 1;

        return [
            'id' => $attempt->quiz->id,
            'name' => $attempt->quiz->name,
            'category_id' => $attempt->quiz->category->id,
            'category_name' => $attempt->quiz->category->category_name,
            'slug' => $attempt->quiz->slug,
            'score' => $totalScore,
        ];
    }

    private function calculateAllUsersAverage($allUserAttempts, $quizIds)
    {
        $stats = [];

        foreach ($quizIds as $quizId) {
            $quizAttempts = $allUserAttempts->where('quiz_id', $quizId);
            $totalScore = 0;
            $attemptCount = 0;

            foreach ($quizAttempts as $attempt) {
                $attemptedQuestions = json_decode($attempt->attempted_question, true) ?? [];
                $questions = QuizQuestion::with(['quizAnswer' => fn($q) => $q->select('id', 'question_id', 'answer', 'is_correct')])
                    ->where('quiz_id', $quizId)
                    ->select('id', 'quiz_id', 'question', 'priority', 'score')
                    ->get();

                $score = 0;

                foreach ($questions as $question) {
                    foreach ($attemptedQuestions as $userAnswer) {
                        foreach ($question->quizAnswer as $answer) {
                            if (
                                $userAnswer['question_id'] == $question->id &&
                                $userAnswer['answer_id'] == $answer->id &&
                                $answer->is_correct
                            ) {
                                $score += $question->score;
                            }
                        }
                    }
                }

                $totalScore += $score;
                $attemptCount++;
            }

            $stats[$quizId] = [
                'average_score' => $attemptCount > 0 ? round($totalScore / $attemptCount, 2) : 0,
                'total_attempts' => $attemptCount
            ];
        }

        return $stats;
    }

    private function formatDuration($seconds)
    {
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $seconds = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);
    }

    //    Assement Api For Job Tag Used


    public function get_quiz_categories(Request $request)
    {
        try {
            // Validate category_id if provided
            $validator = Validator::make($request->all(), [
                'category_id' => 'nullable|integer|exists:wa_quiz_categories,id',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Fetch all categories
            $categories = QuizCategory::select('id', 'category_name','category_type')
                ->where('status_id', 125) // Assuming active status, matching quiz_list_bycategory
                ->where('category_type', 1)
                ->orderBy('category_name')
                ->get();

            if ($categories->isEmpty()) {
                return response()->json(data_res(201, Config::get('api_messages.quiz_list_not_found'), []), 201);
            }

            // Prepare response data
            $responseData = [
                'categories' => $categories,
            ];

            // Fetch sub-categories if category_id is provided
           if ($request->has('category_id')) {
    $subCategories = QuizSubCategory::select('id', 'sub_category_name')
        ->where('category_id', $request->category_id)
        ->where('status_id', 125) // Assuming active status
        ->orderBy('sub_category_name')
        ->get()
        ->reject(function($sub) {
            return strtolower($sub->sub_category_name) === 'other';
        });

    $responseData['sub_categories'] = $subCategories->isEmpty() ? [] : $subCategories;
}

            return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), $responseData), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while fetching quiz categories: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function recommend_quizzes_for_recruiter(Request $request)
    {
        try {
            // Validate request inputs
            $validator = Validator::make($request->all(), [
                'job_id' => 'required|exists:wa_job_basic_details,id'
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Fetch job basic details with industry and functional area
            $jobBasicDetails = JobBasicDetail::with('industry:id,name', 'functionalArea:id,name')
                ->where('id', $request->job_id)
                ->select('id', 'job_title', 'functional_area_id', 'industry_id')
                ->first();

            if (!$jobBasicDetails) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), 'Job not found'), 201);
            }

            // Extract terms from jobBasicDetails
            $jobTitleTerms = array_filter(explode(' ', trim($jobBasicDetails->job_title)));
            $industryTerms = array_filter(explode(' ', trim($jobBasicDetails->industry->name)));
            $functionalAreaTerms = array_filter(explode(' ', trim($jobBasicDetails->functionalArea->name)));

            // Combine all terms for matching
            $allTerms = array_unique(array_merge($jobTitleTerms, $industryTerms, $functionalAreaTerms));

            // Log search terms for debugging
            Log::info('Quiz recommendation search terms', [
                'job_title' => $jobTitleTerms,
                'industry' => $industryTerms,
                'functional_area' => $functionalAreaTerms,
                'all_terms' => $allTerms,
            ]);

            // Build quiz query with joins for category and sub-category
            $excludedQuizIds = [];

            if ($request->job_id) {
                $excludedQuizIds = QuizJobTagged::where('job_id', $request->job_id)
                    ->pluck('quiz_id')
                    ->toArray();
            }

            $quizQuery = Quiz::with([
                'category:id,category_name,slug'
            ])
                ->select(
                    'wa_quizzes.id',
                    'wa_quizzes.category_id',
                    'wa_quizzes.sub_category_id',
                    'wa_quizzes.assessment_sub_category_other_name',
                    'wa_quizzes.name',
                    'wa_quizzes.slug',
                    'wa_quizzes.about',
                    'wa_quizzes.image',
                    'wa_quizzes.duration',
                    'wa_quizzes.priority',
                    'wa_quizzes.status_id',
                    'wa_quizzes.login_required',
                    'wa_quizzes.premium_status',
                    'wa_quizzes.amount',
                    'wa_quizzes.discounted_price',
                    'wa_quizzes.reattempt_after',
                    'wa_quizzes.difficulty_level',
                    'wa_quizzes.create_by_id',
                    'wa_quizzes.question_to_attempt',
                    'wa_quizzes.created_at'
                )
                ->leftJoin('wa_quiz_categories', 'wa_quizzes.category_id', '=', 'wa_quiz_categories.id')
                ->leftJoin('wa_quiz_sub_categories', 'wa_quizzes.sub_category_id', '=', 'wa_quiz_sub_categories.id')
                ->withCount([
                    'quiz_question as quiz_question_count' => function ($query) {
                        $query->where('status_id', 125);
                    }
                ])
                ->where('wa_quizzes.status_id', 125)
                ->whereNotIn('wa_quizzes.id', $excludedQuizIds) // 👈 Exclude already tagged quizzes
                ->having('quiz_question_count', '>', 0);

            // Build LIKE conditions for search terms
            $quizQuery->where(function ($query) use ($allTerms) {
                foreach ($allTerms as $term) {
                    $query->orWhere('wa_quizzes.name', 'LIKE', '%' . $term . '%')
                        ->orWhere('wa_quizzes.about', 'LIKE', '%' . $term . '%')
                        ->orWhere('wa_quiz_categories.category_name', 'LIKE', '%' . $term . '%')
                        ->orWhere('wa_quiz_sub_categories.sub_category_name', 'LIKE', '%' . $term . '%');
                }
            });

            // Fetch the filtered quizzes
            $quiz_list = $quizQuery->take(9)->get();


            // Log query results for debugging
            Log::info('Quiz recommendation results', [
                'count' => $quiz_list->count(),
                'quizzes' => $quiz_list->toArray(),
            ]);

            if ($quiz_list->isEmpty()) {
                return response()->json(data_res(201, Config::get('api_messages.quiz_list_not_found'), []), 201);
            }

            return response()->json(data_res(200, Config::get('api_messages.quiz_category_added'), $quiz_list->toArray()), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while recommending quizzes: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }


    public function quiz_create(Request $request)
    {
        try {
            // Log request details for debugging

            // Check if user is authenticated
            $authUser = AuthUser();
            if (!$authUser || $authUser === false) {
                return response()->json(data_res(201, Config::get('api_messages.unauthenticated'), ''), 201);
            }

            // Get user ID
            $userId = $authUser->id;

            // Use query parameters if present, else fall back to request body
            $input = $request->query() ?: $request->all();


            // Validation rules
            $validator = Validator::make($input, [
                'quiz_id' => 'nullable|numeric|exists:wa_quizzes,id',
                'category_id' => 'required|numeric|exists:wa_quiz_categories,id',
                'sub_category_id' => 'nullable|numeric|exists:wa_quiz_sub_categories,id',
                'name' => [
                    'required',
                    'string',
                    Rule::unique('wa_quizzes', 'name')->ignore($input['quiz_id'] ?? null),
                ],
                'about' => 'required|string|min:250|max:500',
                'image' => ($input['quiz_id'] ?? null)
                    ? 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048'
                    : 'required|image|mimes:jpeg,png,jpg,webp|max:2048',
                'file' => ($input['quiz_id'] ?? null) ? 'nullable|mimes:csv,txt,xls,xlsx|max:2048' : 'required|mimes:csv,txt,xls,xlsx|max:2048',
                'duration' => 'required|integer|min:1|max:60',
                'job_id' => 'required|integer',
                // 'job_id' => 'required|integer|exists:wa_job_basic_details,id',
                'user_view_answers' => 'required|in:No,Yes',
                'question_to_attempt' => 'required|integer|min:0|max:60',
                'can_company_tag' => 'required',
                'quiz_keywords' => 'required|array|min:1',
                'quiz_keywords.*' => 'string|max:255',
                'difficulty_level' => 'required|integer|in:0,1,2',
                'stage' => 'required|string',
                'assessment_sub_category_other_name' => 'nullable|string|max:255',
            ]);
            $validator->sometimes('assessment_sub_category_other_name', 'required|string|max:255', function ($input) {
                if (!empty($input->sub_category_id)) {
                    $subCat = QuizSubCategory::find($input->sub_category_id);
                    return $subCat && strtolower($subCat->sub_category_name) === 'other';
                }
                return false;
            });


            // Validate file separately (from body)
            if ($request->hasFile('file')) {
                $fileValidator = Validator::make($request->all(), [
                    'file' => 'required|file|mimes:csv,xlsx,xls',
                ]);
                if ($fileValidator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $fileValidator->errors()), 201);
                }
            }

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            DB::beginTransaction();
            $userId = AuthUser()->id;

            $assessment_count = Quiz::where('create_by_id', $userId)
                ->count();
            if (!$request->quiz_id) {
                $quizCount = Quiz::where([
                    'create_by_id' => $userId,
                    'job_id'       => $request->job_id,
                    'stage'        => $request->stage
                ])->count();

                if ($quizCount >= 5) {
                    return response()->json(data_res(201, 'Maximum 5 quizzes allowed for this job at the requested stage.', null), 201);
                }
            }
            // Prepare data for insertion or update
            $data = array_intersect_key($input, array_flip([
                'category_id',
                'sub_category_id',
                'assessment_sub_category_other_name',
                'name',
                'about',
                'duration',
                'job_id',
                'priority',
                'login_required',
                'user_view_answers',
                'question_to_attempt',
                'can_company_tag',
                'quiz_keywords',
                'premium_status',
                'amount',
                'discounted_price',
                'discount_check',
                'reattempt_after',
                'difficulty_level',
                'assessment_type',
                'revenue_share',
                'quiz_live_date',
            ]));

            // Set Defaults
            $data['status_id'] = 126; // Pending status
            $data['slug'] = Str::slug($input['name']);
            $data['discount_check'] = 0;
            if ($request->quiz_id == null) {
                $data['priority'] = $assessment_count + 1;
            }
            $data['premium_status'] = (bool) ($input['premium_status'] ?? 0);
            $data['job_id'] = $input['job_id'];
            $data['stage'] = $input['stage'];
            $data['assessment_sub_category_other_name'] = $input['assessment_sub_category_other_name'] ?? null;
            $data['can_company_tag'] = $input['can_company_tag'];
            $data['duration'] = $input['duration'] * 60;
            $data['assessment_type'] = 'promotional';
            $data['quiz_keywords'] = array_values(array_unique(array_filter(array_map('trim', $input['quiz_keywords'] ?? []))));
            $data['premium_status'] = 0;
            $data['login_required'] = 1;
            $data['reattempt_after'] = 0;
            $data['create_by_id'] = $userId;
            $data['create_by_ip'] = $request->ip();


            // Handle image upload (from body)
            // if ($request->hasFile('image')) {
            // $path = Storage::disk('s3')->put('quiz_image', $request->file('image'));
            // $data['image'] = Storage::disk('s3')->url($path);
            // }
            if ($request->hasFile('image')) {
                $image = $request->file('image');
                $imageName = time() . '_' . $image->getClientOriginalName();

                // Move file to public/assets/quiz_image
                $image->move(public_path('assets/quiz_image'), $imageName);

                // Store path relative to public folder
                $data['image'] = asset('assets/quiz_image/' . $imageName);
            }

            // Create or update quiz
            $import_status = null;
            $jobTaggedData = [];
            if ($input['quiz_id'] ?? null) {
                $quiz = Quiz::with('quizSubCategory')->findOrFail($input['quiz_id']);
                if ($quiz->quizSubCategory && $quiz->quizSubCategory->sub_category_name != "Other") {
                    $quiz->assessment_sub_category_other_name = null;
                }
                $data['update_by_id'] = $userId;
                $data['update_by_ip'] = $request->ip();
                $quiz->update($data);
                $message = Config::get('api_messages.quiz_updated');
                $quiz_id = $input['quiz_id'];
            } else {
                $quiz = Quiz::create($data);
                $existingCount = QuizJobTagged::where([
                    'job_id'       => $request->job_id,
                    'stage'        => $request->stage,
                    'create_by_id' => AuthUser()->id,
                ])->count();

                if ($existingCount <= 5) {
                    $jobTaggedData['job_id']       = $request->job_id;
                    $jobTaggedData['quiz_id']      = $quiz->id;
                    $jobTaggedData['stage']        = $request->stage;
                    $jobTaggedData['create_by_id'] = AuthUser()->id;

                    QuizJobTagged::create($jobTaggedData);
                }

                $message = Config::get('api_messages.quiz_added');
                $quiz_id = $quiz->id;
            }

            // Import questions from Excel/CSV if provided (for both create and update)
            // In quiz_create function, replace the Excel import try-catch block with this:
            if ($request->hasFile('file')) {
                try {
                    Excel::import(new QuizQuestionsImport($quiz_id), $request->file('file'));
                    $import_status = 'Questions imported successfully';
                } catch (\Illuminate\Validation\ValidationException $e) {
                    $errors = $e->errors();
                    $errorMessages = [];
                    foreach ($errors as $field => $messages) {
                        foreach ($messages as $message) {
                            $errorMessages[] = $message;
                        }
                    }
                    Log::error('Validation errors during quiz question import', [
                        'user_id' => $userId,
                        'quiz_id' => $quiz_id,
                        'file' => $request->file('file')->getClientOriginalName(),
                        'errors' => $errorMessages,
                    ]);
                    DB::rollBack();
                    return response()->json(data_res(422, 'Validation errors occurred during question import', ['errors' => $errorMessages]), 422);
                } catch (\Exception $e) {
                    Log::error('Error importing quiz questions', [
                        'user_id' => $userId,
                        'quiz_id' => $quiz_id,
                        'file' => $request->file('file')->getClientOriginalName(),
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);
                    DB::rollBack();
                    return response()->json(data_res(500, 'Error importing quiz questions: ' . $e->getMessage(), ''), 500);
                }
            }

            DB::commit();

            if ($request->quiz_id) {
                return response()->json(data_res(200, 'Quiz details updated successfully', [
                    'quiz_id' => $quiz_id,
                    'name' => $quiz->name,
                    'slug' => $quiz->slug,
                    'import_status' => $import_status,
                ]), 200);
            }
            return response()->json(data_res(200, 'Quiz details created successfully', [
                'quiz_id' => $quiz_id,
                'name' => $quiz->name,
                'slug' => $quiz->slug,
                'import_status' => $import_status,
            ]), 200);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('An exception occurred while adding/updating quiz: ' . $e->getMessage(), [
                'request' => $request->all(),
                'query' => $request->query(),
                'auth_key' => $request->header('authkey'),
                'auth_user' => AuthUser() ? AuthUser()->toArray() : null,
                'file' => $request->hasFile('file') ? $request->file('file')->getClientOriginalName() : null,
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function create_quiz_view(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'job_id'  => 'required|integer|exists:wa_job_basic_details,id',
                'quiz_id' => 'required|numeric|exists:wa_quizzes,id',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, 'Invalid input', $validator->errors()), 201);
            }

            // Load quiz with category and subcategory names only
            $quiz = Quiz::select(
                'id',
                'category_id',
                'sub_category_id',
                'name',
                'slug',
                'about',
                'image',
                'duration',
                'question_to_attempt',
                'difficulty_level',
                'quiz_keywords',
                'user_view_answers',
                'can_company_tag',
                'job_id'
            )
                ->with([
                    'category:id,category_name',
                    'quizSubCategory:id,sub_category_name'
                ])
                ->where('id', $request->quiz_id)
                ->where('job_id', $request->job_id)
                ->first();

            if (!$quiz) {
                return response()->json(data_res(201, 'Quiz not found', []), 201);
            }

            // Add category and subcategory names to root
            $quiz->category_name = optional($quiz->category)->category_name;
            $quiz->sub_category_name = optional($quiz->quizSubCategory)->sub_category_name;

            // Remove the unwanted nested category objects
            unset($quiz->category);
            unset($quiz->quizSubCategory);

            // Format additional fields if needed
            $quiz->difficulty_level_text = match ((int)$quiz->difficulty_level) {
                0 => 'Beginner',
                1 => 'Intermediate',
                2 => 'Advanced',
                default => 'Unknown',
            };

            return response()->json([
                'status' => 200,
                'message' => 'Quiz details retrieved successfully',
                'data' => [
                    'id' => $quiz->id,
                    'category_id' => $quiz->category_id,
                    'sub_category_id' => $quiz->sub_category_id,
                    'name' => $quiz->name,
                    'slug' => $quiz->slug,
                    'about' => $quiz->about,
                    'image' => $quiz->image,
                    'duration' => $quiz->duration,
                    'question_to_attempt' => $quiz->question_to_attempt,
                    'difficulty_level' => $quiz->difficulty_level,
                    'quiz_keywords' => $quiz->quiz_keywords,
                    'user_view_answers' => $quiz->user_view_answers,
                    'can_company_tag' => $quiz->can_company_tag,
                    'job_id' => $quiz->job_id,
                    'difficulty_level_text' => $quiz->difficulty_level_text,
                    'category_name' => optional($quiz->category)->name,
                    'sub_category_name' => optional($quiz->quizSubCategory)->name,
                ]
            ]);
        } catch (Exception $e) {
            Log::error("Error fetching quiz details: {$e->getMessage()} at {$e->getFile()}:{$e->getLine()}");
            return response()->json(data_res(500, 'Something went wrong', []), 500);
        }
    }


    public function create_quiz_job_tagged(Request $request)
    {
        try {
            // Validate the request
            $validator = Validator::make($request->all(), [
                'job_id'  => 'required|integer',
                'quiz_id' => 'required|numeric|exists:wa_quizzes,id',
                'stage'   => 'required|in:Apply,Shortlist',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid') ?? 'Invalid input', $validator->errors()), 201);
            }

            // Check for duplicate tag with same job_id, quiz_id, and stage
            $existingTagged = QuizJobTagged::where('job_id', $request->job_id)
                ->where('quiz_id', $request->quiz_id)
                ->where('stage', $request->stage)
                ->exists();

            if ($existingTagged) {
                return response()->json(data_res(201, 'This quiz is already tagged to the job for this stage.', []), 201);
            }

            // Count quizzes tagged for this job_id and stage
            $quizCount = QuizJobTagged::where('job_id', $request->job_id)
                ->where('stage', $request->stage)
                ->count();

            if ($quizCount >= 5) {
                return response()->json(data_res(
                    201,
                    "Maximum 5 quizzes allowed for the '{$request->stage}' stage for this job.",
                    []
                ), 201);
            }

            // Create new tag
            $data = [
                'job_id'       => $request->job_id,
                'quiz_id'      => $request->quiz_id,
                'stage'        => $request->stage,
                'create_by_id' => AuthUser()->id,
            ];

            $quizJobTagged = QuizJobTagged::create($data);

            return response()->json(data_res(200, 'Quiz job tagged created successfully.', [
                'job_id'  => $quizJobTagged->job_id,
                'quiz_id' => $quizJobTagged->quiz_id,
                'stage'   => $quizJobTagged->stage,
            ]), 200);
        } catch (Exception $e) {
            Log::error("Error processing quiz job tagged: {$e->getMessage()} at {$e->getFile()}:{$e->getLine()}");
            return response()->json(data_res(500, Config::get('api_messages.went_wrong') ?? 'Something went wrong', []), 500);
        }
    }

    public function get_question_details(Request $request)
    {
        try {
            // Validate the request
            $validator = Validator::make($request->all(), [
                'question_id' => 'required|integer|exists:wa_quiz_questions,id',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid') ?? 'Invalid input', $validator->errors()), 201);
            }

            // Query question details with answers
            $question = QuizQuestion::with(['quizAnswer' => function ($query) {
                $query->select('id', 'question_id', 'answer', 'is_correct', 'weightage');
            }])
                ->select([
                    'id',
                    'quiz_id',
                    'question',
                    'score',
                ])
                ->where('id', $request->question_id)
                ->first();

            // Check if question exists
            if (!$question) {
                return response()->json(data_res(201, Config::get('api_messages.question_not_found') ?? 'Question not found', []), 201);
            }

            // Transform answers into options format and find correct answer
            $correctAnswerIndex = null;
            $question->options = array_values($question->quizAnswer->map(function ($answer, $index) use (&$correctAnswerIndex) {
                if ($answer->is_correct) {
                    $correctAnswerIndex = $index;
                }
                return [
                    'answer' => $answer->answer
                ];
            })->toArray());

            // Set correct_answer as 1-based index (1, 2, 3, ...)
            $question->correct_answer = $correctAnswerIndex !== null ? $correctAnswerIndex + 1 : null;

            // Remove the quizAnswer relationship from the response
            unset($question->quizAnswer);

            return response()->json(data_res(200, Config::get('api_messages.question_details') ?? 'Question details retrieved successfully', $question), 200);
        } catch (Exception $e) {
            Log::error("Error fetching question details: {$e->getMessage()} at {$e->getFile()}:{$e->getLine()}");
            return response()->json(data_res(500, Config::get('api_messages.went_wrong') ?? 'Something went wrong', []), 500);
        }
    }

    public function quiz_update_question(Request $request)
    {
        try {
            $question_id = $request->id;

            // Validation rules
            $validator = Validator::make($request->all(), [
                'id' => [
                    'required',
                    'numeric',
                    Rule::exists('wa_quiz_questions', 'id')->where(function ($query) use ($question_id) {
                        $query->where('id', $question_id);
                    }),
                ],
                'question' => 'required|string',
                'options' => 'required|array|min:1',
                'options.*.answer' => 'required|string|max:400',
                'correct_answer' => 'required|numeric|min:1'
            ], [
                'question.required' => 'The question field is required.',
                'question.string' => 'The question must be a string.',
                'options.required' => 'At least one option is required.',
                'options.array' => 'The options must be an array.',
                'options.*.answer.required' => 'Each option answer is required.',
                'options.*.answer.string' => 'Each option must be a string.',
                'options.*.answer.max' => 'Each option cannot exceed 400 characters.',
                'correct_answer.required' => 'The correct answer is required.',
                'correct_answer.numeric' => 'The correct answer must be a number.',
                'correct_answer.min' => 'Correct answer must be a valid option index (starting from 1).',
            ]);

            if ($validator->fails()) {
                $formattedErrors = [];
                foreach ($validator->errors()->getMessages() as $field => $messages) {
                    foreach ($messages as $message) {
                        $formattedErrors[] = [
                            'field' => $field,
                            'message' => $message
                        ];
                    }
                }

                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $formattedErrors
                ], 422);
            }

            $question = QuizQuestion::find($question_id);
            if (!$question) {
                return response()->json(data_res(404, 'Question not found', []), 404);
            }

            DB::beginTransaction();

            // Update the question
            $question->update([
                'question' => $request->question,
            ]);

            // Delete existing answers
            $question->quizAnswer()->delete();

            // Recreate answer options
            foreach ($request->options as $index => $option) {
                $isCorrect = ($index + 1 == $request->correct_answer) ? 1 : 0;
                $question->quizAnswer()->create([
                    'question_id' => $question_id,
                    'answer' => $option['answer'],
                    'weightage' => $isCorrect ? 1 : 0,
                    'is_correct' => $isCorrect,
                ]);
            }

            DB::commit();

            // Prepare response
            $question = QuizQuestion::with(['quizAnswer' => function ($query) {
                $query->select('id', 'question_id', 'answer', 'is_correct', 'weightage');
            }])
                ->select(['id', 'quiz_id', 'question', 'score', 'type', 'priority'])
                ->where('id', $question_id)
                ->first();

            $correctAnswerIndex = null;
            $question->options = array_values($question->quizAnswer->map(function ($answer, $index) use (&$correctAnswerIndex) {
                if ($answer->is_correct) {
                    $correctAnswerIndex = $index;
                }
                return [
                    'answer' => $answer->answer,
                    'weightage' => $answer->weightage ?? 0
                ];
            })->toArray());

            $question->correct_answer = $correctAnswerIndex !== null ? $correctAnswerIndex + 1 : null;

            unset($question->quizAnswer);

            return response()->json(data_res(200, 'Question updated successfully', $question), 200);
        } catch (Exception $e) {
            DB::rollBack();
            Log::error("Error updating question: {$e->getMessage()} at {$e->getFile()}:{$e->getLine()}");

            return response()->json(data_res(500, 'Something went wrong', []), 500);
        }
    }



    public function delete_assement_details(Request $request)
    {
        try {
            // Case 1: Delete Quiz, its Questions, and their Answers
            if ($request->quiz_delete == true) {
                $validator = Validator::make($request->all(), [
                    'job_id'  => 'required|integer',
                    'quiz_id' => 'required|integer|exists:wa_quizzes,id',
                ]);

                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }

                $quiz = Quiz::where('id', $request->quiz_id)
                    ->where('job_id', $request->job_id)
                    ->where('create_by_id', AuthUser()->id)
                    ->first();

                if (!$quiz) {
                    $quizJobTaggedDeleted = QuizJobTagged::where('quiz_id', $request->quiz_id)
                        ->where('job_id', $request->job_id)
                        ->delete();

                    if ($quizJobTaggedDeleted) {
                        return response()->json(data_res(200, 'Quiz and all associated questions and answers deleted successfully.', []), 200);
                    } else {
                        return response()->json(data_res(500, 'Failed to delete associated quiz-job link.', []), 500);
                    }
                }

                $quizQuestions = QuizQuestion::where('quiz_id', $quiz->id)->get();

                foreach ($quizQuestions as $question) {
                    QuizAnswer::where('question_id', $question->id)->delete();
                }

                QuizQuestion::where('quiz_id', $quiz->id)->delete();
                QuizJobTagged::where('quiz_id', $quiz->id)->where('job_id', $quiz->job_id)->delete();
                $quiz->delete();

                return response()->json(data_res(200, 'Quiz and all associated questions and answers deleted successfully.', []), 200);
            }

            // Case 2: Delete a specific Question and its Answers
            if ($request->question_delete == true) {
                $validator = Validator::make($request->all(), [
                    'question_id' => 'required|integer|exists:wa_quiz_questions,id',
                ]);

                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }

                $question = QuizQuestion::find($request->question_id);

                if (!$question) {
                    return response()->json(data_res(201, 'Question not found.', []), 201);
                }

                $quiz = Quiz::where('id', $question->quiz_id)
                    ->where('create_by_id', AuthUser()->id)
                    ->first();

                if (!$quiz) {
                    return response()->json(data_res(403, 'Unauthorized to delete this question.', []), 403);
                }

                QuizAnswer::where('question_id', $question->id)->delete();
                $question->delete();

                return response()->json(data_res(200, 'Question and its answers deleted successfully.', []), 200);
            }




            // Case 3: Delete All Questions and Answers for a Quiz
            if ($request->question_delete_all == true) {
                $validator = Validator::make($request->all(), [
                    'quiz_id' => 'required|integer|exists:wa_quizzes,id',
                ]);

                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }

                // Check that the quiz belongs to the authenticated user
                $quiz = Quiz::where('id', $request->quiz_id)
                    ->where('create_by_id', AuthUser()->id)
                    ->first();

                if (!$quiz) {
                    return response()->json(data_res(403, 'Unauthorized access or quiz not found.', []), 403);
                }

                $quizQuestions = QuizQuestion::where('quiz_id', $request->quiz_id)->get();

                foreach ($quizQuestions as $question) {
                    QuizAnswer::where('question_id', $question->id)->delete();
                }

                QuizQuestion::where('quiz_id', $request->quiz_id)->delete();

                return response()->json(data_res(200, 'All questions and answers for the quiz deleted successfully.', []), 200);
            }


            return response()->json(data_res(400, 'No valid delete flag provided in the request.', []), 400);
        } catch (\Exception $e) {
            return response()->json(data_res(500, 'Something went wrong.', ['error' => $e->getMessage()]), 500);
        }
    }

    public function user_quiz_result(Request $request)
    {
        try {
            // Retrieve the user's quiz response
            $validator = Validator::make($request->all(), [
                'quiz_id' => 'required|exists:wa_quizzes,id',
                'job_seeker_id' => 'required|exists:wa_job_seekers,id',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Fetch the quiz attempt either by user ID or email if AuthUser() is null
            if (AuthUser() && AuthUser()->id != null) {
                $existingAttempt = QuizUserResponse::with('quiz:id,name,category_id,slug,about,image', 'quiz.category:id,category_name')
                    ->where('user_id', $request->job_seeker_id)
                    ->where('quiz_id', $request->quiz_id)
                    ->select('id', 'user_id', 'quiz_id', 'attempted_question', 'question_list', 'submission_time', 'start_time', 'created_at')
                    ->latest()
                    ->first();
            }

            if (!$existingAttempt) {
                return response()->json(data_res(201, 'Quiz response not found', []), 201);
            }

            // Calculate time difference
            $timeDifference = null;
            if ($existingAttempt->submission_time && $existingAttempt->start_time) {
                $submissionTime = Carbon::parse($existingAttempt->submission_time);
                $startTime = Carbon::parse($existingAttempt->start_time);
                $differenceInSeconds = $submissionTime->diffInSeconds($startTime);
                $timeDifference = gmdate('H:i:s', $differenceInSeconds); // Format to HH:MM:SS
            }

            // Parse question_list and attempted_question
            $questionList = json_decode($existingAttempt->question_list, true) ?? [];
            $attemptedQuestions = json_decode($existingAttempt->attempted_question, true) ?? [];

            // Fetch correct answers from QuizAnswer to validate attempts
            $questionIds = array_column($questionList, 'id');
            $quizAnswers = QuizAnswer::whereIn('question_id', $questionIds)
                ->select('id', 'question_id', 'answer', 'is_correct')
                ->get()
                ->groupBy('question_id');

            // Initialize metrics
            $totalQuestions = count($questionList);
            $totalAttempted = 0;
            $trueAttemptsCount = 0;
            $incorrectAttemptsCount = 0;



            $totalSkipped = $totalQuestions - $totalAttempted;

            // Fetch all user scores for ranking
            $allUserAttempts = QuizUserResponse::where('quiz_id', $request->quiz_id)
                ->select('id', 'user_id', 'attempted_question', 'email', 'question_list')
                ->get();

            $userScores = $allUserAttempts->map(function ($attempt) use ($quizAnswers) {
                $attemptedQuestions = json_decode($attempt->attempted_question, true) ?? [];
                $questionList = json_decode($attempt->question_list, true) ?? [];
                $questionIds = array_column($questionList, 'id');
                $userTrueAttempts = 0;

                foreach ($attemptedQuestions as $attempted) {
                    $questionId = $attempted['question_id'];
                    if (in_array($questionId, $questionIds)) {
                        $dbAnswer = $quizAnswers->get($questionId, collect())->firstWhere('id', $attempted['answer_id']);
                        if ($dbAnswer && $dbAnswer->is_correct) {
                            $userTrueAttempts++;
                        }
                    }
                }

                return [
                    'user_id' => $attempt->user_id,
                    'email' => $attempt->email ?? null,
                    'true_attempts' => $userTrueAttempts,
                ];
            })->sortByDesc('true_attempts')->values()->toArray();

            $currentUserId = AuthUser() ? AuthUser()->id : null;
            $currentUserEmail = AuthUser() ? null : $request->email;

            // Calculate rank
            $rank = collect($userScores)->search(function ($score) use ($currentUserId, $currentUserEmail) {
                if ($currentUserId) {
                    return $score['user_id'] == $currentUserId;
                } else {
                    return $score['email'] == $currentUserEmail;
                }
            }) + 1;

            // Fetch latest blogs


            $quizDetails = Quiz::where('id', $request->quiz_id)
                ->select('id', 'name', 'slug', 'user_view_answers')
                ->first();

            $responseData = [
                'total_questions' => $totalQuestions,
                'total_attempted' => $totalAttempted,
                'total_skipped' => $totalSkipped,
                'true_attempts' => $trueAttemptsCount,
                'incorrect_attempts' => $incorrectAttemptsCount,
                'timeDifference' => $timeDifference,
                'rank' => $rank,
                'score' => $trueAttemptsCount,
                'created_at' => $existingAttempt->created_at,
                'quizDetails' => $quizDetails,
            ];

            return response()->json(data_res(200, 'Quiz result fetched successfully', $responseData), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while fetching quiz result: ' . $e->getMessage());
            return response()->json(data_res(500, 'Something went wrong', ''), 500);
        }
    }
}
