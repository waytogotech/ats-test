<?php

// php tests/resume_capture_company_first.php
// Optional: php tests/resume_capture_company_first.php "/private/path/Joseph.pdf" "/private/path/Deepak.docx"
// No candidate save, DB write, or uploaded resume storage.

use App\Services\ResumeCapture\CompanyFirstEmploymentExtractor;
use App\Services\ResumeCapture\ProfileSkillSupplement;
use App\Services\ResumeCapture\CertificationDetailsExtractor;
use App\Services\ResumeParserService;
use App\Services\ResumeTextExtractorService;

foreach ([
    'ResumeSectionDetector',
    'CompanyFirstEmploymentExtractor',
    'ProfileSkillSupplement',
    'CertificationDetailsExtractor',
] as $class) {
    require_once __DIR__ . '/../app/Services/ResumeCapture/' . $class . '.php';
}

function checkCompanyFirst(bool $ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "PASS: {$label}\n";
}

$fixture = <<<'TEXT'
SAMPLE CANDIDATE
PROFESSIONAL SUMMARY
Finance professional with experience in client relationships and wealth services.
CORE COMPETENCIES
Mutual Funds (Equity & Debt), PMS, SIP & STP Drives, Risk Profiling
PROFESSIONAL EXPERIENCE
Example Financial Services Limited | Mumbai, India
Deputy Manager - Digital Wealth & Marketing (Grade M6) (October 2025 - Present)
- Managed current portfolio.
Second Asset Management Company Ltd. | Mumbai, India
Virtual Relationship Manager / Assistant Manager (September 2022 - October 2025)
- Managed prior portfolio.
Third Securities Limited | Mumbai, India
Relationship Manager
(October 2021 - September 2022)
- Helped customers.
CERTIFICATIONS
- Certified Professional - Example Learning
- NISM Series V-A: Mutual Fund Distributors Certification
EDUCATION
Bachelor of Arts from Example University (in 2020)
TEXT;

$extractor = new CompanyFirstEmploymentExtractor();
$rows = $extractor->extract($fixture);
checkCompanyFirst(count($rows) === 3, 'three complete structured jobs');
checkCompanyFirst($rows[0]['company_name'] === 'Example Financial Services Limited', 'company-first mapping');
checkCompanyFirst($rows[0]['job_title'] === 'Deputy Manager - Digital Wealth & Marketing (Grade M6)', 'department, hyphen and grade preserved');
checkCompanyFirst($rows[0]['start_date'] === 'October 2025' && $rows[0]['end_date'] === 'Present' && $rows[0]['is_current'], 'current dates and month precision');
checkCompanyFirst($rows[0]['location'] === 'Mumbai, India', 'explicit work location');
checkCompanyFirst($rows[0]['description'] === 'Managed current portfolio.', 'current duties stop before next company');
checkCompanyFirst($rows[1]['description'] === 'Managed prior portfolio.', 'second role duties separated');
checkCompanyFirst($rows[2]['job_title'] === 'Relationship Manager' && $rows[2]['end_date'] === 'September 2022', 'split date line');
checkCompanyFirst($rows[2]['description'] === 'Helped customers.', 'last role stops before certifications');

$legacy = [[
    'company_name' => 'Digital Wealth & Marketing (Grade M6)',
    'job_title' => 'Deputy Manager',
    'start_date' => 'October 2025',
    'end_date' => 'Present',
]];
checkCompanyFirst($extractor->preferOver($rows, $legacy), 'complete explicit layout corrects a mislabeled legacy job with same date range');
$unmatched = array_merge($legacy, [['start_date'=>'January 2019','end_date'=>'January 2020']]);
checkCompanyFirst(!$extractor->preferOver($rows, $unmatched), 'unmatched legacy job retained');
checkCompanyFirst(!$extractor->preferOver($rows, [['start_date'=>null,'end_date'=>null]]), 'undated legacy job is not silently dropped');
checkCompanyFirst(!$extractor->preferOver($rows, array_fill(0,4,$legacy[0])), 'cannot replace a longer legacy history');

$invalid = str_replace('September 2022 - October 2025', 'September 2027 - October 2025', $fixture);
checkCompanyFirst($extractor->extract($invalid) === [], 'invalid date block prevents whole-section override');
$mixed = str_replace('Third Securities Limited | Mumbai, India', 'Third Job from October 2021 to September 2022', $fixture);
checkCompanyFirst($extractor->extract($mixed) === [], 'mixed-format section cannot override existing history');
checkCompanyFirst($extractor->extract("TOTAL WORK EXPERIENCE 11 YEARS\nEXAMPLE BANK LTD. from 15-April-2024 to Till Date\nDesignation: Manager-1") === [], 'existing Phase 1 labelled layout unaffected');
checkCompanyFirst($extractor->extract("EDUCATION\nExample University | Mumbai, India\nAssistant Manager (October 2021 - September 2022)") === [], 'education cannot be mistaken for work');

