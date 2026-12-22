<?php

namespace App\Services\Approval;

use App\Models\Candidates\CandidatePipelineMapping;
use Illuminate\Validation\ValidationException;

class BulkEmailApprovalTrackerService
{
    public const AUTO_FIELDS = [
        'full_name' => 'Candidate Name',
        'current_company' => 'Current Company',
        'current_job_title' => 'Current Designation',
        'total_experience' => 'Total Experience',
        'relevant_experience' => 'Relevant Experience',
        'current_ctc' => 'Current CTC',
        'expected_ctc' => 'Expected CTC',
        'notice_period' => 'Notice Period',
        'current_location' => 'Current Location',
        'preferred_location' => 'Preferred Location',
        'highest_education' => 'Highest Education',
        'skills' => 'Skills',
    ];

    public const OPTIONAL_FIELDS = [
        'email' => 'Email',
        'mobile_number' => 'Mobile Number',
        'gender' => 'Gender',
        'date_of_birth' => 'Date of Birth',
    ];

    public const MANUAL_FIELDS = [
        'reason_for_job_change' => 'Reason for Job Change',
        'last_3_years_rating' => 'Last 3 Years Rating',
        'interview_availability' => 'Interview Availability',
        'recruiter_remarks' => 'Recruiter Remarks',
    ];

    public function fieldMaster(): array
    {
        $fields = [];

        foreach (self::AUTO_FIELDS as $key => $label) {
            $fields[] = [
                'key' => $key,
                'label' => $label,
                'source' => 'database',
                'is_checked' => true,
                'is_required' => $key === 'full_name',
                'is_editable' => false,
            ];
        }

        foreach (self::OPTIONAL_FIELDS as $key => $label) {
            $fields[] = [
                'key' => $key,
                'label' => $label,
                'source' => 'database',
                'is_checked' => false,
                'is_required' => false,
                'is_editable' => false,
            ];
        }

        foreach (self::MANUAL_FIELDS as $key => $label) {
            $fields[] = [
                'key' => $key,
                'label' => $label,
                'source' => 'manual',
                'is_checked' => false,
                'is_required' => false,
                'is_editable' => true,
            ];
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
            . ($years === 1 ? ' Year' : ' Years');
    }

    if ($months > 0) {
        $parts[] = $months
            . ($months === 1 ? ' Month' : ' Months');
    }

    return empty($parts)
        ? '0 Years'
        : implode(' ', $parts);
}

    public function buildCandidateSnapshot(
        CandidatePipelineMapping $mapping,
        array $selectedFields,
        array $manualValues = []
    ): array {

        if ($mapping->candidate_source !== 'ats_candidate') {
            throw ValidationException::withMessages([
                'candidate_source' =>
                    'Tracker is not configured for this candidate source.',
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

            'mobile_number' => trim(
                ($candidate->mobile_country_code ?? '')
                .' '.
                ($candidate->mobile_number ?? '')
            ),

            'gender' => $candidate->gender,

            'date_of_birth' => $candidate->date_of_birth
                ?->format('d M Y'),
        ];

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