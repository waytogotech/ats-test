<?php

namespace App\Services\Candidates;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class ExtensionCandidatePayloadService
{
    public function normalize(Request $request): void
    {
        // Convert extension JSON into existing ATS payload.
        $request->merge($this->mapCandidatePayload($request));

        $payload = [];
        $errors = [];

        /*
        |--------------------------------------------------------------------------
        | Normalize Total Experience
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled('total_experience')
            && ! $request->filled('total_experience_year')
            && ! $request->filled('total_experience_month')
        ) {
            $duration = $this->parseDuration(
                $request->input('total_experience'),
                true
            );

            if ($duration === null) {
                $errors['total_experience'] = [
                    'Invalid experience format. Please use years.months.',
                ];
            } else {
                $payload['total_experience_year'] =
                    $duration['year'];

                $payload['total_experience_month'] =
                    $duration['month'];

                $payload['total_experience'] = round(
                    $duration['year'] + $duration['month'] / 12,
                    2
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Normalize Previous Experiences
        |--------------------------------------------------------------------------
        */

        if (
            $request->has('previous_experiences')
            && is_array($request->input('previous_experiences'))
        ) {
            $experiences = $request->input('previous_experiences');

            foreach ($experiences as $index => $item) {

                if (! is_array($item)) {
                    continue;
                }

                $experience = $item['experience'] ?? null;

                // Already numeric experience will remain unchanged.
                if (
                    $experience === null
                    || $experience === ''
                    || is_numeric($experience)
                ) {
                    continue;
                }

                $duration = $this->parseDuration($experience);

                if ($duration === null) {
                    $errors[
                        "previous_experiences.{$index}.experience"
                    ] = [
                        'Invalid previous experience format.',
                    ];

                    continue;
                }

                $experiences[$index]['experience_year'] =
                    $duration['year'];

                $experiences[$index]['experience_month'] =
                    $duration['month'];

                $experiences[$index]['experience'] = round(
                    $duration['year'] + $duration['month'] / 12,
                    2
                );
            }

            $payload['previous_experiences'] = $experiences;
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages($errors);
        }

        $request->merge($payload);
    }

    /*
    |--------------------------------------------------------------------------
    | Map Extension JSON To Existing ATS Payload
    |--------------------------------------------------------------------------
    */

