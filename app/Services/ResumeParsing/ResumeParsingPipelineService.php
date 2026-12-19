<?php

namespace App\Services\ResumeParsing;

use App\Services\ResumeAiParserService;
use Illuminate\Support\Facades\Log;
use Throwable;

class ResumeParsingPipelineService
{
    public function __construct(
        private readonly ResumeSectionDetectorService $sectionDetector,
        private readonly ResumeDeterministicExtractorService $deterministicExtractor,
        private readonly ResumeFieldValidatorService $validator,
        private readonly ResumeEducationNormalizerService $educationNormalizer,
        private readonly ResumeAiParserService $existingSmartParser
    ) {
    }

    public function parse(
        string $resumeText,
        ?string $fileName = null
    ): array {
        $sections = $this->sectionDetector->detect(
            $resumeText
        );

        $base = $this->deterministicExtractor->extract(
            $resumeText,
            $sections,
            $fileName
        );

        $fallback = [];

        /*
         * PERFORMANCE:
         * The smart/AI parser is a true fallback now. The previous implementation
         * called it for every resume, which makes a 2000-resume batch effectively
         * 2000 external parser calls even when deterministic extraction already
         * found enough data.
         */
        if ($this->shouldUseSmartFallback($base)) {
            try {
                $fallback = $this->existingSmartParser->parse(
                    $this->smartText($sections, $resumeText)
                );
            } catch (Throwable $e) {
                Log::warning(
                    'Resume smart fallback parser failed.',
                    [
                        'message' => $e->getMessage(),
                    ]
                );
            }
        }

        $merged = $this->fillMissing(
            $base,
            is_array($fallback) ? $fallback : []
        );

        return $this->validateFinal(
            $merged
        );
    }

    private function shouldUseSmartFallback(array $base): bool
    {
        $candidate = is_array($base['candidate'] ?? null)
            ? $base['candidate']
            : [];

        $professional = is_array(
            $base['professional_details'] ?? null
        )
            ? $base['professional_details']
            : [];

        // Identity is the most important reason to spend an AI fallback call.
        $identityMissing = empty($candidate['full_name'])
            || empty($candidate['email'])
            || empty($candidate['mobile_number']);

        if ($identityMissing) {
            return true;
        }

        // If deterministic parsing found useful profile data, do not call AI.
        $profileSignals = [
            $candidate['current_location'] ?? null,
            $candidate['notice_period'] ?? null,
            $candidate['date_of_birth'] ?? null,
            $professional['total_experience_year'] ?? null,
            $professional['highest_education'] ?? null,
            ! empty($base['skills']) ? true : null,
            ! empty($base['summary']) ? true : null,
        ];

        $matchedSignals = collect($profileSignals)
            ->filter(
                fn ($value) =>
                    $value !== null
                    && $value !== ''
                    && $value !== []
                    && $value !== false
            )
            ->count();

        // Only weak deterministic results use the slower smart fallback.
        return $matchedSignals < 2;
    }

    private function smartText(
        array $sections,
        string $fullText
    ): string {
        $parts = [
            "HEADER:\n" . ($sections['header'] ?? ''),
            "CONTACT:\n" . ($sections['contact'] ?? ''),
            "EXPERIENCE:\n" . ($sections['experience'] ?? ''),
            "EDUCATION:\n" . ($sections['education'] ?? ''),
            "SKILLS:\n" . ($sections['skills'] ?? ''),
            "PREFERRED LOCATION:\n" . ($sections['preferred_location'] ?? ''),
        ];

        $compact = trim(
            implode("\n\n", $parts)
        );

        return mb_strlen($compact) >= 100
            ? $compact
            : $fullText;
    }

    private function fillMissing(
        array $primary,
        array $fallback
    ): array {
        foreach ($fallback as $key => $value) {
            if (! array_key_exists($key, $primary)) {
                $primary[$key] = $value;
                continue;
            }

            if (
                is_array($primary[$key])
                && is_array($value)
            ) {
                if (
                    array_is_list($primary[$key])
                    && array_is_list($value)
                ) {
                    if ($primary[$key] === []) {
                        $primary[$key] = $value;
                    }

                    continue;
                }

                $primary[$key] = $this->fillMissing(
                    $primary[$key],
                    $value
                );

                continue;
            }

            if ($this->isMissing($primary[$key])) {
                $primary[$key] = $value;
            }
        }

        return $primary;
    }

