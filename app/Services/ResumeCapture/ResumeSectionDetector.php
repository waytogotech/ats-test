<?php

namespace App\Services\ResumeCapture;

final class ResumeSectionDetector
{
    /**
     * Return separate work sections. Only explicit headings enable this
     * fallback; education, projects and personal details do not become jobs.
     */
    public function employmentSections(string $text): array
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $sections = [];
        $active = null;

        foreach ($lines as $line) {
            $line = trim(preg_replace('/[ \t]+/u', ' ', $line) ?? $line);
            if ($line === '') {
                continue;
            }
            $heading = trim($line, " \t:");
            if (preg_match(
                '~^(?:(?:total|overall)\s+)?(?:(?:work|professional|career|employment|job)\s+(?:experience|history|details|background)|experience)(?:\s*[:\-]?\s*\d+(?:\.\d+)?\+?\s*(?:years?|yrs?)(?:\s*(?:and\s+)?\d+\s*(?:months?|mos?))?)?$|^employment$~iu',
                $heading
            )) {
                $sections[] = [];
                $active = count($sections) - 1;
                continue;
            }

            if (preg_match(
                '~^(?:education(?:al)?(?:\s+(?:qualification[s]?|history|details|background|and training))?|academic(?:\s+(?:qualification[s]?|background|details|profile))?|academia|(?:technical|key|core|professional|soft|computer)\s+skills|skills(?:\s+summary)?|core competencies|strengths|other knowledge|computer knowledge|certifications?|courses(?:\s*(?:&|and)\s*certifications)?|training|projects?|achievements?|awards|personal(?:\s+(?:details|information|profile|particulars))?|contact(?:\s+(?:details|information|address))?|languages?(?:\s+known)?|hobbies|interests|declaration|references|career objectives?|professional summary|profile summary|summary|objective)$~iu',
                $heading
            )) {
                $active = null;
                continue;
            }

            if ($active !== null) {
                $sections[$active][] = $line;
            }
        }

        return $sections;
    }
}
