<?php

namespace App\Http\Controllers\Api\V1\Company;

use Exception;
use Illuminate\Http\Request;
use App\Models\Common\Entity;
use App\Models\Company\FaqDetails;
use App\Models\Job\JobBasicDetail;
use Illuminate\Support\Facades\DB;
use App\Models\Company\FormDetails;
use App\Models\Company\NewsDetails;
use App\Models\JobSeeker\JobSeeker;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\Company\AboutDetails;
use App\Models\Company\BasicDetails;
use App\Models\Company\AwardsDetails;
use App\Models\Company\CompanyRating;
use Illuminate\Support\Facades\Cache;
use App\Models\Company\SurveyResponse;
use Illuminate\Support\Facades\Config;
use App\Models\Company\CompanyCategory;
use App\Models\Company\CompanyFollower;
use App\Models\Company\OverviewDetails;
use App\Models\Company\CatalogueDetails;
use Illuminate\Support\Facades\Validator;
use App\Models\Company\SisterCompanyDetails;
use App\Models\Company\ProductServiceDetails;
use App\Models\Company\CompanyPricingPageForm;
use App\Models\Company\JobsAvailabilityDetails;
use App\Models\Recruiter\RecruiterCompanyDetail;
use App\Notifications\JobSeeker\CompanyUpdateNotification;

