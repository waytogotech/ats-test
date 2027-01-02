<?php

namespace App\Services\ResumeCapture;

/**
 * Additional values for the single-resume candidate add form.
 *
 * This adapts the parsed result only at the HTTP endpoint. It does not change
 * ResumeParserService, bulk import, candidate creation, or database values.
 */
final class CandidateResumeFormMapper
{
    public function map(array $parsedData): array
    {
        $candidate = $parsedData['candidate'] ?? null;
        $professional = $parsedData['professional_details'] ?? null;
        if (!is_array($candidate) || !is_array($professional)) {
            return $parsedData;
        }

        // Normalize source to the actual candidate form dropdown labels.
        // Explicit recognized sources take precedence over filename hints.
        $candidate['source'] = $this->normalizeSource($candidate['source'] ?? null)
            ?? $this->normalizeSource($parsedData['source'] ?? null);

        if ($candidate['source'] === null) {
            $fileName = $parsedData['resume']['file_name'] ?? '';
            if (is_string($fileName)) {
                $isLinkedIn = stripos($fileName, 'linkedin') !== false;
                $isJobBoard = stripos($fileName, 'naukri') !== false
                    || stripos($fileName, 'naukari') !== false
                    || preg_match('~(?:^|[^a-z0-9])(?:shine|foundit)(?:[^a-z0-9]|$)~i', $fileName) === 1;

                // Ambiguous or unknown origins remain unselected.
                if ($isLinkedIn && !$isJobBoard) {
                    $candidate['source'] = 'LinkedIn';
                } elseif ($isJobBoard && !$isLinkedIn) {
                    $candidate['source'] = 'Job Board';
                }
            }
        }
        // Resume-upload status is active or inactive (lowercase).
        // Default new CVs to active unless explicitly inactive.
        $candidate['status'] = $this->normalizeStatus($candidate['status'] ?? null)
            ?? $this->normalizeStatus($parsedData['status'] ?? null)
            ?? 'active';

        // Parser's "Employed" is semantically equivalent to the extension's
        // "Currently Working". Preserve the underlying parsed status.
        $jobStatus = $candidate['current_job_status'] ?? null;
        if (!array_key_exists('current_job_status_raw', $candidate)) {
            $candidate['current_job_status_raw'] = $jobStatus;
        }
        if (is_string($jobStatus) && in_array(mb_strtolower(trim($jobStatus)), ['employed', 'currently working'], true)) {
            $candidate['current_job_status'] = 'Currently Working';
        }

        // Use the positive relocation label seen in the supplied extension;
        // do not reinterpret missing or unverified negative/other values.
        $relocation = $candidate['relocation_preference'] ?? null;
        if (is_string($relocation) && strcasecmp(trim($relocation), 'Open to Relocate') === 0) {
            $candidate['relocation_preference'] = 'Open to relocate';
        }

        // Use the fetched summary itself for both note and notes.
        // Preserve the full original summary and every existing response key.
        // The candidate form permits a maximum of 500 characters.
        $notes = null;
        foreach ([
            $parsedData['summary'] ?? null,
            $candidate['notes'] ?? null,
            $parsedData['notes'] ?? null,
            $candidate['note'] ?? null,
            $parsedData['note'] ?? null,
        ] as $value) {
            if (is_string($value) && trim($value) !== '') {
                $notes = mb_substr($value, 0, 500, 'UTF-8');
                break;
            }
        }
        $candidate['notes'] = $notes;
        $candidate['note'] = $notes;
        $parsedData['notes'] = $notes;
        $parsedData['note'] = $notes;

        // Preserve the existing top-level preferred_locations array. Provide
        // the candidate form's singular text field only from explicit values.
        if (!isset($professional['preferred_location']) || $professional['preferred_location'] === '') {
            $locations = $parsedData['preferred_locations'] ?? [];
            $locations = is_array($locations) ? $locations : [];
            $locations = array_values(array_unique(array_filter(
                array_map(static fn ($value): string => is_string($value) ? trim($value) : '', $locations),
                static fn (string $value): bool => $value !== ''
            )));
            $professional['preferred_location'] = $locations ? implode(', ', $locations) : null;
        }

        // Also provide numeric decimal aliases used by the extension's save
        // payload. Retain the years/months fields and never convert null to 0.
        foreach (['total_experience', 'relevant_experience'] as $field) {
            if (!isset($professional[$field])) {
                $professional[$field] = $this->decimalExperience(
                    $professional[$field . '_year'] ?? null,
                    $professional[$field . '_month'] ?? null
                );
            }
        }

        // Explicitly keep unavailable fields null; never infer DOB/gender,
        // CTC, desired location or relevant-role experience from another CV.
        foreach (['gender', 'date_of_birth', 'current_job_status', 'notice_period', 'relocation_preference',
            'current_ctc', 'current_ctc_currency', 'current_ctc_unit'] as $field) {
            $candidate[$field] ??= null;
        }
        foreach (['relevant_experience_year', 'relevant_experience_month',
            'expected_ctc', 'expected_ctc_currency', 'expected_ctc_unit'] as $field) {
            $professional[$field] ??= null;
        }

        $parsedData['candidate'] = $candidate;
        $parsedData['professional_details'] = $professional;

        // Compatibility aliases using the exact Angular form control names
        // and option values. Keep the existing nested fields and API envelope.
        $parsedData['source'] = $candidate['source'];
        $parsedData['status'] = $candidate['status'];

        return $parsedData;
    }

    private function normalizeSource(mixed $source): ?string
    {
        $source = is_string($source) ? strtolower(trim($source)) : '';

        return match ($source) {
            'linkedin', 'linked in' => 'LinkedIn',
            'referral' => 'Referral',
            'job board', 'job_board', 'naukri', 'naukari', 'shine', 'foundit' => 'Job Board',
            'agency' => 'Agency',
            'career site', 'career_site' => 'Career Site',
            default => null,
        };
    }

    private function normalizeStatus(mixed $status): ?string
    {
        $status = is_string($status) ? strtolower(trim($status)) : '';

        return in_array($status, ['active', 'inactive'], true) ? $status : null;
    }

    private function decimalExperience(mixed $years, mixed $months): ?float
    {
        if ($years === null && $months === null) {
            return null;
        }
        // Years/months must be nonnegative integers; do not silently invent
        // missing components or reinterpret a malformed experience value.
        if ($years === null || $months === null
            || filter_var($years, FILTER_VALIDATE_INT) === false
            || filter_var($months, FILTER_VALIDATE_INT) === false
            || (int) $years < 0 || (int) $months < 0 || (int) $months > 11) {
            return null;
        }
        return round((int) $years + ((int) $months / 12), 2);
    }
}
