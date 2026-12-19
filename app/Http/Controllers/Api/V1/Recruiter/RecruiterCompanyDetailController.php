<?php

namespace App\Http\Controllers\Api\V1\Recruiter;

use Exception;
use App\Models\TempEntity;
use Illuminate\Http\Request;
use App\Models\Common\Entity;
use App\Models\Recruiter\Recruiter;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\Recruiter\AboutCompany;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use App\Models\Recruiter\RecruiterCompanyDetail;
use App\Models\Recruiter\CompanyHeadquarterDetail;
use App\Models\Recruiter\RecruiterProfessionalDetail;
use App\Notifications\Recruiter\GeneralAccountUpdateNotification;

class RecruiterCompanyDetailController extends Controller
{
    public function index()
    {
        $recruiterCompanyDetail = RecruiterCompanyDetail::with('company:id,name', 'recruiter.professionalDetails', 'headquarterDetails', 'headquarterDetails.city', 'headquarterDetails.state', 'headquarterDetails.country', 'headquarterDetails.companyType', 'aboutCompany', 'headquarterDetails.industry_serves')->where('recruiter_id', AuthUser()->id)
            ->select(
                'id',
                'recruiter_id',
                'company_name',
                'company_id',
                'company_logo',
                'website_url'
            )->first();
        $data = [];
        if ($recruiterCompanyDetail) {
            $companyTypeName = '';
            if ($recruiterCompanyDetail->headquarterDetails && $recruiterCompanyDetail->headquarterDetails->companyType) {
                $companyTypeName = $recruiterCompanyDetail->headquarterDetails->companyType->name;
            }
            $company_logo = $recruiterCompanyDetail->company_logo;
            if ($recruiterCompanyDetail->recruiter->professionalDetails && $recruiterCompanyDetail->recruiter->professionalDetails->same_as_profile == 1) {
                $company_logo = $recruiterCompanyDetail->recruiter->professionalDetails->profile_image;
            }
            $company_other = null;
            if ($recruiterCompanyDetail->company_id == "1990") {
                $tempData = TempEntity::where(['row_id' => $recruiterCompanyDetail->id, 'via_user_id' => AuthUser()->id, 'key_type' => 'company_other', 'via_user_type' => 'recruiter'])->select('id', 'key')->latest()->first();
                $company_other = $tempData ? $tempData->key : null;
            }


            $data = [
                'company_id' => $recruiterCompanyDetail->company_id ?? '',
                'company_name' => $recruiterCompanyDetail->company_name ?? '',
                'company_other' => $company_other,
                'company_logo' => $company_logo ?? '',
                'website_url' => $recruiterCompanyDetail->website_url ?? '',
                'headquarter_address_line_1' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->address_line_1 : '',
                'headquarter_address_line_2' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->address_line_2 : '',
                'pincode' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->pincode : '',
                'city_id' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->city_id : '',
                'city_name' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->city->city_name : '',
                'state_id' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->state_id : '',
                'state_name' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->state->state_name : '',
                'country_id' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->country_id : '',
                'country_name' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->country->country_name : '',
                'pan_number' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->pan_number : '',
                'pan_document' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->pan_document : '',
                'gst_number' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->gst_number : '',
                'gst_document' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->gst_document : '',
                'company_type_id' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->company_type_id : '',
                'company_type_name' => $companyTypeName,
                'cin_number' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->cin_number : '',
                'year_of_establishment' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->year_of_establishment : '',
                'company_size' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->company_size : '',
                'linkedin_url' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->linkedin_url : '',
                'about_company' => $recruiterCompanyDetail->aboutCompany ? $recruiterCompanyDetail->aboutCompany->about_company : '',
                'same_as_profile' => $recruiterCompanyDetail->recruiter->professionalDetails ? $recruiterCompanyDetail->recruiter->professionalDetails->same_as_profile : 0,

                'industry_serves' => $recruiterCompanyDetail->headquarterDetails
                    ? $recruiterCompanyDetail->headquarterDetails->industry_serves
                    ->map(function ($item) {
                        return ['id' => $item->id, 'name' => $item->name];
                    })
                    ->toArray()
                    : [],
            ];
        }
        return response()->json(data_res(200, Config::get('api_messages.rec_headqurarter_details'), $data), 200);
    }
    public function headqueater_detials()
    {
        $recruiterCompanyDetail = RecruiterCompanyDetail::select(
            'recruiter_id',
            'company_name',
            'company_id',
            'company_logo',
            'website_url'
        )->where('id', AuthUser()->id)->first();

        return response()->json(data_res(200, Config::get('api_messages.rec_headqurarter_details'), $recruiterCompanyDetail), 200);
    }

