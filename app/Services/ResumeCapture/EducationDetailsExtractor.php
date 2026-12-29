<?php

namespace App\Services\ResumeCapture;

final class EducationDetailsExtractor
{
    // Canonical values use the existing ATS parser's naming.
    private const DEGREES = [
        'PhD' => 'Ph\.?\s*D\.?|Doctorate|Doctor of Philosophy',
        'M.Tech' => 'M\.?\s*Tech\.?|Master of Technology',
        'MBA' => 'M\.?B\.?A\.?|Master of Business Administration',
        'MCA' => 'M\.?C\.?A\.?|Master of Computer Applications?',
        'M.Sc' => 'M\.?\s*Sc\.?|Master of Science',
        'M.Com' => 'M\.?\s*Com\.?|Master of Commerce',
        'M.A' => 'M\.?\s*A\.?|Master of Arts',
        'LLM' => 'LLM|Master of Laws?',
        'PGDBM' => 'PGDBM|Post Graduate Diploma in Business Management',
        'PG Diploma in Banking' => 'Post Graduate Diploma in Banking',
        'PG Diploma' => 'PG Diploma|Post Graduate Diploma',
        'BBI' => 'BBI|Bachelor of Banking',
        'B.Tech' => 'B\.?\s*Tech\.?|Bachelor of Technology',
        'B.E' => 'B\.?\s*E\.?|Bachelor of Engineering',
        'BCA' => 'B\.?C\.?A\.?|Bachelor of Computer Applications?',
        'BMS' => 'BMS|Bachelor (?:of|in) Management Studies',
        'BBA' => 'BBA|Bachelor of Business Administration',
        'B.Sc' => 'B\.?\s*Sc\.?|Bachelor of Science',
        'B.Com' => 'B\.?\s*Com\.?|Bachelor of Commerce',
        'B.A' => 'B\.?\s*A\.?|Bachelor of Arts',
        'LLB' => 'LLB|Bachelor of Laws?',
        'Diploma' => 'Diploma',
        '12th' => 'H\.?S\.?C\.?|12th|XII|Higher Secondary',
        '10th' => 'S\.?S\.?C\.?|10th|X|Secondary',
    ];

    /** Read high-confidence explicit degree + institution + passing year lines. */
    public function extract(array $lines): array
    {
        $rows = [];
        foreach ($lines as $line) {
            $line = trim(preg_replace('/^[\s•●▪*–-]+/u', '', $line) ?? $line);
            foreach (self::DEGREES as $degree => $pattern) {
                if (!preg_match('~^(?:' . $pattern . ')\s+(?:from|at)\s+(.+?)\s*(?:\(\s*(?:in\s+)?((?:19|20)\d{2})\s*\)|(?:,\s*|\s+)(?:in\s+)?((?:19|20)\d{2}))\s*\.?$~iu', $line, $m)) {
                    continue;
                }
                $institution = trim($m[1], " \t,;-");
                $year = ($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '');
                if ((int) $year > (int) date('Y') || (int) $year < 1900
                    || mb_strlen($institution) < 2 || mb_strlen($institution) > 180
                    || !preg_match('/\p{L}/u', $institution)
                    || preg_match('/\b(?:worked|working|experience|designation|responsibilities|salary|pursuing|ongoing)\b/iu', $institution)
                    || substr_count($institution, '(') !== substr_count($institution, ')')) {
                    break;
                }
                $key = $degree . '|' . mb_strtolower($institution) . '|' . $year;
                $rows[$key] = ['qualification' => $degree, 'institution' => $institution, 'year' => $year];
                break;
            }
        }
        return array_values($rows);
    }

    /** Fix incomplete old rows only when an explicit row matches their degree/year. */
    public function merge(array $existing, array $captured): array
    {
        foreach ($captured as $new) {
            $matches = [];
            foreach ($existing as $index => $row) {
                if (strcasecmp((string) ($row['qualification'] ?? ''), $new['qualification']) !== 0) {
                    continue;
                }
                if ((string) ($row['year'] ?? '') === $new['year'] || empty($row['year'])) {
                    $matches[] = $index;
                }
            }

            if (count($matches) === 1) {
                $index = $matches[0];
                $oldInstitution = trim((string) ($existing[$index]['institution'] ?? ''));
                // Preserve a separately identified valid institution. Correct
                // missing, identical, or truncated names such as "Board (in".
                $oldNormalized = mb_strtolower(trim(preg_replace('/\s*\(\s*in\s*$/iu', '', $oldInstitution) ?? $oldInstitution));
                if ($oldNormalized === '' || $oldNormalized === mb_strtolower($new['institution'])) {
                    $existing[$index] = $new;
                    continue;
                }
            }

            $duplicate = false;
            foreach ($existing as $row) {
                if (strcasecmp((string) ($row['qualification'] ?? ''), $new['qualification']) === 0
                    && strcasecmp((string) ($row['institution'] ?? ''), $new['institution']) === 0
                    && (string) ($row['year'] ?? '') === $new['year']) {
                    $duplicate = true;
                    break;
                }
            }
            if (!$duplicate) {
                $existing[] = $new;
            }
        }
        return array_values($existing);
    }

    /** Rank only known canonical qualifications. Preserve an existing higher value. */
    public function highest(array $rows, ?string $existing): ?string
    {
        $order = [
            'PhD' => 0,
            'M.Tech' => 1, 'MBA' => 1, 'MCA' => 1, 'M.Sc' => 1, 'M.Com' => 1, 'M.A' => 1, 'LLM' => 1,
            'PGDBM' => 2, 'PG Diploma in Banking' => 2, 'PG Diploma' => 2,
            'BBI' => 3, 'B.Tech' => 3, 'B.E' => 3, 'BCA' => 3, 'BMS' => 3, 'BBA' => 3, 'B.Sc' => 3, 'B.Com' => 3, 'B.A' => 3, 'LLB' => 3,
            'Diploma' => 4, '12th' => 5, '10th' => 6,
        ];
        $best = $existing;
        if ($best !== null && !isset($order[$best])) {
            return $best;
        }
        foreach ($rows as $row) {
            $degree = $row['qualification'] ?? '';
            if (isset($order[$degree]) && ($best === null || $order[$degree] < $order[$best])) {
                $best = $degree;
            }
        }
        return $best;
    }
}
