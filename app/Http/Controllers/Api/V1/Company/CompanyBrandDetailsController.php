<?php

namespace App\Http\Controllers\Api\V1\Company;

use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Models\Common\Entity;
use App\Models\Company\FaqDetails;
use App\Models\Job\JobBasicDetail;
use App\Models\Company\FormDetails;
use App\Models\Company\NewsDetails;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\Company\AboutDetails;
use App\Models\Company\BasicDetails;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\Company\SisterCompanyDetails;
use App\Models\Company\Brand\BrandFaqDetails;
use App\Models\Company\Brand\BrandFormDetails;
use App\Models\Company\Brand\BrandSurveyResponse;
use App\Models\Company\Brand\BrandNewsDetails;
use App\Models\Company\Brand\BrandAboutDetails;
use App\Models\Company\Brand\BrandBasicDetails;
use App\Models\Company\Brand\BrandAwardsDetails;
use App\Models\Company\Brand\BrandCompanyRating;
use App\Models\Company\Brand\BrandCompanyFollower;
use App\Models\Company\Brand\BrandOverviewDetails;
use App\Models\Company\Brand\BrandCatalogueDetails;
use App\Models\Company\Brand\BrandProductServiceDetails;
use App\Models\Company\Brand\BrandJobsAvailabilityDetails;

use App\Models\Company\Brand\CompanyProductSubCategory;

