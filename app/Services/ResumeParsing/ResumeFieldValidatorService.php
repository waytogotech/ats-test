<?php

namespace App\Services\ResumeParsing;

use DateTimeImmutable;

class ResumeFieldValidatorService
{
    public function candidateName(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $name = trim(
            preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value
        );

        $name = preg_replace(
            '/^(?:candidate\s+name|full\s+name|name)\s*[:\-]?\s*/i',
            '',
            $name
        ) ?? $name;

        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 70) {
            return null;
        }

        $lower = strtolower($name);

        if (
            str_contains($name, '@')
            || preg_match('/https?:\/\/|www\.|linkedin/i', $name)
            || preg_match('/\d/u', $name)
            || str_contains($name, '|')
            || str_contains($name, ':')
            || str_contains($lower, 'camscanner')
            || str_contains($lower, 'scanned with')
            || str_contains($lower, 'scanned by')
        ) {
            return null;
        }

        if (
            preg_match(
                '/\b(?:resume|curriculum\s+vitae|cv|summary|profile|objective|information|details|capability|capabilities|competency|competencies|expertise|skill|skills|strength|strengths|highlights?|education|educational|academic|qualification|experience|employment|career|professional|project|projects|certification|certifications|responsibility|responsibilities|preferred|preference|relocation|location|management|business|development|operations|manager|developer|engineer|analyst|executive|officer|consultant|specialist|associate|director|lead|architect|administrator|coordinator|representative|recruiter|sales|marketing|finance|banking|accountant|relationship|portfolio|support|service)\b/i',
                $name
            )
        ) {
            return null;
        }

        if (
            preg_match(
                '/\b(?:bank|limited|ltd|pvt|private|company|corporation|corp|technologies|technology|solutions|services|industries|enterprise|enterprises|consulting|consultancy|infotech|software|systems|group|insurance|university|college|institute)\b/i',
                $name
            )
        ) {
            return null;
        }

        if (
            ! preg_match(
                "/^[\\p{L}][\\p{L}.'-]*(?:\\s+[\\p{L}][\\p{L}.'-]*){1,4}$/u",
                $name
            )
        ) {
            return null;
        }

        $words = preg_split('/\s+/u', $name) ?: [];

        if (count($words) < 2 || count($words) > 5) {
            return null;
        }

