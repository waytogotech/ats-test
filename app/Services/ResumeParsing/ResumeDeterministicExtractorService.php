<?php

namespace App\Services\ResumeParsing;

class ResumeDeterministicExtractorService
{
    public function __construct(
        private readonly ResumeFieldValidatorService $validator,
        private readonly ResumeEducationNormalizerService $educationNormalizer,
        private readonly ResumeExperienceService $experienceService
    ) {
    }

    public function extract(
        string $text,
        array $sections,
        ?string $fileName = null
    ): array {
        $mobile = $this->extractMobile($text);
        $totalExperience = $this->experienceService->total(
            $text,
            $fileName
        );
        $relevantExperience = $this->experienceService->relevant($text);

        $candidate = [
            'full_name' => $this->extractName(
                $sections['header'] ?? '',
                $text
            ),
            'email' => $this->extractEmail($text),
            'mobile_country_code' => $mobile ? '+91' : null,
            'mobile_number' => $mobile,
            'current_location' => $this->extractCurrentLocation($text),
            'notice_period' => $this->extractNoticePeriod($text),
            'gender' => $this->extractGender($text),
            'date_of_birth' => $this->extractDateOfBirth($text),
            'linkedin_profile' => $this->extractLinkedIn($text),
            'current_ctc' => null,
            'current_ctc_currency' => null,
            'current_ctc_unit' => null,
            'current_job_status' => null,
            'relocation_preference' => $this->extractRelocation($text),
        ];

        $currentCtc = $this->extractCtc($text, 'current');

        if ($currentCtc !== null) {
            $candidate['current_ctc'] = $currentCtc;
            $candidate['current_ctc_currency'] = 'INR';
            $candidate['current_ctc_unit'] = 'LPA';
        }

        $expectedCtc = $this->extractCtc($text, 'expected');

        $educationText = trim(
            ($sections['education'] ?? '') . "\n" . $text
        );

        $professional = [
            'current_job_title' => null,
            'current_company' => null,
            'total_experience_year' => $totalExperience['years'],
            'total_experience_month' => $totalExperience['months'],
            'relevant_experience_year' => $relevantExperience['years'],
            'relevant_experience_month' => $relevantExperience['months'],
            'highest_education' => $this->educationNormalizer->highest(
                $educationText
            ),
            'expected_ctc' => $expectedCtc,
            'expected_ctc_currency' => $expectedCtc !== null ? 'INR' : null,
            'expected_ctc_unit' => $expectedCtc !== null ? 'LPA' : null,
            'preferred_location' => null,
        ];

        $preferredLocations = $this->extractPreferredLocations($text);

        if ($preferredLocations !== []) {
            $professional['preferred_location'] = implode(
                ', ',
                $preferredLocations
            );
        }

        return [
            'candidate' => $candidate,
            'professional_details' => $professional,
            'summary' => $this->extractSummary($sections),
            'skills' => $this->extractSkills($sections),
            'tags' => [],
            'education' => [],
            'employment_history' => [],
            'certifications' => [],
            'preferred_locations' => $preferredLocations,
        ];
    }

    private function extractName(
        string $header,
        string $fullText
    ): ?string {
        $headerLines = preg_split('/\n/u', $header) ?: [];

        foreach (array_slice($headerLines, 0, 30) as $line) {
            if (
                preg_match(
                    '/^(?:candidate\s+name|full\s+name|name)\s*[:\-]?\s+(.+)$/i',
                    trim($line),
                    $matches
                )
            ) {
                $name = $this->validator->candidateName(
                    $matches[1]
                );

                if ($name !== null) {
                    return $name;
                }
            }
        }

        foreach (array_slice($headerLines, 0, 20) as $line) {
            $name = $this->validator->candidateName($line);

            if ($name !== null) {
                return $name;
            }
        }

        if (
            preg_match(
                '/(?:^|\n)(?:candidate\s+name|full\s+name|name)\s*[:\-]?\s+([^\n]+)/i',
                $fullText,
                $matches
            )
        ) {
            return $this->validator->candidateName(
                $matches[1]
            );
        }

        return null;
    }

    private function extractEmail(string $text): ?string
    {
        if (
            preg_match(
                '/\b[A-Z0-9][A-Z0-9._%+\-]*@[A-Z0-9](?:[A-Z0-9\-]*[A-Z0-9])?(?:\.[A-Z0-9](?:[A-Z0-9\-]*[A-Z0-9])?)+\b/i',
                $text,
                $matches
            )
        ) {
            return $this->validator->email($matches[0]);
        }

        return null;
    }