    public function update(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'company_logo' => 'nullable|file|mimes:jpeg,png,jpg,gif|max:3072',
                'company_id' => 'required|numeric',
                // 'email' => 'required|email|unique:wa_recruiter_company_details,email,' . AuthUser()->id,
                'website_url' => 'nullable|url|string',
                'headquarter_address_line_1' => 'required|string',
                'headquarter_address_line_2' => 'nullable|string',
                'pincode' => 'required|numeric|digits:6',
                'city_id' => 'required|exists:wa_master_cities,id',
                'state_id' => 'required|exists:wa_master_states,id',
                'country_id' => 'required|exists:wa_master_countries,id',
                'pan_number' => 'nullable|string|min:10|max:10',
                'pan_document' => 'nullable|file|mimetypes:image/jpeg,image/png,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'gst_number' => 'nullable|string|min:15',
                'gst_document' => 'nullable|file|mimetypes:image/jpeg,image/png,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'company_type_id' => 'required',
                'cin_number' => 'nullable|string',
                'year_of_establishment' => 'nullable|string',
                'company_size' => 'nullable|numeric',
                'linkedin_url' => 'nullable|string|url',
                'same_as_profile' => 'nullable|numeric',

                'industry_serve_id' => 'nullable|array',
                'industry_serve_id.*' => 'required_with:industry_serve_id|integer|exists:wa_master_entities,id',
            ]);

            $validator->after(function ($validator) use ($request) {
                if ($request->company_id == '1990') {
                    $validator->errors()->add('company_id', 'Please select a valid company name.');
                }
            });

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $recruiterId = AuthUser()->id;
            $data = [
                'website_url' => $request->website_url,
            ];
            $existingCompany = Entity::where('type', 'company')->where('id', $request->company_id)->first();
            if ($existingCompany) {
                $data['company_id'] = $request->company_id;
                $data['company_name'] = $existingCompany->name;

                // Delete TempEntity if exists
                $tempEntityDetails = TempEntity::where([
                    'via_user_type' => 'recruiter',
                    'via_user_id' => $recruiterId,
                    'key_type' => 'company_other'
                ])->first();

                if ($tempEntityDetails) {
                    $tempEntityDetails->delete();
                }
            }
            $recruiterCompanyDetail = RecruiterCompanyDetail::where('recruiter_id', $recruiterId)->first();

            if ($recruiterCompanyDetail) {
                $recruiterCompanyDetail->update($data);

                // portal notifications

                $recruiter = Recruiter::where('id', AuthUser()->id)->first();
                $extraData['notification_url'] = 'recruiter-profile';
                $notification = new GeneralAccountUpdateNotification('profile_modification', $extraData);
                $notificationData = $notification->toDatabase($recruiter);
                $notificationData = array_merge($notificationData, [
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $data['recruiter_id'] = $recruiterId;
                RecruiterCompanyDetail::create($data);
            }
            $professional_data = [
                'same_as_profile' => $request->same_as_profile ?? 0,
            ];

            $recruiterProfessionalDetail = RecruiterProfessionalDetail::where('recruiter_id', $recruiterId)->first();
            if ($recruiterProfessionalDetail) {
                $recruiterProfessionalDetail->update($professional_data);
            }

            $headquarterData = [
                'address_line_1' => $request->headquarter_address_line_1,
                'address_line_2' => $request->headquarter_address_line_2,
                'pincode' => $request->pincode,
                'city_id' => $request->city_id,
                'state_id' => $request->state_id,
                'country_id' => $request->country_id,
                'pan_number' => $request->pan_number,
                'gst_number' => $request->gst_number,
                'company_type_id' => $request->company_type_id,
                'cin_number' => $request->cin_number,
                'year_of_establishment' => $request->year_of_establishment,
                'company_size' => $request->company_size,
                'linkedin_url' => $request->linkedin_url,
            ];
            $companyHeadquarterDetail = CompanyHeadquarterDetail::where('recruiter_id', $recruiterId)->first();

            if ($companyHeadquarterDetail) {
                $companyHeadquarterDetail->update($headquarterData);
            } else {
                $headquarterData['recruiter_id'] = $recruiterId;
                $companyHeadquarterDetail = CompanyHeadquarterDetail::create($headquarterData);
            }

            if ($request->hasFile('pan_document')) {
                $path = Storage::disk('s3')->put('pan_docs', $request->file('pan_document'));
                $pan_docs_path = Storage::disk('s3')->url($path);

                $companyHeadquarterDetail->update(['pan_document' => $pan_docs_path]);
            }
            if ($request->hasFile('gst_document')) {
                $path = Storage::disk('s3')->put('gst_docs', $request->file('gst_document'));
                $pan_docs_path = Storage::disk('s3')->url($path);

                $companyHeadquarterDetail->update(['gst_document' => $gst_document_path]);
            }
            if ($request->hasFile('company_logo')) {
                // $profileFile = $request->file('company_logo');
                // $company_logo_path = $profileFile->store('public/company_logo');

                $path = Storage::disk('s3')->put('company_logo', $request->file('company_logo'));
                $company_logo_path = Storage::disk('s3')->url($path);

                $recruiterCompanyDetail->update(['company_logo' => $company_logo_path]);
            }
            $industry_serve_ids = $request->industry_serve_id ?? [];

            $companyHeadquarterDetail->industry_serves()->sync($industry_serve_ids);


            $recruiterCompanyDetail = RecruiterCompanyDetail::with('headquarterDetails', 'headquarterDetails.city', 'headquarterDetails.state', 'headquarterDetails.country', 'headquarterDetails.companyType', 'aboutCompany', 'headquarterDetails.industry_serves')->where('recruiter_id', AuthUser()->id)
                ->select(
                    'recruiter_id',
                    'company_name',
                    'company_logo',
                    'website_url'
                )->first();
            $company_details = [];
            if ($recruiterCompanyDetail) {
                $company_details = [
                    'company_name' => $recruiterCompanyDetail->company_name ?? '',
                    'company_logo' => $recruiterCompanyDetail->company_logo ?? '',
                    'website_url' => $recruiterCompanyDetail->website_url ?? '',
                    'headquarter_address_line_1' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->address_line_1 : '',
                    'headquarter_address_line_2' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->address_line_2 : '',
                    'pincode' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->pincode : '',
                    'city_name' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->city->city_name : '',
                    'state_name' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->state->state_name : '',
                    'country_name' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->country->country_name : '',
                    'pan_number' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->pan_number : '',
                    'pan_document' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->pan_document : '',
                    'gst_number' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->gst_number : '',
                    'gst_document' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->gst_document : '',
                    'company_type_name' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->companyType->name : '',
                    'cin_number' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->cin_number : '',
                    'year_of_establishment' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->year_of_establishment : '',
                    'company_size' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->company_size : '',
                    'linkedin_url' => $recruiterCompanyDetail->headquarterDetails ? $recruiterCompanyDetail->headquarterDetails->linkedin_url : '',
                    'about_company' => $recruiterCompanyDetail->aboutCompany ? $recruiterCompanyDetail->aboutCompany->about_company : '',
                    'industry_serves' => $recruiterCompanyDetail->headquarterDetails
                        ? $recruiterCompanyDetail->headquarterDetails->industry_serves
                        ->map(function ($item) {
                            return ['id' => $item->id, 'name' => $item->name];
                        })
                        ->toArray()
                        : [],
                ];
            }
            return response()->json(data_res(200, Config::get('api_messages.rec_headqurarter_details_update'), $company_details), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the recruiter headquarter details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    public function aboutCompanyUpdate(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'about_company' => 'required|string|min:50|max:1000'
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }

            $data = [
                'about_company' => $request->about_company,
            ];
            $recruiterId = AuthUser()->id;
            $aboutCompany = AboutCompany::where('recruiter_id', $recruiterId)->first();

            if ($aboutCompany) {
                $aboutCompany->update($data);
            } else {
                $data['recruiter_id'] = $recruiterId;
                AboutCompany::create($data);
            }

            $aboutCompanyData = AboutCompany::select(
                'about_company'
            )->where('recruiter_id', AuthUser()->id)->first();
            $aboutCmny = [];
            if ($aboutCompanyData) {
                $aboutCmny = ['about_company' => $aboutCompany->about_company];
            }
            return response()->json(data_res(200, Config::get('api_messages.about_company_update'), $aboutCmny), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the about company: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    public function aboutCompany(Request $request)
    {
        try {
            $recruiterId = AuthUser()->id;
            $aboutCompanyData = AboutCompany::select(
                'about_company'
            )->where('recruiter_id', AuthUser()->id)->first();
            $aboutCmny = [];
            if ($aboutCompanyData) {
                $aboutCmny = ['about_company' => $aboutCompanyData->about_company];
            }
            return response()->json(data_res(200, Config::get('api_messages.rec_headqurarter_details'), $aboutCmny), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the about company: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
}