    private function isMissing(mixed $value): bool
    {
        return $value === null
            || $value === ''
            || $value === [];
    }

    private function validateFinal(array $data): array
    {
        $candidate = is_array($data['candidate'] ?? null)
            ? $data['candidate']
            : [];

        $professional = is_array(
            $data['professional_details'] ?? null
        )
            ? $data['professional_details']
            : [];

        $candidate['full_name'] =
            $this->validator->candidateName(
                $candidate['full_name'] ?? null
            );

        $candidate['email'] =
            $this->validator->email(
                $candidate['email'] ?? null
            );

        $candidate['mobile_number'] =
            $this->validator->mobile(
                $candidate['mobile_number'] ?? null
            );

        $candidate['mobile_country_code'] =
            $candidate['mobile_number'] !== null
                ? '+91'
                : null;

        $candidate['current_location'] =
            $this->validator->location(
                $candidate['current_location'] ?? null
            );

        $candidate['notice_period'] =
            $this->validator->noticePeriod(
                $candidate['notice_period'] ?? null
            );

        $candidate['gender'] =
            $this->validator->gender(
                $candidate['gender'] ?? null
            );

        $candidate['date_of_birth'] =
            $this->validator->dateOfBirth(
                $candidate['date_of_birth'] ?? null
            );

        $candidate['linkedin_profile'] =
            $this->validator->linkedIn(
                $candidate['linkedin_profile'] ?? null
            );

        $candidate['current_ctc'] =
            $this->validator->money(
                $candidate['current_ctc'] ?? null
            );

        if ($candidate['current_ctc'] === null) {
            $candidate['current_ctc_currency'] = null;
            $candidate['current_ctc_unit'] = null;
        }

        $professional['current_job_title'] =
            $this->validator->jobTitle(
                $professional['current_job_title'] ?? null
            );

        $professional['current_company'] =
            $this->validator->companyName(
                $professional['current_company'] ?? null
            );

        $professional['total_experience_year'] =
            $this->validator->experienceYear(
                $professional['total_experience_year'] ?? null
            );

        $professional['total_experience_month'] =
            $this->validator->experienceMonth(
                $professional['total_experience_month'] ?? null
            );

        $professional['relevant_experience_year'] =
            $this->validator->experienceYear(
                $professional['relevant_experience_year'] ?? null
            );

        $professional['relevant_experience_month'] =
            $this->validator->experienceMonth(
                $professional['relevant_experience_month'] ?? null
            );

        $professional['highest_education'] =
            $this->educationNormalizer->normalize(
                $professional['highest_education'] ?? null
            );

        $professional['expected_ctc'] =
            $this->validator->money(
                $professional['expected_ctc'] ?? null
            );

        if ($professional['expected_ctc'] === null) {
            $professional['expected_ctc_currency'] = null;
            $professional['expected_ctc_unit'] = null;
        }

        $preferredLocations = collect(
            $data['preferred_locations'] ?? []
        )
            ->map(
                fn ($value) =>
                    $this->validator->location($value)
            )
            ->filter()
            ->unique(
                fn ($value) => strtolower($value)
            )
            ->values()
            ->all();

        $professional['preferred_location'] =
            $preferredLocations !== []
                ? implode(', ', $preferredLocations)
                : null;

        $employmentHistory = $this->employmentHistory(
            $data['employment_history'] ?? []
        );

        $currentEmployment = collect($employmentHistory)
            ->first(
                static fn (array $row): bool =>
                    ($row['is_current'] ?? false) === true
            );

        if (is_array($currentEmployment)) {
            $professional['current_job_title'] =
                $this->validator->jobTitle(
                    $currentEmployment['job_title'] ?? null
                );

            $professional['current_company'] =
                $this->validator->companyName(
                    $currentEmployment['company_name'] ?? null
                );
        } else {
            $professional['current_job_title'] = null;
            $professional['current_company'] = null;
        }

        $normalized = [
            'candidate' => $candidate,
            'professional_details' => $professional,
            'summary' => $this->summary(
                $data['summary'] ?? null
            ),
            'skills' => $this->validator->skills(
                $data['skills'] ?? []
            ),
            'tags' => $this->stringList(
                $data['tags'] ?? []
            ),
            'education' => is_array($data['education'] ?? null)
                ? $data['education']
                : [],
            'employment_history' => $employmentHistory,
            'certifications' => is_array(
                $data['certifications'] ?? null
            )
                ? $data['certifications']
                : [],
            'preferred_locations' => $preferredLocations,
        ];

        $normalized['accuracy_matched'] =
            $this->accuracy($normalized);

        return $normalized;
    }