        return mb_convert_case(
            $name,
            MB_CASE_TITLE,
            'UTF-8'
        );
    }

    public function email(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $email = strtolower(trim((string) $value));

        /*
        |--------------------------------------------------------------------------
        | Resume Extraction Noise
        |--------------------------------------------------------------------------
        |
        | OCR/PDF extraction sometimes prefixes the local-part with '-' or other
        | punctuation from a bullet/column separator. Keep only an email that
        | starts with an alphanumeric character.
        |--------------------------------------------------------------------------
        */
        $email = preg_replace(
            '/^[^a-z0-9]+/i',
            '',
            $email
        ) ?? $email;

        if (
            $email === ''
            || ! preg_match('/^[a-z0-9]/i', $email)
            || ! filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            return null;
        }

        [$local, $domain] = array_pad(
            explode('@', $email, 2),
            2,
            null
        );

        if (
            ! is_string($local)
            || ! is_string($domain)
            || $local === ''
            || $domain === ''
            || str_starts_with($local, '.')
            || str_ends_with($local, '.')
            || str_contains($local, '..')
        ) {
            return null;
        }

        return $email;
    }

    public function mobile(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', (string) $value);

        if (! is_string($digits) || $digits === '') {
            return null;
        }

        if (
            strlen($digits) === 12
            && str_starts_with($digits, '91')
        ) {
            $digits = substr($digits, 2);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits)
            ? $digits
            : null;
    }

    public function location(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $location = trim(
            preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value
        );

        $location = trim($location, " \t\n\r\0\x0B,;|:-");

        if (
            $location === ''
            || mb_strlen($location) > 100
            || str_contains($location, '@')
            || preg_match('/https?:\/\/|www\./i', $location)
        ) {
            return null;
        }

        $words = preg_split('/\s+/u', $location) ?: [];

        if (count($words) > 6) {
            return null;
        }

        if (
            preg_match(
                '/\b(?:summary|objective|profile|experience|skills|education|degree|diploma|university|college|institute|school|manager|developer|engineer|business|sales|marketing|finance|phone|mobile|email|resume|responsibilities)\b/i',
                $location
            )
        ) {
            return null;
        }

        return preg_match(
            "/^[\\p{L}0-9][\\p{L}0-9\\s,.'()\\/\\-&]*$/u",
            $location
        )
            ? $location
            : null;
    }

    public function noticePeriod(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        if (preg_match('/\bimmediate(?:ly)?\b/i', $value)) {
            return 'Immediate';
        }

        if (
            preg_match(
                '/\b(\d{1,3})\s*(days?|weeks?|months?)\b/i',
                $value,
                $matches
            )
        ) {
            $number = (int) $matches[1];

            if ($number > 0 && $number <= 365) {
                return $number . ' ' . ucfirst(strtolower($matches[2]));
            }
        }

        return null;
    }

    public function gender(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        return match (strtolower(trim((string) $value))) {
            'male' => 'Male',
            'female' => 'Female',
            'other' => 'Other',
            default => null,
        };
    }

    public function dateOfBirth(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        try {
            $date = new DateTimeImmutable($value);
            $year = (int) $date->format('Y');
            $currentYear = (int) date('Y');

            if ($year < 1940 || $year > ($currentYear - 15)) {
                return null;
            }

            return $date->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    public function linkedIn(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);
        $value = rtrim($value, ".,;|)");

        if (
            ! preg_match(
                '/^(?:https?:\/\/)?(?:www\.)?linkedin\.com\/in\/[a-zA-Z0-9_%\-]+\/?$/i',
                $value
            )
        ) {
            return null;
        }

        return str_starts_with(strtolower($value), 'http')
            ? $value
            : 'https://' . $value;
    }

    public function money(mixed $value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $amount = (float) $value;

        return $amount > 0 && $amount <= 100000000
            ? $amount
            : null;
    }

    public function jobTitle(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim(
            preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value
        );

        $value = trim($value, " \t\n\r\0\x0B|,;:-");

        if (
            $value === ''
            || mb_strlen($value) > 120
            || str_contains($value, '@')
            || preg_match('/https?:\/\/|www\./i', $value)
            || preg_match('/^[•*▪●]/u', $value)
            || preg_match('/^\d+(?:st|nd|rd|th)?$/i', $value)
            || preg_match('/^[\d\s\-\/.]+$/', $value)
            || preg_match('/\b(?:summary|objective|education|university|college|school|degree|diploma|address|location|mobile|email|phone|dob|date of birth|certification|achievement|award)\b/i', $value)
        ) {
            return null;
        }

        $words = preg_split('/\s+/u', $value) ?: [];

        if (count($words) > 12) {
            return null;
        }

        return preg_match('/\p{L}/u', $value)
            ? $value
            : null;
    }

    public function companyName(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim(
            preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value
        );

        $value = trim($value, " \t\n\r\0\x0B|,;:-");

        if (
            $value === ''
            || mb_strlen($value) > 150
            || str_contains($value, '@')
            || preg_match('/https?:\/\/|www\./i', $value)
            || preg_match('/^[•*▪●]/u', $value)
            || preg_match('/^\d+(?:st|nd|rd|th)?$/i', $value)
            || preg_match('/^[\d\s\-\/.]+$/', $value)
            || preg_match('/\b(?:summary|objective|education|skills|degree|diploma|mobile|email|phone|dob|achievement|award)\b/i', $value)
        ) {
            return null;
        }

        /*
        |--------------------------------------------------------------------------
        | Designation Accidentally Parsed As Company
        |--------------------------------------------------------------------------
        |
        | If a short value is dominated by designation words and has no common
        | organization signal, treat it as ambiguous instead of saving it.
        |--------------------------------------------------------------------------
        */
        $hasDesignationSignal = preg_match(
            '/\b(?:manager|executive|officer|engineer|developer|analyst|consultant|specialist|associate|director|lead|head|president|recruiter|coordinator|administrator|sales|marketing|relationship)\b/i',
            $value
        ) === 1;

        $hasOrganizationSignal = preg_match(
            '/\b(?:bank|limited|ltd|pvt|private|company|corp|corporation|technologies|technology|solutions|services|industries|enterprise|group|insurance|finance|financial|consulting|consultancy|infotech|software|systems)\b/i',
            $value
        ) === 1;

        if ($hasDesignationSignal && ! $hasOrganizationSignal) {
            return null;
        }

        $words = preg_split('/\s+/u', $value) ?: [];

        if (count($words) > 16) {
            return null;
        }

        return preg_match('/\p{L}/u', $value)
            ? $value
            : null;
    }

    public function experienceYear(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $value = (int) $value;

        return $value >= 0 && $value <= 60
            ? $value
            : null;
    }

    public function experienceMonth(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $value = (int) $value;

        return $value >= 0 && $value <= 11
            ? $value
            : null;
    }

    public function skills(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return collect($values)
            ->filter(fn ($value) => is_scalar($value))
            ->map(function ($value): string {
                $value = trim((string) $value);

                $value = preg_replace(
                    '/^[\s•*▪●■◆►➢✓✔\x{F0B7}\x{2022}\x{25AA}.\-:]+/u',
                    '',
                    $value
                ) ?? $value;

                return trim($value);
            })
            ->filter(function (string $value): bool {
                if (
                    $value === ''
                    || mb_strlen($value) > 70
                    || str_contains($value, '@')
                    || preg_match('/https?:\/\/|www\.|linkedin/i', $value)
                    || preg_match('/(?:\+?91[\s\-]?)?[6-9]\d{9}/', $value)
                    || preg_match('/\b\d{4}\b/', $value)
                    || preg_match('/\b\d+%|\b\d+\+\s*(?:calls?|inquiries|customers?|cases?)\b/i', $value)
                ) {
                    return false;
                }

                $words = preg_split('/\s+/u', $value) ?: [];

                if (count($words) > 7) {
                    return false;
                }

                /*
                |--------------------------------------------------------------------------
                | Reject Resume Content, Achievements and Responsibilities
                |--------------------------------------------------------------------------
                */
                if (
                    preg_match(
                        '/\b(?:'
                        . 'phone|mobile|email|name|address|resume|profile'
                        . '|summary|objective|experience|education'
                        . '|achievement|achievements|award|awards|contest|trophy'
                        . '|quarter|resulting|averaging|ensuring|identifying'
                        . '|managed|manage|assisted|assist|collaborated|collaborate'
                        . '|developed|develop|delivered|generated|generate'
                        . '|resolved|resolving|worked|working|handled|handling'
                        . '|responsible|responsibility|responsibilities'
                        . '|customer|customers|inquiries|opportunities'
                        . '|training|reports|metrics'
                        . ')\b/i',
                        $value
                    )
                ) {
                    return false;
                }

                /*
                |--------------------------------------------------------------------------
                | Avoid candidate/company names accidentally becoming skills
                |--------------------------------------------------------------------------
                */
                if (
                    preg_match(
                        '/\b(?:bank|limited|ltd|pvt|private|company|university|college|institute)\b/i',
                        $value
                    )
                ) {
                    return false;
                }

                if (
                    preg_match('/^[A-Z][a-z]+(?:\s+[A-Z][a-z]+){1,3}$/u', $value)
                    && ! preg_match(
                        '/\b(?:management|support|sales|marketing|finance|leadership|office|crm|sap|operations|technical|service|portfolio|relationship|troubleshooting|documentation)\b/i',
                        $value
                    )
                ) {
                    return false;
                }

                return preg_match('/\p{L}/u', $value) === 1;
            })
            ->map(function (string $value): string {
                return preg_replace('/\s+/u', ' ', $value) ?? $value;
            })
            ->unique(fn ($value) => strtolower($value))
            ->values()
            ->all();
    }
}
