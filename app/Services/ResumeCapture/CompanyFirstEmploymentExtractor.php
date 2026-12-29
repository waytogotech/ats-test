<?php

namespace App\Services\ResumeCapture;

use DateTimeImmutable;

/**
 * Recognises a complete, explicit company-first work section, e.g.
 * Company Ltd. | City, Country
 * Deputy Manager - Digital Wealth (Grade M6) (Oct 2025 - Present)
 *
 * Hyphens and parentheses within the role are preserved. A partial/mixed
 * section is not strong enough to override the existing parser.
 */
final class CompanyFirstEmploymentExtractor
{
    private const MONTH = '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)';
    private const DATE = '(?:\d{1,2}[/.\-]\d{1,2}[/.\-](?:19|20)\d{2}|\d{1,2}[/.\-](?:19|20)\d{2}|(?:\d{1,2}\s+)?' . self::MONTH . '\s+(?:19|20)\d{2})';
    private const PRESENT = '(?:Present|Current|Currently|Till\s+Date|Ongoing|Now)';

    public function extract(string $text): array
    {
        $sections = array_values(array_filter((new ResumeSectionDetector())->employmentSections($text)));
        if (count($sections) !== 1) {
            return [];
        }

        $lines = $sections[0];
        $anchors = [];
        $consumed = [];
        foreach ($lines as $i => $line) {
            if (isset($consumed[$i])) {
                continue;
            }

            $employer = $this->employer($line);
            if ($employer === null) {
                continue;
            }

            $role = $this->roleAfter($lines, $i + 1);
            if ($role === null) {
                // A company/location-like heading without a complete adjacent
                // title/date block means the section layout is ambiguous.
                return [];
            }

            $anchors[] = $employer + $role + ['index' => $i];
            for ($j = $i; $j <= $role['last_index']; $j++) {
                $consumed[$j] = true;
            }
        }

        if ($anchors === [] || $anchors[0]['index'] !== 0) {
            return [];
        }

        // Do not silently swallow another dated role in a mixed-format CV.
        $range = $this->rangePattern();
        foreach ($lines as $i => $line) {
            if (!isset($consumed[$i]) && !$this->bullet($line)
                && preg_match('~' . $range . '~iu', $line)) {
                return [];
            }
        }

        $rows = [];
        $seen = [];
        foreach ($anchors as $i => $anchor) {
            $next = $anchors[$i + 1]['index'] ?? count($lines);
            $description = [];
            for ($j = $anchor['last_index'] + 1; $j < $next; $j++) {
                $line = trim($lines[$j]);
                // A separate section or contact information is not a duty.
                if (preg_match('/^(?:key achievements?|awards?|certifications?|education|personal details|references|skills|languages)\s*:?$/iu', $line)
                    || preg_match('/(?:@|https?:\/\/)/iu', $line)) {
                    break;
                }
                $line = trim(preg_replace('/^[\x{F000}-\x{F8FF}•●▪*–—-]+\s*/u', '', $line) ?? $line);
                if ($line !== '') {
                    $description[] = $line;
                }
            }

            $key = mb_strtolower($anchor['company_name'] . '|' . $anchor['job_title'])
                . '|' . $anchor['start_key'] . '|' . $anchor['end_key'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rows[] = [
                'company_name' => $anchor['company_name'],
                'job_title' => $anchor['job_title'],
                'start_date' => $anchor['start_date'],
                'end_date' => $anchor['end_date'],
                'is_current' => $anchor['is_current'],
                'location' => $anchor['location'],
                'description' => $description ? mb_substr(implode(' ', $description), 0, 4000) : null,
            ];
        }

        // Multiple simultaneous current jobs may be valid, but picking one as
        // current without explicit priority would be ambiguous in this ATS.
        $currentCount = count(array_filter($rows, static fn (array $r): bool => $r['is_current']));
        if ($currentCount > 1) {
            return [];
        }
        usort($rows, function (array $a, array $b): int {
            return ((int) $b['is_current'] <=> (int) $a['is_current'])
                ?: strcmp($this->dateKey($b['start_date']) ?? '', $this->dateKey($a['start_date']) ?? '');
        });
        return $rows;
    }

    /**
     * Prefer the explicit complete layout only when it retains every dated
     * old record, with a one-to-one match by date range. Do not discard an
     * unmatched legacy job or merge a mislabeled duplicate into the new rows.
     */
    public function preferOver(array $captured, array $existing): bool
    {
        if ($captured === [] || count($captured) < count($existing)) {
            return false;
        }
        $used = [];
        foreach ($existing as $old) {
            $start = $this->dateKey((string) ($old['start_date'] ?? ''));
            $end = $this->dateKey((string) ($old['end_date'] ?? ''));
            if ($start === null || $end === null) {
                return false;
            }
            $matched = false;
            foreach ($captured as $i => $new) {
                if (!isset($used[$i]) && $start === $this->dateKey($new['start_date'])
                    && $end === $this->dateKey($new['end_date'])) {
                    $used[$i] = true;
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return false;
            }
        }
        return true;
    }

    private function employer(string $line): ?array
    {
        if ($this->bullet($line) || mb_strlen($line) > 210 || str_contains($line, '@')
            || preg_match('/\b(?:19|20)\d{2}\b|^(?:designation|role|job profile|responsibilities|managed|handling|working|worked)\b/iu', $line)) {
            return null;
        }

        $company = $line;
        $location = null;
        if (preg_match('/^([^|]{2,150})\s*\|\s*([^|]{2,70})$/u', $line, $m)) {
            $company = trim($m[1]);
            $location = trim($m[2]);
            // Require a city/region-like value, not a duty or designation.
            if (!preg_match("/^[\p{L}][\p{L}\p{M} .'-]*(?:,\s*[\p{L}][\p{L}\p{M} .'-]*){0,2}$/u", $location)
                || preg_match('/\b(?:manager|analyst|developer|engineer|responsibilities|experience|designation|skills|degree|education|consultant|officer|specialist|executive)\b/iu', $location)) {
                return null;
            }
        } elseif (!preg_match('/\b(?:limited|ltd\.?|inc\.?|llp|llc|corporation|corp\.?|bank|securities|group|company|co\.?)\s*$/iu', $company)) {
            // Without an explicit location separator, need a legal/business suffix.
            return null;
        }

        $company = trim($company);
        if (mb_strlen($company) < 2 || mb_strlen($company) > 150
            || !preg_match('/\p{L}/u', $company)
            || preg_match('/[!?;:]|\b(?:manager|job profile|designation|responsible|working|worked|handling)\b/iu', $company)) {
            return null;
        }
        return ['company_name' => $company, 'location' => $location];
    }

    private function roleAfter(array $lines, int $start): ?array
    {
        $joined = '';
        for ($i = $start; $i <= min($start + 2, count($lines) - 1); $i++) {
            $line = trim($lines[$i]);
            if ($line === '' || $this->bullet($line) || $this->employer($line) !== null) {
                break;
            }
            $joined = trim($joined . ' ' . $line);
            if (mb_strlen($joined) > 230) {
                break;
            }
            $range = $this->rangePattern();
            // Only the final date block is separated. Grade/department stays
            // with the role including its hyphens and earlier parentheses.
            if (!preg_match('~^(.+?)\s*\(\s*' . $range . '\s*\)\s*$~iu', $joined, $m)
                && !preg_match('~^(.+?)\s*(?:\|\s*|\s+)' . $range . '\s*$~iu', $joined, $m)) {
                continue;
            }
            $title = trim($m[1], " \t|,;:-");
            if (!$this->validTitle($title)) {
                return null;
            }

            $startValue = trim($m[2]);
            $endValue = trim($m[3]);
            $startDate = $this->dateValue($startValue);
            $current = preg_match('~^' . self::PRESENT . '$~iu', $endValue) === 1;
            $endDate = $current ? new DateTimeImmutable('today') : $this->dateValue($endValue);
            if ($startDate === null || $endDate === null || $startDate > $endDate) {
                return null;
            }
            $startText = $this->normalizeDate($startValue, $startDate);
            $endText = $current ? 'Present' : $this->normalizeDate($endValue, $endDate);
            return [
                'job_title' => $title,
                'start_date' => $startText,
                'end_date' => $endText,
                'is_current' => $current,
                'start_key' => $this->dateKey($startText),
                'end_key' => $this->dateKey($endText),
                'last_index' => $i,
            ];
        }
        return null;
    }

    private function validTitle(string $title): bool
    {
        return mb_strlen($title) >= 2 && mb_strlen($title) <= 140
            && substr_count($title, '(') === substr_count($title, ')')
            && !preg_match('/\b(?:19|20)\d{2}\b|@|^(?:managed|handling|acquired|responsible|worked|working|provided|conducted|supported)\b/iu', $title)
            && preg_match('/\b(?:head|manager|vice president|president|director|lead|officer|executive|analyst|developer|engineer|consultant|specialist|associate|relationship|recruiter|coordinator|architect|designer|teacher|accountant|intern|trainee|technician|supervisor|clerk|cashier|nurse|driver|chef|mechanic|electrician|administrator|scientist|advisor|adviser|auditor|controller|assistant)\b/iu', $title) === 1;
    }

    private function rangePattern(): string
    {
        return '(' . self::DATE . ')\s*(?:[–—-]|\bto\b|\buntil\b|\bthrough\b)\s*(' . self::PRESENT . '|' . self::DATE . ')';
    }

    private function dateValue(string $value): ?DateTimeImmutable
    {
        $value = trim($value);
        if (preg_match('/^\d{1,2}[/.\-]\d{1,2}[/.\-]\d{4}$/', $value)) {
            $value = str_replace(['/', '.'], '-', $value);
        } elseif (preg_match('/^\d{1,2}[/.\-]\d{4}$/', $value)) {
            $value = str_replace(['.', '-'], '/', $value);
        }
        foreach (['d-m-Y', 'j F Y', 'j M Y', 'F Y', 'M Y', 'm/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))
                && (int) $date->format('Y') >= 1900 && $date <= new DateTimeImmutable('today')) {
                return $date;
            }
        }
        return null;
    }

    private function dateKey(string $value): ?string
    {
        if (preg_match('~^' . self::PRESENT . '$~iu', $value)) {
            return 'present';
        }
        // Preserve precision and distinguish separate day-level intervals.
        $date = $this->dateValue($value);
        return $date ? $date->format($this->hasDay($value) ? 'Y-m-d' : 'Y-m') : null;
    }

    private function hasDay(string $value): bool
    {
        return preg_match('/^(?:\d{1,2}[/.\-]\d{1,2}[/.\-]\d{4}|\d{1,2}\s+[A-Za-z]+\s+\d{4})$/', $value) === 1;
    }

    private function normalizeDate(string $value, DateTimeImmutable $date): string
    {
        return $date->format($this->hasDay($value) ? 'd/m/Y' : 'F Y');
    }

    private function bullet(string $line): bool
    {
        return preg_match('/^[\s\x{F000}-\x{F8FF}•●▪*–—-]*[\x{F000}-\x{F8FF}•●▪*–—-]\s*/u', $line) === 1;
    }
}
