<?php

namespace App\Services\ResumeCapture;

/**
 * Phase 2: add precise evidence to the existing structured ATS response.
 * Never changes the endpoint, storage path, employment rows or response schema.
 */
final class ResumeProfileEnricher
{
    public function enrich(string $text, array $data): array
    {
        $reader = new ProfileSectionReader();
        $sections = $reader->sections($text);
        $education = new EducationDetailsExtractor();
        $captured = $education->extract($sections['education'] ?? []);
        if ($captured !== []) {
            $data['education'] = $education->merge($data['education'], $captured);
            $data['professional_details']['highest_education'] = $education->highest(
                $data['education'],
                $data['professional_details']['highest_education']
            );
        }

        $data['skills'] = (new ProfileSkillSupplement())->enrich(
            $data['skills'], $data['employment_history'], $sections['skills'] ?? []
        );

        $data['certifications'] = (new CertificationDetailsExtractor())->enrich($data['certifications']);

        $fields = new ProfileFieldsExtractor($reader);
        foreach (['current' => 'candidate', 'expected' => 'professional_details'] as $type => $group) {
            $salary = $fields->salary($text, $type);
            if ($salary !== null) {
                $data[$group][$type . '_ctc'] = $salary['amount'];
                $data[$group][$type . '_ctc_currency'] = $salary['currency'];
                $data[$group][$type . '_ctc_unit'] = $salary['unit'];
            }
        }

        $notice = $fields->noticePeriod($text);
        if ($notice !== null) {
            $data['candidate']['notice_period'] = $notice;
        }
        $location = $fields->currentLocation($text);
        if ($location !== null) {
            $data['candidate']['current_location'] = $location;
        }
        $dob = $fields->birthDate($text);
        if ($dob !== null && ($data['candidate']['date_of_birth'] ?? null) === null) {
            $data['candidate']['date_of_birth'] = $dob;
        }
        $preferred = $fields->preferredLocations($text);
        if ($preferred !== [] && empty($data['preferred_locations'])) {
            $data['preferred_locations'] = $preferred;
        }

        // Only fields already supported by parse()'s existing defaults.
        foreach ([
            'reason_for_job_change' => 'reason for (?:job change|change|leaving)|reason of job change',
            'other_benefits' => 'other benefits|additional benefits',
        ] as $key => $label) {
            $value = $fields->explicitText($text, $label);
            if ($value !== null && empty($data['professional_details'][$key])) {
                $data['professional_details'][$key] = $value;
            }
        }

        // Do not invent variable_pay units, compensation-benefit master IDs,
        // or the unknown structure of the performance_ratings form field.
        $summary = $this->boundedSummary($sections);
        if ($summary !== null) {
            $data['summary'] = $summary;
        }

        return $data;
    }

    private function boundedSummary(array $sections): ?string
    {
        foreach (['summary', 'objective'] as $kind) {
            $lines = [];
            foreach ($sections[$kind] ?? [] as $line) {
                $line = trim(preg_replace('/^[\s•●▪*–-]+/u', '', $line) ?? $line);
                // Stop when a contact, job or personal label starts.
                if (preg_match('/^(?:email|e-mail|phone|mobile|contact|date of birth|d\.?o\.?b\.?|sex|gender|marital status|designation|job profile|job responsibilities|current ctc|expected ctc|notice period|current location|preferred locations?)\s*[:=\-]/iu', $line)
                    || preg_match('/\b(?:from|since)\s+(?:\d{1,2}[\s\/.\-]+)?(?:[A-Za-z]{3,9}[\s\/.\-]+)?(?:19|20)\d{2}\s+(?:to|until)\s+/iu', $line)) {
                    break;
                }
                if ($line !== '' && !preg_match('/@|https?:\/\/|\b\d{10,}\b/u', $line)) {
                    $lines[] = $line;
                }
            }
            $value = trim(preg_replace('/\s+/u', ' ', implode(' ', $lines)) ?? '');
            if (mb_strlen($value) >= 30 && mb_strlen($value) <= 2500) {
                return $value;
            }
        }
        return null;
    }
}