    private function extractMobile(string $text): ?string
    {
        $patterns = [
            '/(?:\+?91[\s\-]?)?[6-9]\d{9}\b/',
            '/(?:\+?91[\s\-]?)?[6-9]\d{4}[\s\-]\d{5}\b/',
            '/(?:\+?91[\s\-]?)?[6-9]\d{2}[\s\-]\d{3}[\s\-]\d{4}\b/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                $mobile = $this->validator->mobile($matches[0]);

                if ($mobile !== null) {
                    return $mobile;
                }
            }
        }

        return null;
    }

    private function extractLinkedIn(string $text): ?string
    {
        if (
            preg_match(
                '/(?:https?:\/\/)?(?:www\.)?linkedin\.com\/in\/[a-zA-Z0-9_%\-]+\/?/i',
                $text,
                $matches
            )
        ) {
            return $this->validator->linkedIn($matches[0]);
        }

        return null;
    }

    private function extractCurrentLocation(string $text): ?string
    {
        $patterns = [
            '/\bcurrent\s+location\s*[:\-]\s*([^\n|]+)/i',
            '/\blocation\s*[:\-]\s*([^\n|]+)/i',
            '/\bcurrent\s+city\s*[:\-]\s*([^\n|]+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                $location = $this->validator->location($matches[1]);

                if ($location !== null) {
                    return $location;
                }
            }
        }

        return null;
    }

    private function extractPreferredLocations(string $text): array
    {
        $patterns = [
            '/\bpreferred\s+locations?\s*[:\-]\s*([^\n]+)/i',
            '/\blocation\s+preference\s*[:\-]\s*([^\n]+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                return collect(
                    preg_split('/[,;|\/]+/', $matches[1]) ?: []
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
            }
        }

        return [];
    }

    private function extractNoticePeriod(string $text): ?string
    {
        if (
            preg_match(
                '/\bnotice\s+period\s*[:\-]?\s*([^\n]+)/i',
                $text,
                $matches
            )
        ) {
            return $this->validator->noticePeriod($matches[1]);
        }

        return null;
    }

    private function extractGender(string $text): ?string
    {
        if (
            preg_match(
                '/\bgender\s*[:\-]\s*(male|female|other)\b/i',
                $text,
                $matches
            )
        ) {
            return $this->validator->gender($matches[1]);
        }

        return null;
    }

    private function extractDateOfBirth(string $text): ?string
    {
        if (
            preg_match(
                '/\b(?:date\s+of\s+birth|dob)\s*[:\-]\s*([^\n]+)/i',
                $text,
                $matches
            )
        ) {
            $candidate = trim(
                preg_split('/[|,;]/', $matches[1])[0] ?? $matches[1]
            );

            return $this->validator->dateOfBirth($candidate);
        }

        return null;
    }

    private function extractCtc(
        string $text,
        string $type
    ): ?float {
        $label = $type === 'expected'
            ? '(?:expected\s+(?:ctc|salary|package))'
            : '(?:current\s+(?:ctc|salary|package))';

        if (
            preg_match(
                '/\b' . $label . '\s*[:\-]?\s*(?:rs\.?|inr|₹)?\s*(\d+(?:\.\d+)?)\s*(?:lpa|lakhs?|lacs?)\b/i',
                $text,
                $matches
            )
        ) {
            return $this->validator->money(
                $matches[1]
            );
        }

        return null;
    }

    private function extractRelocation(string $text): ?string
    {
        if (
            preg_match(
                '/\b(?:open|willing)\s+to\s+relocate\b/i',
                $text
            )
        ) {
            return 'Open to Relocate';
        }

        if (
            preg_match(
                '/\bnot\s+(?:open|willing)\s+to\s+relocate\b/i',
                $text
            )
        ) {
            return 'Not Open to Relocate';
        }

        return null;
    }

    private function extractSummary(array $sections): ?string
    {
        $summary = trim($sections['summary'] ?? '');

        if (
            $summary === ''
            || mb_strlen($summary) < 30
            || mb_strlen($summary) > 2500
        ) {
            return null;
        }

        return preg_replace('/\s+/u', ' ', $summary) ?? $summary;
    }

    private function extractSkills(array $sections): array
    {
        $skillsText = trim($sections['skills'] ?? '');

        if ($skillsText === '') {
            return [];
        }

        $values = preg_split(
            '/[\n,;|•▪●]+/u',
            $skillsText
        ) ?: [];

        return $this->validator->skills($values);
    }
}