class CompanyBrandDetailsController extends Controller
{
    public function all_company_brand_list(Request $request)
    {
        try {
            $name = $request->name;  // Filter by company name
            $cityId = $request->city_id;  // Filter by city
            $perPage = $request->per_page ?? 12;  // Results per page
            $sortOrder = $request->sort_order ?? 'created_at_desc';  // Default sorting

            // Fetch company details with required filters and relationships
            $companyDetails = BrandBasicDetails::with([
                'company:id,name,short_code',
                'overview:id,company_id,city_id',
            ])
                ->selectRaw('*, 
    COALESCE((SELECT 
        CASE 
            WHEN AVG(rating) = 0 THEN 0
            ELSE FORMAT(AVG(rating), 1) 
        END
     FROM wa_cm_brand_company_ratings 
     WHERE wa_cm_brand_company_ratings.name = wa_cm_brand_basic_details.name 
       AND wa_cm_brand_company_ratings.type = wa_cm_brand_basic_details.type), 0) AS avg_rating, 
    COALESCE((SELECT COUNT(*) 
     FROM wa_cm_brand_company_ratings 
     WHERE wa_cm_brand_company_ratings.name = wa_cm_brand_basic_details.name 
       AND wa_cm_brand_company_ratings.type = wa_cm_brand_basic_details.type), 0) AS reviews, 
    COALESCE((SELECT COUNT(*) 
     FROM wa_cm_brand_company_followers 
     WHERE wa_cm_brand_company_followers.name = wa_cm_brand_basic_details.name 
       AND wa_cm_brand_company_followers.type = wa_cm_brand_basic_details.type), 0) AS followers_count')

                ->when($name, function ($query) use ($name) {
                    $query->where('name', 'like', "%$name%");
                })
                ->when($cityId, function ($query) use ($cityId) {
                    $query->whereHas('overview', function ($subQuery) use ($cityId) {
                        $subQuery->where('city_id', $cityId);
                    });
                })
                ->where(['wa_cm_brand_basic_details.status' => 'Active', 'type' => 'Brand'])
                ->orderBy('created_at', 'desc') // Apply sorting here
                ->paginate($perPage); // Apply pagination


            // Generate pagination links
            $currentPage = $companyDetails->currentPage();
            $lastPage = $companyDetails->lastPage();
            $paginationLinks = [
                [
                    'url' => $companyDetails->previousPageUrl(),
                    'label' => '&laquo; Previous',
                    'active' => false
                ],
            ];

            // Add numbered links with ellipses for large paginations
            for ($i = 1; $i <= $lastPage; $i++) {
                if ($i == $currentPage) {
                    $paginationLinks[] = ['url' => null, 'label' => $i, 'active' => true];
                } elseif ($i == 1 || $i == $lastPage || abs($i - $currentPage) <= 2) {
                    $paginationLinks[] = ['url' => $companyDetails->url($i), 'label' => $i, 'active' => false];
                } elseif (abs($i - $currentPage) == 3) {
                    $paginationLinks[] = ['url' => null, 'label' => '...', 'active' => false];
                }
            }

            $paginationLinks[] = [
                'url' => $companyDetails->nextPageUrl(),
                'label' => 'Next &raquo;',
                'active' => false
            ];

            // Return the response with paginated data
            return response()->json(data_res(
                200,
                'All company list',
                [
                    'data' => $companyDetails->items(),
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

    public function index(Request $request)
    {
        // return(1);
        try {
            $validator = Validator::make($request->all(), [
                'slug' => 'required|string',
                'company_id' => 'required|numeric|exists:wa_cm_basic_details,company_id',
            ]);
            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $sisterCompanyDetails = SisterCompanyDetails::where('company_id', $request->company_id)->first();
            if (!$sisterCompanyDetails) {
                return response()->json(data_res(201, 'Company Brand Details not found', []), 201);
            }
            // Since 'sister_company' is already an array, directly assign it
            $sisterCompanies = $sisterCompanyDetails->sister_company;
            // Find the record with the requested slug
            $matchedCompany = collect($sisterCompanies)->firstWhere('slug', $request->slug);

            if (!$matchedCompany) {
                return response()->json(data_res(201, 'Company Brand Details not found', []), 201);
            }
            $companyId = $request->company_id;
            $name = $matchedCompany['company_name'];
            $brandDetailsStatus = BrandBasicDetails::where(['type' => 'Brand', 'name' => $name, 'company_id' => $companyId, 'status' => 'Active'])->first();
            if (!$brandDetailsStatus) {
                return response()->json(data_res(201, 'Company Brand Details not found', []), 201);
            }
            $ratings = BrandCompanyRating::where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand"])->get();
            $totalRatings = $ratings->sum('rating'); // Sum all the ratings
            $ratingCount = $ratings->count(); // Count the number of ratings

            if ($ratingCount > 0) {
                $averageRating = round($totalRatings / $ratingCount, 1); // Calculate the average rating
            } else {
                $averageRating = 0; // If there are no ratings, set average to 0
            }
            $followers = BrandCompanyFollower::where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand"])->count();
            $userFollowed = false;
            $userRating = 0;
            if (AuthUser()) {
                $followed = BrandCompanyFollower::where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand", "user_id" => AuthUser()->id, 'user_type' => AuthUser()->userType])->first();
                if ($followed) {
                    $userFollowed = true;
                }
                $userRatingData = BrandCompanyRating::where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand", "user_id" => AuthUser()->id, 'user_type' => AuthUser()->userType])->first();
                if ($userRatingData) {
                    $userRating = $userRatingData->rating;
                }
            }
            //Company Details
            $companyDetails = BrandBasicDetails::with('company:id,type,name')->select(
                'id',
                'company_id',
                'type',
                'name',
                'cover_image',
                'company_logo',
                'company_tagline',
                'company_address'
            )->where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand"])->latest()->first();
            $companyDetails->ratings = $averageRating;
            $companyDetails->reviews = $totalRatings;
            $companyDetails->followers = $followers;
            $companyDetails->userFollowed = $userFollowed;
            $companyDetails->userRating = $userRating;
            $overviewDetails = BrandOverviewDetails::with(
                'city:id,city_name',
                'industry:id,type,name',
                'state:id,state_name',
                'productCategory:id,name',
                'store:id,company_id,store_city_id,store_state_id,store_presence_id,landmark,how_reach_us,working_days,working_hours_from,working_hours_to',
                'store.city:id,city_name',
                'store.state:id,state_name',
                'store.storePresence:id,area_name'
            )->select(
                'id',
                'company_id',
                'type',
                'name',
                'founded_in',
                'usp',
                'segment_served',
                'point_of_purchase',
                'product_category_id',
                'product_subcategory_id',
                'total_store',
                'country_id',
                'state_id',
                'city_id',
                'locations',
                'website_link',
                'industry_id',
                'membership',
                'outlet_type',
                'distributor_chain_category',
                'bussiness_model',
                'owner_name',
                'owner_image',
                'manager_name',
                'manager_image'
            )->where(['company_id' => $companyId, 'name' => $name, 'type' => "Retail"])
              ->latest()
              ->first();
            
            // Check if overviewDetails is not null
            if ($overviewDetails) {
                
            
                // Prepare the response array
                $overviewResponse = $overviewDetails->toArray();
            
                // Handle the owner_name and manager_name fields (can be null)
                $overviewResponse['manager_name'] = $overviewDetails->manager_name ?? null;
                $overviewResponse['owner_name'] = $overviewDetails->owner_name ?? null;
            
                
                // Handle product_subcategory_id
                $productSubcategoryIds = is_string($overviewDetails->product_subcategory_id) 
                    ? json_decode($overviewDetails->product_subcategory_id, true) 
                    : $overviewDetails->product_subcategory_id;
            
                // Ensure productSubcategoryIds is an array
                $productSubcategoryIds = is_array($productSubcategoryIds) ? $productSubcategoryIds : [];
            
                if (!empty($productSubcategoryIds)) {
                    $productSubcategories = CompanyProductSubCategory::whereIn('id', $productSubcategoryIds)->get();
                    $overviewResponse['product_subcategories'] = $productSubcategories;
                } else {
                    $overviewResponse['product_subcategories'] = [];
                }
            } else {
                // Handle the case where overviewDetails is null
                $overviewResponse = [];
            }
            //About details
            $aboutDetails = BrandAboutDetails::select(
                'id',
                'company_id',
                'about_company',
            )->where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand"])->latest()->first();
            //Prdouct Services
            $productdetails = BrandProductServiceDetails::select(
                'id',
                'products_services',
                'whats_new_type',
                'whats_new_image',
                'whats_new', // Add this line
                'company_id',
            )->where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand"])->whereNotNull('products_services')->latest()->first();            //jobs Availabilty
            $jobsAvailablityDetails = BrandJobsAvailabilityDetails::with('jobBasicdetails:id,job_title,slug', 'jobBasicdetails.jobLocation:id,city_name')->select(
                'id',
                'company_id',
                'job_id',
                'created_at',
            )->where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand"])->orderby('created_at', 'desc')->get();
            $latestJobDetails = JobBasicDetail::with([
                'jobLocation:id,city_name',
                'recruiterCompanyDetail'
            ])
                ->select('id', 'job_title', 'slug', 'created_at')
                ->whereHas('recruiterCompanyDetail', function ($query) use ($companyId, $name) {
                    // Now $name is correctly passed to the query
                    $query->where(['company_id' => $companyId, 'company_name' => $name]);
                })
                ->where('status_id', 26)
                ->orderBy('created_at', 'desc')
                ->take(5)
                ->get();
            //Award and Achievments
            $awardsDetails = BrandAwardsDetails::select(
                'id',
                'company_id',
                'awards_image',
                'awards',
                'created_at',
            )->where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand"])->orderby('created_at', 'desc')->get();
            // News Details    
            $newsDetails = BrandNewsDetails::select(
                'id',
                'company_id',
                'news_content',
                'news_image',
            )->where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand"])->orderby('created_at', 'desc')->get();
            //Faq Deatials
            $faqDetails = BrandFaqDetails::select(
                'id',
                'company_id',
                'faqs',
            )->where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand"])->orderby('created_at', 'desc')->first();
            // Form Details    
            $companyFormDetails = BrandFormDetails::select(
                'id',
                'company_id',
                'thumbnail',
                'form_data',
                'short_description',
            )->where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand"])->orderby('created_at', 'desc')->first();
            //Catalogue details
            $catalogueDetails = BrandCatalogueDetails::select(
                'id',
                'company_id',
                'type',
                'file_type',
                'file_path',
            )->where(['company_id' => $companyId, 'name' => $name, 'type' => "Brand"])->orderby('created_at', 'desc')->first();
            $response = [
                "companyDetails" => $companyDetails,
                "overviewDetails" => $overviewResponse,
                "aboutDetails" => $aboutDetails,
                "productdetails" => $productdetails,
                "jobsAvailablityDetails" => $jobsAvailablityDetails,
                "latestJobDetails" => $latestJobDetails,
                "awardsDetails" => $awardsDetails,
                "newsDetails" => $newsDetails,
                "faqDetails" => $faqDetails,
                "companyFormDetails" => $companyFormDetails,
                "catalogueDetails" => $catalogueDetails,
            ];
            $companyDetails->increment('view_count');
            return response()->json(data_res(200, Config::get('api_messages.js_certification'), $response), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while blog user likes: ' . $e->getMessage());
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

    public function brand_overview_website_linkcount(Request $request)
    {
        try {
            // Validate input
            $validator = Validator::make($request->all(), [
                'company_id' => 'required|numeric|exists:wa_cm_brand_basic_details,company_id',
                'name' => 'required|string|exists:wa_cm_brand_basic_details,name',
            ]);
           
    
            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
    
            // Retrieve the record with the required conditions
            $existingWebsiteLink = BrandBasicDetails::with('overview:id,company_id,website_link,website_link_count')
                ->where('company_id', $request->company_id)
                ->where('name', $request->name)
                ->where('type', "Brand")
                ->where('status', 'Active')
                ->first();
                
    
            if ($existingWebsiteLink && $existingWebsiteLink->overview->website_link) {
                // Update the `website_link_count`
                BrandOverviewDetails::where(['company_id'=>$request->company_id,'name'=>$request->name,'type'=>'Brand'])->increment('website_link_count');
                // Retrieve updated count for response
                $updatedWebsiteLinkCount = BrandOverviewDetails::where('company_id', $request->company_id)->value('website_link_count');
    
                return response()->json(data_res(200, 'Website link count updated successfully.', [
                    'company_id' => $request->company_id,
                    'name' => $request->name,
                    'type' => "Brand",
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


    public function company_brand_ratings(Request $request)
    {
        // return($request->all());
        try {
            // Validate incoming request data
            $validator = Validator::make($request->all(), [
                'name' => 'required|string|exists:wa_cm_brand_basic_details,name',
                'company_id' => 'required|numeric|exists:wa_master_entities,id',
                'user_id' => 'required|numeric',
                'user_type' => 'required|string|in:job_seeker,recruiter,guest',
                'rating' => 'required|numeric|min:1|max:5',
            ]);
            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $existingRating = BrandCompanyRating::where('name', $request->name)
                ->where('user_id', $request->user_id)
                ->first();
            // Prepare data for insertion/update
            $data = [
                "name" => $request->name,
                "company_id" => $request->company_id,
                "type" => "Brand",
                "user_id" => $request->user_id,
                "user_type" => $request->user_type,
                "rating" => $request->rating,
            ];
            if ($existingRating) {
                // If rating exists, update it
                $existingRating->update($data);
                $responseMessage = Config::get('api_messages.rating_details');
            } else {
                BrandCompanyRating::create($data);
                $responseMessage = Config::get('api_messages.rating_details');
            }
            return response()->json(data_res(200, $responseMessage, $data), 200);
        } catch (Exception $e) {
            // Log any exception and return an error response
            Log::error('An exception occurred while managing company ratings: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function company_brand_followers(Request $request)
    {
        try {
            // Validate incoming request data
            $validator = Validator::make($request->all(), [
                'name' => 'required|string|exists:wa_cm_brand_basic_details,name',
                'company_id' => 'required|numeric|exists:wa_master_entities,id',
                'user_id' => 'required|numeric',
                'user_type' => 'required|string|in:job_seeker,recruiter,guest',
            ]);
            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $existingRating = BrandCompanyFollower::where('user_id', $request->user_id)
                ->where('name', $request->name)
                ->first();
            // Prepare data for insertion/update
            $data = [
                "company_id" => $request->company_id,
                "name" => $request->name,
                "type" => "Brand",
                "user_id" => $request->user_id,
                "user_type" => $request->user_type,
            ];
            if ($existingRating) {
                // If rating exists, update it
                $existingRating->update($data);
                $responseMessage = Config::get('api_messages.follower_details');
            } else {
                BrandCompanyFollower::create($data);
                $responseMessage = Config::get('api_messages.follower_details');
            }
            return response()->json(data_res(200, $responseMessage, $data), 200);
        } catch (Exception $e) {
            // Log any exception and return an error response
            Log::error('An exception occurred while managing company ratings: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }


    // Company master Data
    public function company_brand_master(Request $request)
    {
        try {
            // Fetch company details with overview and city relationship
            $companyDetails = BrandBasicDetails::with(['overview' => function ($query) {
                $query->where('type', 'Brand');
            }])->where('status', 'Active')
                ->where('type', 'Brand')
                ->where('status', 'Active')
                ->get();
            // Extract unique company names
            $uniqueCompanies = $companyDetails->pluck('name')->unique()->values();

            // Extract unique city details from the overview relationship
            $uniqueCities = $companyDetails->pluck('overview.city')->unique('id')->filter();

            // Prepare company array
            $companyArray = $uniqueCompanies->map(function ($companyName) {
                return [
                    'name' => $companyName,
                ];
            })->toArray();

            // Prepare city array
            $cityArray = $uniqueCities->map(function ($city) {
                return [
                    'id' => $city->id,
                    'name' => $city->city_name,
                ];
            })->toArray();

            // Build the response
            $response = [
                'brands' => $companyArray,
                'city' => $cityArray,
            ];

            // Return the response as JSON
            return response()->json(data_res(200, 'Unique city and company list', $response), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while fetching company list: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function company_brand_survey_user_response(Request $request)
    {
        try {
            // Validation
            $validator = Validator::make($request->all(), [
                'company_id' => 'required|integer|exists:wa_master_entities,id', // Adjust the table name
                'name' => 'required|string|exists:wa_cm_brand_basic_details,name',
                'form_id' => 'required|integer',
                'user_id' => 'nullable|integer',
                'user_type' => 'required|in:job_seeker,recruiter,guest',
                'form_response' => 'required|array',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $surveyResponse  = new BrandSurveyResponse();
            $surveyResponse->company_id = $request->company_id;
            $surveyResponse->name = $request->name;
            $surveyResponse->type = "Brand";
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
}
