<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('users.edit') ?? false;
    }

    public function rules(): array
    {
        $user = $this->route('user');
        $userId = $user?->id;

        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],

            'email' => [
                'nullable',
                'email',
                'regex:/@(wtgconsultants\.in|workassist\.in)$/i',
                Rule::unique('users', 'email')->ignore($userId),
            ],

            'mobile_country_code' => ['nullable', 'string', 'max:10'],

            'mobile_number' => [
                'required',
                'string',
                'max:20',
                Rule::unique('users', 'mobile_number')->ignore($userId),
            ],

            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'status' => ['required', 'in:active,inactive'],

            'role' => ['required', 'array'],
            'role.*' => ['required', 'exists:roles,name'],

            'department_id' => ['required', 'array'],
            'department_id.*' => ['required', 'exists:departments,id'],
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