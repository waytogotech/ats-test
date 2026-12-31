<?php

namespace App\Services\Approval;

use App\Models\Candidates\AtsCandidateJobTracker;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Services\Candidates\CandidateJobTrackerService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BulkEmailApprovalTrackerService
{
    // Existing default selection is unchanged.
    public const AUTO_FIELDS = [
        'full_name' => 'Name of Candidate',
        'current_company' => 'Current Company',
        'current_job_title' => 'Current Designation',
        'total_experience' => 'Total Experience',
        'relevant_experience' => 'Relevant Experience',
        'current_ctc' => 'Current CTC',
        'expected_ctc' => 'Expectation of CTC',
        'notice_period' => 'Notice Period',
        'current_location' => 'Current Location',
        'preferred_location' => 'Preferred Location',
        'highest_education' => 'Educational Details',
        'skills' => 'Skills',
    ];

    public const OPTIONAL_FIELDS = [
        'email' => 'Email ID',
        'mobile_number' => 'Contact Number',
        'gender' => 'Gender',
        'date_of_birth' => 'Date of Birth',
        'job_title' => 'Profile applied for (Role)',
        'variable_pay' => 'Variable Pay',
        'reason_for_job_change' => 'Reason for Job Change',
        'last_3_years_rating' => 'Last 3 years appraisal rating',
    ];

    public const MANUAL_FIELDS = [
        'interview_availability' => 'Interview Availability',
        'recruiter_remarks' => 'Recruiter Remarks',
        'current_grade' => 'Current Grade',
        'catchment_area' => 'Candidate Catchment area',
        'current_branch_location' => 'Candidate Current Branch location',
        'book_size' => 'Book Size (GL Size)',
        'gl_size' => 'General Ledger (GL) Size',
        'aum_size' => 'AUM Size',
        'synopsis' => 'Synopsis (Rest candidate details)',
        'interview_datetime' => 'Date of Interview & time',
        'interview_mode' => 'Interview mode',
        'agency_source' => 'Source of the agency',
    ];

    // Groups and display order for the tracker sidebar.
    private const FIELD_GROUPS = [
        'Candidate Identity' => [
            'full_name', 'current_company', 'current_job_title',
            'current_grade', 'job_title', 'gender',
            'mobile_number', 'email', 'date_of_birth',
        ],
        'Compensation' => [
            'current_ctc', 'variable_pay', 'expected_ctc',
        ],
        'Location' => [
            'current_location', 'preferred_location',
            'catchment_area', 'current_branch_location',
        ],
        'Experience & Eligibility' => [
            'total_experience', 'relevant_experience',
            'highest_education', 'notice_period', 'skills',
            'last_3_years_rating', 'reason_for_job_change',
        ],
        'Business Portfolio' => [
            'book_size', 'gl_size', 'aum_size',
        ],
        'Additional Details' => [
            'synopsis', 'recruiter_remarks', 'agency_source',
        ],
        'Interview Details' => [
            'interview_datetime', 'interview_mode',
            'interview_availability',
        ],
    ];

    public function fieldMaster(): array
    {
        $fields = [];
        $labels = self::AUTO_FIELDS
            + self::OPTIONAL_FIELDS
            + self::MANUAL_FIELDS;

        foreach (self::FIELD_GROUPS as $group => $keys) {
            foreach ($keys as $key) {
                $isManual = array_key_exists($key, self::MANUAL_FIELDS);

                $fields[] = [
                    'key' => $key,
                    'label' => $labels[$key],
                    'group' => $group,
                    'source' => $isManual ? 'manual' : 'database',
                    'is_checked' => array_key_exists($key, self::AUTO_FIELDS),
                    'is_required' => $key === 'full_name',
                    'is_editable' => $isManual,
                ];
            }
        }

        return $fields;
    }

    public function normalizeSelectedFields(
        ?array $selectedFields = null
    ): array {

        $allowedFields = array_keys(
            self::AUTO_FIELDS
            + self::OPTIONAL_FIELDS
            + self::MANUAL_FIELDS
        );

        $selectedFields = $selectedFields
            ?? array_keys(self::AUTO_FIELDS);

        foreach ($selectedFields as $field) {
            if (! in_array($field, $allowedFields, true)) {
                throw ValidationException::withMessages([
                    'selected_fields' => 'Invalid tracker field selected.',
                ]);
            }
        }

        return array_values(array_unique(array_merge(
            ['full_name'],
            $selectedFields
        )));
    }

    public function buildJobSnapshot(
        CandidatePipelineMapping $mapping
    ): array {

        $mapping->loadMissing([
            'job.companyDetail.company',
            'job.jobLocation.state',
            'job.primaryResponsibilityDetail',
        ]);

        $job = $mapping->job;

        if (! $job) {
            throw ValidationException::withMessages([
                'job_id' => 'Job details not found.',
            ]);
        }

        $primary = $job->primaryResponsibilityDetail;

        $company = $job->companyDetail?->company;

        $locations = $job->jobLocation
            ->map(function ($city) {
                return implode(', ', array_filter([
                    $city->city_name,
                    $city->state?->state_name,
                ]));
            })
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'job_id' => (int) $job->id,

            'job_title' => $job->job_title,

            'company_id' => $company?->id,

            'company_name' => $company?->company_name
                ?? $primary?->display_company_name,

            'job_location' => implode(', ', $locations),

            'locations' => $locations,

            'open_positions' => $job->num_open_position !== null
                ? (int) $job->num_open_position
                : null,

            'job_description' => $this->plainText(
                $primary?->job_description
            ),

            'primary_responsibility' => $this->plainText(
                $primary?->primary_responsibilty
            ),
        ];
    }

    protected function formatExperience($experience): ?string
    {
        if (
            $experience === null
            || $experience === ''
            || ! is_numeric($experience)
            || (float) $experience < 0
        ) {
            return null;
        }

        $totalMonths = (int) round(
            (float) $experience * 12
        );

        $years = intdiv($totalMonths, 12);

        $months = $totalMonths % 12;

        $parts = [];

        if ($years > 0) {
            $parts[] = $years
                .($years === 1 ? ' Year' : ' Years');
        }

        if ($months > 0) {
            $parts[] = $months
                .($months === 1 ? ' Month' : ' Months');
        }

        return empty($parts)
            ? '0 Years'
            : implode(' ', $parts);
    }

    protected function getSavedCvManualValues(
        CandidatePipelineMapping $mapping,
        array $selectedFields
    ): array {

        $selectedManualFields = array_intersect_key(
            self::MANUAL_FIELDS,
            array_flip($selectedFields)
        );

        if (empty($selectedManualFields)) {
            return [];
        }

        $mapping->loadMissing([
            'job.companyDetail.company',
            'pipeline',
        ]);

        $company = $mapping->job?->companyDetail?->company;

        $organizationId = (int) $mapping->pipeline?->organization_id;

        if (
            ! $company
            || $organizationId < 1
            || (int) $mapping->job_id < 1
        ) {
            return [];
        }

        if ($mapping->candidate_source === 'ats_candidate') {

            if ((int) $mapping->candidate_id < 1) {
                return [];
            }

            $candidateKey = 'ats:'.$mapping->candidate_id;

        } elseif (
            $mapping->candidate_source === 'workassist_candidate'
        ) {

            if ((int) $mapping->external_candidate_id < 1) {
                return [];
            }

            $candidateKey = 'wa:'.$mapping->external_candidate_id;

        } else {
            return [];
        }

        $record = AtsCandidateJobTracker::query()
            ->where('organization_id', $organizationId)
            ->where('company_id', $company->id)
            ->where('job_id', $mapping->job_id)
            ->where('candidate_source', $mapping->candidate_source)
            ->where('candidate_key', $candidateKey)
            ->first();

        if (! $record) {
            return [];
        }

        $savedValues = $record->manual_values ?? [];

        $normalizedValues = [];

        foreach ($savedValues as $savedKey => $value) {

            $normalizedKey = Str::slug(
                (string) $savedKey,
                '_'
            );

            foreach ($selectedManualFields as $fieldKey => $label) {

                if (
                    $normalizedKey === $fieldKey
                    || $normalizedKey === Str::slug($label, '_')
                ) {

                    // Prefer an existing canonical key if both
                    // the field label and canonical key are saved.
                    if (
                        ! array_key_exists(
                            $fieldKey,
                            $normalizedValues
                        )
                        || $savedKey === $fieldKey
                    ) {
                        $normalizedValues[$fieldKey] = $value;
                    }

                    break;
                }
            }
        }

        return $normalizedValues;
    }

    public function buildCandidateSnapshot(
        CandidatePipelineMapping $mapping,
        array $selectedFields,
        array $manualValues = []
    ): array {
        /*
    |--------------------------------------------------------------------------
    | Reuse Saved CV Approval Manual Tracker Values
    |--------------------------------------------------------------------------
    */

        $savedManualValues = $this->getSavedCvManualValues(
            $mapping,
            $selectedFields
        );

        $manualValues = array_replace(
            $savedManualValues,
            $manualValues
        );

        if ($mapping->candidate_source === 'workassist_candidate') {
            return $this->buildWorkassistCandidateSnapshot(
                $mapping, $selectedFields, $manualValues
            );
        }

        if ($mapping->candidate_source !== 'ats_candidate') {
            throw ValidationException::withMessages([
                'candidate_source' => 'Tracker is not configured for this candidate source.',
            ]);
        }

        $mapping->loadMissing([
            'candidate.professionalDetail',
            'candidate.skills',
            'job',
        ]);

        $candidate = $mapping->candidate;

        if (! $candidate) {
            throw ValidationException::withMessages([
                'candidate_id' => 'Candidate details not found.',
            ]);
        }

        $professional = $candidate->professionalDetail;

        $values = [
            'full_name' => $candidate->full_name,

            'current_company' => $professional?->current_company,

            'job_title' => $mapping->job?->job_title,

            // The professional-detail model stores variable pay as decimal:2.
            // Do not infer an unverified currency or unit.
            'variable_pay' => $professional?->variable_pay,

            'reason_for_job_change' => $professional?->reason_for_job_change,

            'last_3_years_rating' => $this->formatPerformanceRatings(
                $professional?->performance_ratings
            ),

            'current_job_title' => $professional?->current_job_title,
            'total_experience' => $this->formatExperience(
                $professional?->total_experience
            ),

            'relevant_experience' => $this->formatExperience(
                $professional?->relevant_experience
            ),
            'current_ctc' => $this->formatCtc(
                $candidate->current_ctc,
                $candidate->current_ctc_currency,
                $candidate->current_ctc_unit
            ),

            'expected_ctc' => $this->formatCtc(
                $professional?->expected_ctc,
                $professional?->expected_ctc_currency,
                $professional?->expected_ctc_unit
            ),

            'notice_period' => $candidate->notice_period,

            'current_location' => $candidate->current_location,

            'preferred_location' => $professional?->preferred_location,

            'highest_education' => $professional?->highest_education,

            'skills' => $candidate->skills
                ->pluck('skill_name')
                ->filter()
                ->unique()
                ->implode(', '),

            'email' => $candidate->email,

            'mobile_number' => filled($candidate->mobile_number)
    ? trim(
        ($candidate->mobile_country_code ?? '')
        .' '.
        $candidate->mobile_number
    )
    : null,

            'gender' => $candidate->gender,

            'date_of_birth' => $candidate->date_of_birth
                ?->format('d M Y'),
        ];

        // Prevent ATS field overrides through manual values.
        foreach ($manualValues as $key => $value) {

            if (! array_key_exists($key, self::MANUAL_FIELDS)) {

                throw ValidationException::withMessages([
                    'manual_values.'.$mapping->id.'.'.$key => 'This tracker field is not editable.',
                ]);
            }
        }
        foreach (self::MANUAL_FIELDS as $key => $label) {

            $value = $manualValues[$key] ?? null;

            if (
                $value !== null
                && (! is_string($value) || mb_strlen($value) > 5000)
            ) {
                throw ValidationException::withMessages([
                    $key => 'Invalid manual tracker value.',
                ]);
            }

            $values[$key] = $value;
        }

        $selectedFields = $this->normalizeSelectedFields(
            $selectedFields
        );

        $snapshot = [
            'full_name' => $candidate->full_name,
            'job_title' => $mapping->job?->job_title,
        ];

        foreach ($selectedFields as $field) {
            $snapshot[$field] = $values[$field] ?? null;
        }

        return $snapshot;
    }

    protected function buildWorkassistCandidateSnapshot(
        CandidatePipelineMapping $mapping,
        array $selectedFields,
        array $manualValues = []
    ): array {
        $values = app(CandidateJobTrackerService::class)
            ->getWorkassistEmailTrackerValues($mapping);

        foreach ($manualValues as $key => $value) {
            if (! array_key_exists($key, self::MANUAL_FIELDS)) {
                throw ValidationException::withMessages([
                    'manual_values.'.$mapping->id.'.'.$key => 'This tracker field is not editable.',
                ]);
            }

            if ($value !== null && (! is_string($value) || mb_strlen($value) > 5000)) {
                throw ValidationException::withMessages([
                    $key => 'Invalid manual tracker value.',
                ]);
            }

            $values[$key] = $value;
        }

        foreach (['total_experience', 'relevant_experience'] as $key) {
            if (is_numeric($values[$key] ?? null)) {
                $values[$key] = $this->formatExperience($values[$key]);
            }
        }

        if (is_array($values['skills'] ?? null)) {
            $values['skills'] = collect($values['skills'])
                ->filter(fn ($value) => is_string($value) && trim($value) !== '')
                ->unique()
                ->implode(', ');
        }

        if (is_array($values['last_3_years_rating'] ?? null)) {
            $values['last_3_years_rating'] = collect($values['last_3_years_rating'])
                ->filter(fn ($rating) => is_array($rating)
                    && isset($rating['year'], $rating['rating'])
                    && is_scalar($rating['year']) && is_scalar($rating['rating']))
                ->map(fn ($rating) => $rating['year'].': '.$rating['rating'])
                ->implode('; ');
        }

        // Keep Workassist CTC values as supplied; currency/unit are not
        // available in the provided API contract.
        $selectedFields = $this->normalizeSelectedFields($selectedFields);
        $snapshot = [
            'full_name' => $values['full_name'] ?? null,
            'job_title' => $mapping->job?->job_title,
        ];

        foreach ($selectedFields as $field) {
            $value = $values[$field] ?? null;
            $snapshot[$field] = is_scalar($value) ? $value : null;
        }

        return $snapshot;
    }

    public function buildCandidateReview(
        CandidatePipelineMapping $mapping,
        array $selectedFields,
        array $manualValues = []
    ): array {

        $selectedFields = $this->normalizeSelectedFields(
            $selectedFields
        );

        /*
        |--------------------------------------------------------------------------
        | Reuse Existing Candidate Snapshot
        |--------------------------------------------------------------------------
        */

        $snapshot = $this->buildCandidateSnapshot(
            $mapping,
            $selectedFields,
            $manualValues
        );

        /*
        |--------------------------------------------------------------------------
        | Return Only Selected Tracker Fields
        |--------------------------------------------------------------------------
        */

        $tracker = array_intersect_key(
            $snapshot,
            array_flip($selectedFields)
        );

        $missingFields = [];
        $fieldErrors = [];

        /*
        |--------------------------------------------------------------------------
        | Validate Missing Selected Fields
        |--------------------------------------------------------------------------
        */

        foreach ($selectedFields as $key) {

            $value = $tracker[$key] ?? null;

            $isMissing =
                $value === null
                || (
                    is_string($value)
                    && trim($value) === ''
                )
                || (
                    is_array($value)
                    && empty($value)
                );

            if (! $isMissing) {
                continue;
            }

            $missingFields[] = $key;

            /*
            |--------------------------------------------------------------------------
            | Manual Fields Are Editable
            |--------------------------------------------------------------------------
            */

            if (array_key_exists($key, self::MANUAL_FIELDS)) {
                $fieldErrors[$key] = self::MANUAL_FIELDS[$key]
                    .' is required for the selected tracker field.';

                continue;
            }

            /*
            |--------------------------------------------------------------------------
            | ATS Fields Are Not Editable
            |--------------------------------------------------------------------------
            */

            $label = self::AUTO_FIELDS[$key]
                ?? self::OPTIONAL_FIELDS[$key]
                ?? $key;

            $fieldErrors[$key] =
                $label.' is missing in candidate profile.';
        }

        return [
            'tracker' => $tracker,

            'missing_fields' => $missingFields,

            'field_errors' => $fieldErrors,

            'can_submit' => empty($fieldErrors),
        ];
    }

    /**
     * Convert the existing cast performance_ratings array to display text.
     * Preserve its stored keys/values; do not invent rating years or scores.
     */
    protected function formatPerformanceRatings($ratings): ?string
    {
        if (! is_array($ratings)) {
            return is_scalar($ratings) && trim((string) $ratings) !== ''
                ? (string) $ratings
                : null;
        }

        $parts = [];
        $isList = array_is_list($ratings);

        foreach ($ratings as $key => $value) {
            $text = $this->formatPerformanceRatings($value);

            if ($text === null) {
                continue;
            }

            $parts[] = $isList ? $text : $key.': '.$text;
        }

        return $parts === [] ? null : implode('; ', $parts);
    }

    protected function formatCtc(
        $amount,
        ?string $currency,
        ?string $unit
    ): ?string {

        if ($amount === null || $amount === '') {
            return null;
        }

        $currency = strtoupper(trim($currency ?? ''));
        $unit = strtoupper(trim($unit ?? ''));

        $value = (float) $amount;

        // Temporary legacy CTC display normalization.
        if (
            $currency === 'INR'
            && $unit === 'LPA'
            && $value >= 100000
        ) {
            $value = $value / 100000;
        }

        return trim(implode(' ', [
            $currency,
            number_format($value, 2, '.', ''),
            $unit,
        ]));
    }

    protected function plainText($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return trim(
            html_entity_decode(
                strip_tags(
                    preg_replace(
                        '/<br\s*\/?>|<\/p>|<\/li>/i',
                        "\n",
                        (string) $value
                    )
                ),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            )
        );
    }
}
