<?php

// Run from your ATS project root: php tests/resume_capture_phase1.php
// Optional: php tests/resume_capture_phase1.php "/absolute/path/to/Deepak.docx"
// Does not write to the database or upload/store any resume.

use App\Services\ResumeCapture\ResumeCaptureService;
use App\Services\ResumeParserService;
use App\Services\ResumeTextExtractorService;

require_once __DIR__ . '/../app/Services/ResumeCapture/ResumeSectionDetector.php';
require_once __DIR__ . '/../app/Services/ResumeCapture/EmploymentHistoryExtractor.php';
require_once __DIR__ . '/../app/Services/ResumeCapture/ResumeCaptureService.php';

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

$fixture = <<<'TEXT'
CAREER OBJECTIVE
Seeking a professional role.
TOTAL WORK EXPERIENCE 11 YEARS
EXAMPLE BANK LTD. from 15-April-2024 to Till Date
Designation: Manager-1
Job Profile:- Relationship Manager (RM)
Managed a portfolio.
SECOND BANK LTD.from 02-March-2023 to 04-April-2024
Designation: Deputy Manager,
Job Profile:- Current account manager
Supported clients.
THIRD BANK LTD.
Designation: Business Development Executive
I was worked with Third Bank from 08 Sep 2014 to 16 Dec 2016.
Responsibilities:
Client acquisition.
FOURTH DIRECT
Degination : Sales Executive
I was worked with Fourth Direct from 16 march 2013 To 25th August 2013.
FIFTH BANK from 31-February-2020 to March 2021
Designation: Manager
SIXTH BANK from 01-January-2022 to 01-January-2021
Designation: Manager
EDUCATION QUALIFICATION:
UNIVERSITY from 2018 to 2020
Designation: Student
PERSONAL DETAILS:
Date of Birth: 10 Jan 1989
TEXT;

$capture = new ResumeCaptureService();
$rows = $capture->captureEmployment($fixture);
verify(count($rows) === 4, '4 valid jobs; invalid dates and education excluded');
verify($rows[0]['company_name'] === 'EXAMPLE BANK LTD.', 'current employer');
verify($rows[0]['job_title'] === 'Relationship Manager (RM)', 'explicit functional current title');
verify($rows[0]['is_current'] && $rows[0]['end_date'] === 'Present', 'current status');
verify($rows[0]['start_date'] === '15/04/2024', 'named month exact date');
verify(str_contains($rows[0]['description'], 'Designation: Manager-1'), 'formal grade retained in description');
verify($rows[1]['job_title'] === 'Deputy Manager', 'prior formal designation');
verify($rows[2]['company_name'] === 'THIRD BANK LTD.', 'split header matched to employer sentence');
verify($rows[3]['job_title'] === 'Sales Executive' && $rows[3]['end_date'] === '25/08/2013', 'misspelled label and ordinal date');
verify($capture->captureEmployment("EDUCATION\nEXAMPLE COLLEGE from 2018 to 2020\nDesignation: Student") === [], 'no false employment from education');
verify($capture->captureEmployment("WORK EXPERIENCE\nEXAMPLE BANK\nDesignation: Manager\nI worked with Other Bank from 2018 to 2020") === [], 'mismatched employer not associated');
$duplicate = "WORK EXPERIENCE\nABC BANK from Jan 2021 to Feb 2022\nDesignation: Officer\nABC BANK LTD. from Jan 2021 to Feb 2022\nDesignation: Officer";
verify(count($capture->captureEmployment($duplicate)) === 1, 'duplicate employer/title/date blocks removed');

$root = dirname(__DIR__);
if (!is_file($root . '/vendor/autoload.php')) {
    echo "Laravel runtime unavailable; integration checks skipped.\n";
    exit(0);
}

require_once $root . '/vendor/autoload.php';
require_once $root . '/app/Services/ResumeTextExtractorService.php';
require_once $root . '/app/Services/ResumeParserService.php';

$extractor = new ResumeTextExtractorService();
$parser = new ResumeParserService($extractor);
$historyMethod = new ReflectionMethod($parser, 'extractEmploymentHistory');
$historyMethod->setAccessible(true);
$experienceMethod = new ReflectionMethod($parser, 'calculateExperienceFromEmployment');
$experienceMethod->setAccessible(true);

$overlap = [
    ['start_date' => '01/01/2020', 'end_date' => '01/01/2022'],
    ['start_date' => '01/01/2021', 'end_date' => '01/01/2023'],
];
$experience = $experienceMethod->invoke($parser, $overlap);
verify($experience === ['years' => 3, 'months' => 0], 'existing overlap-safe exact-date calculation');

if (isset($argv[1])) {
    $path = $argv[1];
    $text = $extractor->extract($path, strtolower(pathinfo($path, PATHINFO_EXTENSION)));
    $captured = $capture->captureEmployment($text);
    verify(count($captured) === 6, 'Deepak actual document: 6 supplemental job blocks');
    $history = $historyMethod->invoke($parser, $text);
    verify(count($history) === 6, 'integrated parser: 6 employment entries');
    $resultMethod = new ReflectionMethod($parser, 'parseResumeText');
    $resultMethod->setAccessible(true);
    // Pure text parsing; no file storage or database writes.
    $parsed = $resultMethod->invoke($parser, $text);
    verify(count($parsed['previous_experiences']) === 5, '5 previous jobs');
    verify(strcasecmp(rtrim($parsed['professional_details']['current_company'] ?? '', '.'), 'ICICI BANK LTD') === 0, 'current company mapping');
    verify(($parsed['professional_details']['current_job_title'] ?? null) === 'Relationship Manager (RM)', 'current job title mapping');
    echo json_encode([
        'employment_count' => count($parsed['employment_history']),
        'previous_count' => count($parsed['previous_experiences']),
        'professional_details' => $parsed['professional_details'],
        'employment_history' => array_map(static fn ($r) => array_intersect_key($r, array_flip(['company_name','job_title','start_date','end_date','is_current'])), $parsed['employment_history']),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} else {
    echo "For Deepak-specific integration checks pass the actual DOCX path.\n";
}
