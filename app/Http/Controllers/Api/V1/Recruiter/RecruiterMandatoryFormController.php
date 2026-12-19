<?php

namespace App\Http\Controllers\Api\V1\Recruiter;

use Exception;
use Illuminate\Http\Request;
use App\Models\Recruiter\Recruiter;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\Recruiter\AboutCompany;
use App\Models\User\RolePermission;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use App\Models\Recruiter\RecruiterCompanyDetail;
use App\Models\Recruiter\CompanyHeadquarterDetail;
use App\Models\Recruiter\RecruiterProfessionalDetail;
use App\Models\User\PackagePayment;
use App\Models\User\BillingDetails;
use App\Models\User\SubscriptionPackage;
use App\Models\User\Subscription as PackageSubscription;
use Carbon\Carbon;
use App\Models\TempEntity;
use App\Models\Common\Entity;

class RecruiterMandatoryFormController extends Controller
{
    public function index(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'first_name' => 'required|string',
                'middle_name' => 'nullable|string',
                'last_name' => 'required|string',
                'mobile_number' => 'required|numeric|unique:wa_recruiters,mobile_number,' . AuthUser()->id,
                'account_type_id' => 'required|numeric|exists:wa_master_entities,id',     //1=Company, 2=Individual,3=Consulatant	
                'email' => 'required|email|unique:wa_recruiters,email,' . AuthUser()->id,
                'job_role' => 'required|string',
                'address_line_1' => 'required|string',
                'address_line_2' => 'nullable|string',
                'pincode' => 'required|numeric|digits:6',
                'city_id' => 'required|exists:wa_master_cities,id',
                'state_id' => 'required|exists:wa_master_states,id',
                'country_id' => 'required|exists:wa_master_countries,id',
                'about_company' => 'required|string|min:50|max:1000',
                'company_id' => 'required|numeric|exists:wa_master_entities,id',
                'company_other' => $request->company_id != null && $request->company_id  == "1990" ? 'required|string' : 'nullable|string',
                'company_name' => 'nullable|string',
                'department' => 'required|string',
                'website_url' => 'nullable|url|string',
                'industry_serve_id' => 'required|array',
                'industry_serve_id.*' => 'required_with:industry_serve_id|integer|exists:wa_master_entities,id',

                //headquarter
                'company_address_line_1' => 'required|string',
                'company_address_line_2' => 'nullable|string',
                'company_pincode' => 'required|numeric|digits:6',
                'company_city_id' => 'required|exists:wa_master_cities,id',
                'company_state_id' => 'required|exists:wa_master_states,id',
                'company_country_id' => 'required|exists:wa_master_countries,id',
            ]);

            if ($validator->fails()) {
                return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
            }
            $ismandatoryCompleted = false;
            $professionalDetails = [
                'first_name' => $request->first_name,
                'middle_name' => $request->middle_name,
                'last_name' => $request->last_name,
                'mobile_number' => $request->mobile_number,
                'email' => $request->email,
                'account_type_id' => $request->account_type_id,
                'is_recruiter' => 'Yes',
            ];
            $recruiterId = AuthUser()->id;

            $recruiter = Recruiter::where('id',AuthUser()->id)->first();

            if ($recruiter) {
                $recruiter->update($professionalDetails);
            }
            $professional_Company_data = [
                'recruiter_id' => AuthUser()->id,
                'job_role' => $request->job_role,
                'department' => $request->department,
                'address_line_1' => $request->address_line_1,
                'address_line_2' => $request->address_line_2,
                'pincode' => $request->pincode,
                'city_id' => $request->city_id,
                'state_id' => $request->state_id,
                'country_id' => $request->country_id,
                'same_as_profile' => 0,
            ];
            $professional_data = RecruiterProfessionalDetail::where('recruiter_id',AuthUser()->id)->first();

            if ($professional_data) {
                $professional_data->update($professional_Company_data);
            } else {
                $professional_data = RecruiterProfessionalDetail::create($professional_Company_data);

            }

            $headquarterData = [
                'recruiter_id' => AuthUser()->id,
                'address_line_1' => $request->company_address_line_1,
                'address_line_2' => $request->company_address_line_2,
                'pincode' => $request->company_pincode,
                'city_id' => $request->company_city_id,
                'state_id' => $request->company_state_id,
                'country_id' => $request->company_country_id,

            ];

            $existing_headquarterData = CompanyHeadquarterDetail::where('recruiter_id',AuthUser()->id)->first();

            if ($existing_headquarterData) {
                $existing_headquarterData->update($headquarterData);
                $industry_serve_ids = $request->industry_serve_id ?? [];
                $existing_headquarterData->industry_serves()->sync($industry_serve_ids);
            } else {
                $companyHeadquarterDetail = CompanyHeadquarterDetail::create($headquarterData);
                $industry_serve_ids = $request->industry_serve_id ?? [];
                $companyHeadquarterDetail->industry_serves()->sync($industry_serve_ids);
            }


            $aboutCompanydata = [
                'about_company' => $request->about_company,
                'recruiter_id' => AuthUser()->id,
            ];

            $existing_aboutCompanydata = AboutCompany::where('recruiter_id',AuthUser()->id)->first();

            if ($existing_aboutCompanydata) {
                $existing_aboutCompanydata->update($aboutCompanydata);
            } else {
                $aboutCompany_details = AboutCompany::create($aboutCompanydata);

            }
            $companyNameData = Entity::select('id', 'type', 'name')->where('id', $request->company_id)->first();
            if ($companyNameData) {
                $website_url_data = [
                    'recruiter_id' => AuthUser()->id,
                    'website_url' => $request->website_url ?? null,
                    'company_name' => $companyNameData->name,
                    'company_id' => $companyNameData->id,
                ];
            }

            $existing_website_url_data = RecruiterCompanyDetail::where('recruiter_id',AuthUser()->id)->first();

            if ($existing_website_url_data) {
                $existing_website_url_data->update($website_url_data);
                $website_url_details = $existing_website_url_data;
            } else {
                $website_url_details = RecruiterCompanyDetail::create($website_url_data);

            }

            if ($request->company_id == "1990" && $request->company_other != null) {
                // Check if there is an existing TempEntity with key_type 'company_other'
                $existTempData = TempEntity::where([
                    'via_user_type' => AuthUser()->id,
                    'key_type' => 'company_other',
                ])->latest()->first();
            
                // If existing data is found, delete it
                if ($existTempData) {
                    $existTempData->delete();
                }
            
                // Create a new TempEntity record
                $data = [
                    'row_id' => $website_url_details->id,
                    'via_user_type' => 'recruiter',
                    'via_user_id' => AuthUser()->id,
                    'model' => RecruiterCompanyDetail::class,
                    'key' => $request->company_other,
                    'key_type' => 'company_other',
                ];
                $checkTempData = TempEntity::where([
                    'row_id' => $website_url_details->id,
                    'via_user_id' => AuthUser()->id,
                    'key' => $request->company_other,
                ])->latest()->first();
                
                // Create a new record if not found
                if ($checkTempData === null) {
                    TempEntity::create($data);
                }
                
            }else{
                $existTempData = TempEntity::where([
                    'via_user_type' => AuthUser()->id,
                    'key_type' => 'company_other',
                ])->latest()->first();
            
                // If existing data is found, delete it
                if ($existTempData) {
                    $existTempData->delete();
                }
            }



            $recruiter = Recruiter::where('id',AuthUser()->id)->first();
            $professionalData = RecruiterProfessionalDetail::where('recruiter_id',AuthUser()->id)->first();
            $headquarterData = CompanyHeadquarterDetail::where('recruiter_id',AuthUser()->id)->first();
            $aboutCompanyData = AboutCompany::where('recruiter_id',AuthUser()->id)->first();
            $websiteUrlData = RecruiterCompanyDetail::where('recruiter_id',AuthUser()->id)->first();
    
            if ($recruiter && $professionalData && $headquarterData && $aboutCompanyData && $websiteUrlData) {
                $ismandatoryCompleted = true;
                $recManadatoryFieldUpdate = Recruiter::where('id', AuthUser()->id)->update(['is_mandatory_completed' => 1,'status_id'=>51,'by_admin_status_id'=>55]);
                
              
                
                $roleIds = RolePermission::whereIn('element_id', [17, 18, 19, 20])->pluck('role_id')->unique()->all();
                 $permit_user_ids = User::whereHas('role', function ($query) use ($roleIds) {
                    $query->whereIn('role_id', $roleIds);
                })->pluck('id')->toArray();
                
                $authUser =  Recruiter::where('id', AuthUser()->id)->first();
                if (!empty($permit_user_ids)) {
                        foreach ($permit_user_ids as $user_id) {
                            $sender_type = 'recruiter';
                            $receiver_type = 'user';
                            $profile_image = '';
                            $message = $authUser->first_name . " " . $authUser->last_name . " (Recruiter) has completed mandatory fields.";
                            $from_id = $authUser->id;
                            $to_id = $user_id; // Use the user_id from the loop iteration
                            $url = 'recruiter-manage/view/'.base64_encode($authUser->id);
                    
                            bellNotification($sender_type, $receiver_type, $profile_image, $message, $from_id, $to_id, $url);
                        }
                }

                // activate free package for recruiter
                $paymentId = '';
                do {
                    $newPaymentId = 'WA' . strtoupper(substr(uniqid(), 0, 10));
                    $existingPayment = PackagePayment::where('portal_payment_id', $newPaymentId)->exists();
                } while ($existingPayment);
    
                // transaction id
                do {
                    $newTransactionID = 'WAPP' . strtoupper(substr(uniqid(), 0, 16));
                    $existingTransactionID = PackagePayment::where('transaction_id', $newTransactionID)->exists();
                } while ($existingTransactionID);
    
                // Billing Details
                $hasCompany =  has_company_page($request->company_id);
                $billingDetails = new BillingDetails();
                $billingDetails->package_id = $hasCompany ? 6 : 1; // 1 => free package, 2 => free package with company page
                $billingDetails->company_name = $companyNameData->id=='1990'?$request->company_other:$companyNameData->name;
                $billingDetails->company_address = $request->company_address_line_1;
                $billingDetails->billing_address = $request->company_address_line_1;
                $billingDetails->contact_person = $request->first_name.' '.$request->last_name;
                $billingDetails->contact_number = $request->mobile_number;
                $billingDetails->contact_email = $request->email;
                $billingDetails->save();
    
                $packagePayment = new PackagePayment();
                $packagePayment->portal_payment_id = $newPaymentId;
                $packagePayment->recruiter_id = AuthUser()->id;
                $packagePayment->package_id = $hasCompany ? 6 : 1; ;
                $packagePayment->payment_method = 'PhonePay';
                $packagePayment->billing_detail_id = $billingDetails->id;
                $packagePayment->amount_paid = 0;
                $packagePayment->offer_discount = 0;
                $packagePayment->transaction_id = $newTransactionID;
                $packagePayment->payment_status = 'Completed';
                $packagePayment->payment_date = Carbon::now();
                $packagePayment->save();
    
    
    
                $subscriptionPackage = SubscriptionPackage::findOrFail(1);
                $lastSubscription = PackageSubscription::where('recruiter_id', AuthUser()->id)
                    ->where('end_date', '>', Carbon::now())
                    ->orderBy('end_date', 'desc')
                    ->first();
    
                $start_date = $lastSubscription ? Carbon::createFromTimestamp($lastSubscription->end_date)->addSecond() : Carbon::now();
                $end_date = $lastSubscription ? Carbon::createFromTimestamp($lastSubscription->end_date)->addDays($subscriptionPackage->duration) : Carbon::now()->addDays($subscriptionPackage->duration);
    
                $packageStatus = $lastSubscription ? 120 : 94; // 94 => active & 120 => upcoming status
    
                // Create a new package subscription
                $packageSubscription = new PackageSubscription();
                $packageSubscription->recruiter_id = AuthUser()->id;
                $packageSubscription->subscription_package_id = $hasCompany ? 6 : 1; ;
                $packageSubscription->portal_payment_id = $newPaymentId;
                $packageSubscription->start_date = $start_date;
                $packageSubscription->end_date = $end_date;
                $packageSubscription->status_id = $packageStatus;
                $packageSubscription->save();
            }
            
            
            return response()->json(data_res(200, Config::get('api_messages.recruiter_details'), $ismandatoryCompleted), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the recruiter  details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
    
     public function mandatory_view()
    {
        try {
            
            $is_email_verified = false;
            $recruiterId = AuthUser()->id;

            $recruiter = Recruiter::with('companyDetails:id,recruiter_id,company_name,company_id,website_url')->where('id',AuthUser()->id)->select(
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'mobile_number',
                'account_type_id',
                'email_verified_at',
                'is_mandatory_completed'
                )->first();
                
                if($recruiter->companyDetails && ($recruiter->companyDetails->company_id == "1990"))
                {
                   $tempData = TempEntity::where(['row_id'=>$recruiter->companyDetails->id,'via_user_id'=>$recruiterId,'key_type'=>'company_other','via_user_type'=>'recruiter'])->select('id','key')->latest()->first();
                     $recruiter->companyDetails->company_other = $tempData->key;
                }
                
                if($recruiter->email_verified_at !=  null)
                {
                   $isEmailVerified =true; 
                   $recruiter['is_email_verified'] =$isEmailVerified;
                }

            return response()->json(data_res(200, Config::get('api_messages.recruiter_details'), $recruiter), 200);
        } catch (Exception $e) {
            Log::error('An exception occurred while updating the recruiter  details: ' . $e->getMessage());
            return response()->json(data_res(500, Config::get('api_messages.went_wrong'), null), 500);
        }
    }
}
