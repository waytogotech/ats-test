<?php

// Run from the ATS project root: php tests/resume_capture_phase2.php
// Optional: php tests/resume_capture_phase2.php "/private/path/Deepak.docx"
// No DB or file storage writes. Do not commit real candidate resumes.

use App\Services\ResumeCapture\ResumeProfileEnricher;
use App\Services\ResumeCapture\ProfileFieldsExtractor;
use App\Services\ResumeCapture\ProfileSectionReader;
use App\Services\ResumeParserService;
use App\Services\ResumeTextExtractorService;

foreach ([
    'ProfileSectionReader',
    'EducationDetailsExtractor',
    'ProfileSkillSupplement',
    'ProfileFieldsExtractor',
    'CertificationDetailsExtractor',
    'ResumeProfileEnricher',
] as $class) {
    require_once __DIR__ . '/../app/Services/ResumeCapture/' . $class . '.php';
}

function checkPhase2(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

$fixture = <<<'TEXT'
TEST CANDIDATE
CAREER OBJECTIVE
Seeking a responsible position to contribute professional skills to the organization.
TOTAL WORK EXPERIENCE 11 YEARS
EXAMPLE BANK LTD. from 15-April-2024 to Till Date
Designation: Manager-1
Job Profile: Relationship Manager
Handling mapped book and acquiring high net worth accounts. Cross selling and business loans.
EDUCATION QUALIFICATION:
SSC from U.P. Board (in 2004)
HSC from U.P. Board (in 2006)
B.A. from Example University (in 2009)
OTHER KNOWLEDGE:
Computer Knowledge
PERSONAL DETAILS:
Date of Birth: 10-Jan-1989
Current CTC: INR 12,00,000 per annum
Expected CTC: 15 LPA
Notice Period: Immediate
Current Location: Mumbai
Preferred Cities: Mumbai, Pune
Reason For Job Change: Career growth
Other Benefits: Health insurance
TEXT;

$base = [
    'candidate' => [
        'full_name' => 'Test Candidate', 'email' => null, 'mobile_country_code' => null,
        'mobile_number' => null, 'current_location' => null, 'notice_period' => null,
        'gender' => null, 'date_of_birth' => null, 'linkedin_profile' => null,
        'current_ctc' => 12.0, 'current_ctc_currency' => 'INR', 'current_ctc_unit' => 'lpa',
        'current_job_status' => 'Employed', 'relocation_preference' => null,
    ],
    'professional_details' => [
        'current_job_title' => 'Relationship Manager', 'current_company' => 'EXAMPLE BANK LTD.',
        'total_experience_year' => 11, 'total_experience_month' => 0,
        'relevant_experience_year' => null, 'relevant_experience_month' => null,
        'highest_education' => '12th', 'expected_ctc' => null,
        'expected_ctc_currency' => null, 'expected_ctc_unit' => null,
        'variable_pay' => null, 'compensation_benefits' => [], 'other_benefits' => null,
        'performance_ratings' => [], 'reason_for_job_change' => null,
    ],
    'summary' => 'Legacy summary containing employment history',
    'skills' => ['Cross Selling'],
    'education' => [
        ['qualification' => '10th', 'institution' => 'U.P. Board (in', 'year' => '2004'],
        ['qualification' => '12th', 'institution' => 'U.P. Board (in', 'year' => '2006'],
    ],
    'previous_experiences' => [],
    'employment_history' => [[
        'company_name' => 'EXAMPLE BANK LTD.',
        'job_title' => 'Relationship Manager', 'start_date' => '15/04/2024',
        'end_date' => 'Present', 'is_current' => true, 'location' => null,
        'description' => 'Handling mapped book and acquiring high net worth accounts. Cross selling and business loans.',
    ]],
    'certifications' => [], 'preferred_locations' => [],
];

$engine = new ResumeProfileEnricher();
$result = $engine->enrich($fixture, $base);
checkPhase2(array_keys($base) === array_keys($result), 'same top-level result keys');
checkPhase2(array_keys($base['candidate']) === array_keys($result['candidate']), 'same candidate keys');
checkPhase2(array_keys($base['professional_details']) === array_keys($result['professional_details']), 'same professional keys');
checkPhase2($result['employment_history'] === $base['employment_history'], 'employment rows unchanged by Phase 2');
checkPhase2($result['previous_experiences'] === $base['previous_experiences'], 'previous experience rows unchanged');
checkPhase2(count($result['education']) === 3, 'three education records, no duplicates');
checkPhase2($result['education'][0]['institution'] === 'U.P. Board', 'SSC institution corrected');
checkPhase2($result['education'][1]['institution'] === 'U.P. Board', 'HSC institution corrected');
checkPhase2($result['education'][2] === ['qualification'=>'B.A','institution'=>'Example University','year'=>'2009'], 'BA record extracted with exact year and institution');
checkPhase2($result['professional_details']['highest_education'] === 'B.A', 'higher explicit qualification');
checkPhase2($result['summary'] === 'Seeking a responsible position to contribute professional skills to the organization.', 'summary stops at dated work heading');
checkPhase2(in_array('Relationship Management', $result['skills'], true), 'role-supported skill');
checkPhase2(in_array('Portfolio Management', $result['skills'], true), 'responsibility-supported skill');
checkPhase2(in_array('Client Acquisition', $result['skills'], true), 'acquisition skill');
checkPhase2(count($result['skills']) === count(array_unique($result['skills'])) && count($result['skills']) <= 10, 'unique skills, existing maximum 10');
checkPhase2($result['candidate']['current_ctc'] === 12.0 && $result['candidate']['current_ctc_unit'] === 'lpa', 'Indian annual salary normalized to LPA');
checkPhase2($result['professional_details']['expected_ctc'] === 15.0, 'expected salary');
checkPhase2($result['candidate']['notice_period'] === 'Immediate', 'notice period');
checkPhase2($result['candidate']['date_of_birth'] === '1989-01-10', 'explicit alternate DOB');
checkPhase2($result['candidate']['current_location'] === 'Mumbai', 'explicit current location');
checkPhase2($result['preferred_locations'] === ['Mumbai', 'Pune'], 'preferred cities');
checkPhase2($result['professional_details']['reason_for_job_change'] === 'Career growth', 'explicit reason');
checkPhase2($result['professional_details']['other_benefits'] === 'Health insurance', 'explicit other benefits');
checkPhase2($result['professional_details']['compensation_benefits'] === [] && $result['professional_details']['performance_ratings'] === [], 'no invented master IDs or ratings');
checkPhase2($engine->enrich($fixture, $result) === $result, 'enrichment idempotent');

$fields = new ProfileFieldsExtractor(new ProfileSectionReader());
checkPhase2($fields->salary('Current CTC: 50,000 per month', 'current') === ['amount'=>50000.0,'currency'=>'INR','unit'=>'monthly'], 'monthly salary');
checkPhase2($fields->salary('Current CTC: 12 Lakhs per annum', 'current') === ['amount'=>12.0,'currency'=>'INR','unit'=>'lpa'], 'lakh with annual basis');
checkPhase2($fields->salary('Current CTC: 1 Lakh per month', 'current') === ['amount'=>100000.0,'currency'=>'INR','unit'=>'monthly'], 'lakh with monthly basis');
checkPhase2((new \App\Services\ResumeCapture\ProfileSkillSupplement())->enrich(['C++', 'C#', 'C'], []) === ['C++', 'C#', 'C'], 'distinct punctuation-sensitive technology skills preserved');
checkPhase2($fields->salary('Expected CTC: 12-15 LPA', 'expected') === ['amount'=>null,'currency'=>null,'unit'=>null], 'salary range not converted to a point');
checkPhase2($fields->salary('Expected CTC: 12', 'expected') === ['amount'=>null,'currency'=>null,'unit'=>null], 'unlabelled unit not guessed');
checkPhase2($fields->salary("Expected CTC: 12 LPA\nExpected CTC: 15 LPA", 'expected') === ['amount'=>null,'currency'=>null,'unit'=>null], 'conflicting salary not selected');
checkPhase2($fields->salary('Handled annual salary data for payroll.', 'current') === null, 'salary label absent');
checkPhase2($fields->birthDate('DOB: 31-Feb-1989') === null, 'invalid DOB rejected');
checkPhase2($fields->noticePeriod('Worked for 30 days on a project') === null, 'job duration is not notice period');
checkPhase2($fields->currentLocation('Preferred Location: Pune') === null, 'preferred is not current location');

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
$method = new ReflectionMethod($parser, 'parseResumeText');
$method->setAccessible(true);
$data = $method->invoke($parser, $fixture);
checkPhase2(array_keys($data) === [
    'accuracy_matched', 'candidate', 'professional_details', 'summary', 'skills', 'education',
    'previous_experiences', 'employment_history', 'certifications', 'preferred_locations',
], 'integrated result keys match existing API parser');
checkPhase2(count($data['education']) >= 3 && ($data['professional_details']['highest_education'] ?? null) === 'B.A', 'integrated education capture');
checkPhase2(($data['candidate']['current_ctc'] ?? null) === 12.0, 'integrated CTC normalization');
checkPhase2(!str_contains($data['summary'] ?? '', 'TOTAL WORK EXPERIENCE'), 'integrated summary boundary');
checkPhase2(is_int($data['accuracy_matched']) && $data['accuracy_matched'] >= 0 && $data['accuracy_matched'] <= 100, 'existing score format');

if (isset($argv[1])) {
    $path = $argv[1];
    $text = $extractor->extract($path, strtolower(pathinfo($path, PATHINFO_EXTENSION)));
    $actual = $method->invoke($parser, $text);
    $expected = [
        ['qualification'=>'10th','institution'=>'U.P. Board','year'=>'2004'],
        ['qualification'=>'12th','institution'=>'U.P. Board','year'=>'2006'],
        ['qualification'=>'B.A','institution'=>'Purvanchal University','year'=>'2009'],
    ];
    foreach ($expected as $row) {
        checkPhase2(in_array($row, $actual['education'], true), 'actual DOCX education: ' . $row['qualification']);
    }
    checkPhase2(count($actual['employment_history']) === 6, 'actual DOCX still has six jobs');
    checkPhase2(count($actual['previous_experiences']) === 5, 'actual DOCX still has five previous jobs');
    checkPhase2(!str_contains($actual['summary'] ?? '', 'TOTAL WORK EXPERIENCE'), 'actual DOCX summary excludes work history');
    checkPhase2(($actual['candidate']['current_ctc'] ?? null) === null && ($actual['professional_details']['expected_ctc'] ?? null) === null, 'actual DOCX missing salary stays null');
    echo json_encode([
        'education' => $actual['education'],
        'skills' => $actual['skills'],
        'summary' => $actual['summary'],
        'employment_count' => count($actual['employment_history']),
        'previous_count' => count($actual['previous_experiences']),
        'accuracy_matched' => $actual['accuracy_matched'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} else {
    echo "For Deepak-specific checks pass the actual DOCX path.\n";
}