class CompanyDetailsController extends Controller
{
    public function company_category_list()
    {
        $companyCategory = CompanyCategory::get(['id', 'name', 'slug']);
        return response()->json(data_res(200, 'Company category list', $companyCategory), 200);
    }
    public function all_company_list(Request $request)
    {
        try {
            $companyId = $request->company_id;  // Filter by company name
            $industryId = $request->industry_id;  // Filter by industry name
            $companyCategoryId = $request->company_category_id;   // Filter by industry name
            $perPage = $request->per_page ?? 12;  // Number of results per page
            $sortOrder = $request->sort_order ?? 'created_at_desc';  // Default sorting

            $companyDetails = BasicDetails::with([
                'company:id,name,short_code',
                'overview:id,company_id,industry_id',
                'overview.industry:id,name',
                'rating' => function ($query) {
                    $query->selectRaw('company_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                        ->groupBy('company_id');
                },
                'followers' => function ($query) {
                    $query->selectRaw('company_id, COUNT(*) as followers_count')
                        ->groupBy('company_id');
                }
            ])
                ->when($companyId, function ($query) use ($companyId) {
                    $query->whereHas('company', function ($subQuery) use ($companyId) {
                        $subQuery->where('id', $companyId);
                    });
                })
                ->when($industryId, function ($query) use ($industryId) {
                    $query->whereHas('overview', function ($subQuery) use ($industryId) {
                        $subQuery->where('industry_id', $industryId);
                    });
                })
                ->when($companyCategoryId, function ($query) use ($companyCategoryId) {
                    $query->whereHas('overview', function ($subQuery) use ($companyCategoryId) {
                        $subQuery->where('company_category_id', $companyCategoryId);
                    });
                });
            // Sorting logic based on sort_order parameter
            if ($sortOrder === 'a_to_z') {
                $companyDetails->join('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'asc');
            } elseif ($sortOrder === 'created_at_asc') {
                $companyDetails->orderBy('created_at', 'asc');
            } else {
                // Default is 'created_at_desc'
                $companyDetails->orderByDesc('created_at');
            }

            $companyDetails = $companyDetails->where('wa_cm_basic_details.status', 'Active')->paginate($perPage);

            $companyDetails->each(function ($company) {
                if ($company->relationLoaded('rating') && $company->rating->isEmpty()) {
                    $company->setRelation('rating', collect([
                        (object)[
                            'company_id' => $company->id,
                            'avg_rating' => "0",
                            'reviews' => 0,
                        ]
                    ]));
                }

                if ($company->relationLoaded('followers') && $company->followers->isEmpty()) {
                    $company->setRelation('followers', collect([
                        (object)[
                            'company_id' => $company->id,
                            'followers_count' => 0,
                        ]
                    ]));
                }
            });

            $currentPage = $companyDetails->currentPage();
            $lastPage = $companyDetails->lastPage();

            $paginationLinks = [];
            $paginationLinks[] = [
                'url' => $companyDetails->previousPageUrl(),
                'label' => '&laquo; Previous',
                'active' => false
            ];
            for ($i = 1; $i <= $lastPage; $i++) {
                if ($i == $currentPage) {
                    $paginationLinks[] = [
                        'url' => null,
                        'label' => $i,
                        'active' => true
                    ];
                } elseif ($i == 1 || $i == $lastPage || ($i >= $currentPage - 2 && $i <= $currentPage + 2)) {
                    $paginationLinks[] = [
                        'url' => $companyDetails->url($i),
                        'label' => $i,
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
                'url' => $companyDetails->nextPageUrl(),
                'label' => 'Next &raquo;',
                'active' => false
            ];

            // Return the response including the followers count
            return response()->json(data_res(
                200,
                'All company list',
                [
                    'data' => $companyDetails->items(), // Each item will have followers_count included
                    'links' => $paginationLinks,
                    'from' => $companyDetails->firstItem(),
                    'to' => $companyDetails->lastItem(),
                    'total' => $companyDetails->total()
                ]
            ), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while all company list ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function featured_company_list(Request $request)
    {
        try {

            $companyName = $request->company_name;  // Replace with the desired company name
            $industryName = $request->industry_name;

            $companyDetails = BasicDetails::with([
                'company:id,name,short_code',
                'overview:id,company_id,industry_id',
                'overview.industry:id,name',
                'rating' => function ($query) {
                    $query->selectRaw('company_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                        ->groupBy('company_id');
                },
                'followers' => function ($query) {
                    // Count the number of followers
                    $query->selectRaw('company_id, COUNT(*) as followers_count')
                        ->groupBy('company_id');
                }
            ])
                ->whereHas('company', function ($query) use ($companyName) {
                    if ($companyName) {
                        $query->where('name', 'like', '%' . $companyName . '%');
                    }
                })
                ->whereHas('overview.industry', function ($query) use ($industryName) {
                    if ($industryName) {
                        $query->where('name', 'like', '%' . $industryName . '%');
                    }
                })
                ->select(
                    'id',
                    'company_id',
                    'company_logo',
                    'pricing_package',
                    'feature_visibility',
                    'status'
                )
                ->where('status', 'Active')
                ->where('feature_visibility', 1)
                ->orderByDesc('created_at')
                ->take(24)
                ->get();
            $companyDetails->each(function ($company) {
                if ($company->relationLoaded('rating') && $company->rating->isEmpty()) {
                    $company->setRelation('rating', collect([
                        (object)[
                            'company_id' => $company->id,
                            'avg_rating' => "0",
                            'reviews' => 0,
                        ]
                    ]));
                }

                if ($company->relationLoaded('followers') && $company->followers->isEmpty()) {
                    $company->setRelation('followers', collect([
                        (object)[
                            'company_id' => $company->id,
                            'followers_count' => 0,
                        ]
                    ]));
                }
            });

            return response()->json(data_res(200, 'Featured company list', $companyDetails), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while Featured company list ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_overview_website_linkcount(Request $request)
    {
        try {
            // Validate input
            $validator = Validator::make($request->all(), [
                'company_id' => 'required|numeric|exists:wa_cm_basic_details,company_id'
            ]);


            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Retrieve the record with the required conditions
            $existingWebsiteLink = BasicDetails::with('overview:id,company_id,website_link,website_link_count')
                ->where('company_id', $request->company_id)
                ->where('status', 'Active')
                ->first();


            if ($existingWebsiteLink && $existingWebsiteLink->overview->website_link) {
                // Update the `website_link_count`
                OverviewDetails::where('company_id', $request->company_id)->increment('website_link_count');
                // Retrieve updated count for response
                $updatedWebsiteLinkCount = OverviewDetails::where('company_id', $request->company_id)->value('website_link_count');

                return response()->json(data_res(200, 'Website link count updated successfully.', [
                    'company_id' => $request->company_id,
                    'website_link_count' => $updatedWebsiteLinkCount
                ]), 200);
            } else {
                return response()->json(data_res(201, 'No active website link found.', []), 201);
            }
        } catch (\Exception $e) {
            // Handle any unexpected exceptions
            return response()->json(data_res(500, 'An error occurred. Please try again later.', [
                'error_message' => $e->getMessage()
            ]), 500);
        }
    }
    public function index(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                'short_code' => 'required|string|exists:wa_master_entities,short_code'
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $company = Entity::where('short_code', $request->short_code)->first();

            if (!$company) {
                return response()->json(data_res(201, 'Invalid Company Details', $request->short_code), 201);
            }
            $companyId = $company->id;

            $ratings = CompanyRating::where('company_id', $companyId)->get();
            $totalRatings = $ratings->sum('rating'); // Sum all the ratings
            $ratingCount = $ratings->count(); // Count the number of ratings

            if ($ratingCount > 0) {
                $averageRating = round($totalRatings / $ratingCount, 1); // Calculate the average rating
            } else {
                $averageRating = 0; // If there are no ratings, set average to 0
            }
            $followers = CompanyFollower::where('company_id', $companyId)->count();
            $userFollowed = false;
            $userRating = 0;
            if (AuthUser()) {
                $followed = CompanyFollower::where(['company_id' => $companyId, "user_id" => AuthUser()->id, 'user_type' => AuthUser()->userType])->first();
                if ($followed) {
                    $userFollowed = true;
                }
                $userRatingData = CompanyRating::where(['company_id' => $companyId, "user_id" => AuthUser()->id, 'user_type' => AuthUser()->userType])->first();
                if ($userRatingData) {
                    $userRating = $userRatingData->rating;
                }
            }

            // Views increase

            updatePageView($companyId);
            //Company Details
            $companyDetails = BasicDetails::with('company:id,type,name')->select(
                'id',
                'company_id',
                'cover_image',
                'company_logo',
                'company_tagline',
                'company_address',
                'pricing_package',
                'status'
            )->where(['company_id' => $companyId, 'status' => 'Active'])->latest()->first();
            if ($companyDetails) {
                $companyDetails->ratings = $averageRating;
                $companyDetails->reviews = $totalRatings;
                $companyDetails->followers = $followers;
                $companyDetails->userFollowed = $userFollowed;
                $companyDetails->userRating = $userRating;
                //Overview
                $overviewDetails = OverviewDetails::with('company_category:id,name,slug', 'industry:id,type,name', 'city:id,city_name', 'state:id,state_name')->select(
                    'id',
                    'company_id',
                    'ceo_name',
                    'management_team',
                    'key_team_member',
                    'founded_in',
                    'industry_id',
                    'company_size',
                    'country_id',
                    'state_id',
                    'city_id',
                    'website_link',
                    'revenue',
                    'company_category_id',
                    'diversity',
                )->where('company_id', $companyId)->latest()->first();
                //About details
                $aboutDetails = AboutDetails::select(
                    'id',
                    'company_id',
                    'about_company',
                )->where('company_id', $companyId)->latest()->first();

                if (in_array($companyDetails->pricing_package, [2, 3, 4, 5, 6, 7, 8, 9, 10, 11])) {
                    //Prdouct Services
                    $productdetails = ProductServiceDetails::select(
                        'id',
                        'products_services',
                        'whats_new_type',
                        'whats_new_image',
                        'whats_new', // Add this line
                        'company_id',
                    )->where('company_id', $companyId)->whereNotNull('products_services')->latest()->first();

                    //Award and Achievments
                    $awardsDetails = AwardsDetails::select(
                        'id',
                        'company_id',
                        'awards_image',
                        'awards',
                        'created_at',
                    )->where('company_id', $companyId)->orderby('created_at', 'desc')->get();
                    // News Details    
                    $newsDetails = NewsDetails::select(
                        'id',
                        'company_id',
                        'news_content',
                        'news_image',
                    )->where('company_id', $companyId)->orderby('created_at', 'desc')->get();

                    // Sister Company details        
                    $sisterCompanyDetails = SisterCompanyDetails::select(
                        'id',
                        'company_id',
                        'sister_company',
                    )->where('company_id', $companyId)
                        ->whereNotNull('sister_company')
                        ->orderBy('created_at', 'desc')
                        ->first();

                    if ($sisterCompanyDetails) {
                        $allNull = true;

                        // Check if all `company_name` and `company_url` are null
                        foreach ($sisterCompanyDetails->sister_company as $company) {
                            if ($company['company_name'] !== null || $company['company_url'] !== null) {
                                $allNull = false;
                                break;
                            }
                        }

                        // Set `sister_company` to an empty array if all are null
                        if ($allNull) {
                            $sisterCompanyDetails->sister_company = [];
                        }
                    }
                    // Form Details    
                    $companyFormDetails = FormDetails::select(
                        'id',
                        'company_id',
                        'thumbnail',
                        'form_data',
                        'short_description',
                    )->where('company_id', $companyId)->orderby('created_at', 'desc')->first();
                    //Catalogue details
                    $catalogueDetails = CatalogueDetails::select(
                        'id',
                        'company_id',
                        'type',
                        'file_path',
                    )->where('company_id', $companyId)->orderby('created_at', 'desc')->first();
                }
                //jobs Availabilty
                $jobsAvailablityDetails = JobsAvailabilityDetails::with('jobBasicdetails:id,job_title,slug', 'jobBasicdetails.jobLocation:id,city_name')->select(
                    'id',
                    'company_id',
                    'job_id',
                    'created_at',
                )->where('company_id', $companyId)->orderby('created_at', 'desc')->get();



                $latestJobDetails = JobBasicDetail::with([
                    'jobLocation:id,city_name',
                    'recruiterCompanyDetail'
                ])
                    ->select('id', 'job_title', 'slug', 'created_at')
                    ->whereHas('recruiterCompanyDetail', function ($query) use ($companyId) {
                        $query->where('company_id', $companyId); // Now $companyId is accessible here
                    })
                    ->where('status_id', 26)
                    ->orderBy('created_at', 'desc')
                    ->take(6)
                    ->get();


                //Faq Deatials
                $faqDetails = FaqDetails::select(
                    'id',
                    'company_id',
                    'faqs',
                )->where('company_id', $companyId)->orderby('created_at', 'desc')->first();

                $response = [
                    "companyDetails" => $companyDetails,
                    "overviewDetails" => $overviewDetails,
                    "aboutDetails" => $aboutDetails,
                    "productdetails" => $productdetails ?? null,
                    "jobsAvailablityDetails" => $jobsAvailablityDetails,
                    "latestJobDetails" => $latestJobDetails,
                    "awardsDetails" => $awardsDetails ?? [],
                    "newsDetails" => $newsDetails ?? [],
                    "faqDetails" => $faqDetails,
                    "sisterCompanyDetails" => $sisterCompanyDetails ?? [],
                    "companyFormDetails" => $companyFormDetails ?? [],
                    "catalogueDetails" => $catalogueDetails ?? null,
                ];
                $companyDetails->increment('view_count');
                return response()->json(data_res(200, Config::get('api_messages.js_certification'), $response), 200);
            }
            return response()->json(data_res(200, Config::get('api_messages.js_certification'), "alok"), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while blog user likes: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_preview(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                'short_code' => 'required|string|exists:wa_master_entities,short_code'
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $company = Entity::where('short_code', $request->short_code)->first();

            if (!$company) {
                return response()->json(data_res(201, 'Invalid Company Details', $request->short_code), 201);
            }
            $companyId = $company->id;

            $ratings = CompanyRating::where('company_id', $companyId)->get();
            $totalRatings = $ratings->sum('rating'); // Sum all the ratings
            $ratingCount = $ratings->count(); // Count the number of ratings

            if ($ratingCount > 0) {
                $averageRating = round($totalRatings / $ratingCount, 1); // Calculate the average rating
            } else {
                $averageRating = 0; // If there are no ratings, set average to 0
            }
            $followers = CompanyFollower::where('company_id', $companyId)->count();
            $userFollowed = false;
            $userRating = 0;
            if (AuthUser()) {
                $followed = CompanyFollower::where(['company_id' => $companyId, "user_id" => AuthUser()->id, 'user_type' => AuthUser()->userType])->first();
                if ($followed) {
                    $userFollowed = true;
                }
                $userRatingData = CompanyRating::where(['company_id' => $companyId, "user_id" => AuthUser()->id, 'user_type' => AuthUser()->userType])->first();
                if ($userRatingData) {
                    $userRating = $userRatingData->rating;
                }
            }

            // Views increase

            updatePageView($companyId);
            //Company Details
            $companyDetails = BasicDetails::with('company:id,type,name')->select(
                'id',
                'company_id',
                'cover_image',
                'company_logo',
                'company_tagline',
                'company_address',
                'pricing_package',
                'status'
            )->where(['company_id' => $companyId])->latest()->first();
            if ($companyDetails) {
                $companyDetails->ratings = $averageRating;
                $companyDetails->reviews = $totalRatings;
                $companyDetails->followers = $followers;
                $companyDetails->userFollowed = $userFollowed;
                $companyDetails->userRating = $userRating;
                //Overview
                $overviewDetails = OverviewDetails::with('company_category:id,name,slug', 'industry:id,type,name', 'city:id,city_name', 'state:id,state_name')->select(
                    'id',
                    'company_id',
                    'ceo_name',
                    'management_team',
                    'key_team_member',
                    'founded_in',
                    'industry_id',
                    'company_size',
                    'country_id',
                    'state_id',
                    'city_id',
                    'website_link',
                    'revenue',
                    'company_category_id',
                    'diversity',
                )->where('company_id', $companyId)->latest()->first();
                //About details
                $aboutDetails = AboutDetails::select(
                    'id',
                    'company_id',
                    'about_company',
                )->where('company_id', $companyId)->latest()->first();

                if (in_array($companyDetails->pricing_package, [2, 3, 4, 5, 6, 7, 8, 9, 10, 11])) {
                    //Prdouct Services
                    $productdetails = ProductServiceDetails::select(
                        'id',
                        'products_services',
                        'whats_new_type',
                        'whats_new_image',
                        'whats_new', // Add this line
                        'company_id',
                    )->where('company_id', $companyId)->whereNotNull('products_services')->latest()->first();

                    //Award and Achievments
                    $awardsDetails = AwardsDetails::select(
                        'id',
                        'company_id',
                        'awards_image',
                        'awards',
                        'created_at',
                    )->where('company_id', $companyId)->orderby('created_at', 'desc')->get();
                    // News Details    
                    $newsDetails = NewsDetails::select(
                        'id',
                        'company_id',
                        'news_content',
                        'news_image',
                    )->where('company_id', $companyId)->orderby('created_at', 'desc')->get();

                    // Sister Company details        
                    $sisterCompanyDetails = SisterCompanyDetails::select(
                        'id',
                        'company_id',
                        'sister_company',
                    )->where('company_id', $companyId)
                        ->whereNotNull('sister_company')
                        ->orderBy('created_at', 'desc')
                        ->first();

                    if ($sisterCompanyDetails) {
                        $allNull = true;

                        // Check if all `company_name` and `company_url` are null
                        foreach ($sisterCompanyDetails->sister_company as $company) {
                            if ($company['company_name'] !== null || $company['company_url'] !== null) {
                                $allNull = false;
                                break;
                            }
                        }

                        // Set `sister_company` to an empty array if all are null
                        if ($allNull) {
                            $sisterCompanyDetails->sister_company = [];
                        }
                    }
                    // Form Details    
                    $companyFormDetails = FormDetails::select(
                        'id',
                        'company_id',
                        'thumbnail',
                        'form_data',
                        'short_description',
                    )->where('company_id', $companyId)->orderby('created_at', 'desc')->first();
                    //Catalogue details
                    $catalogueDetails = CatalogueDetails::select(
                        'id',
                        'company_id',
                        'type',
                        'file_path',
                    )->where('company_id', $companyId)->orderby('created_at', 'desc')->first();
                }
                //jobs Availabilty
                $jobsAvailablityDetails = JobsAvailabilityDetails::with('jobBasicdetails:id,job_title,slug', 'jobBasicdetails.jobLocation:id,city_name')->select(
                    'id',
                    'company_id',
                    'job_id',
                    'created_at',
                )->where('company_id', $companyId)->orderby('created_at', 'desc')->get();



                $latestJobDetails = JobBasicDetail::with([
                    'jobLocation:id,city_name',
                    'recruiterCompanyDetail'
                ])
                    ->select('id', 'job_title', 'slug', 'created_at')
                    ->whereHas('recruiterCompanyDetail', function ($query) use ($companyId) {
                        $query->where('company_id', $companyId); // Now $companyId is accessible here
                    })
                    ->where('status_id', 26)
                    ->orderBy('created_at', 'desc')
                    ->take(6)
                    ->get();


                //Faq Deatials
                $faqDetails = FaqDetails::select(
                    'id',
                    'company_id',
                    'faqs',
                )->where('company_id', $companyId)->orderby('created_at', 'desc')->first();

                $response = [
                    "companyDetails" => $companyDetails,
                    "overviewDetails" => $overviewDetails,
                    "aboutDetails" => $aboutDetails,
                    "productdetails" => $productdetails ?? null,
                    "jobsAvailablityDetails" => $jobsAvailablityDetails,
                    "latestJobDetails" => $latestJobDetails,
                    "awardsDetails" => $awardsDetails ?? [],
                    "newsDetails" => $newsDetails ?? [],
                    "faqDetails" => $faqDetails,
                    "sisterCompanyDetails" => $sisterCompanyDetails ?? [],
                    "companyFormDetails" => $companyFormDetails ?? [],
                    "catalogueDetails" => $catalogueDetails ?? null,
                ];
                $companyDetails->increment('view_count');
                return response()->json(data_res(200, Config::get('api_messages.js_certification'), $response), 200);
            }
            return response()->json(data_res(200, Config::get('api_messages.js_certification'), []), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while blog user likes: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_ratings(Request $request)
    {
        try {
            // Validate incoming request data
            $validator = Validator::make($request->all(), [
                'company_id' => 'required|numeric|exists:wa_master_entities,id',
                'user_id' => 'required|numeric',
                'user_type' => 'required|string|in:job_seeker,recruiter,guest',
                'rating' => 'required|numeric|min:1|max:5',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $existingRating = CompanyRating::where('company_id', $request->company_id)
                ->where('user_id', $request->user_id)
                ->first();

            // Prepare data for insertion/update
            $data = [
                "company_id" => $request->company_id,
                "user_id" => $request->user_id,
                "user_type" => $request->user_type,
                "rating" => $request->rating,
            ];

            if ($existingRating) {
                // If rating exists, update it
                $existingRating->update($data);
                $responseMessage = Config::get('api_messages.rating_details');
            } else {
                CompanyRating::create($data);
                $responseMessage = Config::get('api_messages.rating_details');
            }

            return response()->json(data_res(200, $responseMessage, $data), 200);
        } catch (Exception $e) {
            // Log any exception and return an error response
            Log::error('An exception occurred while managing company ratings: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_followers(Request $request)
    {
        try {
            // Validate incoming request data
            $validator = Validator::make($request->all(), [
                'company_id' => 'required|numeric|exists:wa_master_entities,id',
                'user_id' => 'required|numeric',
                'user_type' => 'required|string|in:job_seeker,recruiter,guest',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $existingRating = CompanyFollower::where('company_id', $request->company_id)
                ->where('user_id', $request->user_id)
                ->first();

            // Prepare data for insertion/update
            $data = [
                "company_id" => $request->company_id,
                "user_id" => $request->user_id,
                "user_type" => $request->user_type,
            ];

            if ($existingRating) {
                // If rating exists, update it
                $existingRating->update($data);
                $responseMessage = Config::get('api_messages.follower_details');
            } else {
                CompanyFollower::create($data);
                $responseMessage = Config::get('api_messages.follower_details');

                // portal Notification
                if ($request->user_type == 'job_seeker') {
                    $company = Entity::find($request->company_id);
                    $user = JobSeeker::find($request->user_id);
                    if ($user && $company) {
                        // $user->notify(new CompanyUpdateNotification($company, 'followed'));

                        $notification = new CompanyUpdateNotification($company, 'followed');
                        $notificationData = $notification->toDatabase($user);
                        $notificationData = array_merge($notificationData, [
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        DB::table('wa_portal_notifications')->insert($notificationData);
                    }
                }
            }

            return response()->json(data_res(200, $responseMessage, $data), 200);
        } catch (Exception $e) {
            // Log any exception and return an error response
            Log::error('An exception occurred while managing company ratings: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_survey_user_response(Request $request)
    {
        try {
            // Validation
            $validator = Validator::make($request->all(), [
                'company_id' => 'required|integer|exists:wa_master_entities,id', // Adjust the table name
                'form_id' => 'required|integer',
                'user_id' => 'nullable|integer',
                'user_type' => 'required|in:job_seeker,recruiter,guest',
                'form_response' => 'required|array',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $surveyResponse  = new SurveyResponse();
            $surveyResponse->company_id = $request->company_id;
            $surveyResponse->form_id = $request->form_id;
            $surveyResponse->user_id = $request->user_id;
            $surveyResponse->user_type = $request->user_type;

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
            $surveyResponse->form_response = $processedFields;
            $surveyResponse->save();

            return response()->json(data_res(200, 'Thank you! Your response submitted successfully.', $surveyResponse), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while adding quiz details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_pricing_page_form(Request $request)
    {
        try {
            // Validation
            $validator = Validator::make($request->all(), [
                'first_name' => 'required|string|max:255',
                'middle_name' => 'nullable|string|max:255',
                'last_name' => 'required|string|max:255',
                'company' => 'required|string|max:255',
                'role' => 'required|string|max:255',
                'email' => 'required|email|regex:/^([a-z0-9\+_\-]+)(\.[a-z0-9\+_\-]+)*@([a-z0-9\-]+\.)+[a-z]{2,6}$/i',
                'mobile' => 'required|numeric|digits:10',
                'website_link' => 'nullable|url|regex:/^(https?:\/\/)?(www\.)?[a-z0-9]+([-._]?[a-z0-9]+)*\.[a-z]{2,6}(:[0-9]{1,5})?(\/.*)?$/i',
                'address_line_1' => 'required|string|max:355',
                'address_line_2' => 'nullable|string|max:355',
                'pincode' => 'required|string|digits:6',
                'city' => 'required|string|max:100',
                'state' => 'required|string|max:100',
                'country_id' => 'required|string|max:100',
                'plan' => 'required|string|in:Standard,Premium,Enterprise',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $companyPricingPageForm =  CompanyPricingPageForm::create([
                'first_name' => $request->first_name,
                'middle_name' => $request->middle_name,
                'last_name' => $request->last_name,
                'company' => $request->company,
                'role' => $request->role,
                'email' => $request->email,
                'mobile' => $request->mobile,
                'website_link' => $request->website_link,
                'address_line_1' => $request->address_line_1,
                'address_line_2' => $request->address_line_2,
                'pincode' => $request->pincode,
                'city' => $request->city,
                'state' => $request->state,
                'country' => $request->country_id,
                'plan' => $request->plan,
            ]);

            return response()->json(data_res(200, 'Thank you! Form submitted successfully.', $companyPricingPageForm), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while company pricing page forms details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    // Company master Data
    public function company_master(Request $request)
    {
        try {
            $companyDetails = BasicDetails::with([
                'company:id,name,short_code',
                'overview:id,company_id,industry_id,city_id',
                'overview.industry:id,name',
                'overview.city:id,city_name',
            ])
                ->where('status', 'Active')
                ->when($request->catalogue == 'catalogue', function ($query) {
                    $query->where(function ($query) {
                        $query->whereHas('productService', function ($subQuery) {
                            $subQuery->whereNotNull('id'); // Check if productService exists
                        })
                            ->orWhereHas('catalogue', function ($subQuery) {
                                $subQuery->whereNotNull('id'); // Check if catalogue exists
                            });
                    });
                })
                ->when($request->survey == 'survey', function ($query) {
                    $query->where(function ($query) {
                        $query->whereHas('survey', function ($subQuery) {
                            $subQuery->whereNotNull('id'); // Check if productService exists
                        });
                    });
                })
                ->when($request->productService == 'productService', function ($query) {
                    $query->where(function ($query) {
                        $query->whereHas('productService', function ($subQuery) {
                            $subQuery->whereNotNull('whats_new_image')
                                ->orWhereNotNull('whats_new');
                        });
                    });
                })
                ->get();
            // Ensure uniqueness of company details
            $uniqueCompanies = $companyDetails->pluck('company')->filter()->unique('id');
            $uniqueCompanyIds = $uniqueCompanies->pluck('id');

            // Fetch overview details for unique companies
            $overviewDetails = OverviewDetails::with(['industry:id,name', 'city:id,city_name'])
                ->whereIn('company_id', $uniqueCompanyIds)
                ->get();

            // Extract unique industries
            $industryArray = $overviewDetails->pluck('industry')->filter()->unique('id')->map(function ($industry) {
                return [
                    'id' => $industry->id,
                    'name' => $industry->name,
                ];
            })->values();

            // Extract unique cities
            $cityArray = $overviewDetails->pluck('city')->filter()->unique('id')->map(function ($city) {
                return [
                    'id' => $city->id,
                    'cityname' => $city->city_name,
                ];
            })->values();

            // Extract unique companies
            $companyArray = $uniqueCompanies->map(function ($company) {
                return [
                    'id' => $company->id,
                    'name' => $company->name,
                ];
            });

            $response = [
                'industry' => $industryArray,
                'city' => $cityArray,
                'company' => $companyArray,
            ];

            return response()->json(data_res(200, 'Industry master list', $response), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while fetching the company list: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    //  Company Pages Api
    public function company_list_byindustry(Request $request)
    {
        try {
            $companyId = $request->company_id;  // Filter by company name
            $industryId = $request->industry_id;  // Filter by industry name
            $companyCityId = $request->city_id;  // Filter by industry name
            $perPage = $request->per_page ?? 12;  // Number of results per page
            $sortOrder = $request->sort_order ?? 'created_at_desc';  // Default sorting

            $companyDetails = BasicDetails::with([
                'company:id,name,short_code',
                'overview:id,company_id,industry_id,city_id',
                'rating' => function ($query) {
                    $query->selectRaw('company_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                        ->groupBy('company_id');
                },
                'followers' => function ($query) {
                    $query->selectRaw('company_id, COUNT(*) as followers_count')
                        ->groupBy('company_id');
                }
            ])
                // Ensure the industry name is not null
                ->whereHas('overview', function ($query) {
                    $query->whereNotNull('industry_id');
                })
                ->when($companyId, function ($query) use ($companyId) {
                    $query->whereHas('company', function ($subQuery) use ($companyId) {
                        $subQuery->where('id', $companyId);
                    });
                })
                ->when($industryId, function ($query) use ($industryId) {
                    $query->whereHas('overview', function ($subQuery) use ($industryId) {
                        $subQuery->where('industry_id', $industryId);
                    });
                })
                ->when($companyCityId, function ($query) use ($companyCityId) {
                    $query->whereHas('overview', function ($subQuery) use ($companyCityId) {
                        $subQuery->where('city_id', $companyCityId);
                    });
                });

            // Apply sorting based on `sortOrder` with explicit aliasing
            if ($sortOrder === 'a_to_z') {
                $companyDetails->leftJoin('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'asc');
            } elseif ($sortOrder === 'z_to_a') {
                $companyDetails->leftJoin('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'desc');
            } elseif ($sortOrder === 'created_at_asc') {
                $companyDetails->orderBy('wa_cm_basic_details.created_at', 'asc');
            } else {
                // Default to 'created_at_desc'
                $companyDetails->orderByDesc('wa_cm_basic_details.created_at');
            }

            // Explicitly select columns to avoid ID conflicts
            $companyDetails = $companyDetails->select(
                'wa_cm_basic_details.id as original_id',
                'wa_cm_basic_details.*'
            )
                ->where('wa_cm_basic_details.status', 'Active')
                ->paginate($perPage);

            // Rename the aliased `original_id` back to `id` in the final output
            $companyDetails->getCollection()->transform(function ($item) {
                $item->id = $item->original_id;
                unset($item->original_id);
                return $item;
            });
            $companyDetails->each(function ($company) {
                if ($company->relationLoaded('rating') && $company->rating->isEmpty()) {
                    $company->setRelation('rating', collect([
                        (object)[
                            'company_id' => $company->id,
                            'avg_rating' => "0",
                            'reviews' => 0,
                        ]
                    ]));
                }

                if ($company->relationLoaded('followers') && $company->followers->isEmpty()) {
                    $company->setRelation('followers', collect([
                        (object)[
                            'company_id' => $company->id,
                            'followers_count' => 0,
                        ]
                    ]));
                }
            });

            $currentPage = $companyDetails->currentPage();
            $lastPage = $companyDetails->lastPage();

            $paginationLinks = [];
            $paginationLinks[] = [
                'url' => $companyDetails->previousPageUrl(),
                'label' => '&laquo; Previous',
                'active' => false
            ];
            for ($i = 1; $i <= $lastPage; $i++) {
                if ($i == $currentPage) {
                    $paginationLinks[] = [
                        'url' => null,
                        'label' => $i,
                        'active' => true
                    ];
                } elseif ($i == 1 || $i == $lastPage || ($i >= $currentPage - 2 && $i <= $currentPage + 2)) {
                    $paginationLinks[] = [
                        'url' => $companyDetails->url($i),
                        'label' => $i,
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
                'url' => $companyDetails->nextPageUrl(),
                'label' => 'Next &raquo;',
                'active' => false
            ];

            // Return the response including the followers count
            return response()->json(data_res(
                200,
                'All company list',
                [
                    'data' => $companyDetails->items(), // Each item will have followers_count included
                    'links' => $paginationLinks,
                    'from' => $companyDetails->firstItem(),
                    'to' => $companyDetails->lastItem(),
                    'total' => $companyDetails->total()
                ]
            ), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while all company list ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_list_bycategory(Request $request)
    {
        try {
            $companyCategoryId = $request->company_category_id; // Filter by category ID
            $companyCategoryName = $request->company_category_name; // Filter by category name
            $perPage = $request->per_page ?? 12; // Number of results per page
            $sortOrder = $request->sort_order ?? 'created_at_desc'; // Default sorting

            $companyDetails = BasicDetails::with([
                'company:id,name,short_code',
                'overview:id,company_id,industry_id,company_category_id',
                'overview.industry:id,name',
                'overview.company_category:id,name',
                'rating' => function ($query) {
                    $query->selectRaw('company_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                        ->groupBy('company_id');
                },
                'followers' => function ($query) {
                    // Count the number of followers
                    $query->selectRaw('company_id, COUNT(*) as followers_count')
                        ->groupBy('company_id');
                }
            ])
                ->whereHas('overview.company_category', function ($query) {
                    $query->whereNotNull('id'); // Only include companies where company_category_id is not null
                })
                ->when($companyCategoryId, function ($query) use ($companyCategoryId) {
                    // Filter by company category ID if provided
                    $query->whereHas('overview', function ($subQuery) use ($companyCategoryId) {
                        $subQuery->where('company_category_id', $companyCategoryId);
                    });
                })
                ->when($companyCategoryName, function ($query) use ($companyCategoryName) {
                    // Filter by company category name if provided
                    $query->whereHas('overview.company_category', function ($subQuery) use ($companyCategoryName) {
                        $subQuery->where('name', 'like', '%' . $companyCategoryName . '%');
                    });
                })
                ->select(
                    'id',
                    'company_id',
                    'company_logo',
                    'status'
                );

            // Sorting logic based on sort_order parameter
            if ($sortOrder === 'a_to_z') {
                $companyDetails->join('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'asc');
            } elseif ($sortOrder === 'created_at_asc') {
                $companyDetails->orderBy('created_at', 'asc');
            } else {
                // Default is 'created_at_desc'
                $companyDetails->orderByDesc('created_at');
            }

            $companyDetails = $companyDetails->where('status', 'Active')->paginate($perPage);
            $companyDetails->each(function ($company) {
                if ($company->relationLoaded('rating') && $company->rating->isEmpty()) {
                    $company->setRelation('rating', collect([
                        (object)[
                            'company_id' => $company->id,
                            'avg_rating' => "0",
                            'reviews' => 0,
                        ]
                    ]));
                }

                if ($company->relationLoaded('followers') && $company->followers->isEmpty()) {
                    $company->setRelation('followers', collect([
                        (object)[
                            'company_id' => $company->id,
                            'followers_count' => 0,
                        ]
                    ]));
                }
            });

            $currentPage = $companyDetails->currentPage();
            $lastPage = $companyDetails->lastPage();

            $paginationLinks = [];
            $paginationLinks[] = [
                'url' => $companyDetails->previousPageUrl(),
                'label' => '&laquo; Previous',
                'active' => false
            ];
            for ($i = 1; $i <= $lastPage; $i++) {
                if ($i == $currentPage) {
                    $paginationLinks[] = [
                        'url' => null,
                        'label' => $i,
                        'active' => true
                    ];
                } elseif ($i == 1 || $i == $lastPage || ($i >= $currentPage - 2 && $i <= $currentPage + 2)) {
                    $paginationLinks[] = [
                        'url' => $companyDetails->url($i),
                        'label' => $i,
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
                'url' => $companyDetails->nextPageUrl(),
                'label' => 'Next &raquo;',
                'active' => false
            ];

            // Return the response including the followers count
            return response()->json(data_res(
                200,
                'All company list',
                [
                    'data' => $companyDetails->items(), // Each item will have followers_count included
                    'links' => $paginationLinks,
                    'from' => $companyDetails->firstItem(),
                    'to' => $companyDetails->lastItem(),
                    'total' => $companyDetails->total()
                ]
            ), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while all company list ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_list_bylocation(Request $request)
    {
        try {
            $companyId = $request->company_id;   // Filter by company name
            $industryId = $request->industry_id;  // Filter by industry name
            $companyCityId = $request->city_id;  // Filter by industry name
            $perPage = $request->per_page ?? 12;  // Number of results per page
            $sortOrder = $request->sort_order ?? 'created_at_desc';  // Default sorting

            $companyDetails = BasicDetails::with([
                'company:id,name,short_code',
                'overview:id,company_id,industry_id,city_id',
                'rating' => function ($query) {
                    $query->selectRaw('company_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                        ->groupBy('company_id');
                },
                'followers' => function ($query) {
                    $query->selectRaw('company_id, COUNT(*) as followers_count')
                        ->groupBy('company_id');
                }
            ])
                // Ensure the industry name is not null
                ->whereHas('overview', function ($query) {
                    $query->whereNotNull('city_id');
                })
                ->when($companyId, function ($query) use ($companyId) {
                    $query->whereHas('company', function ($subQuery) use ($companyId) {
                        $subQuery->where('id', $companyId);
                    });
                })
                ->when($industryId, function ($query) use ($industryId) {
                    $query->whereHas('overview', function ($subQuery) use ($industryId) {
                        $subQuery->where('industry_id', $industryId);
                    });
                })
                ->when($companyCityId, function ($query) use ($companyCityId) {
                    $query->whereHas('overview', function ($subQuery) use ($companyCityId) {
                        $subQuery->where('city_id', $companyCityId);
                    });
                });

            // Apply sorting based on `sortOrder` with explicit aliasing
            if ($sortOrder === 'a_to_z') {
                $companyDetails->leftJoin('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'asc');
            } elseif ($sortOrder === 'z_to_a') {
                $companyDetails->leftJoin('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'desc');
            } elseif ($sortOrder === 'created_at_asc') {
                $companyDetails->orderBy('wa_cm_basic_details.created_at', 'asc');
            } else {
                // Default to 'created_at_desc'
                $companyDetails->orderByDesc('wa_cm_basic_details.created_at');
            }

            // Explicitly select columns to avoid ID conflicts
            $companyDetails = $companyDetails->select(
                'wa_cm_basic_details.id as original_id',
                'wa_cm_basic_details.*'
            )
                ->where('wa_cm_basic_details.status', 'Active')
                ->paginate($perPage);

            // Rename the aliased `original_id` back to `id` in the final output
            $companyDetails->getCollection()->transform(function ($item) {
                $item->id = $item->original_id;
                unset($item->original_id);
                return $item;
            });
            $companyDetails->each(function ($company) {
                if ($company->relationLoaded('rating') && $company->rating->isEmpty()) {
                    $company->setRelation('rating', collect([
                        (object)[
                            'company_id' => $company->id,
                            'avg_rating' => "0",
                            'reviews' => 0,
                        ]
                    ]));
                }

                if ($company->relationLoaded('followers') && $company->followers->isEmpty()) {
                    $company->setRelation('followers', collect([
                        (object)[
                            'company_id' => $company->id,
                            'followers_count' => 0,
                        ]
                    ]));
                }
            });

            $currentPage = $companyDetails->currentPage();
            $lastPage = $companyDetails->lastPage();

            $paginationLinks = [];
            $paginationLinks[] = [
                'url' => $companyDetails->previousPageUrl(),
                'label' => '&laquo; Previous',
                'active' => false
            ];
            for ($i = 1; $i <= $lastPage; $i++) {
                if ($i == $currentPage) {
                    $paginationLinks[] = [
                        'url' => null,
                        'label' => $i,
                        'active' => true
                    ];
                } elseif ($i == 1 || $i == $lastPage || ($i >= $currentPage - 2 && $i <= $currentPage + 2)) {
                    $paginationLinks[] = [
                        'url' => $companyDetails->url($i),
                        'label' => $i,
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
                'url' => $companyDetails->nextPageUrl(),
                'label' => 'Next &raquo;',
                'active' => false
            ];

            // Return the response including the followers count
            return response()->json(data_res(
                200,
                'All company list',
                [
                    'data' => $companyDetails->items(), // Each item will have followers_count included
                    'links' => $paginationLinks,
                    'from' => $companyDetails->firstItem(),
                    'to' => $companyDetails->lastItem(),
                    'total' => $companyDetails->total()
                ]
            ), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while all company list ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_list_bysurvey(Request $request)
    {
        try {
            $companyId = $request->company_id;  // Filter by company name
            $industryId = $request->industry_id;  // Filter by industry name
            $companyCityId = $request->city_id;  // Filter by industry name
            $perPage = $request->per_page ?? 12;  // Number of results per page
            $sortOrder = $request->sort_order ?? 'created_at_desc';  // Default sorting


            $companyDetails = BasicDetails::with([
                'company:id,name,short_code',
                'overview:id,company_id,industry_id,city_id',
                'survey',
                'rating' => function ($query) {
                    $query->selectRaw('company_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                        ->groupBy('company_id');
                },
                'followers' => function ($query) {
                    // Count the number of followers
                    $query->selectRaw('company_id, COUNT(*) as followers_count')
                        ->groupBy('company_id');
                }
            ])
                ->whereHas('survey', function ($query) {
                    $query->whereNotNull('id'); // Only include companies where company_category_id is not null
                })

                ->when($companyId, function ($query) use ($companyId) {
                    $query->whereHas('company', function ($subQuery) use ($companyId) {
                        $subQuery->where('id', $companyId);
                    });
                })
                ->when($industryId, function ($query) use ($industryId) {
                    $query->whereHas('overview', function ($subQuery) use ($industryId) {
                        $subQuery->where('industry_id', $industryId);
                    });
                })
                ->when($companyCityId, function ($query) use ($companyCityId) {
                    $query->whereHas('overview', function ($subQuery) use ($companyCityId) {
                        $subQuery->where('city_id', $companyCityId);
                    });
                });

            // Apply sorting based on `sortOrder` with explicit aliasing
            if ($sortOrder === 'a_to_z') {
                $companyDetails->leftJoin('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'asc');
            } elseif ($sortOrder === 'z_to_a') {
                $companyDetails->leftJoin('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'desc');
            } elseif ($sortOrder === 'created_at_asc') {
                $companyDetails->orderBy('wa_cm_basic_details.created_at', 'asc');
            } else {
                // Default to 'created_at_desc'
                $companyDetails->orderByDesc('wa_cm_basic_details.created_at');
            }

            // Explicitly select columns to avoid ID conflicts
            $companyDetails = $companyDetails->select(
                'wa_cm_basic_details.id as original_id',
                'wa_cm_basic_details.*'
            )
                ->where('wa_cm_basic_details.status', 'Active')
                ->paginate($perPage);

            // Rename the aliased `original_id` back to `id` in the final output
            $companyDetails->getCollection()->transform(function ($item) {
                $item->id = $item->original_id;
                unset($item->original_id);
                return $item;
            });
            $companyDetails->each(function ($company) {
                if ($company->relationLoaded('rating') && $company->rating->isEmpty()) {
                    $company->setRelation('rating', collect([
                        (object)[
                            'company_id' => $company->id,
                            'avg_rating' => "0",
                            'reviews' => 0,
                        ]
                    ]));
                }

                if ($company->relationLoaded('followers') && $company->followers->isEmpty()) {
                    $company->setRelation('followers', collect([
                        (object)[
                            'company_id' => $company->id,
                            'followers_count' => 0,
                        ]
                    ]));
                }
            });

            $currentPage = $companyDetails->currentPage();
            $lastPage = $companyDetails->lastPage();

            $paginationLinks = [];
            $paginationLinks[] = [
                'url' => $companyDetails->previousPageUrl(),
                'label' => '&laquo; Previous',
                'active' => false
            ];
            for ($i = 1; $i <= $lastPage; $i++) {
                if ($i == $currentPage) {
                    $paginationLinks[] = [
                        'url' => null,
                        'label' => $i,
                        'active' => true
                    ];
                } elseif ($i == 1 || $i == $lastPage || ($i >= $currentPage - 2 && $i <= $currentPage + 2)) {
                    $paginationLinks[] = [
                        'url' => $companyDetails->url($i),
                        'label' => $i,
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
                'url' => $companyDetails->nextPageUrl(),
                'label' => 'Next &raquo;',
                'active' => false
            ];

            // Return the response including the followers count
            return response()->json(data_res(
                200,
                'All company list',
                [
                    'data' => $companyDetails->items(), // Each item will have followers_count included
                    'links' => $paginationLinks,
                    'from' => $companyDetails->firstItem(),
                    'to' => $companyDetails->lastItem(),
                    'total' => $companyDetails->total()
                ]
            ), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while all company list ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_list_byproduct(Request $request)
    {
        try {
            $companyId = $request->company_id;  // Filter by company name
            $industryId = $request->industry_id;  // Filter by industry name
            $companyCityId = $request->city_id;  // Filter by industry name
            $perPage = $request->per_page ?? 12;  // Number of results per page
            $sortOrder = $request->sort_order ?? 'created_at_desc';  // Default sorting


            $companyDetails = BasicDetails::with([
                'company:id,name,short_code',
                'overview:id,company_id,industry_id,city_id',
                'productService',
                'catalogue',
                'rating' => function ($query) {
                    $query->selectRaw('company_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                        ->groupBy('company_id');
                },
                'followers' => function ($query) {
                    // Count the number of followers
                    $query->selectRaw('company_id, COUNT(*) as followers_count')
                        ->groupBy('company_id');
                }
            ])
                ->where(function ($query) {
                    // Companies with `productService` having non-null `id` and `products_services`
                    $query->orwhereHas('productService', function ($subQuery) {
                        $subQuery->whereNotNull('id')
                            ->whereNotNull('products_services');
                    })
                        // OR Companies with `catalogue` having non-null `id` and `file_path`
                        ->orWhereHas('catalogue', function ($subQuery) {
                            $subQuery->whereNotNull('id')
                                ->whereNotNull('file_path');
                        });
                })

                ->when($companyId, function ($query) use ($companyId) {
                    $query->whereHas('company', function ($subQuery) use ($companyId) {
                        $subQuery->where('id', $companyId);
                    });
                })
                ->when($industryId, function ($query) use ($industryId) {
                    $query->whereHas('overview', function ($subQuery) use ($industryId) {
                        $subQuery->where('industry_id', $industryId);
                    });
                })
                ->when($companyCityId, function ($query) use ($companyCityId) {
                    $query->whereHas('overview', function ($subQuery) use ($companyCityId) {
                        $subQuery->where('city_id', $companyCityId);
                    });
                });

            // Apply sorting based on `sortOrder` with explicit aliasing
            if ($sortOrder === 'a_to_z') {
                $companyDetails->leftJoin('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'asc');
            } elseif ($sortOrder === 'z_to_a') {
                $companyDetails->leftJoin('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'desc');
            } elseif ($sortOrder === 'created_at_asc') {
                $companyDetails->orderBy('wa_cm_basic_details.created_at', 'asc');
            } else {
                // Default to 'created_at_desc'
                $companyDetails->orderByDesc('wa_cm_basic_details.created_at');
            }

            // Explicitly select columns to avoid ID conflicts
            $companyDetails = $companyDetails->select(
                'wa_cm_basic_details.id as original_id',
                'wa_cm_basic_details.*'
            )
                ->where('wa_cm_basic_details.status', 'Active')
                ->paginate($perPage);

            // Rename the aliased `original_id` back to `id` in the final output
            $companyDetails->getCollection()->transform(function ($item) {
                $item->id = $item->original_id;
                unset($item->original_id);
                return $item;
            });
            $companyDetails->each(function ($company) {
                if ($company->relationLoaded('rating') && $company->rating->isEmpty()) {
                    $company->setRelation('rating', collect([
                        (object)[
                            'company_id' => $company->id,
                            'avg_rating' => "0",
                            'reviews' => 0,
                        ]
                    ]));
                }

                if ($company->relationLoaded('followers') && $company->followers->isEmpty()) {
                    $company->setRelation('followers', collect([
                        (object)[
                            'company_id' => $company->id,
                            'followers_count' => 0,
                        ]
                    ]));
                }
            });

            $currentPage = $companyDetails->currentPage();
            $lastPage = $companyDetails->lastPage();

            $paginationLinks = [];
            $paginationLinks[] = [
                'url' => $companyDetails->previousPageUrl(),
                'label' => '&laquo; Previous',
                'active' => false
            ];
            for ($i = 1; $i <= $lastPage; $i++) {
                if ($i == $currentPage) {
                    $paginationLinks[] = [
                        'url' => null,
                        'label' => $i,
                        'active' => true
                    ];
                } elseif ($i == 1 || $i == $lastPage || ($i >= $currentPage - 2 && $i <= $currentPage + 2)) {
                    $paginationLinks[] = [
                        'url' => $companyDetails->url($i),
                        'label' => $i,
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
                'url' => $companyDetails->nextPageUrl(),
                'label' => 'Next &raquo;',
                'active' => false
            ];

            // Return the response including the followers count
            return response()->json(data_res(
                200,
                'All company list',
                [
                    'data' => $companyDetails->items(), // Each item will have followers_count included
                    'links' => $paginationLinks,
                    'from' => $companyDetails->firstItem(),
                    'to' => $companyDetails->lastItem(),
                    'total' => $companyDetails->total()
                ]
            ), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while all company list ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_list_bynewlaunch(Request $request)
    {
        try {
            $companyId = $request->company_id;  // Filter by company name
            $industryId = $request->industry_id;  // Filter by industry name
            $companyCityId = $request->city_id;  // Filter by industry name
            $perPage = $request->per_page ?? 12;  // Number of results per page
            $sortOrder = $request->sort_order ?? 'created_at_desc';  // Default sorting


            $companyDetails = BasicDetails::with([
                'company:id,name,short_code',
                'overview:id,company_id,industry_id,city_id',
                'productService' => function ($query) {
                    $query->whereNotNull('id')
                        ->where(function ($subQuery) {
                            $subQuery->whereNotNull('whats_new_image')
                                ->orWhereNotNull('whats_new');
                        });
                },
                'rating' => function ($query) {
                    $query->selectRaw('company_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                        ->groupBy('company_id');
                },
                'followers' => function ($query) {
                    $query->selectRaw('company_id, COUNT(*) as followers_count')
                        ->groupBy('company_id');
                },
            ])
                ->whereHas('productService', function ($query) {
                    $query->whereNotNull('id')
                        ->where(function ($subQuery) {
                            $subQuery->whereNotNull('whats_new_image')
                                ->orWhereNotNull('whats_new');
                        });
                })
                ->when($companyId, function ($query) use ($companyId) {
                    $query->whereHas('company', function ($subQuery) use ($companyId) {
                        $subQuery->where('id', $companyId);
                    });
                })
                ->when($industryId, function ($query) use ($industryId) {
                    $query->whereHas('overview', function ($subQuery) use ($industryId) {
                        $subQuery->where('industry_id', $industryId);
                    });
                })
                ->when($companyCityId, function ($query) use ($companyCityId) {
                    $query->whereHas('overview', function ($subQuery) use ($companyCityId) {
                        $subQuery->where('city_id', $companyCityId);
                    });
                });

            // Apply sorting based on `sortOrder` with explicit aliasing
            if ($sortOrder === 'a_to_z') {
                $companyDetails->leftJoin('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'asc');
            } elseif ($sortOrder === 'z_to_a') {
                $companyDetails->leftJoin('wa_master_entities as company', 'company.id', '=', 'wa_cm_basic_details.company_id')
                    ->orderBy('company.name', 'desc');
            } elseif ($sortOrder === 'created_at_asc') {
                $companyDetails->orderBy('wa_cm_basic_details.created_at', 'asc');
            } else {
                // Default to 'created_at_desc'
                $companyDetails->orderByDesc('wa_cm_basic_details.created_at');
            }

            // Explicitly select columns to avoid ID conflicts
            $companyDetails = $companyDetails->select(
                'wa_cm_basic_details.id as original_id',
                'wa_cm_basic_details.*'
            )
                ->where('wa_cm_basic_details.status', 'Active')
                ->paginate($perPage);

            // Rename the aliased `original_id` back to `id` in the final output
            $companyDetails->getCollection()->transform(function ($item) {
                $item->id = $item->original_id;
                unset($item->original_id);
                return $item;
            });

            $companyDetails->each(function ($company) {
                if ($company->relationLoaded('rating') && $company->rating->isEmpty()) {
                    $company->setRelation('rating', collect([
                        (object)[
                            'company_id' => $company->id,
                            'avg_rating' => "0",
                            'reviews' => 0,
                        ]
                    ]));
                }

                if ($company->relationLoaded('followers') && $company->followers->isEmpty()) {
                    $company->setRelation('followers', collect([
                        (object)[
                            'company_id' => $company->id,
                            'followers_count' => 0,
                        ]
                    ]));
                }
            });

            $currentPage = $companyDetails->currentPage();
            $lastPage = $companyDetails->lastPage();

            $paginationLinks = [];
            $paginationLinks[] = [
                'url' => $companyDetails->previousPageUrl(),
                'label' => '&laquo; Previous',
                'active' => false
            ];
            for ($i = 1; $i <= $lastPage; $i++) {
                if ($i == $currentPage) {
                    $paginationLinks[] = [
                        'url' => null,
                        'label' => $i,
                        'active' => true
                    ];
                } elseif ($i == 1 || $i == $lastPage || ($i >= $currentPage - 2 && $i <= $currentPage + 2)) {
                    $paginationLinks[] = [
                        'url' => $companyDetails->url($i),
                        'label' => $i,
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
                'url' => $companyDetails->nextPageUrl(),
                'label' => 'Next &raquo;',
                'active' => false
            ];

            // Return the response including the followers count
            return response()->json(data_res(
                200,
                'All company list',
                [
                    'data' => $companyDetails->items(), // Each item will have followers_count included
                    'links' => $paginationLinks,
                    'from' => $companyDetails->firstItem(),
                    'to' => $companyDetails->lastItem(),
                    'total' => $companyDetails->total()
                ]
            ), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while all company list ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    // 
}