$skills = (new ProfileSkillSupplement())->enrich(
    ['Mutual Funds', 'Mutual Funds (Equity & Debt)', 'PMS', 'C++', 'C#'],
    [],
    ['Mutual Funds (Equity & Debt), SIP & STP Drives, Risk Profiling']
);
checkCompanyFirst(!in_array('Mutual Funds', $skills, true) && in_array('Mutual Funds (Equity & Debt)', $skills, true), 'specific mutual fund skill avoids semantic duplicate');
checkCompanyFirst(in_array('SIP & STP Drives', $skills, true) && in_array('Risk Profiling', $skills, true), 'literal explicit skills supplemented');
checkCompanyFirst(in_array('C++', $skills, true) && in_array('C#', $skills, true), 'distinct technology skills retained');
checkCompanyFirst(count($skills) <= 10, 'maximum ten skills retained');

$certifications = (new CertificationDetailsExtractor())->enrich([
    ['name'=>'Certified Professional - Example Learning','institution'=>null,'year'=>null],
    ['name'=>'NISM Series V-A: Mutual Fund Distributors Certification','institution'=>null,'year'=>null],
    ['name'=>'AWS Certified Solutions Architect - Associate','institution'=>null,'year'=>null],
]);
checkCompanyFirst($certifications[0] === ['name'=>'Certified Professional','institution'=>'Example Learning','year'=>null], 'explicit provider parsed; year not guessed');
checkCompanyFirst($certifications[1]['institution'] === 'NISM', 'explicit issuer acronym');
checkCompanyFirst($certifications[2]['institution'] === null && str_ends_with($certifications[2]['name'], 'Associate'), 'qualification suffix is not treated as provider');

$root = dirname(__DIR__);
if (!is_file($root . '/vendor/autoload.php')) {
    echo "Laravel runtime unavailable; integration skipped.\n";
    exit(0);
}
require_once $root . '/vendor/autoload.php';
require_once $root . '/app/Services/ResumeTextExtractorService.php';
require_once $root . '/app/Services/ResumeParserService.php';
$textExtractor = new ResumeTextExtractorService();
$parser = new ResumeParserService($textExtractor);
$method = new ReflectionMethod($parser, 'parseResumeText');
$method->setAccessible(true);
$parsed = $method->invoke($parser, $fixture);
checkCompanyFirst(count($parsed['employment_history']) === 3 && count($parsed['previous_experiences']) === 2, 'integrated parser employment counts');
checkCompanyFirst(($parsed['professional_details']['current_company'] ?? null) === 'Example Financial Services Limited', 'integrated company mapping');

if (isset($argv[1])) {
    $path = $argv[1];
    $text = $textExtractor->extract($path, strtolower(pathinfo($path, PATHINFO_EXTENSION)));
    $actual = $method->invoke($parser, $text);
    checkCompanyFirst(count($actual['employment_history']) === 3, 'actual Joseph PDF: three jobs');
    checkCompanyFirst(count($actual['previous_experiences']) === 2, 'actual Joseph PDF: two previous jobs');
    checkCompanyFirst(($actual['professional_details']['current_company'] ?? null) === 'Anand Rathi Financial Services Limited', 'actual Joseph PDF: current company');
    checkCompanyFirst(($actual['professional_details']['current_job_title'] ?? null) === 'Deputy Manager - Digital Wealth & Marketing (Grade M6)', 'actual Joseph PDF: full current role');
    checkCompanyFirst(!str_contains($actual['employment_history'][0]['description'] ?? '', 'ICICI Prudential Asset Management Company Ltd.'), 'actual Joseph PDF: current description does not include prior company');
    $months = ((int) date('Y') - 2021) * 12 + (int) date('n') - 10 + 1;
    checkCompanyFirst(($actual['professional_details']['total_experience_year'] ?? null) === intdiv($months, 12)
        && ($actual['professional_details']['total_experience_month'] ?? null) === $months % 12, 'actual Joseph PDF: existing distinct-calendar-month calculation');
    echo json_encode([
        'professional_details'=>$actual['professional_details'],
        'employment_history'=>array_map(static fn (array $r): array=>array_intersect_key($r,array_flip(['company_name','job_title','start_date','end_date','location'])), $actual['employment_history']),
        'skills'=>$actual['skills'],
        'certifications'=>$actual['certifications'],
        'accuracy_matched'=>$actual['accuracy_matched'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
}
if (isset($argv[2])) {
    $path = $argv[2];
    $text = $textExtractor->extract($path, strtolower(pathinfo($path, PATHINFO_EXTENSION)));
    $actual = $method->invoke($parser, $text);
    checkCompanyFirst(count($actual['employment_history']) === 6, 'actual Deepak DOCX: six roles preserved');
    checkCompanyFirst(count($actual['previous_experiences']) === 5, 'actual Deepak DOCX: five previous roles preserved');
    checkCompanyFirst(($actual['professional_details']['current_job_title'] ?? null) === 'Relationship Manager (RM)', 'actual Deepak DOCX: title preserved');
}
