<?php

namespace App\Services\ResumeParsing;

class ResumeExperienceService
{
    public function total(string $text, ?string $fileName = null): array
    {
        $patterns = [
            '/\b(?:total\s+)?experience\s*[:\-]?\s*(\d{1,2})\s*(?:years?|yrs?|y)\s*(?:(\d{1,2})\s*(?:months?|mos?|m))?/i',
            '/\bexperience\s*[:\-]?\s*(\d{1,2})\s*[yY]\s*[_\-\s]?\s*(\d{1,2})\s*[mM]\b/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                return $this->validated(
                    (int) ($matches[1] ?? 0),
                    (int) ($matches[2] ?? 0)
                );
            }
        }

        if (is_string($fileName) && $fileName !== '') {
            if (
                preg_match(
                    '/(?:\[|\b)(\d{1,2})\s*(?:y|yr|yrs|years)[_\-\s]*(\d{1,2})\s*(?:m|mo|mos|months?)(?:\]|\b)/i',
                    $fileName,
                    $matches
                )
            ) {
                return $this->validated(
                    (int) $matches[1],
                    (int) $matches[2]
                );
            }
        }

        return [
            'years' => null,
            'months' => null,
        ];
    }

    public function relevant(string $text): array
    {
        if (
            preg_match(
                '/\brelevant\s+experience\s*[:\-]?\s*(\d{1,2})\s*(?:years?|yrs?|y)\s*(?:(\d{1,2})\s*(?:months?|mos?|m))?/i',
                $text,
                $matches
            )
        ) {
            return $this->validated(
                (int) ($matches[1] ?? 0),
                (int) ($matches[2] ?? 0)
            );
        }

        return [
            'years' => null,
            'months' => null,
        ];
    }

    private function validated(int $years, int $months): array
    {
        if (
            $years < 0
            || $years > 60
            || $months < 0
            || $months > 11
        ) {
            return [
                'years' => null,
                'months' => null,
            ];
        }

        return [
            'years' => $years,
            'months' => $months,
        ];
    }
}