    private function employmentHistory(mixed $history): array
    {
        if (! is_array($history)) {
            return [];
        }

        $result = [];

        foreach ($history as $row) {
            if (! is_array($row)) {
                continue;
            }

            $company = $this->validator->companyName(
                $row['company_name'] ?? null
            );

            $title = $this->validator->jobTitle(
                $row['job_title'] ?? null
            );

            if ($company === null || $title === null) {
                continue;
            }

            $endDate = is_scalar($row['end_date'] ?? null)
                ? trim((string) $row['end_date'])
                : null;

            $isCurrent = (bool) ($row['is_current'] ?? false);

            if (
                ! $isCurrent
                && is_string($endDate)
                && preg_match(
                    '/\b(?:present|current|till\s+date|ongoing|now)\b/i',
                    $endDate
                )
            ) {
                $isCurrent = true;
            }

            $result[] = [
                'company_name' => $company,
                'job_title' => $title,
                'start_date' => is_scalar($row['start_date'] ?? null)
                    ? trim((string) $row['start_date'])
                    : null,
                'end_date' => $endDate,
                'is_current' => $isCurrent,
                'location' => $this->validator->location(
                    $row['location'] ?? null
                ),
                'description' => is_scalar(
                    $row['description'] ?? null
                )
                    ? trim((string) $row['description'])
                    : null,
            ];
        }

        return $result;
    }

    private function summary(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim(
            preg_replace('/\s+/u', ' ', (string) $value)
            ?? (string) $value
        );

        if (
            mb_strlen($value) < 30
            || mb_strlen($value) > 2500
            || preg_match(
                '/^(?:summary|profile|objective|skills|experience|education)$/i',
                $value
            )
        ) {
            return null;
        }

        return $value;
    }

    private function stringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return collect($values)
            ->filter(
                fn ($value) =>
                    is_scalar($value)
                    && trim((string) $value) !== ''
            )
            ->map(
                fn ($value) => trim((string) $value)
            )
            ->unique(
                fn ($value) => strtolower($value)
            )
            ->values()
            ->all();
    }

    private function accuracy(array $data): int
    {
        $candidate = $data['candidate'] ?? [];
        $professional = $data['professional_details'] ?? [];

        $fields = [
            $candidate['full_name'] ?? null,
            $candidate['email'] ?? null,
            $candidate['mobile_number'] ?? null,
            $candidate['current_location'] ?? null,
            $candidate['notice_period'] ?? null,
            $candidate['gender'] ?? null,
            $candidate['date_of_birth'] ?? null,
            $candidate['linkedin_profile'] ?? null,
            $candidate['current_ctc'] ?? null,
            $professional['current_job_title'] ?? null,
            $professional['current_company'] ?? null,
            $professional['total_experience_year'] ?? null,
            $professional['highest_education'] ?? null,
            $professional['expected_ctc'] ?? null,
            ! empty($data['skills']) ? $data['skills'] : null,
            ! empty($data['employment_history'])
                ? $data['employment_history']
                : null,
            ! empty($data['preferred_locations'])
                ? $data['preferred_locations']
                : null,
        ];

        $matched = collect($fields)
            ->filter(
                fn ($value) =>
                    $value !== null
                    && $value !== ''
                    && $value !== []
                    && $value !== false
            )
            ->count();

        return count($fields) > 0
            ? (int) round(
                ($matched / count($fields)) * 100
            )
            : 0;
    }
}
