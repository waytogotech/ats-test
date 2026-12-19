<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('users.create');
    }

    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],

            'email' => ['required', 'email', 'regex:/@(wtgconsultants\.in|workassist\.in)$/i', 'unique:users,email'],
            'mobile_country_code' => ['nullable', 'string', 'max:10'],
            'mobile_number' => ['required', 'string', 'max:20', 'unique:users,mobile_number'],

            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],

            'status' => ['required', 'in:active,inactive'],

            'role' => ['required', 'array'],
            'role.*' => ['required', 'exists:roles,name'],

            'department_id' => ['required', 'array'],
            'department_id.*' => ['required', 'exists:departments,id'],

            /*
            |--------------------------------------------------------------------------
            | Workassist fields - required only when recruiter is not found
            |--------------------------------------------------------------------------
            */
            'email_verified_at' => ['nullable', 'date'],
            'mobile_verified_at' => ['nullable', 'date'],

            // 'company_id' => ['nullable', 'numeric'],
            // 'company_other' => ['nullable', 'string'],
            // 'company_name' => ['nullable', 'string'],
            // 'account_type_id' => ['nullable', 'numeric'],
            // 'term_condition' => ['nullable', 'in:0,1'],
            // 'need_notification' => ['nullable', 'in:0,1'],

            // 'job_role' => ['nullable', 'string'],
            // 'department' => ['nullable', 'string'],

            // 'address_line_1' => ['nullable', 'string'],
            // 'address_line_2' => ['nullable', 'string'],
            // 'pincode' => ['nullable', 'numeric'],

            // 'city_id' => ['nullable', 'numeric'],
            // 'state_id' => ['nullable', 'numeric'],
            // 'country_id' => ['nullable', 'numeric'],

            // 'about_company' => ['nullable', 'string'],
            // 'website_url' => ['nullable', 'url'],

            // 'industry_serve_id' => ['nullable', 'array'],
            // 'industry_serve_id.*' => ['nullable', 'numeric'],

            // 'company_address_line_1' => ['nullable', 'string'],
            // 'company_address_line_2' => ['nullable', 'string'],
            // 'company_pincode' => ['nullable', 'numeric'],
            // 'company_city_id' => ['nullable', 'numeric'],
            // 'company_state_id' => ['nullable', 'numeric'],
            // 'company_country_id' => ['nullable', 'numeric'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->request->remove('password');

        $this->merge([
            'mobile_country_code' => $this->mobile_country_code ?: '+91',
        ]);
    }
}