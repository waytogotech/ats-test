<?php

namespace App\Services\ResumeParsing;

class ResumeSectionDetectorService
{
    public function detect(string $text): array
    {
        $text = $this->normalizeText($text);

        $sections = [
            'header' => [],
            'contact' => [],
            'summary' => [],
            'skills' => [],
            'experience' => [],
            'education' => [],
            'certifications' => [],
            'preferred_location' => [],
            'other' => [],
        ];

        $currentSection = 'header';
        $lines = preg_split('/\n/u', $text) ?: [];

        foreach ($lines as $index => $rawLine) {
            $line = trim($rawLine);

            if ($line === '') {
                continue;
            }

            $detectedSection = $this->sectionForHeading($line);

            if ($detectedSection !== null) {
                $currentSection = $detectedSection;
                continue;
            }

            if ($currentSection === 'header' && $index > 35) {
                $currentSection = 'other';
            }

            $sections[$currentSection][] = $line;

            if (
                $currentSection === 'header'
                && $this->looksLikeContactLine($line)
            ) {
                $sections['contact'][] = $line;
            }
        }

        return collect($sections)
            ->map(fn (array $lines) => implode("\n", $lines))
            ->all();
    }

    private function sectionForHeading(string $line): ?string
    {
        $value = strtolower(
            trim(
                preg_replace('/[\s:|\-–—]+/u', ' ', $line) ?? $line
            )
        );

        $map = [
            'summary' => [
                'summary',
                'professional summary',
                'profile summary',
                'career summary',
                'executive summary',
                'profile',
                'career objective',
                'objective',
                'about me',
            ],
            'skills' => [
                'skills',
                'skill set',
                'key skills',
                'technical skills',
                'core skills',
                'professional skills',
                'functional skills',
                'competencies',
                'core competencies',
                'key competencies',
                'areas of expertise',
                'areas of capability',
                'strengths',
                'technical competencies',
            ],
            'experience' => [
                'experience',
                'work experience',
                'professional experience',
                'employment history',
                'work history',
                'career history',
                'professional background',
                'employment details',
                'professional experience details',
            ],
            'education' => [
                'education',
                'educational details',
                'education details',
                'academic details',
                'academics',
                'academic qualification',
                'educational qualification',
                'qualifications',
                'academic qualifications',
            ],
            'certifications' => [
                'certifications',
                'certification',
                'courses',
                'training',
                'trainings',
                'licenses',
            ],
            'preferred_location' => [
                'preferred location',
                'preferred locations',
                'location preference',
                'preferred work location',
            ],
            /*
            |--------------------------------------------------------------------------
            | Sections that must STOP skills/experience capture
            |--------------------------------------------------------------------------
            */
            'other' => [
                'achievement',
                'achievements',
                'awards',
                'award',
                'accomplishments',
                'projects',
                'project details',
                'responsibilities',
                'roles and responsibilities',
                'key responsibilities',
                'personal details',
                'personal information',
                'personal particulars',
                'declaration',
                'references',
                'languages',
                'language known',
                'languages known',
                'interests',
                'hobbies',
                'extra curricular activities',
            ],
        ];

        foreach ($map as $section => $headings) {
            if (in_array($value, $headings, true)) {
                return $section;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Generic Heading Boundary
        |--------------------------------------------------------------------------
        |
        | A short all-uppercase line is usually a section heading. If it isn't a
        | known skills/experience/education heading, move subsequent lines to
        | "other" so achievements/responsibilities don't leak into Skills.
        |--------------------------------------------------------------------------
        */
        if (
            mb_strlen($line) <= 55
            && preg_match('/\p{L}/u', $line)
            && mb_strtoupper($line, 'UTF-8') === $line
            && ! preg_match('/@|\d{6,}|https?:\/\//i', $line)
        ) {
            return 'other';
        }

        return null;
    }

    private function looksLikeContactLine(string $line): bool
    {
        return preg_match(
            '/@|(?:\+?91[\s\-]?)?[6-9]\d{9}|linkedin\.com\/in\//i',
            $line
        ) === 1;
    }

    private function normalizeText(string $text): string
    {
        $text = str_replace(
            ["\r\n", "\r", "\t", "\u{00A0}"],
            ["\n", "\n", ' ', ' '],
            $text
        );

        $text = preg_replace('/[ ]{2,}/u', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;

        return trim($text);
    }
}
