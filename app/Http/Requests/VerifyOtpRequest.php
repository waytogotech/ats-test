<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VerifyOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'mobile_country_code' => ['nullable', 'string', 'max:10'],
            'mobile_number' => ['required', 'string', 'max:20'],
            'otp' => ['required', 'digits:6'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'mobile_country_code' => $this->mobile_country_code ?: '+91',
        ]);
    }
}