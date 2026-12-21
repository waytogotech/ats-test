<?php

namespace App\Services\Candidates;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as LaravelValidator;

/**
 * Bulk import uses the same field constraints as CandidateController::validationRules().
 * The candidate controller itself is intentionally left unchanged.
 */
class CandidateBulkFieldRules
{
    public static function flattened(array $parsed): array
    {
        $candidate = (array) ($parsed['candidate'] ?? []);
        $professional = (array) ($parsed['professional_details'] ?? []);

        return array_merge($candidate, $professional, [
            'skills' => $parsed['skills'] ?? [],
            'tags' => $parsed['tags'] ?? [],
            'resume' => null,
        ]);
    }

//    public static function rules(?string $status = null): array
// {
//     return [
//         'status' => 'nullable|in:draft,active,inactive',

//         'full_name' => 'required|string|max:150|regex:/^[\p{L}\p{M} .\'\-]+$/u',

//         'email' => 'required|email|max:255|regex:/@[^@\s]+\.(?!www$)[a-z]{2,63}$/iD',

//         'mobile_country_code' => 'required|string|max:10',
//         'mobile_number' => 'required|string|digits:10',

//         'current_location' => 'required|string|max:255',
//         'notice_period' => 'required|string|max:100',
//         'current_ctc' => 'required|numeric|min:0',

//         'current_ctc_currency' => 'nullable|string|max:20',
//         'current_ctc_unit' => 'nullable|string|max:20',

//         'gender' => 'required|string|max:50',
//         'date_of_birth' => 'nullable|date|before:today',

//         'linkedin_profile' => 'nullable|string|max:500',

//         'current_job_title' => 'required|string|max:255',
//         'current_company' => 'required|string|max:255',

//         'total_experience' => 'required|numeric|min:0',
//         'relevant_experience' => 'nullable|numeric|min:0',

//         'total_experience_month' => 'nullable|integer|min:0|max:12',
//         'relevant_experience_month' => 'nullable|integer|min:0|max:12',

//         'highest_education' => 'nullable|string|max:255',
//         'expected_ctc' => 'nullable|numeric|min:0',
//         'expected_ctc_currency' => 'nullable|string|max:20',
//         'expected_ctc_unit' => 'nullable|string|max:20',

//         'preferred_location' => 'nullable|string|max:255',

//         'skills' => 'required|array|min:5',
//         'skills.*' => 'required|string|max:100|distinct:ignore_case',

//         'tags' => 'nullable|array',
//         'tags.*' => 'string|max:100',

//         'source' => 'required|string|max:100',

//         'current_job_status' => 'nullable|string|max:100',
//         'relocation_preference' => 'nullable|string|max:100',
//         'notes' => 'nullable|string|max:500',

//         'resume' => 'nullable|file|mimes:pdf,doc,docx|max:5120',

//         'job_id' => 'nullable|exists:ats_job_basic_details,id',
//         'job_source' => 'nullable|in:all,ats_jobs_only,ats_posted_workassist_job,workassist_job',
//         'external_job_id' => 'nullable|numeric',

//         'candidate_source' => 'nullable|in:all,ats_candidate,workassist_candidate,ats_registered,workassist_registered',

//         'pipeline_id' => 'nullable|exists:ats_pipelines,id',
//         'pipeline_stage_id' => 'nullable|exists:ats_pipeline_stages,id',
//         'stage_id' => 'nullable|exists:ats_pipeline_stages,id',
//         'stage' => 'nullable|string|max:100',
//     ];
// }

public static function rules(?string $status = null): array
{
    return [
        'status' => 'nullable|in:draft,active,inactive',

        'full_name' => 'required|string|max:150|regex:/^[\p{L}\p{M} .\'\-]+$/u',

       'email' => 'required|email:rfc,dns|max:255|regex:/@[^@\s]+\.[a-z]{2,63}$/iD',

        'mobile_country_code' => 'required|string|max:10',
        'mobile_number' => 'required|string|digits:10',

        'current_location' => 'required|string|max:255',
        'notice_period' => 'required|string|max:100',
        'current_ctc' => 'required|numeric|min:0',

        'current_ctc_currency' => 'nullable|string|max:20',
        'current_ctc_unit' => 'nullable|string|max:20',

        'gender' => 'required|string|max:50',
        'date_of_birth' => 'nullable|date|before:today',

        'linkedin_profile' => 'nullable|string|max:500',

        'current_job_title' => 'required|string|max:255',
        'current_company' => 'required|string|max:255',

        'total_experience' => 'required_without:total_experience_year|nullable|numeric|min:0',
        'total_experience_year' => 'required_without:total_experience|nullable|integer|min:0',
        'total_experience_month' => 'nullable|integer|min:0|max:12',

        'relevant_experience' => 'nullable|numeric|min:0',
        'relevant_experience_year' => 'nullable|integer|min:0',
        'relevant_experience_month' => 'nullable|integer|min:0|max:12',

        'highest_education' => 'required|string|max:255',
        'expected_ctc' => 'nullable|numeric|min:0',
        'expected_ctc_currency' => 'nullable|string|max:20',
        'expected_ctc_unit' => 'nullable|string|max:20',

        'preferred_location' => 'nullable|string|max:255',

        'skills' => 'required|array|min:5',
        'skills.*' => 'required|string|max:100|distinct:ignore_case',

        'tags' => 'nullable|array',
        'tags.*' => 'string|max:100',

        'source' => 'required|string|max:100',

        'current_job_status' => 'nullable|string|max:100',
        'relocation_preference' => 'nullable|string|max:100',
        'notes' => 'nullable|string|max:500',

        'resume' => 'nullable|file|mimes:pdf,doc,docx|max:5120',

        'job_id' => 'nullable|exists:ats_job_basic_details,id',
        'job_source' => 'nullable|in:all,ats_jobs_only,ats_posted_workassist_job,workassist_job',
        'external_job_id' => 'nullable|numeric',

        'candidate_source' => 'nullable|in:all,ats_candidate,workassist_candidate,ats_registered,workassist_registered',

        'pipeline_id' => 'nullable|exists:ats_pipelines,id',
        'pipeline_stage_id' => 'nullable|exists:ats_pipeline_stages,id',
        'stage_id' => 'nullable|exists:ats_pipeline_stages,id',
        'stage' => 'nullable|string|max:100',
    ];
}
public static function messages(): array
{
    return [
        'full_name.required' => 'Full name is required.',
        'full_name.regex' => 'Please enter a valid full name.',
        'full_name.max' => 'Full name must not exceed 150 characters.',

        'email.required' => 'Email address is required.',
        'email.email' => 'Please enter a valid email address.',
        'email.regex' => 'Please enter a valid email address.',
        'email.max' => 'Email address must not exceed 255 characters.',
        'total_experience.required_without' => 'Total experience is required.',

'total_experience_year.required_without' => 'Total experience is required.',

'total_experience_year.integer' => 'Total experience in years must be a whole number.',

'total_experience_year.min' => 'Total experience cannot be negative.',

'relevant_experience_year.integer' => 'Relevant experience in years must be a whole number.',

'relevant_experience_year.min' => 'Relevant experience cannot be negative.',

        'mobile_country_code.required' => 'Mobile country code is required.',

        'mobile_number.required' => 'Mobile number is required.',
        'mobile_number.digits' => 'Mobile number must be exactly 10 digits.',
        'mobile_number.string' => 'Please enter a valid mobile number.',

        'current_location.required' => 'Current location is required.',
        'current_location.max' => 'Current location must not exceed 255 characters.',

        'notice_period.required' => 'Notice period is required.',
        'notice_period.max' => 'Notice period must not exceed 100 characters.',

        'current_ctc.required' => 'Current CTC is required.',
        'current_ctc.numeric' => 'Current CTC must be a valid number.',
        'current_ctc.min' => 'Current CTC cannot be negative.',

        'gender.required' => 'Please select gender.',

        'date_of_birth.required' => 'Date of birth is required.',
        'date_of_birth.date' => 'Please enter a valid date of birth.',
        'date_of_birth.before' => 'Date of birth must be before today.',

        'current_job_title.required' => 'Current job title is required.',
        'current_job_title.max' => 'Current job title must not exceed 255 characters.',

        'current_company.required' => 'Current company is required.',
        'current_company.max' => 'Current company must not exceed 255 characters.',

        'total_experience.required' => 'Total experience is required.',
        'total_experience.numeric' => 'Total experience must be a valid number.',
        'total_experience.min' => 'Total experience cannot be negative.',

        'total_experience_month.integer' => 'Total experience in months must be a whole number.',
        'total_experience_month.min' => 'Total experience in months cannot be negative.',
        'total_experience_month.max' => 'Total experience in months cannot exceed 12.',

        'skills.required' => 'Please add at least 5 key skills.',
        'skills.array' => 'Skills must be provided as an array.',
        'skills.min' => 'Please add at least 5 key skills.',
        'skills.*.required' => 'Skill name is required.',
        'skills.*.string' => 'Please enter a valid skill name.',
        'skills.*.max' => 'Skill name must not exceed 100 characters.',
        'skills.*.distinct' => 'Duplicate skills are not allowed.',

        'source.required' => 'Please select candidate source.',
        'source.max' => 'Candidate source must not exceed 100 characters.',

        'expected_ctc.numeric' => 'Expected CTC must be a valid number.',
        'expected_ctc.min' => 'Expected CTC cannot be negative.',

        'notes.max' => 'Notes must not exceed 500 characters.',

        'resume.file' => 'Please upload a valid resume file.',
        'resume.mimes' => 'Resume must be a PDF, DOC or DOCX file.',
        'resume.max' => 'Resume file size must not exceed 5 MB.',
    ];
}
 public static function validator(array $parsed): LaravelValidator
{
    $data = self::flattened($parsed);

    return Validator::make(
        $data,
        self::rules($data['status'] ?? null),
        self::messages()
    );
}

    public static function errors(array $parsed): array
    {
        return self::validator($parsed)->errors()->toArray();
    }

    public static function missingFields(array $parsed): array
    {
        return array_values(array_unique(array_map(
            static fn (string $key): string => explode('.', $key)[0],
            array_keys(self::errors($parsed))
        )));
    }
}
