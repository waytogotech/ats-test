<?php

namespace App\Services\ResumeCapture;

use DateTimeImmutable;

/**
 * Conservative supplemental parser for explicitly labelled employment blocks.
 * Produces the exact existing ResumeParserService history row schema.
 */
final class EmploymentHistoryExtractor
{
    private const DATE_PATTERN =
        '(?:\d{1,2}(?:st|nd|rd|th)?[\s.-]+[A-Za-z]{3,9}[\s.-]+\d{4}'
        . '|\d{1,2}[/.-]\d{1,2}[/.-]\d{4}'
        . '|[A-Za-z]{3,9}\s+\d{4}|\d{1,2}[/.-]\d{4}|\d{4})';

    private const CURRENT_PATTERN =
        '(?:present|current(?:ly)?|till\s+date|till\s+now|to\s+date|ongoing|now)';

    public function extract(array $sections): array
    {
        $rows = [];
        foreach ($sections as $lines) {
            if (!is_array($lines)) {
                continue;
            }
            $headers = [];
            foreach ($lines as $index => $line) {
                $header = $this->readHeader($lines, $index);
                if ($header !== null) {
                    $headers[] = $header;
                }
            }
            foreach ($headers as $index => $header) {
                // Never associate a description across the next recognised job.
                $next = $headers[$index + 1]['index'] ?? count($lines);
                $description = [];
                if ($header['profile'] !== null) {
                    if ($header['is_current'] && $header['profile'] !== $header['designation']) {
                        $description[] = 'Designation: ' . $header['designation'];
                    } else {
                        $description[] = 'Job Profile: ' . $header['profile'];
                    }
                }

                for ($j = $header['last_index'] + 1; $j < $next; $j++) {
                    $line = trim($lines[$j]);
                    if ($line === '' || $this->readRange($line) !== null ||
                        preg_match('/^(?:designation|degination|desgination|job\s+title|job\s+profile|position|role|location)\s*[:\-]/iu', $line)) {
                        continue;
                    }
                    // Keep actual responsibilities; avoid copying a large document
                    // into a single row. These rows are optional context only.
                    $line = preg_replace('/^[\x{F000}-\x{F8FF}•●▪*\-]+\s*/u', '', $line) ?? $line;
                    $line = trim($line);
                    if ($line !== '') {
                        $description[] = $line;
                    }
                }

                $row = [
                    'company_name' => $header['company'],
                    'job_title' => $header['is_current'] && $header['profile'] !== null
                        ? $header['profile'] : $header['designation'],
                    'start_date' => $header['start_date'],
                    'end_date' => $header['end_date'],
                    'is_current' => $header['is_current'],
                    'location' => null,
                    'description' => $description ? mb_substr(implode(' ', $description), 0, 4000) : null,
                ];

                $key = $this->companyKey($row['company_name']) . '|'
                    . mb_strtolower($row['job_title']) . '|'
                    . $row['start_date'] . '|' . $row['end_date'];
                $rows[$key] ??= $row;
            }
        }

        $rows = array_values($rows);
        // Explicit current positions first; latest start date breaks ties.
        usort($rows, function (array $a, array $b): int {
            return ((int) $b['is_current'] <=> (int) $a['is_current'])
                ?: ($this->dateObject($b['start_date']) <=> $this->dateObject($a['start_date']));
        });

        return $rows;
    }

    private function readHeader(array $lines, int $i): ?array
    {
        $line = trim($lines[$i]);
        $range = $this->readRange($line);
        $company = $range['company'] ?? $this->cleanCompany($line);
        if (!$this->validCompany($company)) {
            return null;
        }
        // Sentence-style date lines belong to a preceding explicit header.
        if (preg_match('/^(?:i\s+|was\s+|worked\s+|working\s+|employed\s+)/iu', $line)) {
            return null;
        }

        $designation = null;
        $profile = null;
        $last = $i;
        // Require tightly adjacent evidence. Do not scan into a later job.
        for ($j = $i + 1; $j <= min($i + 4, count($lines) - 1); $j++) {
            $next = trim($lines[$j]);
            if (preg_match('/^(?:designation|degination|desgination|job\s+title|position|role)\s*[:\-]+\s*(.*)$/iu', $next, $m)) {
                $value = $m[1];
                if ($value === '' && isset($lines[$j + 1]) && $this->validTitle($lines[$j + 1])) {
                    $value = $lines[++$j];
                }
                $value = $this->cleanTitle($value);
                if (!$this->validTitle($value) || $designation !== null) {
                    break;
                }
                $designation = $value;
                $last = $j;
                continue;
            }
            if (preg_match('/^job\s+profile\s*[:\-]+\s*(.+)$/iu', $next, $m)) {
                $value = $this->cleanTitle($m[1]);
                if (!$this->validTitle($value)) {
                    break;
                }
                $profile = $value;
                $last = $j;
                continue;
            }
            $candidateRange = $this->readRange($next);
            if ($range === null && $candidateRange !== null
                && ($candidateRange['company'] === ''
                    || $this->companyKey($candidateRange['company']) === $this->companyKey($company))) {
                $range = $candidateRange;
                $last = $j;
                continue;
            }
            break;
        }
        if ($range === null || ($designation === null && $profile === null)) {
            return null;
        }
        // For a split header, require an employer name and a matching dated line
        // (or an adjacent date-only line), never a responsibility sentence.
        $designation ??= $profile;

        return [
            'index' => $i,
            'last_index' => $last,
            'company' => $company,
            'designation' => $designation,
            'profile' => $profile,
            'start_date' => $range['start_date'],
            'end_date' => $range['end_date'],
            'is_current' => $range['is_current'],
        ];
    }