    private function mapCandidatePayload(Request $request): array
    {
        $input = $request->input();

        // Support JSON payload with multipart resume upload.
        if ($request->has('payload')) {

            $input = $request->input('payload');

            if (is_string($input)) {
                $input = json_decode($input, true);
            }

            if (! is_array($input) || array_is_list($input)) {
                throw ValidationException::withMessages([
                    'payload' => ['Invalid candidate JSON payload.'],
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Support Nested And Flat Candidate Structures
        |--------------------------------------------------------------------------
        */

        $candidate = data_get($input, 'data.candidate')
            ?? data_get($input, 'candidate')
            ?? $input;

        if (! is_array($candidate) || array_is_list($candidate)) {
            throw ValidationException::withMessages([
                'candidate' => ['Invalid candidate details.'],
            ]);
        }

        $professional = $candidate['professional_detail']
            ?? $candidate['professional_details']
            ?? [];

        if (! is_array($professional)) {
            throw ValidationException::withMessages([
                'professional_detail' => [
                    'Invalid professional details.',
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate Personal Fields
        |--------------------------------------------------------------------------
        */

        $personalFields = [
            'status',
            'full_name',
            'email',
            'mobile_country_code',
            'mobile_number',
            'current_location',
            'notice_period',
            'gender',
            'date_of_birth',
            'linkedin_profile',
            'current_ctc',
            'current_ctc_currency',
            'current_ctc_unit',
            'source',
            'notes',
            'current_job_status',
            'relocation_preference',
        ];

        /*
        |--------------------------------------------------------------------------
        | Candidate Professional Fields
        |--------------------------------------------------------------------------
        */

        $professionalFields = [
            'current_job_title',
            'current_company',
            'total_experience',
            'total_experience_year',
            'total_experience_month',
            'experience_year',
            'experience_month',
            'relevant_experience',
            'relevant_experience_year',
            'relevant_experience_month',
            'highest_education',
            'expected_ctc',
            'expected_ctc_currency',
            'expected_ctc_unit',
            'preferred_location',
            'variable_pay',
            'compensation_benefits',
            'other_benefits',
            'performance_ratings',
            'reason_for_job_change',
        ];

        $payload = array_merge(
            Arr::only($candidate, $personalFields),
            Arr::only($professional, $professionalFields),
            Arr::only($candidate, $professionalFields)
        );

        /*
        |--------------------------------------------------------------------------
        | Normalize Skills
        |--------------------------------------------------------------------------
        */

        if (array_key_exists('skills', $candidate)) {

            $skills = $candidate['skills'];

            if (is_array($skills)) {
                $skills = array_map(
                    function ($skill) {
                        return is_array($skill)
                            ? ($skill['skill_name'] ?? null)
                            : $skill;
                    },
                    $skills
                );
            }

            $payload['skills'] = $skills;
        }

        /*
        |--------------------------------------------------------------------------
        | Normalize Previous Experience Objects
        |--------------------------------------------------------------------------
        */

        if (array_key_exists('previous_experiences', $candidate)) {

            $experiences = $candidate['previous_experiences'];

            if (is_array($experiences)) {
                $experiences = array_map(
                    function ($experience) {

                        if (! is_array($experience)) {
                            return $experience;
                        }

                        return Arr::only($experience, [
                            'company_name',
                            'job_title',
                            'experience',
                            'experience_year',
                            'experience_month',
                        ]);
                    },
                    $experiences
                );
            }

            $payload['previous_experiences'] = $experiences;
        }

        /*
        |--------------------------------------------------------------------------
        | Normalize Tags
        |--------------------------------------------------------------------------
        */

        if (array_key_exists('tags', $candidate)) {

            $tags = $candidate['tags'];

            if (is_array($tags)) {
                $tags = array_map(
                    function ($tag) {
                        return is_array($tag)
                            ? ($tag['tag_name'] ?? null)
                            : $tag;
                    },
                    $tags
                );
            }

            $payload['tags'] = $tags;
        }

        return $payload;
    }

    /*
    |--------------------------------------------------------------------------
    | Parse Experience Duration
    |--------------------------------------------------------------------------
    */

    private function parseDuration(
        $value,
        bool $numericYearMonth = false
    ): ?array {

        if (
            ! is_string($value)
            && ! is_int($value)
            && ! is_float($value)
        ) {
            return null;
        }

        $value = trim((string) $value);

        $years = 0;
        $months = 0;

        // Example: 19.08 = 19 years and 8 months.
        if (
            $numericYearMonth
            && preg_match(
                '/^(\d+)(?:\.(\d{2}))?$/D',
                $value,
                $matches
            )
        ) {
            $years = (int) $matches[1];
            $months = (int) ($matches[2] ?? 0);
        }

        // Example: 1 Yr - 5 Months.
        elseif (preg_match(
            '/^(\d+)\s*(?:years?|yrs?)\s*[-,]?\s*(\d+)\s*(?:months?|mos?)$/i',
            $value,
            $matches
        )) {
            $years = (int) $matches[1];
            $months = (int) $matches[2];
        }

        // Example: 5 Years.
        elseif (preg_match(
            '/^(\d+)\s*(?:years?|yrs?)$/i',
            $value,
            $matches
        )) {
            $years = (int) $matches[1];
        }

        // Example: 6 Months.
        elseif (preg_match(
            '/^(\d+)\s*(?:months?|mos?)$/i',
            $value,
            $matches
        )) {
            $months = (int) $matches[1];
        }

        else {
            return null;
        }

        if ($months > 11) {
            return null;
        }

        return [
            'year' => $years,
            'month' => $months,
        ];
    }
}