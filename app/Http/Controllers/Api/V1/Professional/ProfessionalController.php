<?php

namespace App\Http\Controllers\Api\V1\Professional;

use Exception;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Models\Partner\Firm\Step1;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use App\Models\Partner\PartnerContact;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\Partner\ProfessionalRating;
use App\Models\Partner\ProfessionalContact;
use App\Models\Partner\ProfessionalFollower;
use App\Models\Partner\ProfessionalContactUs;
use App\Models\Partner\Firm\Step2 as FirmStep2;
use App\Models\Partner\Firm\Step3 as FirmStep3;
use App\Models\Partner\Firm\Step4 as FirmStep4;
use App\Models\Partner\Firm\Step5 as FirmStep5;
use App\Models\Partner\Firm\Step6 as FirmStep6;
use App\Models\Partner\Firm\Step7 as FirmStep7;
use App\Models\Partner\Firm\Step8 as FirmStep8;
use App\Models\Partner\Firm\Step9 as FirmStep9;
use App\Models\Partner\Firm\Step10 as FirmStep10;
use App\Models\Partner\Firm\Step11 as FirmStep11;
use App\Models\Partner\Firm\Step12 as FirmStep12;
use App\Models\Partner\Firm\Step13 as FirmStep13;
use App\Models\Partner\Firm\Step14 as FirmStep14;
use App\Models\Partner\Firm\ProfessionlFirmResponse;
use App\Models\Partner\Professional_Individual\Step9;
use App\Models\Partner\Professional_Individual\AppointmentSlot;
use App\Models\Partner\Professional_Individual\TestimonialStep9;
use App\Models\Partner\Professional_Individual\AppointmentPayment;
use App\Models\Partner\Professional_Individual\AppointmentUserDetails;
use App\Models\Partner\Professional_Individual\Step2 as IndividualStep2;
use App\Models\Partner\Professional_Individual\Step3 as IndividualStep3;
use App\Models\Partner\Professional_Individual\Step4 as IndividualStep4;
use App\Models\Partner\Professional_Individual\Step5 as IndividualStep5;
use App\Models\Partner\Professional_Individual\Step6 as IndividualStep6;
use App\Models\Partner\Professional_Individual\Step7 as IndividualStep7;
use App\Models\Partner\Professional_Individual\Step8 as IndividualStep8;
use App\Models\Partner\Professional_Individual\Step10 as IndividualStep10;
use App\Models\Partner\Professional_Individual\Step12 as IndividualStep12;
use App\Models\Partner\Professional_Individual\Step13 as IndividualStep13;
use App\Models\Partner\Professional_Individual\Step14 as IndividualStep14;
use App\Models\Partner\Professional_Individual\ProfessionalIndividualResponse;