    private function readRange(string $line): ?array
    {
        // Support punctuation-adjacent "LTD.from", ordinal days and a dated
        // sentence ("I was worked with Axis bank from ... to ...").
        $line = preg_replace('/\.(?=from\b)/iu', '. ', trim($line)) ?? $line;
        $date = self::DATE_PATTERN;
        $end = '(?:' . self::CURRENT_PATTERN . '|' . $date . ')';
        $prefix = '';
        $start = $finish = '';
        if (preg_match('~^(.*?)\bfrom\s+(' . $date . ')\s*(?:\bto\b|\buntil\b|\bthrough\b|[–—-])\s*(' . $end . ')\s*[.)]?\s*$~iu', $line, $m)) {
            [, $prefix, $start, $finish] = $m;
        } elseif (preg_match('~^(' . $date . ')\s*(?:\bto\b|\buntil\b|\bthrough\b|[–—-])\s*(' . $end . ')\s*[.)]?\s*$~iu', $line, $m)) {
            [, $start, $finish] = $m;
        } else {
            return null;
        }

        $prefix = preg_replace('~^(?:i\s+)?(?:(?:was|am|have\s+been)\s+)?(?:worked|working|employed)\s+(?:with|at|in|for)\s+~iu', '', trim($prefix)) ?? $prefix;
        $company = $this->cleanCompany($prefix);
        $start = $this->normalizeDate($start);
        $current = preg_match('~^' . self::CURRENT_PATTERN . '$~iu', $finish) === 1;
        $finish = $current ? 'Present' : $this->normalizeDate($finish);
        if ($start === null || $finish === null) {
            return null;
        }
        $startDate = $this->dateObject($start);
        $endDate = $current ? new DateTimeImmutable('today') : $this->dateObject($finish);
        if ($startDate === null || $endDate === null || $startDate > $endDate) {
            return null;
        }

        return ['company' => $company, 'start_date' => $start, 'end_date' => $finish, 'is_current' => $current];
    }

    private function cleanCompany(string $value): string
    {
        $value = preg_replace('/^(?:company(?:\s+name)?|employer|organisation|organization)\s*:\s*/iu', '', trim($value)) ?? $value;
        return trim($value, " \t,;:|");
    }

    private function companyKey(string $value): string
    {
        $key = mb_strtolower($value);
        $key = preg_replace('/\b(?:pvt|private|ltd|limited|llp|inc|corporation|corp)\b\.?/iu', ' ', $key) ?? $key;
        return preg_replace('/[^\p{L}\p{N}]+/u', '', $key) ?? $key;
    }

    private function validCompany(string $value): bool
    {
        if ($value === '' || mb_strlen($value) > 120 || preg_match('/^[•●▪*\-\x{F000}-\x{F8FF}]/u', $value)) {
            return false;
        }
        return preg_match('/^[\p{L}\p{N}][\p{L}\p{N}\p{M} .,&()\x{27}\x{2019}\/-]*$/u', $value) === 1
            && preg_match('/\b(?:designation|degination|desgination|job\s+(?:title|profile|responsibilities)|education|summary|references|responsible|handling|managed|working|worked|from|until)\b/iu', $value) !== 1
            && count(preg_split('/\s+/u', $value) ?: []) <= 12;
    }

    private function cleanTitle(string $value): string
    {
        return trim(trim($value), " \t,;:|-");
    }

    private function validTitle(string $value): bool
    {
        $value = $this->cleanTitle($value);
        return $value !== '' && mb_strlen($value) <= 120
            && preg_match('/^[\p{L}\p{N}][\p{L}\p{N}\p{M} .,&()\x{27}\x{2019}\/+\-]*$/u', $value) === 1
            && count(preg_split('/\s+/u', $value) ?: []) <= 12
            && preg_match('/\b(?:responsibilities|handling|managed|managing|responsible|worked|working|from|until|education|designation|degination|desgination|job\s+profile)\b/iu', $value) !== 1;
    }

    private function normalizeDate(string $value): ?string
    {
        $value = trim($value);
        $value = preg_replace('/(?<=\d)(?:st|nd|rd|th)\b/iu', '', $value) ?? $value;
        if (preg_match('/^\d{1,2}[\/.-]\d{1,2}[\/.-]\d{4}$/', $value)) {
            $formats = ['d-m-Y'];
            $value = str_replace(['/', '.'], '-', $value);
            $output = 'd/m/Y';
        } elseif (preg_match('/^\d{1,2}[\s.-]+[A-Za-z]+[\s.-]+\d{4}$/', $value)) {
            $formats = ['j F Y', 'j M Y'];
            $value = preg_replace('/[\s.-]+/', ' ', $value) ?? $value;
            $output = 'd/m/Y';
        } elseif (preg_match('/^\d{1,2}[\/.-]\d{4}$/', $value)) {
            $formats = ['m/Y'];
            $value = str_replace(['-', '.'], '/', $value);
            $output = 'm/Y';
        } elseif (preg_match('/^[A-Za-z]+\s+\d{4}$/', $value)) {
            $formats = ['F Y', 'M Y'];
            $output = 'm/Y';
        } elseif (preg_match('/^\d{4}$/', $value)) {
            $formats = ['Y'];
            $output = 'Y';
        } else {
            return null;
        }

        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date && ($errors === false || (!$errors['warning_count'] && !$errors['error_count']))
                && (int) $date->format('Y') >= 1900 && $date <= new DateTimeImmutable('today')) {
                return $date->format($output);
            }
        }
        return null;
    }

    private function dateObject(string $value): ?DateTimeImmutable
    {
        $format = strlen($value) === 4 ? 'Y' : (strlen($value) === 7 ? 'm/Y' : 'd/m/Y');
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
        return $date ?: null;
    }
}
