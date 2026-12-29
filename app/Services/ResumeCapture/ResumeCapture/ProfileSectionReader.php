<?php

namespace App\Services\ResumeCapture;

/**
 * Read complete headings or explicitly labelled inline headings.
 * Never match a heading occurring in the middle of a sentence.
 */
final class ProfileSectionReader
{
    public function sections(string $text): array
    {
        $groups = [
            'summary' => 'professional summary|profile summary|career summary|executive summary|summary|about me|personal profile|profile',
            'objective' => 'career objectives?|objectives?',
            'education' => 'education(?:al)?(?: qualifications?| details| history| background| and training)?|academic(?: qualifications?| details| background| profile| history)?|academia',
            'skills' => '(?:key|core|technical|professional|functional|soft|computer|software) skills|skills(?: summary| and competencies)?|core competencies|areas of expertise|technical expertise|tools (?:and|&) technologies',
            'work' => '(?:(?:total|overall) )?(?:(?:work|professional|career|employment|job) (?:experience|history|details|background)|experience|employment)(?:\s*[:\-]?\s*\d+(?:\.\d+)?\+?\s*(?:years?|yrs?)(?:\s*(?:and\s+)?\d+\s*(?:months?|mos?))?)?',
            'other' => 'other knowledge|computer knowledge|strengths|certifications?|professional certifications?|courses(?: (?:and|&) certifications)?|certificates?|training|projects?|achievements?|awards(?: and recognition)?|personal details|personal information|personal particulars|communication (?:and|&) personal details|contact(?: information| details| address)?|address|languages?(?: known| knowledge)?|hobbies(?: (?:and|&) interests)?|interests|other interests|references|declaration|passport details|salary details|compensation details|remuneration',
        ];

        $active = null;
        $sections = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $raw) {
            $line = trim(preg_replace('/[ \t]+/u', ' ', $raw) ?? $raw);
            if ($line === '') {
                continue;
            }

            $matched = false;
            foreach ($groups as $kind => $pattern) {
                // A colon may introduce a same-line section value.
                if (!preg_match('~^(?:' . $pattern . ')(?:\s*:\s*(.*)|\s*)$~iu', $line, $match)) {
                    continue;
                }
                $active = $kind;
                $sections[$kind] ??= [];
                if (trim($match[1] ?? '') !== '') {
                    $sections[$kind][] = trim($match[1]);
                }
                $matched = true;
                break;
            }
            if (!$matched && $active !== null) {
                $sections[$active][] = $line;
            }
        }
        return $sections;
    }

    /** Explicit one-line field values, including a labelled field on its own line. */
    public function labelValues(string $text, string $label): array
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $values = [];
        foreach ($lines as $index => $line) {
            // A vertical bar can delimit independently labelled fields.
            foreach (explode('|', $line) as $part) {
                if (!preg_match('~^\s*(?:[•●▪*]\s*)?(?:' . $label . ')\s*[:=\-]\s*(.*?)\s*$~iu', $part, $m)) {
                    continue;
                }
                $value = trim($m[1]);
                if ($value === '' && count(explode('|', $line)) === 1) {
                    $value = trim($lines[$index + 1] ?? '');
                    // Do not take the next independently labelled field.
                    if (preg_match('/^[\p{L}][\p{L} .\/&_-]{1,50}\s*[:=]/u', $value)) {
                        $value = '';
                    }
                }
                if ($value !== '' && mb_strlen($value) <= 400) {
                    $values[mb_strtolower($value)] = $value;
                }
            }
        }
        return array_values($values);
    }
}