class ProfessionalController extends Controller
{
    public function professional_keyword_search(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'keyword' => 'required|string|min:1|max:255',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $keyword = strtolower($request->input('keyword')); // Convert input to lowercase

            // Query for both tables
            $query1 = DB::table('wa_professional_firm_step2')
                ->where('keyword', 'LIKE', '%' . $keyword . '%')
                ->select('id', 'keyword', 'created_at')
                ->orderBy('created_at', 'desc')
                ->limit(10);

            $query2 = DB::table('wa_professional_individual_step2')
                ->where('keyword', 'LIKE', '%' . $keyword . '%')
                ->select('id', 'keyword', 'created_at')
                ->orderBy('created_at', 'desc')
                ->limit(10);

            $results = $query1->union($query2)->get();

            $keywords = $results->map(function ($item) use ($keyword) {
                $decoded = json_decode($item->keyword, true);

                return collect($decoded)->filter(function ($word) use ($keyword) {
                    return stripos(strtolower($word), $keyword) !== false;
                })->values();
            })->flatten()->unique()->values();

            return response()->json(data_res(200, "Search result.", $keywords), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while professional keyword search: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function professional_contact_us(Request $request)
    {
        try {
            // Validate incoming request data
            $validator = Validator::make($request->all(), [
                'partner_id' => 'required|numeric',
                'full_name' => 'required|string|max:255',
                'mobile_number' => 'required|digits:10|numeric',
                'email' => 'required|email',
                'subject' => 'required|string|max:255',
                'message' => 'nullable|string|max:200',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Check if record with same email and contact number already exists
            $existingSchedule = ProfessionalContactUs::where('email', $request->email)
                ->where('mobile_number', $request->mobile_number)
                ->first();

            if ($existingSchedule) {
                return response()->json(data_res(201, 'You have already contacted.', null), 201);
            }

            // Create new schedule entry
            $schedule = ProfessionalContactUs::create($request->all());

            return response()->json(data_res(200, "Your request has been submitted. We'll be in touch soon.", $schedule), 200);
        } catch (Exception $e) {
            // Log exception and return error response
            Log::error('An exception occurred while scheduling a demo: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function partner_contact(Request $request)
    {
        try {
            // Validate the request
            $validator = Validator::make($request->all(), [
                'subject' => 'required|string',
                'name' => 'required|string',
                'email' => 'required|email',
                'mobile_number' => 'required|numeric|digits:10',
                'query' => 'nullable|string',
            ], [
                'subject.required' => 'Reason for contacting field is required.',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Check if the same mobile_number and email combination already exists
            $existingContact = PartnerContact::where('email', $request->email)
                ->where('mobile_number', $request->mobile_number)
                ->first();

            if ($existingContact) {
                return response()->json(data_res(200, 'You have already shared a query with this contact information.', [
                    'email' => $request->email,
                    'mobile_number' => $request->mobile_number,
                ]), 200);
            }

            // Create a new record
            $contact = PartnerContact::create([
                'subject' => $request->input('subject'),
                'name' => $request->input('name'), // Changed from 'full_name' to 'name'
                'email' => $request->input('email'),
                'mobile_number' => $request->input('mobile_number'),
                'query' => $request->input('query'),
            ]);

            return response()->json(data_res(200, Config::get('api_messages.contact_stored_and_email_sent'), [
                'email' => $request->email,
                'mobile_number' => $request->mobile_number,
            ]), 200);
        } catch (\Exception $e) {
            Log::error('Exception in partner_contact: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }

    public function professional_view(Request $request)
    {
        $userFollowed = false;
        if (AuthUser()) {
            $followed = ProfessionalFollower::where(['partner_id' => $request->partner_id, "user_id" => AuthUser()->id, 'user_type' => AuthUser()->userType])->first();
            if ($followed) {
                $userFollowed = true;
            }
        }
        if ($request->user_type == "FIRM") {
            try {
                // Validate the incoming request
                $validator = Validator::make($request->all(), [
                    'partner_id' => 'required|exists:wa_professional_firm_step1,partner_id',
                ]);

                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }

                // Check if the professional profile is active
                $isIndividualActive = Step1::where('status', 'APPROVED')->where('partner_id', $request->partner_id)->first();

                if ($isIndividualActive == false) {
                    return response()->json(data_res(201, 'Professional Profile is not active', []), 201);
                }
                // // individual Basic
                $firmStep2 = FirmStep2::with([
                    'rating' => function ($query) {
                        $query->selectRaw('partner_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                            ->groupBy('partner_id');
                    },
                    'followers' => function ($query) {
                        $query->selectRaw('partner_id, COUNT(*) as followers_count')
                            ->groupBy('partner_id');
                    }
                ])->where('partner_id', $request->partner_id)->first();



                $professionlfirmBasicDetails = [
                    'id' => $firmStep2->id,
                    'user_type' => $firmStep2->user_type,
                    'partner_id' => $firmStep2->partner_id,
                    'firm_name' => $firmStep2->firm_name ?? null,
                    'email' => $isIndividualActive->email_visibility == 1 ? $firmStep2->email : maskEmail($firmStep2->email),
                    'address' => $firmStep2->address ?? null,
                    'mobile_number' => $isIndividualActive->phone_visibility == 1 ? $firmStep2->mobile_number : maskPhoneNumber($firmStep2->mobile_number),
                    'total_members' => $firmStep2->total_members ?? 0,
                    'profession_id' => $firmStep2->profession_id ?? '',
                    'userFollowed' => $userFollowed,
                    'followers' => !empty($individualStep2->followers) && isset($individualStep2->followers[0]->followers_count)
                        ? (int) $firmStep2->followers[0]->followers_count
                        : 0,

                    'rating' => [
                        'avg_rating' => !empty($firmStep2->rating) && isset($firmStep2->rating[0]->avg_rating)
                            ? (float) $firmStep2->rating[0]->avg_rating
                            : 0.0,

                        'reviews' => !empty($firmStep2->rating) && isset($firmStep2->rating[0]->reviews)
                            ? (int) $firmStep2->rating[0]->reviews
                            : 0
                    ],
                    'profession_firm_category' => $firmStep2->professionFirmCategory
                        ? [
                            'id' => $firmStep2->professionFirmCategory->id,
                            'name' => $firmStep2->professionFirmCategory->name
                        ]
                        : [],
                    'hospital_size' => $firmStep2->hospital_size ?? '',
                    'city_id' => $firmStep2->city ? $firmStep2->city->id : '',
                    'city_name' => $firmStep2->city ? $firmStep2->city->city_name : '',
                    'state_id' => $firmStep2->state ? $firmStep2->state->id : '',
                    'state_name' => $firmStep2->state ? $firmStep2->state->state_name : '',
                    'languages' => $firmStep2->languages->map(function ($language) {
                        return [
                            'id' => $language->id,
                            'name' => $language->name
                        ];
                    }) ?? [],
                    'firm_logo' => $firmStep2->firm_logo ?? null,
                    'short_description' => $firmStep2->short_description ?? null,
                    'members' => [
                        [
                            'first_name' => json_decode($firmStep2->first_name)[0] ?? '', // Decode JSON and get the first value
                            'middle_name' => json_decode($firmStep2->middle_name)[0] ?? '', // Decode JSON and get the first value
                            'last_name' => json_decode($firmStep2->last_name)[0] ?? '', // Decode JSON and get the first value
                            'designation' => json_decode($firmStep2->designation)[0] ?? '', // Decode JSON and get the first value
                            'profile_images' => $firmStep2->profile_images ? $firmStep2->profile_images[0] : '' // Extract the first profile image as string
                        ]
                    ],
                    'seo_title' => $isIndividualActive->seo_title ?? '',
                    'seo_description' => $isIndividualActive->seo_description ?? '',
                ];


                // Fetch Firm Key Member Details
                $firmStep3 = FirmStep3::where('partner_id', $request->partner_id)->first();

                $professionalFirmKeyMemberDetails = null;

                if ($firmStep3) {
                    $qualifications = json_decode($firmStep3->qualification, true);
                    $names = json_decode($firmStep3->name, true);
                    $roles = json_decode($firmStep3->role, true);
                    $expertiseAreas = json_decode($firmStep3->expertise, true);

                    // Ensure all decoded fields are arrays
                    $qualifications = is_array($qualifications) ? $qualifications : [$firmStep3->qualification];
                    $names = is_array($names) ? $names : [$firmStep3->name];
                    $roles = is_array($roles) ? $roles : [$firmStep3->role];
                    $expertiseAreas = is_array($expertiseAreas) ? $expertiseAreas : [$firmStep3->expertise];

                    $members = [];
                    foreach ($names as $key => $name) {
                        $members[] = [
                            "name" => $name,
                            "qualifications" => $qualifications[$key] ?? '',
                            "role" => $roles[$key] ?? '',
                            "expertise" => $expertiseAreas[$key] ?? '',
                        ];
                    }

                    $professionalFirmKeyMemberDetails = $members;
                }


                // Fetch FIRM Experience Details


                $firmStep4 = FirmStep4::where('partner_id', $request->partner_id)->get();

                $professionalFirmExperience = [];
                $totalExperience = null;
                $specialization = null;
                $industry = [];

                foreach ($firmStep4 as $index => $step) {
                    if ($index === 0) {
                        // Ensure industry is properly formatted
                        $totalExperience = $step->total_experience;
                        $specialization = $step->specialization;
                        $industry = is_array($step->industry) ? $step->industry : json_decode($step->industry, true);
                    }

                    // Decode JSON-encoded values if necessary
                    $names = is_array($step->name) ? $step->name : json_decode($step->name, true);
                    $roles = is_array($step->role) ? $step->role : json_decode($step->role, true);
                    $locations = is_array($step->location) ? $step->location : json_decode($step->location, true);
                    $fromDates = is_array($step->from) ? $step->from : json_decode($step->from, true);
                    $toDates = is_array($step->to) ? $step->to : json_decode($step->to, true);
                    $currentlyWorking = is_array($step->currently_working) ? $step->currently_working : json_decode($step->currently_working, true);

                    if (is_array($names)) {
                        foreach ($names as $key => $name) {
                            $professionalFirmExperience[] = [
                                "name" => $name,
                                "role" => $roles[$key] ?? null,
                                "location" => $locations[$key] ?? null,
                                "from" => $fromDates[$key] ?? null,
                                "to" => $toDates[$key] ?? null,
                                "currently_working" => $currentlyWorking[$key] ?? 0, // Ensure correct value
                            ];
                        }
                    }
                }


                // Fix: Correct variable name
                $professionalFirmExperienceDetails = [
                    "total_experience" => $totalExperience,
                    "specialization" => $specialization,
                    "industry" => $industry,
                    "organisation" => $professionalFirmExperience // Fix: Now contains data
                ];



                // Fetch FIRM Introductory Services
                $firmStep5 = FirmStep5::where('partner_id', $request->partner_id)->first();
                $professionalIntroductoryServicesDetails = new \stdClass(); // Create a new stdClass object

                if ($firmStep5) {
                    // Decode service_mode as an array
                    $serviceModes = json_decode($firmStep5->service_mode, true);
                    $serviceModes = is_array($serviceModes) ? $serviceModes : [$firmStep5->service_mode];

                    // Decode start_day as an array of working hours
                    $workingDays = json_decode($firmStep5->start_day, true) ?? [];

                    // Set values for the object properties
                    $professionalIntroductoryServicesDetails->id = $firmStep5->id;
                    $professionalIntroductoryServicesDetails->video = $firmStep5->intro_video;
                    $professionalIntroductoryServicesDetails->service_mode = $serviceModes;
                    $professionalIntroductoryServicesDetails->working = array_map(function ($day) {
                        return (object)[
                            "day" => $day['day'] ?? '', // Ensure 'day' exists
                            "start_time" => !empty($day['start_time']) ? date("h:i A", strtotime($day['start_time'])) : '', // Convert to AM/PM
                            "end_time" => !empty($day['end_time']) ? date("h:i A", strtotime($day['end_time'])) : '' // Convert to AM/PM
                        ];
                    }, $workingDays);
                }

                // Fetch FIRM Association Details
                $firmStep6 = FirmStep6::where('partner_id', $request->partner_id)->get();
                $professionalFirmAssociationDetails = [];

                foreach ($firmStep6 as $step) {
                    $associationNames = json_decode($step->association_name, true);
                    $fromDates = json_decode($step->from_date, true);
                    $toDates = json_decode($step->to_date, true);
                    $currentlyAssociated = json_decode($step->currently_associated, true);

                    $associationNames = is_array($associationNames) ? $associationNames : [$step->association_name];
                    $fromDates = is_array($fromDates) ? $fromDates : [$step->from_date];
                    $toDates = is_array($toDates) ? $toDates : [$step->to_date];
                    $currentlyAssociated = is_array($currentlyAssociated) ? $currentlyAssociated : [$step->currently_associated];

                    foreach ($associationNames as $key => $name) {
                        $professionalFirmAssociationDetails[] = [
                            "id" => $step->id,
                            "association_name" => $name,
                            "from_date" => $fromDates[$key] ?? '',
                            "to_date" => $toDates[$key] ?? '',
                            "currently_associated" => $currentlyAssociated[$key] ?? 0,
                        ];
                    }
                }

                // Fetch FIRM Services Details
                $firmStep7 = FirmStep7::where('partner_id', $request->partner_id)->get();
                $professionalFirmServicesDetails = [];

                foreach ($firmStep7 as $step) {
                    // Ensure only non-array values are decoded
                    $serviceNames = is_string($step->service_name) ? json_decode($step->service_name, true) : $step->service_name;
                    $descriptions = is_string($step->description) ? json_decode($step->description, true) : $step->description;
                    $serviceImage = is_string($step->service_image) ? json_decode($step->service_image, true) : $step->service_image;

                    // Ensure they are arrays
                    $serviceNames = is_array($serviceNames) ? $serviceNames : [$step->service_name];
                    $descriptions = is_array($descriptions) ? $descriptions : [$step->description];
                    $serviceImage = is_array($serviceImage) ? $serviceImage : [$step->service_image];

                    // Iterate over services and descriptions
                    foreach ($serviceNames as $key => $service) {
                        $professionalFirmServicesDetails[] = [
                            "id" => $step->id,
                            "service" => $service,
                            "description" => $descriptions[$key] ?? '',
                            "service_image" => $serviceImage[$key] ?? '',
                        ];
                    }
                }


                // Fetch FIRM Articles Details
                $firmStep8 = FirmStep8::where('partner_id', $request->partner_id)->get();
                $professionalFirmArticleDetails = [];

                foreach ($firmStep8 as $step) {
                    // Decode JSON values and ensure they're arrays
                    $titles = json_decode($step->title, true);
                    $descriptions = json_decode($step->description, true);
                    $links = json_decode($step->link, true);

                    $titles = is_array($titles) ? $titles : [$step->title];
                    $descriptions = is_array($descriptions) ? $descriptions : [$step->description];
                    $links = is_array($links) ? $links : [$step->link];

                    // Loop through titles and create the response structure
                    foreach ($titles as $key => $title) {
                        $professionalFirmArticleDetails[] = [
                            "id" => $step->id,
                            "image" => !empty($step->article_images) ? $step->article_images[0] : '', // Get the first image URL
                            "title" => $title,
                            "description" => $descriptions[$key] ?? '',
                            "link" => $links[$key] ?? '',
                        ];
                    }
                }

                // Fetch FIRM Awards Details

                $firmStep9 = FirmStep9::where('partner_id', $request->partner_id)->first();

                if ($firmStep9) {
                    function decodeJson($value)
                    {
                        if (is_string($value)) {
                            $decoded = json_decode($value, true);
                            return is_array($decoded) ? $decoded : [$value]; // Ensure array
                        }
                        return is_array($value) ? $value : []; // If already an array, return it
                    }

                    // Decode and ensure array format
                    $awardImages = decodeJson($firmStep9->award_images); // Use correct key
                    $awardNames = decodeJson($firmStep9->award_name);
                    $designations = decodeJson($firmStep9->award_designation);
                    $presenters = decodeJson($firmStep9->award_presenter);
                    $dates = decodeJson($firmStep9->award_date);

                    $reviewerImages = decodeJson($firmStep9->reviewer_images); // Use correct key
                    $reviewerName = decodeJson($firmStep9->reviewer_name);
                    $reviewerDesignation = decodeJson($firmStep9->reviewer_designation);
                    $reviewerLocation = decodeJson($firmStep9->reviewer_location);
                    $review = decodeJson($firmStep9->review);

                    $awardCount = count($awardNames);
                    $awards = [];

                    $testimonialCount = count($reviewerName);
                    $testimonial = [];

                    // Loop through all awards and construct the response
                    for ($i = 0; $i < $awardCount; $i++) {
                        $awards[] = [
                            "image" => $awardImages[$i] ?? '', // Ensure using correct key
                            "name" => $awardNames[$i] ?? '',
                            "designation" => $designations[$i] ?? '',
                            "presenter" => $presenters[$i] ?? '',
                            "date" => $dates[$i] ?? '',
                        ];
                    }

                    // Loop through all testimonials
                    for ($i = 0; $i < $testimonialCount; $i++) {
                        $testimonial[] = [
                            "image" => $reviewerImages[$i] ?? '', // Ensure using correct key
                            "name" => $reviewerName[$i] ?? '',
                            "designation" => $reviewerDesignation[$i] ?? '',
                            "location" => $reviewerLocation[$i] ?? '',
                            "description" => $review[$i] ?? '',
                        ];
                    }

                    // Construct the final response
                    $professionalFirmAwardsDetails = $awards;
                    $professionalFirmTestimonialsDetails = $testimonial;
                }

                // Fetch FIRM FAQ Details
                $firmStep11 = FirmStep11::where('partner_id', $request->partner_id)->get();
                $professionalFirmFaqaDetails = [];

                foreach ($firmStep11 as $step) {
                    $questions = json_decode($step->question, true);
                    $answers = json_decode($step->answer, true);

                    $questions = is_array($questions) ? $questions : [$step->question];
                    $answers = is_array($answers) ? $answers : [$step->answer];

                    foreach ($questions as $key => $question) {
                        $professionalFirmFaqaDetails[] = [
                            "id" => $step->id,
                            "question" => $question,
                            "answer" => $answers[$key] ?? '',
                        ];
                    }
                }

                // Fetch Individual Portfolio Details
                $frimStep12 = FirmStep12::where('partner_id', $request->partner_id)->get();
                $professionalFirmPortfolioDetails = [];
                foreach ($frimStep12 as $step) {
                    $video = $step->video;
                    $image = is_string($step->image) ? json_decode($step->image, true) : $step->image;
                    $description = $step->description;

                    // Ensure each image is processed properly
                    $imageUrls = [];
                    if (is_array($image)) {
                        $imageUrls = array_map(function ($img) {
                            return ltrim($img, '/');
                        }, $image);
                    } else {
                        $imageUrls[] = ltrim($image, '/');
                    }

                    $professionalFirmPortfolioDetails[] = [
                        "id" => $step->id,
                        "media_type" => $step->media_type,
                        "video" => $step->video,
                        "image" => $imageUrls, // Return all images as an array
                        "description" => $step->description
                    ];
                }

                $jobsAvailablityDetails = FirmStep13::with('jobBasicdetails:id,job_title,slug', 'jobBasicdetails.jobLocation:id,city_name')->select(
                    'id',
                    'company_id',
                    'partner_id',
                    'job_id',
                    'created_at',
                )->where('company_id', $request->partner_id)->orderby('created_at', 'desc')->get();

                $FormDetails = FirmStep14::select(
                    'id',
                    'company_id',
                    'partner_id',
                    'thumbnail',
                    'form_data',
                    'short_description',
                )->where('partner_id', $request->partner_id)->get();


                // Prepare the final response
                $response = [
                    "basic_details" => $professionlfirmBasicDetails ?? '',
                    "keymembers_details" => $professionalFirmKeyMemberDetails ?? [],
                    "experience_details" => $professionalFirmExperienceDetails ?? [],
                    "introductory_details" => $professionalIntroductoryServicesDetails ?? [],
                    "association_details" => $professionalFirmAssociationDetails ?? [],
                    "services_details" => $professionalFirmServicesDetails ?? [],
                    "article_details" => $professionalFirmArticleDetails ?? [],
                    "awards_details" => $professionalFirmAwardsDetails ?? [],
                    "testimonials_details" => $professionalFirmTestimonialsDetails ?? [],
                    "faqs_details" => $professionalFirmFaqaDetails ?? [],
                    "portfolio_details" => $frimStep12 ?? [],
                    "form_details" => $FormDetails ?? [],
                    "jobs_availablity_details" => $jobsAvailablityDetails ?? [],
                ];

                // Return the response
                return response()->json(data_res(200, Config::get('api_messages.job_details_store'), $response), 200);
            } catch (\Exception $e) {
                return response()->json(data_res(500, 'Internal server error', []), 500);
            }
        } elseif ($request->user_type == "INDIVIDUAL") {
            try {
                // Validate the incoming request
                $validator = Validator::make($request->all(), [
                    'partner_id' => 'required|exists:wa_professional_firm_step1,partner_id',
                ]);

                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }

                // Check if the professional profile is active
                $isIndividualActive = Step1::where('status', 'APPROVED')->where('partner_id', $request->partner_id)->first();

                if ($isIndividualActive == false) {
                    return response()->json(data_res(201, 'Professional Profile is not active', []), 201);
                }

                // individual Basic
                $individualStep2 = IndividualStep2::with([
                    'rating' => function ($query) {
                        $query->selectRaw('partner_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                            ->groupBy('partner_id');
                    },
                    'followers' => function ($query) {
                        $query->selectRaw('partner_id, COUNT(*) as followers_count')
                            ->groupBy('partner_id');
                    }
                ])->where('partner_id', $request->partner_id)->first();
                $professionlIndividualBasicDetails = [
                    'id' => $individualStep2->id,
                    'user_type' => $individualStep2->user_type,
                    'partner_id' => $individualStep2->partner_id,
                    'name' => $individualStep2->first_name . ' ' . $individualStep2->middle_name . ' ' . $individualStep2->last_name ?? null,
                    'profession_id' => $individualStep2->profession_id ?? '',
                    'designation' => $individualStep2->designation ?? '',
                    'email' => $isIndividualActive->email_visibility == 1 ? $individualStep2->email : maskEmail($individualStep2->email),
                    'mobile_number' => $isIndividualActive->phone_visibility == 1 ? $individualStep2->mobile_number : maskPhoneNumber($individualStep2->mobile_number),
                    'address' => $individualStep2->address ?? '',
                    'zipcode' => $individualStep2->zipcode ?? '',
                    'userFollowed' => $userFollowed,
                    'followers' => !empty($individualStep2->followers) && isset($individualStep2->followers[0]->followers_count)
                        ? (int) $individualStep2->followers[0]->followers_count
                        : 0,

                    'rating' => [
                        'avg_rating' => !empty($individualStep2->rating) && isset($individualStep2->rating[0]->avg_rating)
                            ? (float) $individualStep2->rating[0]->avg_rating
                            : 0.0,

                        'reviews' => !empty($individualStep2->rating) && isset($individualStep2->rating[0]->reviews)
                            ? (int) $individualStep2->rating[0]->reviews
                            : 0
                    ],
                    'profession' => $individualStep2->profession->name,

                    'profession_category' => $individualStep2->professionCategory
                        ? [
                            'id' => $individualStep2->professionCategory->id,
                            'name' => $individualStep2->professionCategory->name
                        ]
                        : [],
                    'profession_sub_category' => $individualStep2->professionSubCategory
                        ? [
                            'id' => $individualStep2->professionSubCategory->id,
                            'name' => $individualStep2->professionSubCategory->name
                        ]
                        : [],
                    'city_id' => $individualStep2->city ? $individualStep2->city->id : '',
                    'short_description' => $individualStep2->short_description ?? null,
                    'city_name' => $individualStep2->city ? $individualStep2->city->city_name : '',
                    'state_id' => $individualStep2->state ? $individualStep2->state->id : '',
                    'state_name' => $individualStep2->state ? $individualStep2->state->state_name : '',
                    'languages' => $individualStep2->languages->map(function ($language) {
                        return [
                            'id' => $language->id,
                            'name' => $language->name
                        ];
                    }) ?? [],
                    'profile_images' => $individualStep2->profile_image ?? null,
                    'seo_title' => $isIndividualActive->seo_title ?? '',
                    'seo_description' => $isIndividualActive->seo_description ?? '',
                ];


                // Fetch Individual Qualification Details
                $individualStep3 = IndividualStep3::where('partner_id', $request->partner_id)->get();

                $professionalIndividualQualificationDetails = [];
                foreach ($individualStep3 as $step) {
                    $qualifications = json_decode($step->qualification, true);
                    $courses = json_decode($step->course, true);
                    $specializations = json_decode($step->specialization, true);
                    $universities = json_decode($step->university, true);
                    $passingYears = json_decode($step->passing_year, true);

                    $qualifications = is_array($qualifications) ? $qualifications : [$step->qualification];
                    $courses = is_array($courses) ? $courses : [$step->course];
                    $specializations = is_array($specializations) ? $specializations : [$step->specialization];
                    $universities = is_array($universities) ? $universities : [$step->university];
                    $passingYears = is_array($passingYears) ? $passingYears : [$step->passing_year];

                    foreach ($qualifications as $key => $qualification) {
                        $professionalIndividualQualificationDetails[] = [
                            "id" => $step->id,
                            "qualification" => $qualification,
                            "course" => $courses[$key] ?? '',
                            "specialization" => $specializations[$key] ?? '',
                            "university" => $universities[$key] ?? '',
                            "passing_year" => $passingYears[$key] ?? '',
                        ];
                    }
                }


                // Similarly process all the other steps

                $individualStep4 = IndividualStep4::where('partner_id', $request->partner_id)->get();

                $professionalIndividualExperience = [];
                $totalExperience = null;
                $specialization = null;

                foreach ($individualStep4 as $index => $step) {
                    if ($index === 0) {
                        // Store total experience and specialization only once
                        $totalExperience = $step->total_exp;
                        $specialization = $step->specialization;
                    }
                    if ($step->from != null) {
                        $professionalIndividualExperience[] = [
                            "id" => $step->id,
                            "company" => $step->company,
                            "designation" => $step->designation,
                            "location" => $step->location,
                            "from" => $step->from,
                            "to" => $step->to,
                            "currently_working" => $step->currently_working ?? 0,
                        ];
                    }
                }

                $professionalIndividualExperienceDetails = [
                    "total_experience" => $totalExperience,
                    "specialization" => $specialization,
                    "experience_details" => $professionalIndividualExperience
                ];

                // Process the other steps similarly, adjusting for the specific fields in each step.

                // Example for Individual Introductory Services (Step 5)
                $individualStep5 = IndividualStep5::where('partner_id', $request->partner_id)->first();
                $professionalIntroductoryServicesDetails = new \stdClass(); // Create a new stdClass object

                if ($individualStep5) {
                    // Decode service_mode and ensure it's always an array
                    $serviceModes = json_decode($individualStep5->service_mode, true);
                    $serviceModes = is_array($serviceModes) ? $serviceModes : [$individualStep5->service_mode];

                    // Decode start_day as an array of working hours
                    $workingDays = json_decode($individualStep5->start_day, true) ?? [];

                    // Set values for the object properties
                    $professionalIntroductoryServicesDetails->id = $individualStep5->id;
                    $professionalIntroductoryServicesDetails->video = $individualStep5->intro_video;
                    $professionalIntroductoryServicesDetails->service_mode = $serviceModes;
                    $professionalIntroductoryServicesDetails->working = array_map(function ($day) {
                        // Convert start and end times to AM/PM format
                        return (object)[
                            "day" => $day['day'] ?? '', // Ensure 'day' exists
                            "start_time" => date("h:i A", strtotime($day['start_time'] ?? '00:00')), // Convert to AM/PM
                            "end_time" => date("h:i A", strtotime($day['end_time'] ?? '00:00')) // Convert to AM/PM
                        ];
                    }, $workingDays);
                }
                // Fetch Individual Association Details
                $individualStep6 = IndividualStep6::where('partner_id', $request->partner_id)->get();
                $professionalIndividualAssociationDetails = [];
                foreach ($individualStep6 as $step) {
                    $associationNames = json_decode($step->association_name, true);
                    $fromDates = json_decode($step->from_date, true);
                    $toDates = json_decode($step->to_date, true);
                    $currentlyAssociated = json_decode($step->currently_associated, true);

                    $associationNames = is_array($associationNames) ? $associationNames : [$step->association_name];
                    $fromDates = is_array($fromDates) ? $fromDates : [$step->from_date];
                    $toDates = is_array($toDates) ? $toDates : [$step->to_date];
                    $currentlyAssociated = is_array($currentlyAssociated) ? $currentlyAssociated : [$step->currently_associated];

                    foreach ($associationNames as $key => $associationName) {
                        $professionalIndividualAssociationDetails[] = [
                            "id" => $step->id,
                            "association_name" => $associationName,
                            "from_date" => $fromDates[$key] ?? '',
                            "to_date" => $toDates[$key] ?? '',
                            "currently_associated" => $currentlyAssociated[$key] ?? 0,
                        ];
                    }
                }


                // Fetch Individual Services Details
                $individualStep7 = IndividualStep7::where('partner_id', $request->partner_id)->get();
                $professionalIndividualServicesDetails = [];

                foreach ($individualStep7 as $step) {
                    // Ensure only non-array values are decoded
                    $services = is_string($step->service_name) ? json_decode($step->service_name, true) : $step->service_name;
                    $descriptions = is_string($step->description) ? json_decode($step->description, true) : $step->description;
                    $serviceImage = is_string($step->service_image) ? json_decode($step->service_image, true) : $step->service_image;

                    // Ensure they are arrays
                    $services = is_array($services) ? $services : [$step->service_name];
                    $descriptions = is_array($descriptions) ? $descriptions : [$step->description];
                    $serviceImage = is_array($serviceImage) ? $serviceImage : [$step->service_image];

                    // Iterate over services and descriptions
                    foreach ($services as $key => $service) {
                        $professionalIndividualServicesDetails[] = [
                            "id" => $step->id,
                            "service" => $service,
                            "description" => $descriptions[$key] ?? '',
                            "service_image" => $serviceImage[$key] ?? '',
                        ];
                    }
                }

                // Fetch Individual Articles Details
                $individualStep8 = IndividualStep8::where('partner_id', $request->partner_id)->get();
                $professionalIndividualArticleDetails = [];

                foreach ($individualStep8 as $step) {
                    // Decode JSON values and ensure they are arrays
                    $titles = json_decode($step->title, true);
                    $descriptions = json_decode($step->description, true);
                    $articleLinks = json_decode($step->article_link, true);

                    $titles = is_array($titles) ? $titles : [$step->title];
                    $descriptions = is_array($descriptions) ? $descriptions : [$step->description];
                    $articleLinks = is_array($articleLinks) ? $articleLinks : [$step->article_link];

                    // Loop through titles and create the response structure
                    foreach ($titles as $key => $title) {
                        $professionalIndividualArticleDetails[] = [
                            "id" => $step->id,
                            "image" => !empty($step->article_img) ? $step->article_img[0] : '', // Get the first image URL
                            "title" => $title,
                            "description" => $descriptions[$key] ?? '',
                            "link" => $articleLinks[$key] ?? '',
                        ];
                    }
                }
                // Fetch Individual Awards Details
                $individualStep9 = Step9::where('partner_id', $request->partner_id)->first();

                if ($individualStep9) {
                    // Helper function to decode JSON fields safely
                    function decodeJson($value)
                    {
                        if (is_string($value)) {
                            $decoded = json_decode($value, true);
                            return is_array($decoded) ? array_map('trim', $decoded) : [trim($value)];
                        }
                        return is_array($value) ? $value : [];
                    }

                    // Decode and ensure array format
                    $awardImages = decodeJson($individualStep9->award_images);
                    $awardNames = decodeJson($individualStep9->award_name);
                    $designations = decodeJson($individualStep9->award_designation);
                    $presenters = decodeJson($individualStep9->award_presenter);
                    $dates = decodeJson($individualStep9->award_date);

                    $reviewerImages = decodeJson($individualStep9->reviewer_images);
                    $reviewerNames = decodeJson($individualStep9->reviewer_name);
                    $reviewerDesignations = decodeJson($individualStep9->reviewer_designation);
                    $reviewerLocations = decodeJson($individualStep9->reviewer_location);
                    $reviews = decodeJson($individualStep9->review);

                    // Construct awards response
                    $awards = [];
                    foreach ($awardNames as $i => $name) {
                        $awards[] = [
                            "image" => $awardImages[$i] ?? '',
                            "name" => $name ?? '',
                            "designation" => $designations[$i] ?? '',
                            "presenter" => $presenters[$i] ?? '',
                            "date" => $dates[$i] ?? '',
                        ];
                    }

                    // Construct testimonials response
                    $testimonials = [];
                    foreach ($reviewerNames as $i => $name) {
                        $testimonials[] = [
                            "image" => $reviewerImages[$i] ?? '',
                            "name" => $name ?? '',
                            "designation" => $reviewerDesignations[$i] ?? '',
                            "location" => $reviewerLocations[$i] ?? '',
                            "description" => $reviews[$i] ?? '',
                        ];
                    }

                    // Final response
                    $professionalIndividualAwardsDetails = $awards;
                    $professionalIndividualTestimonialDetails = $testimonials;
                }



                // Fetch Individual FAQ Details
                $individualStep10 = IndividualStep10::where('partner_id', $request->partner_id)->get();
                $professionalIndividualFaqaDetails = [];
                foreach ($individualStep10 as $step) {
                    $questions = json_decode($step->question, true);
                    $answers = json_decode($step->answer, true);

                    $questions = is_array($questions) ? $questions : [$step->question];
                    $answers = is_array($answers) ? $answers : [$step->answer];

                    foreach ($questions as $key => $question) {
                        $professionalIndividualFaqaDetails[] = [
                            "id" => $step->id,
                            "question" => $question,
                            "answer" => $answers[$key] ?? '',
                        ];
                    }
                }

                // Fetch Individual Portfolio Details
                $individualStep12 = IndividualStep12::where('partner_id', $request->partner_id)->get();
                $professionalIndividualPortfolioDetails = [];
                foreach ($individualStep12 as $step) {
                    $image = is_string($step->image) ? json_decode($step->image, true) : $step->image;
                    $description = $step->description;

                    // Ensure each image is processed properly
                    $imageUrls = [];
                    if (is_array($image)) {
                        $imageUrls = array_map(function ($img) {
                            return ltrim($img, '/');
                        }, $image);
                    } else {
                        $imageUrls[] = ltrim($image, '/');
                    }

                    $professionalIndividualPortfolioDetails[] = [
                        "id" => $step->id,
                        "media_type" => $step->media_type,
                        "video" => $step->video,
                        "image" => $imageUrls, // Return all images as an array
                        "description" => $description
                    ];
                }

                $jobsAvailablityDetails = IndividualStep13::with('jobBasicdetails:id,job_title,slug', 'jobBasicdetails.jobLocation:id,city_name')->select(
                    'id',
                    'company_id',
                    'partner_id',
                    'job_id',
                    'created_at',
                )->where('company_id', $request->partner_id)->orderby('created_at', 'desc')->get();

                $FormDetails = IndividualStep14::select(
                    'id',
                    'company_id',
                    'partner_id',
                    'thumbnail',
                    'form_data',
                    'short_description',
                )->where('partner_id', $request->partner_id)->get();
                // Prepare the final response

                if ($isIndividualActive->plan_id == 1) {
                    $professionalIndividualServicesDetails = [];
                }
                $response = [
                    "basic_details" => $professionlIndividualBasicDetails ?? '',
                    "qualification_details" => $professionalIndividualQualificationDetails ?? [],
                    "experience_details" => $professionalIndividualExperienceDetails ?? [],
                    "introductory_details" => $professionalIntroductoryServicesDetails ?? [],
                    "association_details" => $professionalIndividualAssociationDetails ?? [],
                    "services_details" => $professionalIndividualServicesDetails ?? [],
                    "article_details" => $professionalIndividualArticleDetails ?? [],
                    "awards_details" => $professionalIndividualAwardsDetails ?? [],
                    "testimonials_details" => $professionalIndividualTestimonialDetails ?? [],
                    "faqs_details" => $professionalIndividualFaqaDetails ?? [],
                    "portfolio_details" => $professionalIndividualPortfolioDetails ?? [],
                    "form_details" => $FormDetails ?? [],
                    "jobs_availablity_details" => $jobsAvailablityDetails ?? [],
                ];

                // Return the response
                return response()->json(data_res(200, Config::get('api_messages.job_details_store'), $response), 200);
            } catch (\Exception $e) {
                return response()->json(data_res(500, 'Internal server error', []), 500);
            }
        }
    }
    public function professional_preview(Request $request)
    {
        $userFollowed = false;
        if (AuthUser()) {
            $followed = ProfessionalFollower::where(['partner_id' => $request->partner_id, "user_id" => AuthUser()->id, 'user_type' => AuthUser()->userType])->first();
            if ($followed) {
                $userFollowed = true;
            }
        }
        if ($request->user_type == "FIRM") {
            try {
                // Validate the incoming request
                $validator = Validator::make($request->all(), [
                    'partner_id' => 'required|exists:wa_professional_firm_step1,partner_id',
                ]);

                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }

                // Check if the professional profile is active
                $isIndividualActive = Step1::where('status', 'APPROVED')->where('partner_id', $request->partner_id)->first();
                // // individual Basic
                $firmStep2 = FirmStep2::with([
                    'rating' => function ($query) {
                        $query->selectRaw('partner_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                            ->groupBy('partner_id');
                    },
                    'followers' => function ($query) {
                        $query->selectRaw('partner_id, COUNT(*) as followers_count')
                            ->groupBy('partner_id');
                    }
                ])->where('partner_id', $request->partner_id)->first();



                $professionlfirmBasicDetails = [
                    'id' => $firmStep2->id,
                    'user_type' => $firmStep2->user_type,
                    'partner_id' => $firmStep2->partner_id,
                    'firm_name' => $firmStep2->firm_name ?? null,
                    'email' => $firmStep2->email ?? null,
                    'address' => $firmStep2->address ?? null,
                    'mobile_number' => $firmStep2->mobile_number ?? null,
                    'total_members' => $firmStep2->total_members ?? 0,
                    'profession_id' => $firmStep2->profession_id ?? '',
                    'userFollowed' => $userFollowed,
                    'followers' => !empty($individualStep2->followers) && isset($individualStep2->followers[0]->followers_count)
                        ? (int) $firmStep2->followers[0]->followers_count
                        : 0,

                    'rating' => [
                        'avg_rating' => !empty($firmStep2->rating) && isset($firmStep2->rating[0]->avg_rating)
                            ? (float) $firmStep2->rating[0]->avg_rating
                            : 0.0,

                        'reviews' => !empty($firmStep2->rating) && isset($firmStep2->rating[0]->reviews)
                            ? (int) $firmStep2->rating[0]->reviews
                            : 0
                    ],
                    'profession_firm_category' => $firmStep2->professionFirmCategory
                        ? [
                            'id' => $firmStep2->professionFirmCategory->id,
                            'name' => $firmStep2->professionFirmCategory->name
                        ]
                        : [],
                    'hospital_size' => $firmStep2->hospital_size ?? '',
                    'city_id' => $firmStep2->city ? $firmStep2->city->id : '',
                    'city_name' => $firmStep2->city ? $firmStep2->city->city_name : '',
                    'state_id' => $firmStep2->state ? $firmStep2->state->id : '',
                    'state_name' => $firmStep2->state ? $firmStep2->state->state_name : '',
                    'languages' => $firmStep2->languages->map(function ($language) {
                        return [
                            'id' => $language->id,
                            'name' => $language->name
                        ];
                    }) ?? [],
                    'firm_logo' => $firmStep2->firm_logo ?? null,
                    'short_description' => $firmStep2->short_description ?? null,
                    'members' => [
                        [
                            'first_name' => json_decode($firmStep2->first_name)[0] ?? '', // Decode JSON and get the first value
                            'middle_name' => json_decode($firmStep2->middle_name)[0] ?? '', // Decode JSON and get the first value
                            'last_name' => json_decode($firmStep2->last_name)[0] ?? '', // Decode JSON and get the first value
                            'designation' => json_decode($firmStep2->designation)[0] ?? '', // Decode JSON and get the first value
                            'profile_images' => $firmStep2->profile_images ? $firmStep2->profile_images[0] : '' // Extract the first profile image as string
                        ]
                    ],
                    'seo_title' => $isIndividualActive->seo_title ?? '',
                    'seo_description' => $isIndividualActive->seo_description ?? '',
                ];


                // Fetch Firm Key Member Details
                $firmStep3 = FirmStep3::where('partner_id', $request->partner_id)->first();

                $professionalFirmKeyMemberDetails = null;

                if ($firmStep3) {
                    $qualifications = json_decode($firmStep3->qualification, true);
                    $names = json_decode($firmStep3->name, true);
                    $roles = json_decode($firmStep3->role, true);
                    $expertiseAreas = json_decode($firmStep3->expertise, true);

                    // Ensure all decoded fields are arrays
                    $qualifications = is_array($qualifications) ? $qualifications : [$firmStep3->qualification];
                    $names = is_array($names) ? $names : [$firmStep3->name];
                    $roles = is_array($roles) ? $roles : [$firmStep3->role];
                    $expertiseAreas = is_array($expertiseAreas) ? $expertiseAreas : [$firmStep3->expertise];

                    $members = [];
                    foreach ($names as $key => $name) {
                        $members[] = [
                            "name" => $name,
                            "qualifications" => $qualifications[$key] ?? '',
                            "role" => $roles[$key] ?? '',
                            "expertise" => $expertiseAreas[$key] ?? '',
                        ];
                    }

                    $professionalFirmKeyMemberDetails = $members;
                }


                // Fetch FIRM Experience Details


                $firmStep4 = FirmStep4::where('partner_id', $request->partner_id)->get();

                $professionalFirmExperience = [];
                $totalExperience = null;
                $specialization = null;
                $industry = [];

                foreach ($firmStep4 as $index => $step) {
                    if ($index === 0) {
                        // Ensure industry is properly formatted
                        $totalExperience = $step->total_experience;
                        $specialization = $step->specialization;
                        $industry = is_array($step->industry) ? $step->industry : json_decode($step->industry, true);
                    }

                    // Decode JSON-encoded values if necessary
                    $names = is_array($step->name) ? $step->name : json_decode($step->name, true);
                    $roles = is_array($step->role) ? $step->role : json_decode($step->role, true);
                    $locations = is_array($step->location) ? $step->location : json_decode($step->location, true);
                    $fromDates = is_array($step->from) ? $step->from : json_decode($step->from, true);
                    $toDates = is_array($step->to) ? $step->to : json_decode($step->to, true);
                    $currentlyWorking = is_array($step->currently_working) ? $step->currently_working : json_decode($step->currently_working, true);

                    if (is_array($names)) {
                        foreach ($names as $key => $name) {
                            $professionalFirmExperience[] = [
                                "name" => $name,
                                "role" => $roles[$key] ?? null,
                                "location" => $locations[$key] ?? null,
                                "from" => $fromDates[$key] ?? null,
                                "to" => $toDates[$key] ?? null,
                                "currently_working" => $currentlyWorking[$key] ?? 0, // Ensure correct value
                            ];
                        }
                    }
                }


                // Fix: Correct variable name
                $professionalFirmExperienceDetails = [
                    "total_experience" => $totalExperience,
                    "specialization" => $specialization,
                    "industry" => $industry,
                    "organisation" => $professionalFirmExperience // Fix: Now contains data
                ];



                // Fetch FIRM Introductory Services
                $firmStep5 = FirmStep5::where('partner_id', $request->partner_id)->first();
                $professionalIntroductoryServicesDetails = new \stdClass(); // Create a new stdClass object

                if ($firmStep5) {
                    // Decode service_mode as an array
                    $serviceModes = json_decode($firmStep5->service_mode, true);
                    $serviceModes = is_array($serviceModes) ? $serviceModes : [$firmStep5->service_mode];

                    // Decode start_day as an array of working hours
                    $workingDays = json_decode($firmStep5->start_day, true) ?? [];

                    // Set values for the object properties
                    $professionalIntroductoryServicesDetails->id = $firmStep5->id;
                    $professionalIntroductoryServicesDetails->video = $firmStep5->intro_video;
                    $professionalIntroductoryServicesDetails->service_mode = $serviceModes;
                    $professionalIntroductoryServicesDetails->working = array_map(function ($day) {
                        return (object)[
                            "day" => $day['day'] ?? '', // Ensure 'day' exists
                            "start_time" => !empty($day['start_time']) ? date("h:i A", strtotime($day['start_time'])) : '', // Convert to AM/PM
                            "end_time" => !empty($day['end_time']) ? date("h:i A", strtotime($day['end_time'])) : '' // Convert to AM/PM
                        ];
                    }, $workingDays);
                }

                // Fetch FIRM Association Details
                $firmStep6 = FirmStep6::where('partner_id', $request->partner_id)->get();
                $professionalFirmAssociationDetails = [];

                foreach ($firmStep6 as $step) {
                    $associationNames = json_decode($step->association_name, true);
                    $fromDates = json_decode($step->from_date, true);
                    $toDates = json_decode($step->to_date, true);
                    $currentlyAssociated = json_decode($step->currently_associated, true);

                    $associationNames = is_array($associationNames) ? $associationNames : [$step->association_name];
                    $fromDates = is_array($fromDates) ? $fromDates : [$step->from_date];
                    $toDates = is_array($toDates) ? $toDates : [$step->to_date];
                    $currentlyAssociated = is_array($currentlyAssociated) ? $currentlyAssociated : [$step->currently_associated];

                    foreach ($associationNames as $key => $name) {
                        $professionalFirmAssociationDetails[] = [
                            "id" => $step->id,
                            "association_name" => $name,
                            "from_date" => $fromDates[$key] ?? '',
                            "to_date" => $toDates[$key] ?? '',
                            "currently_associated" => $currentlyAssociated[$key] ?? 0,
                        ];
                    }
                }

                // Fetch FIRM Services Details
                $firmStep7 = FirmStep7::where('partner_id', $request->partner_id)->get();
                $professionalFirmServicesDetails = [];

                foreach ($firmStep7 as $step) {
                    // Ensure only non-array values are decoded
                    $serviceNames = is_string($step->service_name) ? json_decode($step->service_name, true) : $step->service_name;
                    $descriptions = is_string($step->description) ? json_decode($step->description, true) : $step->description;
                    $serviceImage = is_string($step->service_image) ? json_decode($step->service_image, true) : $step->service_image;

                    // Ensure they are arrays
                    $serviceNames = is_array($serviceNames) ? $serviceNames : [$step->service_name];
                    $descriptions = is_array($descriptions) ? $descriptions : [$step->description];
                    $serviceImage = is_array($serviceImage) ? $serviceImage : [$step->service_image];

                    // Iterate over services and descriptions
                    foreach ($serviceNames as $key => $service) {
                        $professionalFirmServicesDetails[] = [
                            "id" => $step->id,
                            "service" => $service,
                            "description" => $descriptions[$key] ?? '',
                            "service_image" => $serviceImage[$key] ?? '',
                        ];
                    }
                }


                // Fetch FIRM Articles Details
                $firmStep8 = FirmStep8::where('partner_id', $request->partner_id)->get();
                $professionalFirmArticleDetails = [];

                foreach ($firmStep8 as $step) {
                    // Decode JSON values and ensure they're arrays
                    $titles = json_decode($step->title, true);
                    $descriptions = json_decode($step->description, true);
                    $links = json_decode($step->link, true);

                    $titles = is_array($titles) ? $titles : [$step->title];
                    $descriptions = is_array($descriptions) ? $descriptions : [$step->description];
                    $links = is_array($links) ? $links : [$step->link];

                    // Loop through titles and create the response structure
                    foreach ($titles as $key => $title) {
                        $professionalFirmArticleDetails[] = [
                            "id" => $step->id,
                            "image" => !empty($step->article_images) ? $step->article_images[0] : '', // Get the first image URL
                            "title" => $title,
                            "description" => $descriptions[$key] ?? '',
                            "link" => $links[$key] ?? '',
                        ];
                    }
                }

                // Fetch FIRM Awards Details

                $firmStep9 = FirmStep9::where('partner_id', $request->partner_id)->first();

                if ($firmStep9) {
                    function decodeJson($value)
                    {
                        if (is_string($value)) {
                            $decoded = json_decode($value, true);
                            return is_array($decoded) ? $decoded : [$value]; // Ensure array
                        }
                        return is_array($value) ? $value : []; // If already an array, return it
                    }

                    // Decode and ensure array format
                    $awardImages = decodeJson($firmStep9->award_images); // Use correct key
                    $awardNames = decodeJson($firmStep9->award_name);
                    $designations = decodeJson($firmStep9->award_designation);
                    $presenters = decodeJson($firmStep9->award_presenter);
                    $dates = decodeJson($firmStep9->award_date);

                    $reviewerImages = decodeJson($firmStep9->reviewer_images); // Use correct key
                    $reviewerName = decodeJson($firmStep9->reviewer_name);
                    $reviewerDesignation = decodeJson($firmStep9->reviewer_designation);
                    $reviewerLocation = decodeJson($firmStep9->reviewer_location);
                    $review = decodeJson($firmStep9->review);

                    $awardCount = count($awardNames);
                    $awards = [];

                    $testimonialCount = count($reviewerName);
                    $testimonial = [];

                    // Loop through all awards and construct the response
                    for ($i = 0; $i < $awardCount; $i++) {
                        $awards[] = [
                            "image" => $awardImages[$i] ?? '', // Ensure using correct key
                            "name" => $awardNames[$i] ?? '',
                            "designation" => $designations[$i] ?? '',
                            "presenter" => $presenters[$i] ?? '',
                            "date" => $dates[$i] ?? '',
                        ];
                    }

                    // Loop through all testimonials
                    for ($i = 0; $i < $testimonialCount; $i++) {
                        $testimonial[] = [
                            "image" => $reviewerImages[$i] ?? '', // Ensure using correct key
                            "name" => $reviewerName[$i] ?? '',
                            "designation" => $reviewerDesignation[$i] ?? '',
                            "location" => $reviewerLocation[$i] ?? '',
                            "description" => $review[$i] ?? '',
                        ];
                    }

                    // Construct the final response
                    $professionalFirmAwardsDetails = $awards;
                    $professionalFirmTestimonialsDetails = $testimonial;
                }

                // Fetch FIRM FAQ Details
                $firmStep11 = FirmStep11::where('partner_id', $request->partner_id)->get();
                $professionalFirmFaqaDetails = [];

                foreach ($firmStep11 as $step) {
                    $questions = json_decode($step->question, true);
                    $answers = json_decode($step->answer, true);

                    $questions = is_array($questions) ? $questions : [$step->question];
                    $answers = is_array($answers) ? $answers : [$step->answer];

                    foreach ($questions as $key => $question) {
                        $professionalFirmFaqaDetails[] = [
                            "id" => $step->id,
                            "question" => $question,
                            "answer" => $answers[$key] ?? '',
                        ];
                    }
                }

                // Fetch Individual Portfolio Details
                $frimStep12 = FirmStep12::where('partner_id', $request->partner_id)->get();
                $professionalFirmPortfolioDetails = [];
                foreach ($frimStep12 as $step) {
                    $video = $step->video;
                    $image = is_string($step->image) ? json_decode($step->image, true) : $step->image;
                    $description = $step->description;

                    // Ensure each image is processed properly
                    $imageUrls = [];
                    if (is_array($image)) {
                        $imageUrls = array_map(function ($img) {
                            return ltrim($img, '/');
                        }, $image);
                    } else {
                        $imageUrls[] = ltrim($image, '/');
                    }

                    $professionalFirmPortfolioDetails[] = [
                        "id" => $step->id,
                        "media_type" => $step->media_type,
                        "video" => $step->video,
                        "image" => $imageUrls, // Return all images as an array
                        "description" => $step->description
                    ];
                }

                $jobsAvailablityDetails = FirmStep13::with('jobBasicdetails:id,job_title,slug', 'jobBasicdetails.jobLocation:id,city_name')->select(
                    'id',
                    'company_id',
                    'partner_id',
                    'job_id',
                    'created_at',
                )->where('company_id', $request->partner_id)->orderby('created_at', 'desc')->get();

                $FormDetails = FirmStep14::select(
                    'id',
                    'company_id',
                    'partner_id',
                    'thumbnail',
                    'form_data',
                    'short_description',
                )->where('partner_id', $request->partner_id)->get();


                // Prepare the final response
                $response = [
                    "basic_details" => $professionlfirmBasicDetails ?? '',
                    "keymembers_details" => $professionalFirmKeyMemberDetails ?? [],
                    "experience_details" => $professionalFirmExperienceDetails ?? [],
                    "introductory_details" => $professionalIntroductoryServicesDetails ?? [],
                    "association_details" => $professionalFirmAssociationDetails ?? [],
                    "services_details" => $professionalFirmServicesDetails ?? [],
                    "article_details" => $professionalFirmArticleDetails ?? [],
                    "awards_details" => $professionalFirmAwardsDetails ?? [],
                    "testimonials_details" => $professionalFirmTestimonialsDetails ?? [],
                    "faqs_details" => $professionalFirmFaqaDetails ?? [],
                    "portfolio_details" => $frimStep12 ?? [],
                    "form_details" => $FormDetails ?? [],
                    "jobs_availablity_details" => $jobsAvailablityDetails ?? [],
                ];

                // Return the response
                return response()->json(data_res(200, Config::get('api_messages.job_details_store'), $response), 200);
            } catch (\Exception $e) {
                return response()->json(data_res(500, 'Internal server error', []), 500);
            }
        } elseif ($request->user_type == "INDIVIDUAL") {
            try {
                // Validate the incoming request
                $validator = Validator::make($request->all(), [
                    'partner_id' => 'required|exists:wa_professional_firm_step1,partner_id',
                ]);

                if ($validator->fails()) {
                    return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
                }

                // Check if the professional profile is active
                $isIndividualActive = Step1::where('status', 'APPROVED')->where('partner_id', $request->partner_id)->first();

                // individual Basic
                $individualStep2 = IndividualStep2::with([
                    'rating' => function ($query) {
                        $query->selectRaw('partner_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                            ->groupBy('partner_id');
                    },
                    'followers' => function ($query) {
                        $query->selectRaw('partner_id, COUNT(*) as followers_count')
                            ->groupBy('partner_id');
                    }
                ])->where('partner_id', $request->partner_id)->first();
                $professionlIndividualBasicDetails = [
                    'id' => $individualStep2->id,
                    'user_type' => $individualStep2->user_type,
                    'partner_id' => $individualStep2->partner_id,
                    'name' => $individualStep2->first_name . ' ' . $individualStep2->middle_name . ' ' . $individualStep2->last_name ?? null,
                    'profession_id' => $individualStep2->profession_id ?? '',
                    'designation' => $individualStep2->designation ?? '',
                    'email' => $individualStep2->email ?? '',
                    'mobile_number' => $individualStep2->mobile_number ?? '',
                    'address' => $individualStep2->address ?? '',
                    'zipcode' => $individualStep2->zipcode ?? '',
                    'userFollowed' => $userFollowed,
                    'followers' => !empty($individualStep2->followers) && isset($individualStep2->followers[0]->followers_count)
                        ? (int) $individualStep2->followers[0]->followers_count
                        : 0,

                    'rating' => [
                        'avg_rating' => !empty($individualStep2->rating) && isset($individualStep2->rating[0]->avg_rating)
                            ? (float) $individualStep2->rating[0]->avg_rating
                            : 0.0,

                        'reviews' => !empty($individualStep2->rating) && isset($individualStep2->rating[0]->reviews)
                            ? (int) $individualStep2->rating[0]->reviews
                            : 0
                    ],
                    'profession' => $individualStep2->profession->name,

                    'profession_category' => $individualStep2->professionCategory
                        ? [
                            'id' => $individualStep2->professionCategory->id,
                            'name' => $individualStep2->professionCategory->name
                        ]
                        : [],
                    'profession_sub_category' => $individualStep2->professionSubCategory
                        ? [
                            'id' => $individualStep2->professionSubCategory->id,
                            'name' => $individualStep2->professionSubCategory->name
                        ]
                        : [],
                    'city_id' => $individualStep2->city ? $individualStep2->city->id : '',
                    'short_description' => $individualStep2->short_description ?? null,
                    'city_name' => $individualStep2->city ? $individualStep2->city->city_name : '',
                    'state_id' => $individualStep2->state ? $individualStep2->state->id : '',
                    'state_name' => $individualStep2->state ? $individualStep2->state->state_name : '',
                    'languages' => $individualStep2->languages->map(function ($language) {
                        return [
                            'id' => $language->id,
                            'name' => $language->name
                        ];
                    }) ?? [],
                    'profile_images' => $individualStep2->profile_image ?? null,
                    'seo_title' => $isIndividualActive->seo_title ?? '',
                    'seo_description' => $isIndividualActive->seo_description ?? '',
                ];


                // Fetch Individual Qualification Details
                $individualStep3 = IndividualStep3::where('partner_id', $request->partner_id)->get();

                $professionalIndividualQualificationDetails = [];
                foreach ($individualStep3 as $step) {
                    $qualifications = json_decode($step->qualification, true);
                    $courses = json_decode($step->course, true);
                    $specializations = json_decode($step->specialization, true);
                    $universities = json_decode($step->university, true);
                    $passingYears = json_decode($step->passing_year, true);

                    $qualifications = is_array($qualifications) ? $qualifications : [$step->qualification];
                    $courses = is_array($courses) ? $courses : [$step->course];
                    $specializations = is_array($specializations) ? $specializations : [$step->specialization];
                    $universities = is_array($universities) ? $universities : [$step->university];
                    $passingYears = is_array($passingYears) ? $passingYears : [$step->passing_year];

                    foreach ($qualifications as $key => $qualification) {
                        $professionalIndividualQualificationDetails[] = [
                            "id" => $step->id,
                            "qualification" => $qualification,
                            "course" => $courses[$key] ?? '',
                            "specialization" => $specializations[$key] ?? '',
                            "university" => $universities[$key] ?? '',
                            "passing_year" => $passingYears[$key] ?? '',
                        ];
                    }
                }


                // Similarly process all the other steps

                $individualStep4 = IndividualStep4::where('partner_id', $request->partner_id)->get();

                $professionalIndividualExperience = [];
                $totalExperience = null;
                $specialization = null;

                foreach ($individualStep4 as $index => $step) {
                    if ($index === 0) {
                        // Store total experience and specialization only once
                        $totalExperience = $step->total_exp;
                        $specialization = $step->specialization;
                    }
                    if ($step->from != null) {
                        $professionalIndividualExperience[] = [
                            "id" => $step->id,
                            "company" => $step->company,
                            "designation" => $step->designation,
                            "location" => $step->location,
                            "from" => $step->from,
                            "to" => $step->to,
                            "currently_working" => $step->currently_working ?? 0,
                        ];
                    }
                }

                $professionalIndividualExperienceDetails = [
                    "total_experience" => $totalExperience,
                    "specialization" => $specialization,
                    "experience_details" => $professionalIndividualExperience
                ];

                // Process the other steps similarly, adjusting for the specific fields in each step.

                // Example for Individual Introductory Services (Step 5)
                $individualStep5 = IndividualStep5::where('partner_id', $request->partner_id)->first();
                $professionalIntroductoryServicesDetails = new \stdClass(); // Create a new stdClass object

                if ($individualStep5) {
                    // Decode service_mode and ensure it's always an array
                    $serviceModes = json_decode($individualStep5->service_mode, true);
                    $serviceModes = is_array($serviceModes) ? $serviceModes : [$individualStep5->service_mode];

                    // Decode start_day as an array of working hours
                    $workingDays = json_decode($individualStep5->start_day, true) ?? [];

                    // Set values for the object properties
                    $professionalIntroductoryServicesDetails->id = $individualStep5->id;
                    $professionalIntroductoryServicesDetails->video = $individualStep5->intro_video;
                    $professionalIntroductoryServicesDetails->service_mode = $serviceModes;
                    $professionalIntroductoryServicesDetails->working = array_map(function ($day) {
                        // Convert start and end times to AM/PM format
                        return (object)[
                            "day" => $day['day'] ?? '', // Ensure 'day' exists
                            "start_time" => date("h:i A", strtotime($day['start_time'] ?? '00:00')), // Convert to AM/PM
                            "end_time" => date("h:i A", strtotime($day['end_time'] ?? '00:00')) // Convert to AM/PM
                        ];
                    }, $workingDays);
                }
                // Fetch Individual Association Details
                $individualStep6 = IndividualStep6::where('partner_id', $request->partner_id)->get();
                $professionalIndividualAssociationDetails = [];
                foreach ($individualStep6 as $step) {
                    $associationNames = json_decode($step->association_name, true);
                    $fromDates = json_decode($step->from_date, true);
                    $toDates = json_decode($step->to_date, true);
                    $currentlyAssociated = json_decode($step->currently_associated, true);

                    $associationNames = is_array($associationNames) ? $associationNames : [$step->association_name];
                    $fromDates = is_array($fromDates) ? $fromDates : [$step->from_date];
                    $toDates = is_array($toDates) ? $toDates : [$step->to_date];
                    $currentlyAssociated = is_array($currentlyAssociated) ? $currentlyAssociated : [$step->currently_associated];

                    foreach ($associationNames as $key => $associationName) {
                        $professionalIndividualAssociationDetails[] = [
                            "id" => $step->id,
                            "association_name" => $associationName,
                            "from_date" => $fromDates[$key] ?? '',
                            "to_date" => $toDates[$key] ?? '',
                            "currently_associated" => $currentlyAssociated[$key] ?? 0,
                        ];
                    }
                }


                // Fetch Individual Services Details
                $individualStep7 = IndividualStep7::where('partner_id', $request->partner_id)->get();
                $professionalIndividualServicesDetails = [];

                foreach ($individualStep7 as $step) {
                    // Ensure only non-array values are decoded
                    $services = is_string($step->service_name) ? json_decode($step->service_name, true) : $step->service_name;
                    $descriptions = is_string($step->description) ? json_decode($step->description, true) : $step->description;
                    $serviceImage = is_string($step->service_image) ? json_decode($step->service_image, true) : $step->service_image;

                    // Ensure they are arrays
                    $services = is_array($services) ? $services : [$step->service_name];
                    $descriptions = is_array($descriptions) ? $descriptions : [$step->description];
                    $serviceImage = is_array($serviceImage) ? $serviceImage : [$step->service_image];

                    // Iterate over services and descriptions
                    foreach ($services as $key => $service) {
                        $professionalIndividualServicesDetails[] = [
                            "id" => $step->id,
                            "service" => $service,
                            "description" => $descriptions[$key] ?? '',
                            "service_image" => $serviceImage[$key] ?? '',
                        ];
                    }
                }

                // Fetch Individual Articles Details
                $individualStep8 = IndividualStep8::where('partner_id', $request->partner_id)->get();
                $professionalIndividualArticleDetails = [];

                foreach ($individualStep8 as $step) {
                    // Decode JSON values and ensure they are arrays
                    $titles = json_decode($step->title, true);
                    $descriptions = json_decode($step->description, true);
                    $articleLinks = json_decode($step->article_link, true);

                    $titles = is_array($titles) ? $titles : [$step->title];
                    $descriptions = is_array($descriptions) ? $descriptions : [$step->description];
                    $articleLinks = is_array($articleLinks) ? $articleLinks : [$step->article_link];

                    // Loop through titles and create the response structure
                    foreach ($titles as $key => $title) {
                        $professionalIndividualArticleDetails[] = [
                            "id" => $step->id,
                            "image" => !empty($step->article_img) ? $step->article_img[0] : '', // Get the first image URL
                            "title" => $title,
                            "description" => $descriptions[$key] ?? '',
                            "link" => $articleLinks[$key] ?? '',
                        ];
                    }
                }
                // Fetch Individual Awards Details
                $individualStep9 = Step9::where('partner_id', $request->partner_id)->first();

                if ($individualStep9) {
                    // Helper function to decode JSON fields safely
                    function decodeJson($value)
                    {
                        if (is_string($value)) {
                            $decoded = json_decode($value, true);
                            return is_array($decoded) ? array_map('trim', $decoded) : [trim($value)];
                        }
                        return is_array($value) ? $value : [];
                    }

                    // Decode and ensure array format
                    $awardImages = decodeJson($individualStep9->award_images);
                    $awardNames = decodeJson($individualStep9->award_name);
                    $designations = decodeJson($individualStep9->award_designation);
                    $presenters = decodeJson($individualStep9->award_presenter);
                    $dates = decodeJson($individualStep9->award_date);

                    $reviewerImages = decodeJson($individualStep9->reviewer_images);
                    $reviewerNames = decodeJson($individualStep9->reviewer_name);
                    $reviewerDesignations = decodeJson($individualStep9->reviewer_designation);
                    $reviewerLocations = decodeJson($individualStep9->reviewer_location);
                    $reviews = decodeJson($individualStep9->review);

                    // Construct awards response
                    $awards = [];
                    foreach ($awardNames as $i => $name) {
                        $awards[] = [
                            "image" => $awardImages[$i] ?? '',
                            "name" => $name ?? '',
                            "designation" => $designations[$i] ?? '',
                            "presenter" => $presenters[$i] ?? '',
                            "date" => $dates[$i] ?? '',
                        ];
                    }

                    // Construct testimonials response
                    $testimonials = [];
                    foreach ($reviewerNames as $i => $name) {
                        $testimonials[] = [
                            "image" => $reviewerImages[$i] ?? '',
                            "name" => $name ?? '',
                            "designation" => $reviewerDesignations[$i] ?? '',
                            "location" => $reviewerLocations[$i] ?? '',
                            "description" => $reviews[$i] ?? '',
                        ];
                    }

                    // Final response
                    $professionalIndividualAwardsDetails = $awards;
                    $professionalIndividualTestimonialDetails = $testimonials;
                }



                // Fetch Individual FAQ Details
                $individualStep10 = IndividualStep10::where('partner_id', $request->partner_id)->get();
                $professionalIndividualFaqaDetails = [];
                foreach ($individualStep10 as $step) {
                    $questions = json_decode($step->question, true);
                    $answers = json_decode($step->answer, true);

                    $questions = is_array($questions) ? $questions : [$step->question];
                    $answers = is_array($answers) ? $answers : [$step->answer];

                    foreach ($questions as $key => $question) {
                        $professionalIndividualFaqaDetails[] = [
                            "id" => $step->id,
                            "question" => $question,
                            "answer" => $answers[$key] ?? '',
                        ];
                    }
                }

                // Fetch Individual Portfolio Details
                $individualStep12 = IndividualStep12::where('partner_id', $request->partner_id)->get();
                $professionalIndividualPortfolioDetails = [];
                foreach ($individualStep12 as $step) {
                    $image = is_string($step->image) ? json_decode($step->image, true) : $step->image;
                    $description = $step->description;

                    // Ensure each image is processed properly
                    $imageUrls = [];
                    if (is_array($image)) {
                        $imageUrls = array_map(function ($img) {
                            return ltrim($img, '/');
                        }, $image);
                    } else {
                        $imageUrls[] = ltrim($image, '/');
                    }

                    $professionalIndividualPortfolioDetails[] = [
                        "id" => $step->id,
                        "media_type" => $step->media_type,
                        "video" => $step->video,
                        "image" => $imageUrls, // Return all images as an array
                        "description" => $description
                    ];
                }

                $jobsAvailablityDetails = IndividualStep13::with('jobBasicdetails:id,job_title,slug', 'jobBasicdetails.jobLocation:id,city_name')->select(
                    'id',
                    'company_id',
                    'partner_id',
                    'job_id',
                    'created_at',
                )->where('company_id', $request->partner_id)->orderby('created_at', 'desc')->get();

                $FormDetails = IndividualStep14::select(
                    'id',
                    'company_id',
                    'partner_id',
                    'thumbnail',
                    'form_data',
                    'short_description',
                )->where('partner_id', $request->partner_id)->get();
                // Prepare the final response
                $response = [
                    "basic_details" => $professionlIndividualBasicDetails ?? '',
                    "qualification_details" => $professionalIndividualQualificationDetails ?? [],
                    "experience_details" => $professionalIndividualExperienceDetails ?? [],
                    "introductory_details" => $professionalIntroductoryServicesDetails ?? [],
                    "association_details" => $professionalIndividualAssociationDetails ?? [],
                    "services_details" => $professionalIndividualServicesDetails ?? [],
                    "article_details" => $professionalIndividualArticleDetails ?? [],
                    "awards_details" => $professionalIndividualAwardsDetails ?? [],
                    "testimonials_details" => $professionalIndividualTestimonialDetails ?? [],
                    "faqs_details" => $professionalIndividualFaqaDetails ?? [],
                    "portfolio_details" => $professionalIndividualPortfolioDetails ?? [],
                    "form_details" => $FormDetails ?? [],
                    "jobs_availablity_details" => $jobsAvailablityDetails ?? [],
                ];

                // Return the response
                return response()->json(data_res(200, Config::get('api_messages.job_details_store'), $response), 200);
            } catch (\Exception $e) {
                return response()->json(data_res(500, 'Internal server error', []), 500);
            }
        }
    }

    public function professional_firm_details(Request $request)
    {
        try {
            // Paginate the partnerList with a limit per page (e.g., 10 results per page)
            $sort_order = $request->get('sort_order', 'desc');
            $perPage = $request->get('per_page', 10); // Default per page

            $query = Step1::where('wa_professional_firm_step1.status', 'APPROVED')
                ->with('partner');

            // Fetch user type dynamically from Step1
            $query->leftJoin('wa_professional_firm_step1 as step1', 'step1.id', '=', 'wa_professional_firm_step1.id')
                ->select('wa_professional_firm_step1.*', 'step1.user_type');

            // Determine Sorting Column Based on User Type
            if ($sort_order === 'created_at_asc') {
                $query->orderBy('wa_professional_firm_step1.created_at', 'asc');
            } elseif (in_array($sort_order, ['z_to_a', 'a_to_z'])) {
                $query->leftJoin('wa_professional_individual_step2 as partners', 'wa_professional_firm_step1.partner_id', '=', 'partners.partner_id')
                    ->leftJoin('wa_professional_firm_step2 as firm', 'wa_professional_firm_step1.partner_id', '=', 'firm.partner_id');

                $query->orderByRaw(
                    "
                CASE 
                    WHEN step1.user_type = 'INDIVIDUAL' THEN COALESCE(partners.first_name, '') 
                    ELSE COALESCE(firm.firm_name, '') 
                END " . ($sort_order === 'z_to_a' ? "DESC" : "ASC")
                );
            } else {
                $query->orderBy('wa_professional_firm_step1.created_at', 'desc');
            }

            // Paginate results
            $companyDetails = $query->paginate($perPage);


            $allProfessionalList = collect(); // Initialize an empty collection for the details

            $profession_id = $request->profession_id;
            $city_id = $request->city_id; // Get city_id from the request
            $keyword = $request->keyword; // Get city_id from the request
            $profession_category_id = $request->profession_category_id; // Get profession_category_id from the request
            // Get profession_category_id from the request

            foreach ($companyDetails as $partner) {
                if ($partner->user_type == "INDIVIDUAL") {
                    // Fetch individual professional data
                    $individualProfessional = IndividualStep2::with([
                        'state:id,state_name',
                        'city:id,city_name',
                        'experience:id,partner_id,total_exp',
                        'profession:id,name',
                        'rating' => function ($query) {
                            $query->selectRaw('partner_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                                ->groupBy('partner_id');
                        },
                        'followers' => function ($query) {
                            $query->selectRaw('partner_id, COUNT(*) as followers_count')
                                ->groupBy('partner_id');
                        }
                    ])
                        ->when($profession_id, function ($query) use ($profession_id) {
                            $query->whereHas('profession', function ($subQuery) use ($profession_id) {
                                $subQuery->where('id', $profession_id);
                            });
                        })
                        ->when($profession_category_id, function ($query) use ($profession_category_id) {
                            $query->whereHas('professionCategory', function ($subQuery) use ($profession_category_id) {
                                $subQuery->where('id', $profession_category_id);
                            });
                        })
                        ->when($city_id, function ($query) use ($city_id) {
                            $query->where('city_id', $city_id); // Apply city_id filter
                        })
                        ->when($keyword, function ($query) use ($keyword) {
                            $query->where('keyword', 'LIKE', "%{$keyword}%"); // Apply LIKE filter
                        })

                        ->where('partner_id', $partner->partner_id)
                        ->select(
                            'id',
                            'partner_id',
                            'first_name',
                            'user_type',
                            'middle_name',
                            'last_name',
                            'profession_id',
                            'profession_category_id',
                            'profession_sub_category_id',
                            'designation',
                            'state_id',
                            'city_id',
                            'language',
                            'profile_image',
                            'keyword',
                        )
                        ->first();
                    if ($individualProfessional) {
                        // Manually format the data for individual professionals
                        $allProfessionalList->push([
                            'id' => $individualProfessional->id,
                            'user_type' => $individualProfessional->user_type,
                            'partner_id' => $individualProfessional->partner_id,
                            'name' => $individualProfessional->first_name . ' ' . $individualProfessional->middle_name . ' ' . $individualProfessional->last_name ?? null,
                            'profession_id' => $individualProfessional->profession_id ?? '',
                            'profession_category' => $individualProfessional->professionCategory
                                ? [
                                    'id' => $individualProfessional->professionCategory->id,
                                    'name' => $individualProfessional->professionCategory->name
                                ]
                                : [],
                            'profession_sub_category' => $individualProfessional->professionSubCategory
                                ? [
                                    'id' => $individualProfessional->professionSubCategory->id,
                                    'name' => $individualProfessional->professionSubCategory->name
                                ]
                                : [],
                            'city_id' => $individualProfessional->city ? $individualProfessional->city->id : '',
                            'city_name' => $individualProfessional->city ? $individualProfessional->city->city_name : '',
                            'state_id' => $individualProfessional->state ? $individualProfessional->state->id : '',
                            'state_name' => $individualProfessional->state ? $individualProfessional->state->state_name : '',
                            'languages' => $individualProfessional->languages->map(function ($language) {
                                return [
                                    'id' => $language->id,
                                    'name' => $language->name
                                ];
                            }) ?? [],
                            'experience' => $individualProfessional->experience ? $individualProfessional->experience->total_exp : '',
                            'profile_images' => $individualProfessional->profile_image ?? null,
                            'followers' => !empty($individualProfessional->followers) && isset($individualProfessional->followers[0]->followers_count)
                                ? (int) $individualProfessional->followers[0]->followers_count
                                : 0,

                            'rating' => [
                                'avg_rating' => !empty($individualProfessional->rating) && isset($individualProfessional->rating[0]->avg_rating)
                                    ? (float) $individualProfessional->rating[0]->avg_rating
                                    : 0.0,

                                'reviews' => !empty($individualProfessional->rating) && isset($individualProfessional->rating[0]->reviews)
                                    ? (int) $individualProfessional->rating[0]->reviews
                                    : 0
                            ],
                            'keyword' => $individualProfessional->keyword ? json_decode($individualProfessional->keyword, true) : [],
                            'firm_logo' => null
                        ]);
                    }
                } elseif ($partner->user_type == "FIRM") {
                    // Fetch firm professional data
                    $firmProfessional = FirmStep2::with([
                        'state:id,state_name',
                        'city:id,city_name',
                        'experience:id,partner_id,total_experience,industry',
                        'profession:id,name',
                        'rating' => function ($query) {
                            $query->selectRaw('partner_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews')
                                ->groupBy('partner_id');
                        },
                        'followers' => function ($query) {
                            $query->selectRaw('partner_id, COUNT(*) as followers_count')
                                ->groupBy('partner_id');
                        }
                    ])
                        ->when($profession_id, function ($query) use ($profession_id) {
                            $query->whereHas('profession', function ($subQuery) use ($profession_id) {
                                $subQuery->where('id', $profession_id);
                            });
                        })
                        ->when($city_id, function ($query) use ($city_id) {
                            $query->where('city_id', $city_id); // Apply city_id filter
                        })
                        ->when($keyword, function ($query) use ($keyword) {
                            $query->where('keyword', 'LIKE', "%{$keyword}%"); // Apply LIKE filter
                        })

                        ->where('partner_id', $partner->partner_id)
                        ->select(
                            'id',
                            'partner_id',
                            'firm_name',
                            'profession_id',
                            'profession_firm_category_id',
                            'hospital_size',
                            'state_id',
                            'city_id',
                            'language',
                            'user_type',
                            'profile_images',
                            'firm_logo',
                            'keyword'
                        )
                        ->first();

                    if ($firmProfessional) {
                        // Manually format the data for firm professionals
                        $allProfessionalList->push([
                            'id' => $firmProfessional->id,
                            'user_type' => $firmProfessional->user_type,
                            'partner_id' => $firmProfessional->partner_id,
                            'name' => $firmProfessional->firm_name ?? null,
                            'profession_id' => $firmProfessional->profession_id ?? '',
                            'profession_firm_category' => $firmProfessional->professionFirmCategory
                                ? [
                                    'id' => $firmProfessional->professionFirmCategory->id,
                                    'name' => $firmProfessional->professionFirmCategory->name
                                ]
                                : [],
                            'hospital_size' => $firmProfessional->hospital_size ?? '',

                            'city_id' => $firmProfessional->city ? $firmProfessional->city->id : '',
                            'city_name' => $firmProfessional->city ? $firmProfessional->city->city_name : '',
                            'state_id' => $firmProfessional->state ? $firmProfessional->state->id : '',
                            'state_name' => $firmProfessional->state ? $firmProfessional->state->state_name : '',
                            'languages' => $firmProfessional->languages->map(function ($language) {
                                return [
                                    'id' => $language->id,
                                    'name' => $language->name
                                ];
                            }) ?? [],
                            'experience' => $firmProfessional->experience ? $firmProfessional->experience->total_experience : '',
                            'profile_images' => $firmProfessional->profile_images ?? null,
                            'firm_logo' => $firmProfessional->firm_logo ?? null,
                            'followers' => !empty($firmProfessional->followers) && isset($firmProfessional->followers[0]->followers_count)
                                ? (int) $firmProfessional->followers[0]->followers_count
                                : 0,

                            'rating' => [
                                'avg_rating' => !empty($firmProfessional->rating) && isset($firmProfessional->rating[0]->avg_rating)
                                    ? (float) $firmProfessional->rating[0]->avg_rating
                                    : 0.0,

                                'reviews' => !empty($firmProfessional->rating) && isset($firmProfessional->rating[0]->reviews)
                                    ? (int) $firmProfessional->rating[0]->reviews
                                    : 0
                            ],
                            'keyword' => $firmProfessional->keyword ? json_decode($firmProfessional->keyword, true) : [],
                        ]);
                    }
                }
            }

            // Generate custom pagination links
            $paginationLinks = [
                [
                    'url' => $companyDetails->previousPageUrl(),
                    'label' => '&laquo; Previous',
                    'active' => false
                ],
            ];

            for ($i = 1; $i <= $companyDetails->lastPage(); $i++) {
                if ($i == $companyDetails->currentPage()) {
                    $paginationLinks[] = ['url' => null, 'label' => $i, 'active' => true];
                } elseif ($i == 1 || $i == $companyDetails->lastPage() || abs($i - $companyDetails->currentPage()) <= 2) {
                    $paginationLinks[] = ['url' => $companyDetails->url($i), 'label' => $i, 'active' => false];
                } elseif (abs($i - $companyDetails->currentPage()) == 3) {
                    $paginationLinks[] = ['url' => null, 'label' => '...', 'active' => false];
                }
            }

            $paginationLinks[] = [
                'url' => $companyDetails->nextPageUrl(),
                'label' => 'Next &raquo;',
                'active' => false
            ];

            // Return the response with paginated data and custom pagination links
            return response()->json(data_res(
                200,
                'Partner firm details retrieved successfully',
                [
                    'data' => $allProfessionalList,
                    'links' => $paginationLinks,
                    'from' => $companyDetails->firstItem(),
                    'to' => $companyDetails->lastItem(),
                    'total' => $companyDetails->total()
                ]
            ), 200);
        } catch (\Exception $e) {
            \Log::error('An exception occurred while fetching partner firm details: ' . $e->getMessage());
            return response()->json([
                'status' => 500,
                'message' => config('api_messages.went_wrong'),
                'data' => ''
            ], 500);
        }
    }


    public function master_profession(Request $request)
    {
        try {
            $profession_id = $request->profession_id;
            $partnerList = Step1::where('status', 'APPROVED')->get();
            $professionMasterList = collect(); // Initialize an empty collection for professions
            $cityMasterList = collect(); // Initialize an empty collection for cities
            $categoryMasterList = collect(); // Initialize an empty collection for profession categories

            foreach ($partnerList as $partner) {
                $allProfessional = null;

                // Check user type and fetch appropriate data
                if ($partner->user_type == "INDIVIDUAL") {
                    // Conditionally add the profession_id filter if it's present in the request
                    $query = IndividualStep2::with(['profession:id,name', 'city:id,city_name', 'professionCategory:id,name'])
                        ->where('partner_id', $partner->partner_id)
                        ->select('id', 'partner_id', 'profession_id', 'city_id', 'profession_category_id');

                    if ($profession_id) {
                        $query->where('profession_id', $profession_id); // Apply filter only if profession_id is provided
                    }

                    $allProfessional = $query->first();
                } elseif ($partner->user_type == "FIRM") {
                    // Conditionally add the profession_id filter if it's present in the request
                    $query = FirmStep2::with(['profession:id,name', 'city:id,city_name', 'professionFirmCategory:id,name'])
                        ->where('partner_id', $partner->partner_id)
                        ->select('id', 'partner_id', 'profession_id', 'city_id', 'profession_firm_category_id');

                    if ($profession_id) {
                        $query->where('profession_id', $profession_id); // Apply filter only if profession_id is provided
                    }

                    $allProfessional = $query->first();
                }

                // If profession data exists, add it to the profession list
                if ($allProfessional && $allProfessional->profession) {
                    $professionMasterList->push([
                        'id' => $allProfessional->profession->id,
                        'name' => $allProfessional->profession->name
                    ]);
                }

                // If city data exists, add it to the city list
                if ($allProfessional && $allProfessional->city) {
                    $cityMasterList->push([
                        'id' => $allProfessional->city->id,
                        'name' => $allProfessional->city->city_name
                    ]);
                }

                // If profession category data exists, add it to the category list

            };

            // Return combined response with profession, city, and category data
            return response()->json([
                'status' => 200,
                'message' => 'Professional profession, city, and category master retrieved successfully',
                'data' => [
                    'profession_master' => $professionMasterList,
                    'city_master' => $cityMasterList,
                ]
            ], 200);
        } catch (\Exception $e) {
            \Log::error('An exception occurred while fetching partner firm details: ' . $e->getMessage());
            return response()->json([
                'status' => 500,
                'message' => config('api_messages.went_wrong'),
                'data' => []
            ], 500);
        }
    }

    public function master_profession_category(Request $request)
    {
        try {
            $profession_id = $request->profession_id;
            $partnerList = Step1::where('status', 'APPROVED')->get();
            $professionMasterList = collect(); // Initialize an empty collection

            foreach ($partnerList as $partner) {
                $allProfessional = null;

                if ($partner->user_type == "INDIVIDUAL") {
                    $allProfessional = IndividualStep2::where('partner_id', $partner->partner_id)
                        ->where('profession_id', $profession_id)
                        ->select('id', 'partner_id', 'profession_id', 'profession_category_id')
                        ->first();
                } elseif ($partner->user_type == "FIRM") {
                    $allProfessional = FirmStep2::where('profession_id', $profession_id)
                        ->where('partner_id', $partner->partner_id)
                        ->select('id', 'partner_id', 'profession_id', 'profession_firm_category_id')
                        ->first();
                }

                // Ensure we only process valid entries
                if ($allProfessional && $allProfessional->professionCategory) {
                    $professionMasterList->push([
                        'id' => $allProfessional->professionCategory->id,
                        'name' => $allProfessional->professionCategory->name
                    ]);
                }
            }

            return response()->json(data_res(200, 'Professional profession category master retrieved successfully', $professionMasterList), 200);
        } catch (\Exception $e) {
            \Log::error('An exception occurred while fetching partner firm details: ' . $e->getMessage());
            return response()->json(data_res(500, config('api_messages.went_wrong'), ''), 500);
        }
    }


    public function professional_ratings(Request $request)
    {
        try {
            // Validate incoming request data
            $validator = Validator::make($request->all(), [
                'partner_id' => 'required|numeric|exists:wa_professional_firm_step1,partner_id',
                'user_id' => 'required|numeric',
                'user_type' => 'required|string|in:job_seeker,recruiter,guest',
                'rating' => 'required|numeric|min:1|max:5',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $existingRating = ProfessionalRating::where('partner_id', $request->partner_id)
                ->where('user_id', $request->user_id)
                ->first();

            // Prepare data for insertion/update
            $data = [
                "partner_id" => $request->partner_id,
                "user_id" => $request->user_id,
                "user_type" => $request->user_type,
                "rating" => $request->rating,
            ];

            if ($existingRating) {
                // If rating exists, update it
                $existingRating->update($data);
                $responseMessage = Config::get('api_messages.rating_details');
            } else {
                ProfessionalRating::create($data);
                $responseMessage = Config::get('api_messages.rating_details');
            }

            return response()->json(data_res(200, 'Your response saved successfully', $data), 200);
        } catch (Exception $e) {
            // Log any exception and return an error response
            Log::error('An exception occurred while managing professional ratings: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function professional_followers(Request $request)
    {
        try {
            // Validate incoming request data
            $validator = Validator::make($request->all(), [
                'partner_id' => 'required|numeric|exists:wa_professional_firm_step1,partner_id',
                'user_id' => 'required|numeric',
                'user_type' => 'required|string|in:job_seeker,recruiter,guest',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $existingRating = ProfessionalFollower::where('partner_id', $request->partner_id)
                ->where('user_id', $request->user_id)
                ->first();

            // Prepare data for insertion/update
            $data = [
                "partner_id" => $request->partner_id,
                "user_id" => $request->user_id,
                "user_type" => $request->user_type,
            ];

            if ($existingRating) {
                // If rating exists, update it
                $existingRating->update($data);
                $responseMessage = Config::get('api_messages.follower_details');
            } else {
                ProfessionalFollower::create($data);
                $responseMessage = Config::get('api_messages.follower_details');
            }

            return response()->json(data_res(200, 'Your response saved successfully', $data), 200);
        } catch (Exception $e) {
            // Log any exception and return an error response
            Log::error('An exception occurred while managing company ratings: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function professional_portfolio(Request $request)
    {
        try {
            // Validate input
            $validator = Validator::make($request->all(), [
                'partner_id' => 'required|numeric|exists:wa_professional_firm_step1,partner_id',
                'user_type' => 'required|string|in:FIRM,INDIVIDUAL',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Common query for fetching portfolio details based on user type
            $portfolioDetails = null;
            if ($request->user_type == "FIRM") {
                $portfolioDetails = FirmStep12::select('id', 'partner_id', 'video', 'image', 'description', 'category', 'partner_id', 'media_type')
                    ->where('partner_id', $request->partner_id)
                    ->when($request->has('category'), function ($query) use ($request) {
                        $query->where('category', $request->category);
                    })
                    ->orderBy('created_at', 'desc')
                    ->get();
            } elseif ($request->user_type == "INDIVIDUAL") {
                $portfolioDetails = IndividualStep12::select('id', 'partner_id', 'video', 'image', 'description', 'category', 'media_type')
                    ->when($request->input('category'), function ($query, $category) {
                        return $query->where('category', $category);
                    })
                    ->where('partner_id', $request->partner_id)
                    ->orderBy('created_at', 'desc')
                    ->get();
            }
            // Check if portfolioDetails are retrieved and return response accordingly
            if ($portfolioDetails && $portfolioDetails->isNotEmpty()) {
                return response()->json(data_res(200, 'Professsional portfolio retreived successfully.', [
                    'portfolioDetails' => $portfolioDetails
                ]), 200);
            } else {
                return response()->json(data_res(201, 'No catalogue found.', []), 201);
            }
        } catch (\Exception $e) {
            // Handle any unexpected exceptions
            return response()->json(data_res(500, 'An error occurred. Please try again later.', [
                'error_message' => $e->getMessage()
            ]), 500);
        }
    }

    public function professional_portfolioCategory(Request $request)
    {
        try {
            // Validate input
            $validator = Validator::make($request->all(), [
                'partner_id' => 'required|numeric|exists:wa_professional_firm_step1,partner_id',
                'user_type' => 'required|string|in:FIRM,INDIVIDUAL',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $uniqueCategories = [];

            if ($request->user_type == "FIRM") {
                // Fetch unique categories for FIRM
                $uniqueCategories = FirmStep12::select('category')
                    ->where('partner_id', $request->partner_id)
                    ->distinct()
                    ->orderBy('category')
                    ->pluck('category');
            } elseif ($request->user_type == "INDIVIDUAL") {
                // Fetch unique categories for INDIVIDUAL
                $uniqueCategories = IndividualStep12::select('category')
                    ->where('partner_id', $request->partner_id)
                    ->distinct()
                    ->orderBy('category')
                    ->pluck('category');
            }

            if ($uniqueCategories->isEmpty()) {
                return response()->json(data_res(201, 'No portfolio category found.', []), 201);
            }

            return response()->json(data_res(200, 'Professional portfolio category retrieved successfully.', [
                'portfolioCategoryDetails' => $uniqueCategories
            ]), 200);
        } catch (\Exception $e) {
            // Handle any unexpected exceptions
            return response()->json(data_res(500, 'An error occurred. Please try again later.', [
                'error_message' => $e->getMessage()
            ]), 500);
        }
    }

    public function professional_contact_us_query(Request $request)
    {
        try {
            // Validate the request
            $validator = Validator::make($request->all(), [
                'partner_id' => 'required|numeric|exists:wa_professional_firm_step1,partner_id',
                'user_type' => 'required|in:INDIVIDUAL,FIRM',
                'subject' => 'required|string',
                'full_name' => 'required|string',
                'email' => 'required|email',
                'mobile_number' => 'required|numeric|digits:10',
                'subject' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            // Check if the same mobile_number and email combination already exists
            $existingContact = ProfessionalContact::where('email', $request->email)
                ->where('mobile_number', $request->mobile_number)
                ->first();

            if ($existingContact) {
                return response()->json(data_res(200, 'You have already shared a query with this contact information.', [
                    'email' => $request->email,
                    'mobile_number' => $request->mobile_number,
                ]), 200);
            }

            // Create a new record
            $contact = ProfessionalContact::create([
                'subject' => $request->input('subject'),
                'full_name' => $request->input('full_name'), // Changed from 'full_name' to 'name'
                'email' => $request->input('email'),
                'partner_id' => $request->input('partner_id'),
                'user_type' => $request->input('user_type'),
                'mobile_number' => $request->input('mobile_number'),
            ]);

            return response()->json(data_res(200, Config::get('api_messages.contact_stored_and_email_sent'), [
                'email' => $request->email,
                'mobile_number' => $request->mobile_number,
            ]), 200);
        } catch (\Exception $e) {
            Log::error('Exception in partner_contact: ' . $e->getMessage());

            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }

    public function professional_firm_survey_user_response(Request $request)
    {
        try {
            // Validation
            $validator = Validator::make($request->all(), [
                'partner_id' => 'required|integer|exists:wa_professional_firm_step1,partner_id', // Adjust the table name
                'form_id' => 'required|integer',
                'user_id' => 'nullable|integer',
                'user_type' => 'required|in:job_seeker,recruiter,guest',
                'form_response' => 'required|array',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $surveyResponse  = new ProfessionlFirmResponse();
            $surveyResponse->partner_id = $request->partner_id;
            $surveyResponse->form_id = $request->form_id;
            $surveyResponse->user_id = $request->user_id;
            $surveyResponse->user_type = $request->user_type;

            $surveyResponse->form_response = json_encode($request->input('form_response'));
            $surveyResponse->save();

            return response()->json(data_res(200, 'Thank you! Your response submitted successfully.', $surveyResponse), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while adding quiz details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }
    public function professional_individual_survey_user_response(Request $request)
    {
        try {
            // Validation
            $validator = Validator::make($request->all(), [
                'partner_id' => 'required|integer|exists:wa_professional_firm_step1,partner_id', // Adjust the table name
                'form_id' => 'required|integer',
                'user_id' => 'nullable|integer',
                'user_type' => 'required|in:job_seeker,recruiter,guest',
                'form_response' => 'required|array',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $surveyResponse  = new ProfessionalIndividualResponse();
            $surveyResponse->partner_id = $request->partner_id;
            $surveyResponse->form_id = $request->form_id;
            $surveyResponse->user_id = $request->user_id;
            $surveyResponse->user_type = $request->user_type;

            $surveyResponse->form_response = json_encode($request->input('form_response'));
            $surveyResponse->save();

            return response()->json(data_res(200, 'Thank you! Your response submitted successfully.', $surveyResponse), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while adding quiz details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function healthcare_individual_appointment_slots(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'partner_id' => 'required',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $slots = AppointmentSlot::where('partner_id', $request->partner_id)
                ->where('slot_status', 'available')
                ->orderBy('slot_date')
                ->orderBy('slot_time_from')
                ->get()
                ->groupBy('consultation_mode') // Group by online / in_person
                ->map(function ($consultationGroup) {
                    return $consultationGroup->groupBy('slot_date')->map(function ($daySlots, $date) {
                        return [
                            'day' => Carbon::parse($date)->format('d M D'),
                            'available_slots_count' => $daySlots->count(),
                            'slots' => $daySlots->map(function ($slot) {
                                return [
                                    'from' => $slot->slot_time_from,
                                    'to' => $slot->slot_time_to,
                                    'time_display' => Carbon::parse($slot->slot_time_from)->format('g:i A'),
                                    'slot_id' => $slot->id,
                                ];
                            })->values(),
                        ];
                    })->values(); // return array of days for each consultation type
                });

            return response()->json(data_res(200, "appointment slots.", $slots), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while appointment slots: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    public function healthcare_individual_appointment_booking(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                'appointment_slot_id' => 'required|integer|exists:appointment_slots,id',
                'appointment_for' => 'required|in:self,relation',
                'full_name' => 'required|string|max:255',
                'mobile_number' => 'required|string|regex:/^[0-9]{10,15}$/',
                'age' => 'required|integer|min:0|max:120',
                'gender' => 'required|in:male,female,other',
                'email' => 'nullable|email|max:255',
                'relation' => 'nullable|string|max:255',
                'symptoms' => 'nullable|string',
                'pre_existing_diseases' => 'nullable|string',
                'emergency_contact' => 'nullable|string|regex:/^[0-9]{10,15}$/',
                'address' => 'nullable|string',

                // Appointment Payment fields
                'transaction_id' => 'required|string|max:255',
                'amount' => 'required|numeric|min:0',
                'gst_percentage' => 'nullable|numeric|min:0|max:100',
                'base_amount' => 'required|numeric|min:0',
                'promo_code_id' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            DB::beginTransaction();

            // Payment Start

            do {
                $newTransactionID = 'WAPP' . strtoupper(substr(uniqid(), 0, 16));
                $existingTransactionID = AppointmentPayment::where('transaction_id', $newTransactionID)->exists();
            } while ($existingTransactionID);

            $payamount = 100 * (int)$request->amount;

            $normalPayload = [
                "merchantId"            => env('MERCHANTE_ID_PHONEPAY'),
                "merchantTransactionId" => $newTransactionID,
                "merchantUserId"        => "MUID123",
                "amount"                => $payamount,
                "redirectUrl"           => $request->success_url,
                "redirectMode"          => "POST",
                "callbackUrl"           => 'https://web.workassist.in/healthcare-appointment-payment-return-callback',
                "mobileNumber"          => AuthUser()->mobile_number,
                "paymentInstrument"     => [
                    "type" => "PAY_PAGE",
                ],
            ];

            $encode = base64_encode(json_encode($normalPayload));
            $finalXverify = self::get_checksum_value_request($encode);
            $response = self::payment_with_curl_lib($finalXverify, $encode);

            if ($response['code'] === 'SUCCESS') {
                $requestData = array_merge($request->all(), ['booking_user_id' => AuthUser()->id, 'booking_user_type' => 'job_seeker']);
                // Temporarily store request data in cache with transaction ID as key
                Cache::put('payment_request_' . $newTransactionID, $requestData, now()->addMinutes(30));

                DB::commit();
                return response()->json($response);
            } else {
                return response()->json($response);
            }



            DB::commit();
            return response()->json(data_res(200, 'Thank you! Your form submitted successfully.', $appointmentUserDetails), 200);
        } catch (\Exception $e) {
            Log::error('An exception occurred while submitted form details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), ''), 500);
        }
    }

    // Checksum Generator Request
    private function get_checksum_value_request($payload)
    {
        $saltKey   = env('SALT_MAIN_KEY_PHONEPAY');
        $saltIndex = env('SALT_MAIN_INDEX_PHONEPAY');

        $string = $payload . '/pg/v1/pay' . $saltKey;

        $sha256 = hash('sha256', $string);
        $finalXverify = $sha256 . '###' . $saltIndex;
        return $finalXverify;
    }

    // Normal Payment With Curl Lib
    private function payment_with_curl_lib($finalXverify, $encode)
    {
        $hostURL = env('HOST_URL_PHONEPAY');

        $response = Http::withHeaders([
            'Content-Type' => 'application/json',
            'X-VERIFY' => $finalXverify,
        ])
            ->post($hostURL . '/pg/v1/pay', [
                'request' => $encode,
            ]);

        // Debugging
        if (config('app.debug')) {
            file_put_contents(public_path('test.txt'), print_r($response->body(), true));
        }
        $returnData = json_decode($response->body());
        if (count((array) $returnData->data) > 0) {
            return ['message' => '', 'url' => $returnData->data->instrumentResponse->redirectInfo->url, 'code' => 'SUCCESS'];
        } else {
            if ($returnData->code === "TOO_MANY_REQUESTS") {
                return ['message' => 'Too many requests. Please try again later.', 'url' => '', 'code' => 'TOO_MANY_REQUESTS'];
            }
        }
    }

    // Phone Pay Return Function
    public function payment_return(Request $request)
    {
        try {
            $hostURL = env('HOST_URL_PHONEPAY');
            $saltKey = env('SALT_MAIN_KEY_PHONEPAY');
            $saltIndex = env('SALT_MAIN_INDEX_PHONEPAY');

            if (isset($request->all()['response'])) {
                $encodedResponse = $request->all()['response'];
                $decodedResponse = base64_decode($encodedResponse);
                $decodedData = json_decode($decodedResponse, true);

                // Log::info('Decoded Response Data: ', $decodedData);
                $code = $decodedData['code'];
                $merchantTransactionId = $decodedData['data']['merchantTransactionId'];
                // Log::info('Code value: ' . AuthUser()->id);

                if ($code == 'PAYMENT_SUCCESS') {

                    DB::beginTransaction();

                    $requestData = Cache::get('payment_request_' . $merchantTransactionId); // Retrieve cached request data
                    Log::info('Decoded Response Data: ', $requestData);
                    if ($requestData) {
                        Log::info('Retrieved request data from cache for transaction ID: ' . $merchantTransactionId, ['data' => $requestData]);



                        $appointmentUserDetails  = new AppointmentUserDetails();
                        $appointmentUserDetails->appointment_slot_id = $requestData['appointment_slot_id'];
                        $appointmentUserDetails->appointment_for = $requestData['appointment_for'];
                        $appointmentUserDetails->full_name = $requestData['full_name'];
                        $appointmentUserDetails->mobile_number = $requestData['mobile_number'];
                        $appointmentUserDetails->age = $requestData['age'];
                        $appointmentUserDetails->gender = $requestData['gender'];
                        $appointmentUserDetails->email = $requestData['email'];
                        $appointmentUserDetails->relation = $requestData['relation'];
                        $appointmentUserDetails->symptoms = $requestData['symptoms'];
                        $appointmentUserDetails->pre_existing_diseases = $requestData['pre_existing_diseases'];
                        $appointmentUserDetails->emergency_contact = $requestData['emergency_contact'];
                        $appointmentUserDetails->address = $requestData['address'];

                        $appointmentUserDetails->save();

                        $appointmentSlot = AppointmentSlot::find($requestData['appointment_slot_id']);
                        if ($appointmentSlot) {
                            $appointmentSlot->slot_status = 'booked';
                            $appointmentSlot->booking_user_id = $appointmentUserDetails->booking_user_id;
                            $appointmentSlot->booking_user_type = $appointmentUserDetails->booking_user_type;
                            $appointmentSlot->save();
                        }

                        // Save payment details
                        $payment = new AppointmentPayment();
                        $payment->appointment_slot_id = $requestData['appointment_slot_id'];
                        $payment->transaction_id = $requestData['transaction_id'];
                        $payment->amount = $requestData['amount'];
                        $payment->payment_method = 'PhonePe';
                        $payment->payment_status = 'completed';
                        $payment->gst_percentage = $requestData['gst_percentage'];
                        $payment->base_amount = $requestData['base_amount'];
                        $payment->promo_code_id = $requestData['promo_code_id'];
                        $payment->currency = 'INR';
                        $payment->payment_date = now();
                        $payment->save();
                        Log::info('Saved appointmentUserDetails details', ['data' => $appointmentUserDetails]);

                        Log::info('Saved payment details', ['data' => $payment]);

                        DB::commit();
                    } else {
                        Log::error('Cached request data not found for transaction ID: ' . $merchantTransactionId);
                    }
                }
            }
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error saving package payment', ['exception' => $e]);
            // throw $e;
        }
    }
}
