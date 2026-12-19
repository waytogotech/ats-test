<?php

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ResumeParserService
{
    public function __construct(
        private readonly ResumeTextExtractorService $textExtractorService
    ) {
    }

    public function parse(UploadedFile $file): array
    {
        $path = null;
        $absolutePath = $file->getRealPath();

        if (
            is_string($absolutePath)
            && $absolutePath !== ''
            && is_file($absolutePath)
        ) {
            $publicDiskRoot =
                Storage::disk('public')->path('');

            $normalizedAbsolutePath =
                str_replace(
                    '\\',
                    '/',
                    $absolutePath
                );

            $normalizedPublicDiskRoot =
                rtrim(
                    str_replace(
                        '\\',
                        '/',
                        $publicDiskRoot
                    ),
                    '/'
                ) . '/';

            if (
                str_starts_with(
                    $normalizedAbsolutePath,
                    $normalizedPublicDiskRoot
                )
            ) {
                $path =
                    ltrim(
                        substr(
                            $normalizedAbsolutePath,
                            strlen(
                                $normalizedPublicDiskRoot
                            )
                        ),
                        '/'
                    );
            }
        }

        if (
            ! is_string($absolutePath)
            ||
            $absolutePath === ''
            ||
            ! is_file($absolutePath)
            ||
            ! $path
        ) {
            $uploadExtension = strtolower($file->getClientOriginalExtension());
            if (!in_array($uploadExtension, ['pdf', 'doc', 'docx'], true)) {
                throw new RuntimeException('Unsupported resume format.');
            }
            $path = $file->storeAs('candidate-resumes/temp', \Illuminate\Support\Str::random(40) . '.' . $uploadExtension, 'public');

            if (! $path) {
                throw new RuntimeException(
                    'Resume could not be uploaded.'
                );
            }

            $absolutePath =
                Storage::disk('public')->path(
                    $path
                );
        }

        $extension =
            strtolower(
                $file->getClientOriginalExtension()
            );

        $resumeText =
            $this->textExtractorService->extract(
                $absolutePath,
                $extension
            );

        if (blank($resumeText)) {
            throw new RuntimeException(
                'No readable text was found in the resume.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Accurate Resume Parsing
        |--------------------------------------------------------------------------
        |
        | ResumeAiParserService logic is now handled directly inside this service.
        | Bulk import already calls ResumeParserService, so no queue/controller
        | behavior needs to change.
        |--------------------------------------------------------------------------
        */
        if (config('services.openai.resume_parsing_enabled', false)) {
            try {
                $parsedData = app(ExternalResumeParserService::class)->parse($resumeText);
            } catch (Throwable $exception) {
                if (!config('services.openai.resume_fallback', true)) {
                    throw $exception;
                }
                \Illuminate\Support\Facades\Log::warning('OpenAI resume parsing fallback', [
                    'exception_type' => get_class($exception),
                ]);
                $parsedData = $this->parseResumeText($resumeText);
            }
        } else {
            $parsedData = $this->parseResumeText($resumeText);
        }

        $parsedData['professional_details'] += [
            'variable_pay' => null,
            'compensation_benefits' => [],
            'other_benefits' => null,
            'performance_ratings' => [],
            'reason_for_job_change' => null,
        ];
        $parsedData['previous_experiences'] ??= [];
        $parsedData['accuracy_matched'] = $this->calculateConfidence($parsedData);

        return array_merge(
            [
                'resume' => [
                    'file_name' =>
                        $file->getClientOriginalName(),

                    'file_path' =>
                        $path,

                    'file_url' =>
                        Storage::disk('public')
                            ->url($path),

                    'file_type' =>
                        $extension,

                    'file_size' =>
                        $file->getSize(),

                    'parse_status' =>
                        'parsed',

                    'accuracy_matched' =>
                        $parsedData[
                            'accuracy_matched'
                        ]
                        ?? null,
                ],

                'raw_text' =>
                    config('app.debug')
                        ? $resumeText
                        : null,
            ],
            $parsedData
        );
    }

    private function parseResumeText(string $resumeText): array
    {
        $resumeText = $this->normalizeText($resumeText);
        $resumeText = preg_replace('/^[ \t]*(?:[A-Z][A-Z &\/,-]{2,65} )?SKILLS(?: AND COMPETENCIES)?[ \t]*:?[ \t]*$/m', 'KEY SKILLS', $resumeText) ?? $resumeText;
        $resumeText = preg_replace('/[ \t]*([●•▪])[ \t]*/u', "\n$1 ", $resumeText) ?? $resumeText;

        $mobile = $this->extractMobile($resumeText);

        $employmentHistory = $this->extractEmploymentHistory(
            $resumeText
        );

        $currentEmployment = $this->getCurrentEmployment(
            $employmentHistory
        );

        $experience = $this->normalizeExperienceParts(
            $this->extractTotalExperience(
                $resumeText,
                $employmentHistory
            )
        );

        $relevantExperience = $this->normalizeExperienceParts(
            $this->extractRelevantExperience(
                $resumeText
            )
        );

        $currentCtc = $this->extractCtc(
            $resumeText,
            'current'
        );

        $expectedCtc = $this->extractCtc(
            $resumeText,
            'expected'
        );

        $candidate = [
            'full_name' => $this->extractCandidateName(
                $resumeText
            ),

            'email' => $this->extractEmail(
                $resumeText
            ),

            'mobile_country_code' =>
                $this->extractCountryCode($mobile),

            'mobile_number' =>
                $this->cleanMobileNumber($mobile),

            'current_location' =>
                $this->extractCurrentLocation($resumeText),

            'notice_period' =>
                $this->extractNoticePeriod($resumeText),

            'gender' =>
                $this->extractGender($resumeText),

            'date_of_birth' =>
                $this->extractDateOfBirth($resumeText),

            'linkedin_profile' =>
                $this->extractLinkedIn($resumeText),

            'current_ctc' =>
                $currentCtc['amount'],

            'current_ctc_currency' =>
                $currentCtc['currency'],

            'current_ctc_unit' =>
                $currentCtc['unit'],

            'current_job_status' =>
                $this->extractCurrentJobStatus(
                    $resumeText,
                    $currentEmployment
                ),

            'relocation_preference' =>
                $this->extractRelocationPreference(
                    $resumeText
                ),
        ];

        $professionalDetails = [
            'current_job_title' =>
                $currentEmployment['job_title'] ?? null,

            'current_company' =>
                $currentEmployment['company_name'] ?? null,

            'total_experience_year' =>
                $experience['years'],

            'total_experience_month' =>
                $experience['months'],

            'relevant_experience_year' =>
                $relevantExperience['years'] ?? null,

            'relevant_experience_month' =>
                $relevantExperience['months'] ?? null,

            'highest_education' =>
                $this->extractHighestEducation($resumeText),

            'expected_ctc' =>
                $expectedCtc['amount'],

            'expected_ctc_currency' =>
                $expectedCtc['currency'],

            'expected_ctc_unit' =>
                $expectedCtc['unit'],
        ];

        $parsedData = [
            'candidate' => $candidate,

            'professional_details' =>
                $professionalDetails,

            'summary' =>
                $this->extractSummary($resumeText),

            'skills' =>
                $this->extractSkills($resumeText),

            /*
             * Response structure same rakhne ke liye
             * ye keys retain ki gayi hain.
             */
            'education' => $this->extractEducation($resumeText),
            'previous_experiences' => $this->extractPreviousExperiences($employmentHistory),

            'employment_history' =>
                array_map(static function ($row) { unset($row['_duration_months']); return $row; }, $employmentHistory),

            'certifications' => $this->extractCertifications($resumeText),

            'preferred_locations' =>
                $this->extractPreferredLocations(
                    $resumeText
                ),
        ];

        return array_merge(
            [
                'accuracy_matched' =>
                    $this->calculateConfidence($parsedData),
            ],
            $parsedData
        );
    }

    private function normalizeText(string $text): string
    {
        $text = str_replace(
            [
                "\r\n",
                "\r",
                "\u{00A0}",
                "\f",
            ],
            [
                "\n",
                "\n",
                ' ',
                "\n",
            ],
            $text
        );

        $text = preg_replace(
            '/[ \t]+/',
            ' ',
            $text
        );

        $text = preg_replace(
            "/\n{3,}/",
            "\n\n",
            (string) $text
        );

        return trim((string) $text);
    }
    private function extractEmail(string $text): ?string
    {
        /*
         * Prefer email values from the header/contact area first. This prevents
         * an email appearing later in references/footer text from being selected.
         */
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $searchBlocks = [
            implode("\n", array_slice($lines, 0, 45)),
            $text,
        ];

        foreach ($searchBlocks as $block) {
            if (! preg_match_all(
                '/(?<![a-zA-Z0-9._%+\-])[a-zA-Z0-9][a-zA-Z0-9._%+\-]*@[a-zA-Z0-9][a-zA-Z0-9.\-]*\.[a-zA-Z]{2,}(?![a-zA-Z0-9._%+\-])/i',
                $block,
                $matches
            )) {
                continue;
            }

            foreach ($matches[0] as $email) {
                $email = strtolower(
                    rtrim(
                        trim((string) $email),
                        ".,;:|)]}> "
                    )
                );

               if (
    filter_var($email, FILTER_VALIDATE_EMAIL)
    && preg_match(
        '/^[^@\s]+@[^@\s]+\.(?!www$)[a-z]{2,}$/i',
        $email
    )
) {
    return $email;
}
            }
        }

        return null;
    }
    private function extractMobile(string $text): ?string
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];

        /*
         * Contact/header lines get first priority. Phone-like numbers from work
         * history, account numbers, IDs and dates should not win over contact data.
         */
        $priorityLines = [];

        foreach (array_slice($lines, 0, 45) as $line) {
            if (
                preg_match('/\b(?:mobile|mob|phone|contact|cell|tel|telephone)\b/i', $line)
                || str_contains($line, '@')
                || preg_match('/\+?91|\b[6-9][0-9\s().-]{8,15}\b/', $line)
            ) {
                $priorityLines[] = $line;
            }
        }

        $blocks = [
            implode("\n", $priorityLines),
            implode("\n", array_slice($lines, 0, 45)),
            $text,
        ];

        $pattern = '/(?<!\d)(?:(?:\+91|0091|91|0)[\s().-]*)?([6-9](?:[\s().-]*\d){9})(?!\d)/';

        foreach ($blocks as $block) {
            if ($block === '') {
                continue;
            }

            if (! preg_match_all($pattern, $block, $matches)) {
                continue;
            }

            foreach ($matches[0] as $mobile) {
                if ($this->cleanMobileNumber($mobile) !== null) {
                    return trim((string) $mobile);
                }
            }
        }

        return null;
    }


   private function extractCountryCode(
    ?string $mobile
): ?string {
    return $this->cleanMobileNumber($mobile) !== null
        ? '+91'
        : null;
}

    private function cleanMobileNumber(
        ?string $mobile
    ): ?string {
        if (! $mobile) {
            return null;
        }

        $number = preg_replace('/\D+/', '', $mobile);

        if (! is_string($number) || $number === '') {
            return null;
        }

       if (strlen($number) === 14 && str_starts_with($number, '0091')) {
            $number = substr($number, 4);
        } elseif (strlen($number) === 12 && str_starts_with($number, '91')) {
            $number = substr($number, 2);
        } elseif (strlen($number) === 11 && str_starts_with($number, '0')) {
            $number = substr($number, 1);
        }

        return preg_match('/^[6-9][0-9]{9}$/', $number)
            ? $number
            : null;
    }


    private function extractLinkedIn(string $text): ?string
    {
        preg_match(
            '/(?:https?:\/\/)?(?:www\.)?linkedin\.com\/in\/[a-zA-Z0-9\-_%]+\/?/i',
            $text,
            $matches
        );

        if (empty($matches[0])) {
            return null;
        }

        $url = trim(
            $matches[0],
            " \t\n\r\0\x0B.,;:"
        );

        if (
            ! str_starts_with(
                strtolower($url),
                'http'
            )
        ) {
            $url = 'https://' . $url;
        }

        return $url;
    }
    private function extractCandidateName(
        string $text
    ): ?string {
        $lines = preg_split('/\r\n|\r|\n/', $text);

        if (! is_array($lines)) {
            return null;
        }

        if (preg_match('/^\s*([\p{L}]{3,30})\s*\n/u', $text, $single) && !preg_match('/^(resume|profile|summary|objective|education|contact|skills|experience|curriculum|declaration)$/i', $single[1]) && preg_match('/@/', implode("\n", array_slice($lines, 0, 10)))) return mb_convert_case($single[1], MB_CASE_TITLE, 'UTF-8');

        $blockedExact = [
            'resume', 'curriculum vitae', 'cv',
            'scanned with camscanner', 'scanned by camscanner', 'camscanner',
            'summary', 'professional summary', 'profile summary', 'career summary',
            'executive summary', 'profile', 'career objective', 'objective',
            'personal information', 'personal info', 'personal profile',
            'personal details', 'personal particulars', 'candidate information',
            'candidate details', 'contact', 'contact details', 'contact information',
            'skills', 'technical skills', 'key skills', 'core skills',
            'professional skills', 'areas of capability', 'area of capability',
            'areas of capabilities', 'area of capabilities', 'capabilities',
            'capability', 'core competencies', 'core competency', 'competencies',
            'competency', 'key competencies', 'areas of expertise', 'area of expertise',
            'expertise', 'strengths', 'key strengths', 'core strengths', 'experience',
            'professional experience', 'work experience', 'employment history',
            'work history', 'education', 'educational details', 'education details',
            'academic details', 'academics', 'certifications', 'projects',
            'achievements', 'awards', 'declaration', 'references',
        ];

        $businessOrRolePattern = '/\b(?:'
            . 'bank|banking|limited|ltd|pvt|private|company|corporation|corp|technologies|technology'
            . '|solutions|services|industries|enterprise|enterprises|consulting|consultancy|infotech'
            . '|software|systems|group|finance|financial|insurance|university|college|institute'
            . '|manager|maneger|manger|maner|management|deputy|developer|engineer|analyst|executive'
            . '|officer|head|consultant|specialist|associate|director|lead|architect|administrator'
            . '|coordinator|representative|recruiter|intern|trainee|president|assistant|supervisor'
            . '|relationship|branch|cluster|regional|region|area|sales|marketing|operations|operation'
            . '|wealth|portfolio|customer|service|business|designation|role'
            . ')\b/i';

        $knownOrganizationPattern = '/\b(?:'
            . 'icici|hdfc|axis|sbi|rbl|yes\s+bank|kotak|indusind|ujjivan|idfc|hsbc|citi|citibank'
            . '|tata|reliance|infosys|wipro|accenture|cognizant|capgemini|deloitte|amazon|google|microsoft'
            . ')\b/i';

        $isValidName = function (string $value) use (
            $blockedExact,
            $businessOrRolePattern,
            $knownOrganizationPattern
        ): bool {
            $value = trim(
                preg_replace('/\s+/u', ' ', $value) ?? $value,
                " \t\n\r\0\x0B,;|:-"
            );

            if ($value === '' || mb_strlen($value) > 60) {
                return false;
            }

            $lower = mb_strtolower($value, 'UTF-8');

            if (in_array($lower, $blockedExact, true)) {
                return false;
            }

            if (
                str_contains($value, '@')
                || preg_match('/https?:\/\/|www\.|linkedin|camscanner|scanned\s+(?:with|by)/i', $value)
                || preg_match('/\d/u', $value)
                || str_contains($value, ',')
                || str_contains($value, '|')
                || str_contains($value, ':')
                || preg_match('/[!?]/u', $value)
            ) {
                return false;
            }

            if (
                preg_match('/\b(?:summary|profile|objective|skill|skills|experience|employment|education|academic|certification|project|achievement|declaration|responsibilit|location|preferred|preference|contact|information|details)\w*\b/i', $value)
                || preg_match($businessOrRolePattern, $value)
                || preg_match($knownOrganizationPattern, $value)
            ) {
                return false;
            }

            if (! preg_match(
                "/^[\\p{L}][\\p{L}.'-]*(?:\\s+[\\p{L}][\\p{L}.'-]*){1,4}$/u",
                $value
            )) {
                return false;
            }

            $words = preg_split('/\s+/u', $value) ?: [];

            if (count($words) < 2 || count($words) > 5) {
                return false;
            }

            $connectorCount = 0;
            foreach ($words as $word) {
                if (in_array(
                    mb_strtolower($word, 'UTF-8'),
                    ['of', 'in', 'for', 'with', 'from', 'at', 'to', 'within', 'and'],
                    true
                )) {
                    $connectorCount++;
                }

                if (mb_strlen($word) > 20) {
                    return false;
                }
            }

            if ($connectorCount >= 2) {
                return false;
            }

            return true;
        };

        /* Priority 1: explicit name label in the first part of the resume. */
        foreach (array_slice($lines, 0, 35) as $line) {
            if (preg_match(
                '/^(?:name|candidate\s+name|full\s+name)\s*[:\-]\s*(.+)$/i',
                trim($line),
                $matches
            )) {
                $candidate = trim($matches[1]);

                if ($isValidName($candidate)) {
                    return mb_convert_case($candidate, MB_CASE_TITLE, 'UTF-8');
                }
            }
        }

        /*
         * Priority 2: header lines only. A likely name should normally appear
         * before contact/job/company/summary content. Do not scan deep into resume.
         */
        foreach (array_slice($lines, 0, 12) as $line) {
            $candidate = trim(preg_replace('/^(?:resume|cv)\s*[-–—:]\s*/iu', '', trim($line)));

            if ($isValidName($candidate)) {
                return mb_convert_case($candidate, MB_CASE_TITLE, 'UTF-8');
            }
        }

        return null;
    }


    private function extractCurrentLocation(
        string $text
    ): ?string {
        if (preg_match('/(?:^|\n)\s*(?:current\s+address|address)\s*:?\s*(.{0,1000})/isu', $text, $address)) {
            if (preg_match('/(?:^|\n|,)\s*([\p{L}][\p{L} .\'-]{1,40})\s*[-,]?\s*[1-9]\d{5}\b/u', $address[1], $postal)) {
                $city = trim($postal[1], " -,.\t");
                if ($this->isValidLocation($city, true) && !$this->looksLikeNonLocationResumeContent($city)) return $city;
            }
        }
        foreach (array_slice(explode("\n", $text), 0, 12) as $line) {
            if (preg_match('/\b([\p{L}][\p{L} .-]{1,35})\s*,\s*India\b/iu', $line, $m) && preg_match('/\b\d{6}\b/', $line)) {
                $city = trim($m[1]);
                if ($this->isValidLocation($city, true)) return $city;
            }
        }
        $labelPatterns = [
            '/(?:current\s+location|location|address)\s*[:\-]\s*([^\n|]+)/i',
            '/(?:based\s+in|residing\s+at)\s*[:\-]?\s*([^\n|]+)/i',
        ];

        foreach ($labelPatterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                $location = trim(preg_replace('/,\s*India\s*$/i','',$matches[1]));
                if (preg_match('/^[\p{L} .-]+(?:,\s*[\p{L} .-]+){0,2}$/u',$location) && strlen($location)<80 && !$this->looksLikeNonLocationResumeContent($location)) return $location;
                $location = $this->cleanLocation($matches[1]);

                if ($this->isValidLocation($location, true)) {
                    return $location;
                }
            }
        }

        $lines = preg_split('/\r\n|\r|\n/', $text);

        if (! is_array($lines)) {
            return null;
        }

        /*
         * Strongest fallback: contact line containing email/mobile.
         * Example:
         * Mumbai, India 421201 | 8879262032 | email@example.com
         */
        foreach (array_slice($lines, 0, 35) as $line) {
            $line = trim($line);

            if (
                ! str_contains($line, '@') &&
                ! preg_match('/(?:\+?91[\s\-]?)?[6-9]\d(?:[\s\-]?\d){8}/', $line)
            ) {
                continue;
            }

            $parts = preg_split('/\|/', $line) ?: [];

            foreach ($parts as $part) {
                if (
                    str_contains($part, '@') ||
                    preg_match('/(?:\+?91[\s\-]?)?[6-9]\d(?:[\s\-]?\d){8}/', $part)
                ) {
                    continue;
                }

                $location = $this->cleanLocation($part);

                if ($this->isValidLocation($location, false)) {
                    return $location;
                }
            }
        }

        /*
         * Some resumes put the postal address on the line immediately before
         * the mobile/email line. Do not return the whole address as location.
         * Extract only the trailing city when the line clearly looks like an
         * address. Example:
         * B 1002, Bhoomi Legend, Akurli Road, Kandivali (East) Mumbai
         * -> Mumbai
         */
        foreach (array_slice($lines, 0, 35) as $index => $line) {
            $line = trim($line);

            if (! $this->looksLikeAddressLine($line)) {
                continue;
            }

            $nextLine = trim((string) ($lines[$index + 1] ?? ''));
            $nearContact =
                str_contains($line, '@') ||
                preg_match('/(?:\+?91[\s\-]?)?[6-9]\d(?:[\s\-]?\d){8}/', $line) ||
                str_contains($nextLine, '@') ||
                preg_match('/(?:\+?91[\s\-]?)?[6-9]\d(?:[\s\-]?\d){8}/', $nextLine);

            if (! $nearContact) {
                continue;
            }

            $location = $this->extractCityFromAddressLine($line);

            if ($this->isValidLocation($location, true)) {
                return $location;
            }
        }

        /*
         * Header-location fallback. Many designed resumes extract the header
         * columns as separate lines, for example:
         *
         *   +91 97648 86611
         *   shounakdeshpande32@gmail.com
         *   Pune, Maharashtra
         *
         * In that layout the location line does not contain the phone/email.
         * Only inspect the small header area and accept a value when a known
         * Indian city can be identified. This deliberately avoids generic
         * comma-based guessing, so education/company text is never used as
         * current_location.
         */
        foreach (array_slice($lines, 0, 15) as $line) {
            $line = trim($line);

            if ($line === '' || $this->looksLikeNonLocationResumeContent($line)) {
                continue;
            }

            $city = $this->extractKnownIndianCity($line);

            if ($city !== null) {
                return $city;
            }
        }

        /*
         * No confident location evidence found. Keep it null rather than
         * populating a wrong value.
         */
        return null;
    }

    private function extractKnownIndianCity(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        static $cities = null;

        if ($cities === null) {
            $cities = [
            'Ahmedabad', 'Ajmer', 'Bangalore', 'Bengaluru', 'Bhopal',
            'Bhubaneswar', 'Chandigarh', 'Chennai', 'Coimbatore', 'Dehradun',
            'Delhi', 'Faridabad', 'Ghaziabad', 'Gurgaon', 'Gurugram',
            'Hyderabad', 'Indore', 'Jaipur', 'Jamshedpur', 'Kanpur',
            'Kochi', 'Kolkata', 'Lucknow', 'Ludhiana', 'Mangalore',
            'Mumbai', 'Mysore', 'Mysuru', 'Nagpur', 'Nashik',
            'Navi Mumbai', 'New Delhi', 'Noida', 'Patna', 'Pune',
            'Raipur', 'Rajkot', 'Ranchi', 'Surat', 'Thane',
            'Trivandrum', 'Thiruvananthapuram', 'Vadodara', 'Varanasi',
            'Vijayawada', 'Visakhapatnam',
        ];

        // Prefer longer city names first (e.g. Navi Mumbai before Mumbai).
        usort(
            $cities,
            static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a)
        );
        }

        foreach ($cities as $city) {
            if (preg_match(
                '/(?<![\p{L}])' . preg_quote($city, '/') . '(?![\p{L}])/iu',
                $value
            )) {
                // Normalize common historical/current spellings.
                return match (strtolower($city)) {
                    'bangalore' => 'Bengaluru',
                    'gurgaon' => 'Gurugram',
                    'mysore' => 'Mysuru',
                    'trivandrum' => 'Thiruvananthapuram',
                    default => $city,
                };
            }
        }

        return null;
    }

    private function looksLikeNonLocationResumeContent(string $line): bool
    {
        if (mb_strlen($line) > 150) {
            return true;
        }

        return preg_match(
            '/\b(?:summary|profile|objective|skills?|experience|employment|career|education|academia|qualification|certification|project|achievement|competenc|mba|bba|bca|mca|b\.?com|m\.?com|b\.?tech|m\.?tech|university|college|school|institute|finance|marketing|commerce|engineering|manager|developer|engineer|analyst|executive|officer|head|consultant|specialist|associate|director|lead|bank|limited|ltd\.?|pvt\.?|private)\b/i',
            $line
        ) === 1;
    }

    private function isValidLocation(
        ?string $location,
        bool $allowSingleCity = false
    ): bool {
        if (! $location) {
            return false;
        }

        $location = trim($location);

        if (
            strlen($location) > 80 ||
            str_contains($location, '@') ||
            str_contains($location, '|') ||
            preg_match('/[.!?]$/', $location) ||
            preg_match('/\b(summary|experience|skills|education|objective|profile|responsible|managing|leading|solving|decision-making|portfolio|revenue|customer|client|team|competencies|highlights|career|job|mba|bba|bcom|b\.?com|mcom|m\.?com|btech|b\.?tech|mtech|m\.?tech|bca|mca|degree|diploma|university|college|institute|school|finance|marketing|commerce|engineering)\b/i', $location)
        ) {
            return false;
        }

        if (
            preg_match(
                '/^[\p{L}][\p{L} .\'\-]{1,50},\s*[\p{L}][\p{L} .\'\-]{1,40}$/u',
                $location
            )
        ) {
            return true;
        }

        if (! $allowSingleCity) {
            return false;
        }

        return preg_match(
            '/^[\p{L}][\p{L} .\'\-]{1,40}$/u',
            $location
        ) === 1
            && str_word_count($location) <= 4;
    }

    private function looksLikeAddressLine(string $line): bool
    {
        if ($line === '' || strlen($line) > 180) {
            return false;
        }

        $hasAddressCue = preg_match(
            '/\b(road|rd\.?|street|st\.?|lane|ln\.?|nagar|colony|sector|block|apartment|apartments|flat|tower|building|society|east|west|north|south)\b/i',
            $line
        ) === 1;

        $hasStructure =
            substr_count($line, ',') >= 1 ||
            preg_match('/\b\d{1,6}\b/', $line) === 1;

        return $hasAddressCue && $hasStructure;
    }

    private function extractCityFromAddressLine(string $line): ?string
    {
        $line = trim($line);

        if ($line === '') {
            return null;
        }

        // Remove trailing postal code first if present.
        $line = preg_replace('/\s*[-,]?\s*\d{5,6}\s*$/', '', $line) ?? $line;
        $line = trim($line, " \t\n\r\0\x0B,-");

        // "Kandivali (East) Mumbai" -> "Mumbai"
        if (
            preg_match(
                '/\([^)]*\)\s*([\p{L}][\p{L} .\'\-]{1,40})$/u',
                $line,
                $matches
            )
        ) {
            return trim($matches[1]);
        }

        // Last comma-separated part if it is a plausible city.
        $parts = array_values(
            array_filter(
                array_map('trim', explode(',', $line)),
                fn ($value) => $value !== ''
            )
        );

        if ($parts !== []) {
            $last = (string) end($parts);

            if (
                preg_match('/^[\p{L}][\p{L} .\'\-]{1,40}$/u', $last) &&
                str_word_count($last) <= 4
            ) {
                return $last;
            }
        }

        return null;
    }

    private function cleanLocation(
        string $location
    ): ?string {
        $location = $this->cleanParsedFragment($location);

        $location = trim(
            $location,
            " \t\n\r\0\x0B-|"
        );

        /*
         * PDF text extraction can occasionally leave a standalone literal
         * "n" at a line boundary where a newline/control glyph existed.
         * Example: "n Gurgaon, India" -> "Gurgaon, India".
         */
        $location = preg_replace('/^n\s+(?=[\p{L}])/iu', '', $location) ?? $location;
        $location = preg_replace('/\s+n$/iu', '', $location) ?? $location;

        $location = preg_replace(
            '/\s*[–—-]\s*\d{5,6}\s*$/u',
            '',
            $location
        );

        $location = preg_replace(
            '/\s+\d{5,6}\s*$/',
            '',
            (string) $location
        );

        $location = trim((string) $location);

        if ($location === '') {
            return null;
        }

        /* Normalize common city naming without changing the rest of location. */
        $location = preg_replace('/\bGurgaon\b/iu', 'Gurugram', $location) ?? $location;
        $location = preg_replace('/\bBangalore\b/iu', 'Bengaluru', $location) ?? $location;

        return trim($location);
    }

    private function cleanParsedFragment(string $value): string
    {
        $value = trim(
            preg_replace('/\s+/u', ' ', $value) ?? $value
        );

        /* Remove common PDF/OCR separator glyphs from boundaries only. */
        $value = preg_replace('/^[■▪●•◆►➢✓✔]+\s*/u', '', $value) ?? $value;
        $value = preg_replace('/\s*[■▪●•◆►➢✓✔]+$/u', '', $value) ?? $value;

        /*
         * Some extracted PDFs expose a newline/control marker as literal "n".
         * Only strip it at a field boundary, never from inside real words.
         */
        $value = preg_replace('/^n\s+(?=[\p{L}])/iu', '', $value) ?? $value;
        $value = preg_replace('/\s+n$/iu', '', $value) ?? $value;

        return trim($value);
    }

    private function cleanParsedJobTitle(string $value): string
    {
        $value = $this->cleanParsedFragment($value);
        $value = preg_replace('/^[a-z]{2,30}\.(?=[A-Z][a-z])/', '', $value) ?? $value;
        $value = preg_replace('/\s*[|■▪●•]+\s*$/u', '', $value) ?? $value;
        $value = preg_replace('/\s+n$/iu', '', $value) ?? $value;

        return trim($value, " \t\n\r\0\x0B|,;:-");
    }

    private function cleanParsedCompanyName(string $value): string
    {
        $value = $this->cleanParsedFragment($value);

        /* Country suffix after a dash is location, not part of company name. */
        $value = preg_replace(
            '/\s*[–—-]\s*(?:India|UAE|United Arab Emirates|UK|United Kingdom|USA|United States)\s*$/iu',
            '',
            $value
        ) ?? $value;

        return trim($value, " \t\n\r\0\x0B|,;:-");
    }

    private function isStandaloneCompanyLine(string $line): bool
    {
        $line = $this->cleanParsedFragment($line);

        if (
            $line === ''
            || mb_strlen($line) > 120
            || preg_match('/^[•\-*▪●]/u', $line)
            || preg_match('/\b(?:19|20)\d{2}\b/', $line)
            || preg_match('/[.!?]\s*$/u', $line)
        ) {
            return false;
        }

        $words = preg_split('/\s+/u', $line) ?: [];

        if (count($words) > 12) {
            return false;
        }

        /* Responsibilities/descriptions must never become company names. */
        if (preg_match(
            '/\b(?:handling|managed|managing|overseeing|assisting|responsible|driving|coordinating|supervising|supporting|ensuring|working|worked|developed|delivered|providing|maintaining|executing|monitoring|advisory|clients?|customers?|operations?\s+for)\b/iu',
            $line
        )) {
            return false;
        }

        return $this->looksLikeCompanyName(
            $this->cleanParsedCompanyName($line)
        );
    }

    private function parseTitleDateLine(string $line): ?array
    {
        $line = $this->cleanParsedFragment($line);

        $monthPattern =
            '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|' .
            'Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|' .
            'Aug(?:ust)?|Sep(?:t(?:ember)?)?|' .
            'Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)';

        $startDatePattern =
            '(?:' .
                $monthPattern . '\s+(?:\d{1,2},?\s+)?(?:19|20)\d{2}' . '|\d{1,2}\s+' . $monthPattern . '\s+(?:19|20)\d{2}' . '|\d{1,2}[\/.\-]\d{1,2}[\/.\-](?:19|20)\d{2}' .
                '|' .
                '\d{1,2}[\/\-](?:19|20)\d{2}' .
                '|' .
                '(?:19|20)\d{2}' .
            ')';

        $endDatePattern =
            '(?:' .
                'Present|Current|Till\s+Date|Ongoing|Now' .
                '|' .
                $monthPattern . '\s+(?:\d{1,2},?\s+)?(?:19|20)\d{2}' . '|\d{1,2}\s+' . $monthPattern . '\s+(?:19|20)\d{2}' . '|\d{1,2}[\/.\-]\d{1,2}[\/.\-](?:19|20)\d{2}' .
                '|' .
                '\d{1,2}[\/\-](?:19|20)\d{2}' .
                '|' .
                '(?:19|20)\d{2}' .
            ')';

        /*
         * Examples:
         * InvestNow Specialist | Oct 2022 – Present
         * Assistant Vice President (AVP) n Nov 2024 – Present
         * Senior Analyst ■ June 2022 – October 2024
         */
        $pattern =
            '/^(.+?)\s*(?:[|■▪●•]\s*)?' .
            '(' . $startDatePattern . ')' .
            '\s*[–—-]\s*' .
            '(' . $endDatePattern . ')' .
            '$/iu';

        if (! preg_match($pattern, $line, $matches)) {
            return null;
        }

        $title = $this->cleanParsedJobTitle((string) ($matches[1] ?? ''));
        $startDate = trim((string) ($matches[2] ?? ''));
        $endDate = trim((string) ($matches[3] ?? ''));

        if (
            $title === ''
            || $startDate === ''
            || $endDate === ''
            || ! $this->looksLikeJobTitle($title)
        ) {
            return null;
        }

        return [
            'job_title' => $title,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ];
    }

    private function extractNoticePeriod(
        string $text
    ): ?string {
        $patterns = [
            '/notice\s+period\s*[:\-]?\s*(immediate(?:ly)?|\d+\s*(?:days?|weeks?|months?))/i',

            '/\b(immediate\s+joiner)\b/i',

            '/\b(available\s+immediately)\b/i',

            '/\b(\d+\s*(?:days?|weeks?|months?))\s+notice\b/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                $value = trim($matches[1]);

                if (
                    preg_match(
                        '/immediate/i',
                        $value
                    )
                ) {
                    return 'Immediate';
                }

                return ucwords(strtolower($value));
            }
        }

        return null;
    }


    private function extractGender(string $text): ?string
    {
        preg_match_all('/\b(?:gender|sex)\s*[:=\-]?\s*(male|female|other)\b/iu', $text, $matches);
        $values = array_unique(array_map('strtolower', $matches[1] ?? []));
        return count($values) === 1 ? ucfirst(reset($values)) : null;
    }


    private function extractDateOfBirth(string $text): ?string
    {
         $text = preg_replace('/(\d{1,2})\s*(?:st|nd|rd|th)(?=\s*[A-Za-z])/i', '$1', $text) ?? $text;
        preg_match_all('/\b(?:date\s+of\s+birth|d\.?o\.?b\.?|birth\s*date)\s*[:=\-]?\s*(\d{4}[\/.\-]\d{1,2}[\/.\-]\d{1,2}|\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}|\d{1,2}\s+[a-z]+\s+\d{4}|[a-z]+\s+\d{1,2},?\s+\d{4})(?!\d)/iu', $text, $matches);
        $dates = [];
        foreach ($matches[1] ?? [] as $value) {
            $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
            $value = str_replace(['/', '.', ','], ['-', '-', ''], $value);
            foreach (['Y-m-d', 'd-m-Y', 'd-m-y', 'd F Y', 'd M Y', 'F d Y', 'M d Y'] as $format) {
                $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
                $errors = DateTimeImmutable::getLastErrors();
                if ($date && (!$errors || (!$errors['warning_count'] && !$errors['error_count'])) && $date < new DateTimeImmutable('today') && (int)$date->format('Y') >= 1900) {
                    $dates[] = $date->format('Y-m-d'); break;
                }
            }
        }
        $dates = array_unique($dates);
        return count($dates) === 1 ? reset($dates) : null;
    }


    private function extractCurrentJobStatus(
        string $text,
        ?array $currentEmployment
    ): ?string {
        if (
            preg_match(
                '/(?:current\s+job\s+status|employment\s+status)\s*[:\-]\s*(employed|unemployed|self[\s\-]?employed|fresher|student)/i',
                $text,
                $matches
            )
        ) {
            return $this->normalizeJobStatus(
                $matches[1]
            );
        }

        if (
            preg_match(
                '/\b(?:not\s+currently\s+working|currently\s+unemployed)\b/i',
                $text
            )
        ) {
            return 'Unemployed';
        }

        if ($currentEmployment !== null) {
            return 'Employed';
        }

        if (
            preg_match(
                '/\b(?:fresher|fresh\s+graduate)\b/i',
                $text
            )
        ) {
            return 'Fresher';
        }

        return null;
    }

    private function normalizeJobStatus(
        string $status
    ): string {
        $status = strtolower(
            trim($status)
        );

        return match (true) {
            str_contains($status, 'self') =>
                'Self Employed',

            $status === 'unemployed' =>
                'Unemployed',

            $status === 'fresher' =>
                'Fresher',

            $status === 'student' =>
                'Student',

            default =>
                'Employed',
        };
    }

    private function extractRelocationPreference(
        string $text
    ): ?string {
        if (
            preg_match(
                '/\bnot\s+(?:open|willing)\s+to\s+relocate\b/i',
                $text
            )
        ) {
            return 'Not Open to Relocate';
        }

        if (
            preg_match(
                '/\b(?:open|willing)\s+to\s+relocate\b/i',
                $text
            )
        ) {
            return 'Open to Relocate';
        }

        if (
            preg_match(
                '/relocation\s+preference\s*[:\-]\s*([^\n,;]+)/i',
                $text,
                $matches
            )
        ) {
            return trim($matches[1]);
        }

        return null;
    }

    private function extractSummary(
        string $text
    ): ?string {
        if (preg_match('/\bPERSONAL[ \t]+PROFILE\b[ \t]*:?\s*(.+?)(?=\b(?:WORK EXPERIENCE|PROFESSIONAL EXPERIENCE|EDUCATIONAL HISTORY|EDUCATION|EMPLOYMENT HISTORY|SKILLS SUMMARY|OTHER INTERESTS?)\b|\z)/isu', $text, $profile)) {
            $value = trim(preg_replace('/\s+/u', ' ', $profile[1]) ?? $profile[1]);
            if (strlen($value) >= 60 && preg_match('/[.!?]/', $value)) return $value;
        }
        $sectionText = preg_replace(
            '/^(\s*)(PROFESSIONAL SUMMARY|PROFILE SUMMARY|CAREER SUMMARY|EXECUTIVE SUMMARY|PERSONAL PROFILE|SUMMARY|PROFILE|CAREER OBJECTIVE|OBJECTIVE|TECHNICAL SKILLS|KEY SKILLS|CORE SKILLS|SKILLS|PROFESSIONAL EXPERIENCE|WORK EXPERIENCE|EMPLOYMENT HISTORY|WORK HISTORY|EXPERIENCE|EDUCATION|EDUCATION AND TRAINING|PROJECTS|CERTIFICATIONS)[ \t]+(?=\S)/mi',
            '$1$2' . "\n",
            $text
        ) ?? $text;

        $sectionText = preg_replace('/^.*?\bPERSONAL PROFILE[ \t]*:?[ \t]*(?=\S)/mi', "PERSONAL PROFILE\n", $sectionText) ?? $sectionText;
        $section = $this->extractSection(
            $sectionText,
            [
                'PROFESSIONAL SUMMARY',
                'PROFILE SUMMARY',
                'CAREER SUMMARY',
                'EXECUTIVE SUMMARY',
                'PERSONAL PROFILE',
                'SUMMARY',
                'PROFILE',
                'CAREER OBJECTIVE',
                'OBJECTIVE',
            ],
            [
                'SKILLS SUMMARY',
                'OTHER INTEREST',
                'OTHER INTERESTS',
                'HOBBIES',
                'PERSONAL DETAILS',
                'TECHNICAL SKILLS',
                'KEY SKILLS',
                'CORE SKILLS',
                'SKILLS',
                'PROFESSIONAL EXPERIENCE',
                'WORK EXPERIENCE',
                'EMPLOYMENT HISTORY',
                'EXPERIENCE',
                'EDUCATION',
                'PROJECTS',
                'CERTIFICATIONS',
            ]
        );

        if (! $section && preg_match('/^[A-Z][A-Z &-]{5,70} PROFESSIONAL\s*\n(.+?)(?=\n\s*(?:PROFESSIONAL EXPERIENCE|WORK EXPERIENCE|EDUCATION)\s*\n)/ms', $text, $m)) $section=$m[1];
        if (! $section) {
            return null;
        }

        $section = preg_replace(
            '/^[-•●▪*]\s*/mu',
            '',
            $section
        );

        $section = preg_replace(
            '/\s+/',
            ' ',
            (string) $section
        );

        return trim(preg_replace('/^SUMMARY\s+/i', '', (string) $section) ?? $section);
    }

    private function extractEmploymentHistory(string $text): array
    {
        $history = array_merge($this->extractInlineJobs($text), $this->extractStructuredJobs($text));
        // Contact columns can interrupt a sentence in extracted PDF text.
        $clean = preg_replace('/^\s*(?:Contact|Phone|Email|Address)\s*:?\s*$\n?/mi', '', $text) ?? $text;
        $clean = preg_replace('/^.*(?:@|\+91\s*\d).*$/m', '', $clean) ?? $clean;
        $clean = preg_replace('/^\s*(?:[A-Z]{1,3}\.?\s*\d+\s+main|Opp\s*:.*)$/mi', '', $clean) ?? $clean;
        $date = '(?:\d{1,2}[\/.-]\d{1,2}[\/.-]\d{4}|\d{1,2}[\/-]\d{4}|[A-Za-z]{3,9}\s+\d{4}|\d{4})';
        $pattern = '/\b(?:currently\s+)?(?:worked|working|employed)\s+(?:at|in|with|for)\s+(.{2,180}?)\s+as\s+(.{2,100}?)\s*[.,]?\s*(?:from|since)\s+('.$date.')\s*(?:(?:to|until|through|[–—-])\s*('.$date.'|present|current|till?\s+date|ongoing|now))?/isu';
        preg_match_all($pattern, $clean, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $company = $this->cleanParsedCompanyName($m[1]);
            $title = $this->cleanParsedJobTitle($m[2]);
            $title = rtrim($title, '.');
            // An unclosed department parenthesis is not part of the employer name.
            if (preg_match('/^(.+?)\s*\(/u', $company, $parts)) $company = trim($parts[1]);
            $end = trim($m[4] ?? '');
            if ($end === '' && preg_match('/^currently\b/i', $m[0])) $end = 'Present';
            if ($end === '' || !$this->looksLikeJobTitle($title) || preg_match('/\b(?:worked|working|from|education)\b/i', $company)) continue;
            $startDate = $this->parseResumeDate($m[3], false);
            $endDate = $this->parseResumeDate($end, true);
            if (!$startDate || !$endDate || $endDate->format('Y-m') < $startDate->format('Y-m')) continue;
            $history[] = ['company_name'=>$company, 'job_title'=>$title, 'start_date'=>$m[3], 'end_date'=>$this->isCurrentDate($end)?'Present':$end, 'is_current'=>$this->isCurrentDate($end), 'location'=>null, 'description'=>null];
        }
        $section = $this->extractSection($text, ['PROFESSIONAL EXPERIENCE','WORK EXPERIENCE','EMPLOYMENT HISTORY','WORK HISTORY','EXPERIENCE','CAREER HISTORY'], ['EDUCATION','SKILLS','CERTIFICATIONS','PROJECTS','PERSONAL DETAILS','DECLARATION']);
        $lines = explode("\n", $section ?? '');
        foreach ($lines as $i => $line) {
            if (!preg_match('/^\s*([^|]{2,120})\s*\|\s*([^|]{2,180})\s*$/u', $line, $m)) continue;
            $range = $this->parseEmploymentDateRangeLine(trim($lines[$i+1] ?? ''));
            if (!$range) continue;
            $title = trim($m[1]); $company = trim($m[2]);
            if (!$this->looksLikeJobTitle($title) && $this->looksLikeJobTitle($company)) { [$title,$company] = [$company,$title]; }
            if (!$this->looksLikeJobTitle($title)) continue;
            $start = $this->parseResumeDate($range['start_date'], false); $end = $this->parseResumeDate($range['end_date'], true);
            if (!$start || !$end || $start > $end) continue;
            $history[] = ['company_name'=>$company,'job_title'=>$title,'start_date'=>$range['start_date'],'end_date'=>$this->isCurrentDate($range['end_date'])?'Present':$range['end_date'],'is_current'=>$this->isCurrentDate($range['end_date']),'location'=>null,'description'=>null];
        }
        foreach ($this->extractLegacyEmploymentHistory($text) as $row) {
            $duplicate = false;
            foreach ($history as $existing) {
                if (strcasecmp($existing['company_name'], $row['company_name']) === 0 && strcasecmp($existing['job_title'], $row['job_title']) === 0) { $duplicate = true; break; }
            }
            if (!$duplicate && $this->validJobPair($row['job_title'] ?? '', $row['company_name'] ?? '')) $history[] = $row;
        }
        $unique=[];
        foreach ($history as $row) {
            if (!$this->validJobPair($row['job_title'] ?? '', $row['company_name'] ?? '')) continue;
            $row['job_title'] = $this->cleanParsedJobTitle($row['job_title']);
            $row['company_name'] = $this->repairJoinedWords($row['company_name']);
            $key=strtolower(trim($row['company_name']).'|'.trim($row['job_title']).'|'.($this->parseResumeDate($row['start_date'] ?? null,false)?->format('Y-m') ?? $row['start_date']));
            if (!isset($unique[$key])) $unique[$key]=$row;
            elseif (empty($unique[$key]['description']) && !empty($row['description'])) $unique[$key]['description']=$row['description'];
        }
        return array_values($unique);
    }

    private function extractInlineJobs(string $text): array
    {
        $section=$this->extractSection($text,['PROFESSIONAL EXPERIENCE','WORK EXPERIENCE','EMPLOYMENT HISTORY','WORK HISTORY','CAREER HISTORY','EXPERIENCE'],['EDUCATION','SKILLS','CERTIFICATIONS','PERSONAL DETAILS','DECLARATION']);
        $lines=array_values(array_filter(array_map('trim',explode("\n",$section??'')),'strlen'));
        $rows=[]; $active=null;
        foreach ($lines as $i=>$line) {
            $header=$line; $range=null; $duration=null; $consume=false;
            if (preg_match('/^(.+?)\s*\(([^()]*)\)\s*$/u',$line,$m)) {
                $range=$this->parseEmploymentDateRangeLine($m[2]);
                if ($range) $header=$m[1];
            }
            if (!$range && isset($lines[$i+1])) {
                $next=preg_replace('/\s*\([^()]*\)\s*$/u','',$lines[$i+1]);
                $range=$this->parseEmploymentDateRangeLine($next);
                if (!$range && preg_match('/^(\d+(?:\.\d+)?)\s*(?:years?|yrs?)$/i',$next,$d)) $duration=(int)round((float)$d[1]*12);
            }
            $pair=null;
            if (($range || $duration!==null) && !preg_match('/^[-•●▪*]/u',$header)) {
                $pieces=preg_split('/\s*\|\s*/u',$header,2);
                if (count($pieces)!==2) $pieces=preg_split('/\s+[–—-]\s+/u',$header,2);
                if (count($pieces)===2) {
                    [$a,$b]=array_map('trim',$pieces);
                    $role='/\b(?:manager|analyst|executive|officer|clerk|engineer|developer|director|consultant|specialist|associate|coordinator|lead|teacher|nurse|accountant|technician|supervisor|intern|cashier)\b/i';
                    if (preg_match($role,$a) && !preg_match($role,$b)) $pair=[$a,$b];
                    elseif (preg_match($role,$b)) $pair=[$b,$a];
                }
            }
            if ($pair && $this->validJobPair($pair[0],$pair[1])) {
                $location=null; $company=$pair[1];
                if (preg_match('/^(.+?),\s*([\p{L} .-]+)$/u',$company,$m)) { $company=$m[1]; $location=$m[2]; }
                $current=$range && $this->isCurrentDate($range['end_date']);
                $row=['company_name'=>$company,'job_title'=>$pair[0],'start_date'=>$range['start_date']??null,'end_date'=>$current?'Present':($range['end_date']??null),'is_current'=>(bool)$current,'location'=>$location,'description'=>null];
                if ($duration!==null) $row['_duration_months']=$duration;
                $rows[]=$row; $active=count($rows)-1; continue;
            }
            if ($active!==null && !$this->parseEmploymentDateRangeLine(preg_replace('/\s*\([^()]*\)\s*$/u','',$line)) && !preg_match('/^\d+(?:\.\d+)?\s*(?:years?|yrs?)$/i',$line)) {
                $rows[$active]['description']=trim(($rows[$active]['description']??'').' '.preg_replace('/^[-•●▪*]\s*/u','',$line));
            }
        }
        return $rows;
    }

    private function validJobPair(string $title, string $company): bool
    {
        return $this->looksLikeJobTitle($title) && $company !== '' && strlen($company) <= 180
            && !preg_match('/^(?:[-•●▪]|cross[- ]sold|provided|managed|acquired|conducted|maintained|responsible|delivered|developed|handled|supported|worked|working)\b/iu', $company)
            && !preg_match('/\b(?:including|responsibilities|date of birth)\b/i', $company)
            && !preg_match('/\b(?:19|20)\d{2}\b|@/', $title);
    }

    private function extractStructuredJobs(string $text): array
    {
        $section = $this->extractSection($text, ['WORK EXPERIENCE','PROFESSIONAL EXPERIENCE','EMPLOYMENT HISTORY','WORK HISTORY','CAREER HISTORY','EXPERIENCE'], ['EDUCATION','EDUCATIONAL HISTORY','EDUCATIONAL DETAILS','SKILLS','KEY SKILLS','CERTIFICATIONS','PROFESSIONAL CERTIFICATE','PERSONAL DETAILS','ACHIEVEMENTS','DECLARATION']);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $section ?? '')), 'strlen'));
        $rows = [];
        $anchors = [];
        foreach ($lines as $i => $line) {
            $company = ''; $title = ''; $location = null;
            $range = $this->parseEmploymentDateRangeLine($line);
            if (!$range && preg_match('/^(.+?)\s*\|\s*(.+)$/u',$line,$m)) {
                $range=$this->parseEmploymentDateRangeLine($m[2]);
                if ($range) { $company=preg_replace('/^Client:\s*/i','',$m[1]); $title=$lines[$i-1]??''; if (preg_match('/^[^()]+\)$/',$title)) $title=($lines[$i-2]??'').' '.$title; }
            }
            if (!$range) continue;
            if ($company==='') {
                $a=$lines[$i-2]??''; $b=$lines[$i-1]??''; $c=$lines[$i+1]??'';
                if ($this->looksLikeJobTitle($a) && !$this->looksLikeJobTitle($b)) { $title=$a; $company=$b; }
                elseif ($this->looksLikeJobTitle($b)) { $title=$b; $company=$a; }
                elseif ($this->looksLikeJobTitle($c)) { $title=$c; $company=$b; }
                if (preg_match('/^(.+?)\s*\|\s*(.+)$/u',$b,$m) && $this->looksLikeJobTitle($m[1])) { $title=$m[1]; $company=$m[2]; }
            }
            if (preg_match('/^(.+?\b(?:Ltd\.?|Limited|Inc\.?|LLP))\s+[-–—]\s+(.+)$/iu',$company,$m)) { $company=$m[1]; $location=$m[2]; }
            if (!$this->validJobPair($title,$company)) continue;
            $start=$this->parseResumeDate($range['start_date'],false); $end=$this->parseResumeDate($range['end_date'],true);
            if (!$start || !$end || $start>$end) continue;
            $startText=$range['start_date'];
            if (preg_match('/\d{1,2},?\s+(?:19|20)\d{2}$/',$startText) && preg_match('/[a-z]/i',$startText)) $startText=$start->format('d/m/Y');
            $anchors[] = ['start' => $i, 'header' => max(0, $i - (str_contains($line, '|') ? 1 : (isset($m[1]) && str_contains($lines[$i-1] ?? '', '|') ? 1 : 2))), 'title_after' => ($lines[$i+1] ?? '') === $title];
            $rows[]=['company_name'=>trim($company),'job_title'=>trim($title),'start_date'=>$startText,'end_date'=>$this->isCurrentDate($range['end_date'])?'Present':$range['end_date'],'is_current'=>$this->isCurrentDate($range['end_date']),'location'=>$location,'description'=>null];
        }
        foreach ($anchors as $k => $anchor) {
            $from = $anchor['start'] + 1 + (int) $anchor['title_after'];
            $to = $anchors[$k+1]['header'] ?? count($lines);
            $items = [];
            for ($j = $from; $j < $to; $j++) {
                $line = trim($lines[$j]);
                if (preg_match('/(?:@|\+91\s*\d|CONTACT ME AT)/i', $line)) break;
                if (preg_match('/^(?:key responsibilities|responsibilities|duties|role and responsibilities)\s*:?$/i', $line)) continue;
                if (preg_match('/^(?:education|educational history|skills summary|other interests|personal details|achievements|certifications)\b/i', $line)) break;
                if (preg_match('/^[-•●▪*]\s*(.+)$/u', $line, $b) && preg_match('/\p{L}/u', $b[1])) $items[] = $b[1];
                elseif ($items && ! $this->parseEmploymentDateRangeLine($line) && ! $this->looksLikeJobTitle($line)) $items[count($items)-1] .= ' '.$line;
            }
            if ($items) $rows[$k]['description'] = implode(' ', $items);
        }
        return $rows;
    }

    private function extractCertifications(string $text): array
    {
        $section=$this->extractSection($text,['CERTIFICATIONS','CERTIFICATES','PROFESSIONAL CERTIFICATE','PROFESSIONAL CERTIFICATIONS','COURSES & CERTIFICATIONS','COURSES AND CERTIFICATIONS'],['PERSONAL DETAILS','DECLARATION','EDUCATION','SKILLS','ACHIEVEMENTS']);
        $rows=[];
        foreach (explode("\n",$section??'') as $line) {
            $line=trim(preg_replace('/^[\s•●▪*–-]+/u','',$line));
            if ($line!=='' && strlen($line)<=180) $rows[]=['name'=>$line,'institution'=>null,'year'=>null];
        }
        return $rows;
    }

    private function extractPreviousExperiences(array $history): array
    {
        $rows = [];
        foreach ($history as $row) {
            if ($row['is_current'] ?? false) continue;
            $parts = isset($row['_duration_months']) ? ['years'=>intdiv($row['_duration_months'],12),'months'=>$row['_duration_months']%12] : $this->calculateExperienceFromEmployment([$row]);
            $years = $parts['years']; $months = $parts['months'];
            $rows[] = ['company_name'=>$row['company_name'], 'job_title'=>$row['job_title'], 'experience'=>$years === null ? null : round($years + $months / 12, 2), 'experience_year'=>$years, 'experience_month'=>$months];
        }
        return $rows;
    }

    private function extractEducation(string $text): array
    {
        $rows = [];
        $degree = '(?:MBA|MCA|BCA|BBA|Ph\.?D|[BM]\.?\s*(?:COM|TECH|SC|A|E)|PUC|HSC|SSC|Diploma|12th|10th)';
        preg_match_all('/\b('.$degree.')\s+(?:from|at)\s+(.{2,180}?)[,\s]+((?:19|20)\d{2})\b/isu', $text, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            if (preg_match('/\b(?:worked|working|experience|declaration)\b/i', $m[2])) continue;
            $rows[] = ['qualification'=>$this->extractHighestEducation($m[1]) ?? strtoupper($m[1]), 'institution'=>$this->cleanParsedFragment($m[2]), 'year'=>$m[3]];
        }
        $section = $this->extractSection($text, ['EDUCATION','EDUCATIONAL HISTORY','EDUCATIONAL DETAILS','ACADEMIC QUALIFICATIONS','EDUCATIONAL QUALIFICATIONS','ACADEMIC BACKGROUND'], ['SKILLS','EXPERIENCE','CERTIFICATIONS','DECLARATION','PERSONAL DETAILS']);
        $section = preg_replace('/\s*\|\s*(?=(?:HSC|SSC|PUC|12th|10th)\b)/i', "\n", $section ?? '');
        $eduLines = array_values(array_filter(array_map('trim', explode("\n", $section ?? '')), 'strlen'));
        foreach ($eduLines as $i => $line) {
            $line = trim(preg_replace('/^[\s•●▪*–-]+/u','',$line));
            if (!preg_match('/^(Master of [A-Za-z ]+|Bachelor (?:of|in) [A-Za-z ]+|BMS|Associate of [A-Za-z ]+|MMS|MBA|MCA|BCA|BBA|[BM]\.?(?:Com|Tech|Sc|A|E)|Ph\.?D|Diploma|Post Graduate Diploma|Bachelor[’\x27]s|Higher Secondary|Secondary Examination|PUC|HSC|SSC)\b/iu', $line)) continue;
            $qualification = $this->extractHighestEducation($line) ?? $line;
            if (preg_match('/^Diploma\s+in\s+[^|,]+/i', $line, $dm)) $qualification = trim($dm[0]);
            if (preg_match('/\b(?:pursuing|ongoing|in progress)\b/i',$line)) $qualification = $line;
            $exists = false;
            foreach ($rows as $row) if (strcasecmp($row['qualification'],$qualification)===0) $exists=true;
            if (!$exists) {
                $institution = null; $year = null;
                $block = $line;
                foreach (array_slice($eduLines, $i+1, 2) as $next) {
                    if (preg_match('/^(?:MBA|BBA|BCA|MCA|Bachelor|Master|Diploma|Post Graduate|Higher Secondary|Secondary Examination|[BM]\.?(?:Com|Tech|Sc))\b/i', $next)) break;
                    $block .= ' ' . $next;
                    if ($institution === null && preg_match('/\b(?:university|college|institute|institution|school|board)\b/i', $next)) $institution = trim(preg_replace('/[\s–—-]*(?:19|20)\d{2}\s*$/u','',$next));
                }
                if (preg_match_all('/\b((?:19|20)\d{2})\b/', $line, $ym) || preg_match_all('/\b((?:19|20)\d{2})\b/', $block, $ym)) $year=end($ym[1]);
                if (preg_match('/(?:\||\s[–—-]\s|,\s)\s*([^|]+?)(?:\s*\((?:19|20)\d{2}[^)]*\)|$)/u', $line, $im) && preg_match('/\b(?:university|college|institute|institution|school|board|academy)\b/i',$im[1])) $institution=trim($im[1]);
                if ($institution === null && $i>0 && !preg_match('/^Diploma\b/i', $line) && preg_match('/\b(?:university|college|institute|institution|school|board)\b/i',$eduLines[$i-1])) $institution=$eduLines[$i-1];
                $rows[]=['qualification'=>$qualification,'institution'=>$institution,'year'=>$year];
            }
        }
        return $rows;
    }

    private function extractLegacyEmploymentHistory(
        string $text
    ): array {
        $sectionText = preg_replace(
            '/^(\s*)(PROFESSIONAL EXPERIENCE|WORK EXPERIENCE|EMPLOYMENT HISTORY|WORK HISTORY|EXPERIENCE|CAREER HIGHLIGHTS|CAREER EXPERIENCE|PROJECTS|EDUCATION|EDUCATION AND TRAINING|ACADEMIA|CERTIFICATIONS|TECHNICAL SKILLS|KEY SKILLS|SKILLS|ACHIEVEMENTS|PERSONAL DETAILS|DECLARATION|AVOWAL)[ \t]+(?=\S)/mi',
            '$1$2' . "\n",
            $text
        ) ?? $text;

        $section = $this->extractSection(
            $sectionText,
            [
                'PROFESSIONAL EXPERIENCE',
                'WORK EXPERIENCE',
                'EMPLOYMENT HISTORY',
                'WORK HISTORY',
                'EXPERIENCE',
                'CAREER HIGHLIGHTS',
                'CAREER EXPERIENCE',
            ],
            [
                'PROJECTS',
                'EDUCATION',
                'EDUCATION AND TRAINING',
                'ACADEMIA',
                'CERTIFICATIONS',
                'TECHNICAL SKILLS',
                'KEY SKILLS',
                'SKILLS',
                'ACHIEVEMENTS',
                'PERSONAL DETAILS',
                'DECLARATION',
                'AVOWAL',
            ]
        );

        if (! $section) {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $section);

        if (! is_array($lines)) {
            return [];
        }

        $history = [];
        $currentIndex = null;

        // Layout A: title + dates, then company/location.
        $pendingTitle = null;
        $pendingStart = null;
        $pendingEnd = null;

        // Layout B: company/location + dates, then title.
        $pendingCompany = null;
        $pendingLocation = null;
        $pendingCompanyStart = null;
        $pendingCompanyEnd = null;

        /*
         * Common layout C:
         * HDFC Securities
         * InvestNow Specialist | Oct 2022 – Present
         */
        $pendingStandaloneCompany = null;

        /*
         * Common layout D:
         * Preferred Relationship Manager – HDFC Bank
         * Dhaurra Mafi Branch, Aligarh
         * January 2025 – Present
         */
        $pendingRoleCompanyTitle = null;
        $pendingRoleCompanyName = null;
        $pendingRoleCompanyLocation = null;

        foreach ($lines as $line) {
            $line = $this->cleanParsedFragment(trim($line));

            if ($line === '') {
                continue;
            }

            /*
             * Date-only employment line must be handled before the generic
             * "title + date range" parser. Otherwise a line such as
             * "January 2025 – Present" can incorrectly become:
             * job_title = January, start_date = 2025.
             */
            $dateOnlyRange = $this->parseEmploymentDateRangeLine($line);

            if (
                $dateOnlyRange !== null
                && $pendingRoleCompanyTitle !== null
                && $pendingRoleCompanyName !== null
            ) {
                $history[] = [
                    'company_name' => $pendingRoleCompanyName,
                    'job_title' => $pendingRoleCompanyTitle,
                    'start_date' => $dateOnlyRange['start_date'],
                    'end_date' => $dateOnlyRange['end_date'],
                    'is_current' => $this->isCurrentDate(
                        $dateOnlyRange['end_date']
                    ),
                    'location' => $pendingRoleCompanyLocation,
                    'description_items' => [],
                ];

                $currentIndex = count($history) - 1;
                $pendingRoleCompanyTitle = null;
                $pendingRoleCompanyName = null;
                $pendingRoleCompanyLocation = null;
                $pendingStandaloneCompany = null;
                $pendingTitle = $pendingStart = $pendingEnd = null;
                $pendingCompany = $pendingLocation = null;
                $pendingCompanyStart = $pendingCompanyEnd = null;
                continue;
            }

            /*
             * Role + Company without dates on the same line.
             * Example: Preferred Relationship Manager – HDFC Bank
             */
            $roleCompany = $this->parseRoleCompanyLine($line);

            if ($roleCompany !== null) {
                $pendingRoleCompanyTitle = $roleCompany['job_title'];
                $pendingRoleCompanyName = $roleCompany['company_name'];
                $pendingRoleCompanyLocation = $roleCompany['location'];

                $pendingStandaloneCompany = null;
                $pendingTitle = $pendingStart = $pendingEnd = null;
                $pendingCompany = $pendingLocation = null;
                $pendingCompanyStart = $pendingCompanyEnd = null;
                continue;
            }

            /*
             * When role/company is already known, allow the next short line to
             * contribute only a location. Never promote it to title/company.
             */
            if (
                $pendingRoleCompanyTitle !== null
                && $pendingRoleCompanyName !== null
                && $dateOnlyRange === null
            ) {
                $candidateLocation = $this->cleanLocation($line);

                if (
                    $candidateLocation !== null
                    && $this->isValidLocation($candidateLocation, false)
                    && ! $this->looksLikeJobTitle($line)
                    && ! $this->looksLikeCompanyName($line)
                    && ! preg_match('/^[•\-*▪●]/u', $line)
                ) {
                    $pendingRoleCompanyLocation = $candidateLocation;
                    continue;
                }
            }

            $header = $this->parseEmploymentHeader($line);

            if ($header !== null) {
                $history[] = $header;
                $currentIndex = count($history) - 1;

                $pendingTitle = $pendingStart = $pendingEnd = null;
                $pendingCompany = $pendingLocation = null;
                $pendingCompanyStart = $pendingCompanyEnd = null;
                $pendingStandaloneCompany = null;
                $pendingRoleCompanyTitle = null;
                $pendingRoleCompanyName = null;
                $pendingRoleCompanyLocation = null;
                continue;
            }

            /*
             * Layout C example:
             * HDFC Securities
             * InvestNow Specialist | Oct 2022 – Present
             *
             * Or:
             * IIFL Capital Services Ltd. – India
             * Assistant Vice President (AVP) n Nov 2024 – Present
             */
            if ($pendingStandaloneCompany !== null) {
                $titleWithDates = $this->parseTitleDateLine($line);

                if ($titleWithDates !== null) {
                    $history[] = [
                        'company_name' => $pendingStandaloneCompany,
                        'job_title' => $titleWithDates['job_title'],
                        'start_date' => $titleWithDates['start_date'],
                        'end_date' => $titleWithDates['end_date'],
                        'is_current' => $this->isCurrentDate(
                            $titleWithDates['end_date']
                        ),
                        'location' => null,
                        'description_items' => [],
                    ];

                    $currentIndex = count($history) - 1;
                    $pendingStandaloneCompany = null;
                    $pendingTitle = $pendingStart = $pendingEnd = null;
                    $pendingCompany = $pendingLocation = null;
                    $pendingCompanyStart = $pendingCompanyEnd = null;
                    continue;
                }

                /*
                 * If the next line is clearly a responsibility/bullet, discard
                 * the pending company rather than associating unrelated content.
                 */
                if (
                    preg_match('/^[•\-*▪●]/u', $line)
                    || preg_match('/\b(?:handling|managed|managing|overseeing|assisting|responsible|driving|coordinating|supervising)\b/iu', $line)
                ) {
                    $pendingStandaloneCompany = null;
                }
            }

            if ($this->isStandaloneCompanyLine($line)) {
                $pendingStandaloneCompany = $this->cleanParsedCompanyName($line);
                continue;
            }

            /*
             * Layout B example:
             * TATA CAPITAL LTD. – Mumbai Jul 2025 – Till Date
             * Cluster Head – Wealth (M5)
             */
            $companyWithDates = $this->parseCompanyLocationDateLine($line);

            if ($companyWithDates !== null) {
                $pendingCompany = $this->cleanParsedCompanyName($companyWithDates['company_name']);
                $pendingLocation = $companyWithDates['location'];
                $pendingCompanyStart = $companyWithDates['start_date'];
                $pendingCompanyEnd = $companyWithDates['end_date'];

                $pendingTitle = $pendingStart = $pendingEnd = null;
                continue;
            }

            if ($pendingCompany !== null) {
                if ($this->looksLikeJobTitle($line)) {
                    $history[] = [
                        'company_name' => $pendingCompany,
                        'job_title' => $this->cleanParsedJobTitle($line),
                        'start_date' => $pendingCompanyStart,
                        'end_date' => $pendingCompanyEnd,
                        'is_current' => $this->isCurrentDate(
                            (string) $pendingCompanyEnd
                        ),
                        'location' => $pendingLocation,
                        'description_items' => [],
                    ];

                    $currentIndex = count($history) - 1;
                    $pendingCompany = $pendingLocation = null;
                    $pendingCompanyStart = $pendingCompanyEnd = null;
                    continue;
                }

                // Do not let a bullet/description become a job title.
                if (preg_match('/^[•\-*▪●]/u', $line)) {
                    $pendingCompany = $pendingLocation = null;
                    $pendingCompanyStart = $pendingCompanyEnd = null;
                }
            }

            /*
             * Layout A example:
             * Regional Head - NRI Banking 04/2025 - Current
             * Ujjivan Small Finance Bank, Mumbai, India
             */
            if (
                $dateOnlyRange === null
                && preg_match(
                '/^(.+?)\s+((?:\d{1,2}[\/\-](?:19|20)\d{2}|(?:19|20)\d{2}|(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\s+(?:19|20)\d{2}))\s*[–—\-]\s*(Present|Current|Till\s+Date|Ongoing|Now|\d{1,2}[\/\-](?:19|20)\d{2}|(?:19|20)\d{2}|(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\s+(?:19|20)\d{2})$/iu',
                $line,
                $matches
            )) {
                $pendingTitle = $this->cleanParsedJobTitle((string) $matches[1]);
                $pendingStart = trim($matches[2]);
                $pendingEnd = trim($matches[3]);
                continue;
            }

            if ($pendingTitle !== null) {
                $companyLine = trim($line);
                $parts = array_map('trim', explode(',', $companyLine));
                $companyName = $parts[0] ?? '';
                $location = count($parts) >= 2
                    ? trim(implode(', ', array_slice($parts, 1)))
                    : null;

                $companyName = $this->cleanParsedCompanyName($companyName);

                if (
                    $companyName !== '' &&
                    strlen($companyName) <= 120 &&
                    $this->isStandaloneCompanyLine($companyName)
                ) {
                    $cleanedLocation = $this->cleanLocation((string) $location);

                    $history[] = [
                        'company_name' => $companyName,
                        'job_title' => $pendingTitle,
                        'start_date' => $pendingStart,
                        'end_date' => $pendingEnd,
                        'is_current' => $this->isCurrentDate(
                            (string) $pendingEnd
                        ),
                        'location' => $this->isValidLocation(
                            $cleanedLocation,
                            false
                        )
                            ? $cleanedLocation
                            : null,
                        'description_items' => [],
                    ];

                    $currentIndex = count($history) - 1;
                    $pendingTitle = $pendingStart = $pendingEnd = null;
                    continue;
                }
            }

            if (
                $currentIndex !== null &&
                preg_match('/^[-•●▪*]\s*(.+)$/u', $line, $matches)
            ) {
                $description = trim($matches[1]);

                if ($description !== '') {
                    $history[$currentIndex]['description_items'][] = $description;
                }
            }
        }

        return array_map(
            function (array $item): array {
                $descriptionItems = $item['description_items'] ?? [];
                unset($item['description_items']);

                $item['description'] = empty($descriptionItems)
                    ? null
                    : implode(' ', $descriptionItems);

                return $item;
            },
            $history
        );
    }

    private function parseEmploymentDateRangeLine(string $line): ?array
    {
        $line = $this->cleanParsedFragment($line);

        $monthPattern =
            '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|' .
            'Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|' .
            'Aug(?:ust)?|Sep(?:t(?:ember)?)?|' .
            'Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)';

        $datePattern =
            '(?:' .
                $monthPattern . '\s+(?:\d{1,2},?\s+)?(?:19|20)\d{2}' . '|\d{1,2}\s+' . $monthPattern . '\s+(?:19|20)\d{2}' . '|\d{1,2}[\/.\-]\d{1,2}[\/.\-](?:19|20)\d{2}' .
                '|' .
                '\d{1,2}[\/\-](?:19|20)\d{2}' .
                '|' .
                '(?:19|20)\d{2}' .
            ')';

        $endPattern =
            '(?:Present|Current|Till\s+Date|Ongoing|Now|' .
            $datePattern . ')';

        if (! preg_match(
            '/^(' . $datePattern . ')\s*[–—-]\s*(' . $endPattern . ')$/iu',
            $line,
            $matches
        )) {
            return null;
        }

        return [
            'start_date' => trim((string) ($matches[1] ?? '')),
            'end_date' => trim((string) ($matches[2] ?? '')),
        ];
    }

    private function parseRoleCompanyLine(string $line): ?array
    {
        $line = $this->cleanParsedFragment($line);

        if (
            $line === ''
            || mb_strlen($line) > 180
            || $this->parseEmploymentDateRangeLine($line) !== null
        ) {
            return null;
        }

        /*
         * Examples:
         * Preferred Relationship Manager – HDFC Bank
         * YES Premia Relationship Manager – YES Bank | Aligarh
         * Burgundy Relationship Manager – Axis Bank | Noida
         */
        if (! preg_match(
            '/^(.+?)\s*[–—-]\s*(.+?)(?:\s*\|\s*(.+))?$/u',
            $line,
            $matches
        )) {
            return null;
        }

        $title = $this->cleanParsedJobTitle(
            (string) ($matches[1] ?? '')
        );

        $company = $this->cleanParsedCompanyName(
            (string) ($matches[2] ?? '')
        );

        if (
            $title === ''
            || $company === ''
            || ! $this->looksLikeJobTitle($title)
            || ! $this->looksLikeCompanyName($company)
        ) {
            return null;
        }

        $location = null;

        if (! empty($matches[3])) {
            $candidateLocation = $this->cleanLocation(
                (string) $matches[3]
            );

            if ($this->isValidLocation($candidateLocation, false)) {
                $location = $candidateLocation;
            }
        }

        return [
            'job_title' => $title,
            'company_name' => $company,
            'location' => $location,
        ];
    }

    private function parseCompanyLocationDateLine(
        string $line
    ): ?array {
        $monthPattern =
            '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|' .
            'Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|' .
            'Aug(?:ust)?|Sep(?:t(?:ember)?)?|' .
            'Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)';

        $startDatePattern =
            '(?:' .
                $monthPattern . '\s+(?:\d{1,2},?\s+)?(?:19|20)\d{2}' . '|\d{1,2}\s+' . $monthPattern . '\s+(?:19|20)\d{2}' . '|\d{1,2}[\/.\-]\d{1,2}[\/.\-](?:19|20)\d{2}' .
                '|' .
                '\d{1,2}[\/\-](?:19|20)\d{2}' .
                '|' .
                '(?:19|20)\d{2}' .
            ')';

        $endDatePattern =
            '(?:' .
                'Present|Current|Till\s+Date|Ongoing|Now' .
                '|' .
                $monthPattern . '\s+(?:\d{1,2},?\s+)?(?:19|20)\d{2}' . '|\d{1,2}\s+' . $monthPattern . '\s+(?:19|20)\d{2}' . '|\d{1,2}[\/.\-]\d{1,2}[\/.\-](?:19|20)\d{2}' .
                '|' .
                '\d{1,2}[\/\-](?:19|20)\d{2}' .
                '|' .
                '(?:19|20)\d{2}' .
            ')';

        $pattern =
            '/^(.+?)\s*[–—\-]\s*' .
            '([\p{L}][\p{L} .\'()\-]{1,60}?)\s+' .
            '(' . $startDatePattern . ')' .
            '\s*[–—\-]\s*' .
            '(' . $endDatePattern . ')' .
            '$/iu';

        if (! preg_match($pattern, trim($line), $matches)) {
            return null;
        }

        $company = $this->cleanParsedCompanyName((string) ($matches[1] ?? ''));
        $location = $this->cleanLocation(trim($matches[2] ?? ''));
        $startDate = trim($matches[3] ?? '');
        $endDate = trim($matches[4] ?? '');

        if (
            $company === '' ||
            $startDate === '' ||
            $endDate === '' ||
            ! $this->looksLikeCompanyName($company)
        ) {
            return null;
        }

        return [
            'company_name' => $company,
            'location' => $this->isValidLocation($location, true)
                ? $location
                : null,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ];
    }

    private function looksLikeCompanyName(string $value): bool
    {
        $value = trim($value);

        if ($value === '' || strlen($value) > 120) {
            return false;
        }

        return preg_match(
            '/\b(bank|ltd\.?|limited|capital|finance|financial|securities|insurance|company|co\.?|technologies|technology|solutions|services|consulting|consultancy|corporation|corp\.?|pvt\.?|private|llp|inc\.?|associates|group|holdings|investments?|wealth|advisory|broking)\b/i',
            $value
        ) === 1;
    }

    private function looksLikeJobTitle(string $line): bool
    {
        if (
            $line === '' ||
            strlen($line) > 120 ||
            str_contains($line, '@') ||
            preg_match('/^[•\-*▪●]/u', $line) ||
            preg_match('/\b(accountable|managed|managing|responsible|implemented|ensured|monitored|determined|maintained|handling|guidance|conducting|leading|driving|delivered|collaborating|created|acquired)\b/i', $line)
        ) {
            return false;
        }

        if (str_word_count(strip_tags($line)) > 12) {
            return false;
        }

        return preg_match(
            '/\b(head|manager|vice\s+president|president|director|lead|officer|executive|analyst|developer|engineer|consultant|specialist|associate|relationship|branch|cluster|area|regional|business|sales|service|rm|recruiter|coordinator|architect|designer|teacher|accountant|intern|technician|supervisor|officer|clerk|cashier|nurse|driver|chef|mechanic|electrician)\b/i',
            $line
        ) === 1;
    }

    private function parseEmploymentHeader(string $line): ?array
{
    $line = trim($line);

    if ($line === '') {
        return null;
    }

    $monthPattern =
        '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|' .
        'Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|' .
        'Aug(?:ust)?|Sep(?:t(?:ember)?)?|' .
        'Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)';

    $startDatePattern =
        '(?:' .
            $monthPattern . '\s+(?:\d{1,2},?\s+)?(?:19|20)\d{2}' . '|\d{1,2}\s+' . $monthPattern . '\s+(?:19|20)\d{2}' . '|\d{1,2}[\/.\-]\d{1,2}[\/.\-](?:19|20)\d{2}' .
            '|' .
            '\d{1,2}[\/\-](?:19|20)\d{2}' .
            '|' .
            '(?:19|20)\d{2}' .
        ')';

    $endDatePattern =
        '(?:' .
            'Present|Current|Till\s+Date|Ongoing|Now' .
            '|' .
            $monthPattern . '\s+(?:\d{1,2},?\s+)?(?:19|20)\d{2}' . '|\d{1,2}\s+' . $monthPattern . '\s+(?:19|20)\d{2}' . '|\d{1,2}[\/.\-]\d{1,2}[\/.\-](?:19|20)\d{2}' .
            '|' .
            '\d{1,2}[\/\-](?:19|20)\d{2}' .
            '|' .
            '(?:19|20)\d{2}' .
        ')';

    $dateRangePattern =
        '(' . $startDatePattern . ')' .
        '\s*[–—\-]\s*' .
        '(' . $endDatePattern . ')';

    $patterns = [
        /*
         * Company - Job Title (June 2023 - Present)
         */
        [
            'pattern' =>
                '/^(.+?)\s*[–—\-]\s*(.+?)\s*\(\s*' .
                $dateRangePattern .
                '\s*\)$/iu',

            'company_group' => 1,
            'title_group' => 2,
            'start_group' => 3,
            'end_group' => 4,
        ],

        /*
         * Job Title | Company | June 2023 - Present
         */
        [
            'pattern' =>
                '/^(.+?)\s*\|\s*(.+?)\s*\|\s*' .
                $dateRangePattern .
                '$/iu',

            'company_group' => 2,
            'title_group' => 1,
            'start_group' => 3,
            'end_group' => 4,
        ],

        /*
         * Job Title - Company | June 2023 - Present
         */
        [
            'pattern' =>
                '/^(.+?)\s*[–—\-]\s*(.+?)\s*\|\s*' .
                $dateRangePattern .
                '$/iu',

            'company_group' => 2,
            'title_group' => 1,
            'start_group' => 3,
            'end_group' => 4,
        ],

        /*
         * Company, Job Title (June 2023 - Present)
         */
        [
            'pattern' =>
                '/^(.+?),\s*(.+?)\s*\(\s*' .
                $dateRangePattern .
                '\s*\)$/iu',

            'company_group' => 1,
            'title_group' => 2,
            'start_group' => 3,
            'end_group' => 4,
        ],
    ];

    foreach ($patterns as $configuration) {
        $matched = preg_match(
            $configuration['pattern'],
            $line,
            $matches
        );

        if ($matched !== 1) {
            continue;
        }

        $companyName = $this->cleanParsedCompanyName(
            (string) ($matches[$configuration['company_group']] ?? '')
        );

        $jobTitle = $this->cleanParsedJobTitle(
            (string) ($matches[$configuration['title_group']] ?? '')
        );

        $startDate = trim(
            $matches[$configuration['start_group']] ?? ''
        );

        $endDate = trim(
            $matches[$configuration['end_group']] ?? ''
        );

        if (
            $companyName === '' ||
            $jobTitle === '' ||
            $startDate === '' ||
            $endDate === ''
        ) {
            continue;
        }

        return [
            'company_name' => $companyName,
            'job_title' => $jobTitle,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'is_current' => $this->isCurrentDate($endDate),
            'location' => null,
            'description_items' => [],
        ];
    }

    return null;
}
    private function getCurrentEmployment(
        array $employmentHistory
    ): ?array {
        foreach ($employmentHistory as $employment) {
            if (($employment['is_current'] ?? false) !== true) {
                continue;
            }

            $company = $this->cleanParsedCompanyName(
                (string) ($employment['company_name'] ?? '')
            );
            $title = $this->cleanParsedJobTitle(
                (string) ($employment['job_title'] ?? '')
            );

            /*
             * Current employment is exposed only when both sides were actually
             * parsed. Never promote a company-only or title-only fragment.
             */
            if ($company === '' || $title === '') {
                continue;
            }

            if (
                preg_match('/\b(?:summary|objective|education|skills|responsibilities|achievement|project)\b/i', $company)
                || preg_match('/\b(?:summary|objective|education|skills|responsibilities|achievement|project)\b/i', $title)
            ) {
                continue;
            }

            $employment['company_name'] = $company;
            $employment['job_title'] = $title;

            return $employment;
        }

        /* Never use an older employment record as current employment. */
        return null;
    }


    private function extractTotalExperience(
        string $text,
        array $employmentHistory
    ): array {
        if ($employmentHistory) {
            $calculated = $this->calculateExperienceFromEmployment($employmentHistory);
            if ($calculated['years'] !== null) {
                $hasUndated = false;
                foreach ($employmentHistory as $row) if (isset($row['_duration_months']) && empty($row['start_date'])) $hasUndated = true;
                if (!$hasUndated) return $calculated;
                if (preg_match('/\b(\d+)\+?\s*years?\s+of\s+experience/i', $this->extractSummary($text) ?? '', $m) && (int)$m[1]*12 > $calculated['years']*12+$calculated['months']) return ['years'=>(int)$m[1],'months'=>0];
                return $calculated;
            }
        }
        $patterns = [
            '/(?:over|more than|approximately)?\s*(\d+)\+?\s*years?\s+of\s+(?:progressive|professional|work|industry)?\s*experience/i',
            '/(?:total\s+)?experience\s*(?:of|:|-)?\s*(\d+)\s*(?:years?|yrs?)\s*(?:and|,)?\s*(\d+)?\s*(?:months?|mos?)?/i',

            '/(\d+)\s*(?:years?|yrs?)\s*(\d+)\s*(?:months?|mos?)\s+(?:of\s+)?experience/i',

            '/(\d+(?:\.\d+)?)\+?\s*(?:years?|yrs?)\s+(?:of\s+)?experience/i',
        ];

        foreach ($patterns as $pattern) {
            if (
                ! preg_match(
                    $pattern,
                    $text,
                    $matches
                )
            ) {
                continue;
            }

            $yearsValue = (float) $matches[1];

            if (
                str_contains(
                    $matches[1],
                    '.'
                )
            ) {
                $years = (int) floor($yearsValue);

                $months = (int) round(
                    ($yearsValue - $years) * 12
                );

                return [
                    'years' => $years,
                    'months' => $months,
                ];
            }

            return [
                'years' => (int) $matches[1],

                'months' =>
                    isset($matches[2]) &&
                    $matches[2] !== ''
                        ? (int) $matches[2]
                        : 0,
            ];
        }

        return $this->calculateExperienceFromEmployment(
            $employmentHistory
        );
    }

    private function extractRelevantExperience(
        string $text
    ): array {
        $patterns = [
            '/(?:relevant\s+experience|experience\s+in\s+relevant\s+role)\s*[:\-]?\s*(\d+)\s*(?:years?|yrs?)\s*(?:and|,)?\s*(\d+)?\s*(?:months?|mos?)?/i',

            '/(?:relevant\s+experience|experience\s+in\s+relevant\s+role)\s*[:\-]?\s*(\d+(?:\.\d+)?)\s*(?:years?|yrs?)/i',
        ];

        foreach ($patterns as $pattern) {
            if (
                ! preg_match(
                    $pattern,
                    $text,
                    $matches
                )
            ) {
                continue;
            }

            $yearsValue = (float) $matches[1];

            if (
                str_contains(
                    $matches[1],
                    '.'
                )
            ) {
                $years = (int) floor($yearsValue);

                return [
                    'years' => $years,

                    'months' => (int) round(
                        ($yearsValue - $years) * 12
                    ),
                ];
            }

            return [
                'years' => (int) $matches[1],

                'months' =>
                    isset($matches[2]) &&
                    $matches[2] !== ''
                        ? (int) $matches[2]
                        : 0,
            ];
        }

        $summary = $this->extractSummary($text) ?? '';
        if (preg_match('/\b(?:I (?:bring|have)|with)\s+(\d{1,2})\s+years?\s+of\s+experience\s+in\s+([^.!?]{3,160})/i', $summary, $m) && (int)$m[1] <= 60 && !preg_match('/\b(?:overall|total|various|multiple)\b/i', $m[2])) {
            return ['years' => (int)$m[1], 'months' => 0];
        }
        return [
            'years' => null,
            'months' => null,
        ];
    }


    private function normalizeExperienceParts(
        array $experience
    ): array {
        $years = isset($experience['years']) && is_numeric($experience['years'])
            ? max(0, (int) $experience['years'])
            : null;

        $months = isset($experience['months']) && is_numeric($experience['months'])
            ? max(0, (int) $experience['months'])
            : null;

        if ($years === null && $months === null) {
            return [
                'years' => null,
                'months' => null,
            ];
        }

        if ($months === null) {
            $months = 0;
        }

        if ($months > 12) {
            if (
                $years !== null
                &&
                $years > 0
                &&
                $months === ($years * 12)
            ) {
                $months = 0;
            } else {
                $years = ($years ?? 0) + intdiv($months, 12);
                $months = $months % 12;
            }
        }

        if ($months === 12) {
            $years = ($years ?? 0) + 1;
            $months = 0;
        }

        return [
            'years' => $years ?? 0,
            'months' => $months,
        ];
    }

    private function calculateExperienceFromEmployment(
        array $employmentHistory
    ): array {
        if (empty($employmentHistory)) {
            return [
                'years' => null,
                'months' => null,
            ];
        }

        $intervals = [];
        $exact = true;
        foreach ($employmentHistory as $row) {
            $a = $row['start_date'] ?? ''; $b = $row['end_date'] ?? '';
            if (!preg_match('/^\d{1,2}[\/.-]\d{1,2}[\/.-]\d{4}$/',$a) || (!$this->isCurrentDate($b) && !preg_match('/^\d{1,2}[\/.-]\d{1,2}[\/.-]\d{4}$/',$b))) { $exact=false; break; }
            $start=$this->parseResumeDate($a,false); $end=$this->isCurrentDate($b)?new DateTimeImmutable('today'):$this->parseResumeDate($b,true);
            if (!$start || !$end || $end<$start) { $exact=false; break; }
            $intervals[]=[$start->getTimestamp(),$end->getTimestamp()];
        }
        if ($exact && $intervals) {
            sort($intervals); $merged=[];
            foreach ($intervals as [$a,$b]) { $i=count($merged)-1; if ($i>=0 && $a<=$merged[$i][1]) $merged[$i][1]=max($merged[$i][1],$b); else $merged[]=[$a,$b]; }
            $days=0; foreach ($merged as [$a,$b]) $days+=($b-$a)/86400;
            $months=(int) floor($days/(365.2425/12));
            return ['years'=>intdiv($months,12),'months'=>$months%12];
        }
        $uniqueMonths = [];

        foreach ($employmentHistory as $employment) {
            $startDate = $this->parseResumeDate(
                $employment['start_date'] ?? null,
                false
            );

            $endDate = $this->parseResumeDate(
                $employment['end_date'] ?? null,
                true
            );

            if (
                ! $startDate ||
                ! $endDate ||
                $endDate < $startDate
            ) {
                continue;
            }

            $cursor = $startDate->modify(
                'first day of this month'
            );

            $lastMonth = $endDate->modify(
                'first day of this month'
            );

            while ($cursor <= $lastMonth) {
                $uniqueMonths[
                    $cursor->format('Y-m')
                ] = true;

                $cursor = $cursor->modify(
                    '+1 month'
                );
            }
        }

        if (empty($uniqueMonths)) {
            return [
                'years' => null,
                'months' => null,
            ];
        }

        $totalMonths = count($uniqueMonths);
        // Undated durations are not added to dated intervals: overlap is unknown.

        return [
            'years' => intdiv($totalMonths, 12),
            'months' => $totalMonths % 12,
        ];
    }

    private function parseResumeDate(
        ?string $value,
        bool $allowCurrent
    ): ?DateTimeImmutable {
        if (! $value) {
            return null;
        }

        $value = trim($value);

        if (
            $allowCurrent &&
            $this->isCurrentDate($value)
        ) {
            /*
             * Current employment runs through the current calendar month.
             * Month-level normalization avoids day-of-month differences.
             */
            return (new DateTimeImmutable('now'))
                ->modify('first day of this month')
                ->setTime(0, 0);
        }

        if (preg_match('/^\d{1,2}[\/.-]\d{1,2}[\/.-]\d{4}$/', $value)) {
            $date = DateTimeImmutable::createFromFormat('!d-m-Y', str_replace(['/', '.'], '-', $value));
            $errors = DateTimeImmutable::getLastErrors();
            return $date && (!$errors || (!$errors['warning_count'] && !$errors['error_count'])) && (int) $date->format('Y') >= 1900 && $date <= new DateTimeImmutable('today') ? $date : null;
        }
        $formats = [
            'F j, Y', 'M j, Y', 'F j Y', 'M j Y', 'j F Y', 'j M Y',
            'F Y',
            'M Y',
            'm/Y',
            'm-Y',
            'Y',
        ];

        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat(
                '!' . $format,
                $value
            );

            if ($date instanceof DateTimeImmutable) {
                $errors = DateTimeImmutable::getLastErrors();
                if (($errors === false || (!$errors['warning_count'] && !$errors['error_count']))
                    && (int) $date->format('Y') >= 1900
                    && $date <= new DateTimeImmutable('today')) {
                    return $date;
                }
            }
        }

        try {
            return null;
        } catch (Throwable) {
            return null;
        }
    }

    private function isCurrentDate(string $date): bool
    {
        return preg_match(
            '/\b(present|current|till?\s+date|ongoing|now)\b/i',
            $date
        ) === 1;
    }

    private function extractHighestEducation(
        string $text
    ): ?string {
        /*
         * Keep only the minimum canonical qualification.
         * College, university, year, percentage and location are intentionally
         * not included in highest_education.
         */
        $degrees = [

            [
                'pattern' => '/\b(?:Ph\.?\s?D|Doctorate|Doctor of Philosophy)\b/i',
                'value' => 'PhD',
            ],
            [
                'pattern' => '/\b(?:M\.?\s?Tech|Master of Technology)\b/i',
                'value' => 'M.Tech',
            ],
            [
                'pattern' => '/\b(?:MBA|Master of Business Administration)\b/i',
                'value' => 'MBA',
            ],
            [
                'pattern' => '/\b(?:MCA|Master of Computer Applications?)\b/i',
                'value' => 'MCA',
            ],
            [
                'pattern' => '/\b(?:M\.?\s?Sc|Master of Science)\b/i',
                'value' => 'M.Sc',
            ],
            [
                'pattern' => '/\b(?:M\.?\s?Com|Master of Commerce)\b/i',
                'value' => 'M.Com',
            ],
            [
                'pattern' => '/\b(?:M\.?\s?A|Master of Arts)\b/i',
                'value' => 'M.A',
            ],
            ['pattern' => '/\b(?:PGDBM|Post Graduate Diploma in Business Management)\b/i', 'value' => 'PGDBM'],
            ['pattern' => '/\bPost Graduate Diploma in Banking\b/i', 'value' => 'PG Diploma in Banking'],
            ['pattern' => '/\b(?:PG Diploma|Post Graduate Diploma)\b/i', 'value' => 'PG Diploma'],
            ['pattern' => '/\b(?:BBI|Bachelor of Banking)\b/i', 'value' => 'BBI'],
            [
                'pattern' => '/\b(?:B\.?\s?Tech|Bachelor of Technology)\b/i',
                'value' => 'B.Tech',
            ],
            [
                'pattern' => '/\b(?:B\.?\s?E|Bachelor of Engineering)\b/i',
                'value' => 'B.E',
            ],
            [
                'pattern' => '/\b(?:BCA|Bachelor of Computer Applications?)\b/i',
                'value' => 'BCA',
            ],
            [
                'pattern' => '/\b(?:BMS|Bachelor (?:of|in) Management Studies)\b/i',
                'value' => 'BMS',
            ],
            [
                'pattern' => '/\b(?:BBA|Bachelor of Business Administration)\b/i',
                'value' => 'BBA',
            ],
            [
                'pattern' => '/\b(?:B\.?\s?Sc|Bachelor of Science)\b/i',
                'value' => 'B.Sc',
            ],
            ['pattern' => '/\bBachelor[’\x27]s\s+in\s+commerce\b/iu', 'value' => 'B.Com'],
            [
                'pattern' => '/\b(?:B\.?\s?Com|Bachelor of Commerce)\b/i',
                'value' => 'B.Com',
            ],
            [
                'pattern' => '/\b(?:B\.?\s?A|Bachelor of Arts)\b/i',
                'value' => 'B.A',
            ],
            [
                'pattern' => '/\b(?:LLM|Master of Laws?)\b/i',
                'value' => 'LLM',
            ],
            [
                'pattern' => '/\b(?:LLB|Bachelor of Laws?)\b/i',
                'value' => 'LLB',
            ],
            [
                'pattern' => '/\bDiploma\b/i',
                'value' => 'Diploma',
            ],
            [
                'pattern' => '/\b(?:12th|XII|Higher Secondary|HSC)\b/i',
                'value' => '12th',
            ],
            [
                'pattern' => '/\b(?:10th|X|Secondary|SSC)\b/i',
                'value' => '10th',
            ],
        ];

        foreach ($degrees as $degree) {
            if (
                preg_match(
                    $degree['pattern'],
                    $text
                )
            ) {
                return $degree['value'];
            }
        }

        return null;
    }

    private function extractCtc(
        string $text,
        string $type
    ): array {
        $label = $type === 'expected'
            ? '(?:expected\s+(?:ctc|salary|package)|ectc)'
            : '(?:current\s+(?:ctc|salary|package)|current\s+package|cctc)';

        $patterns = [
            '/' . $label .
            '\s*[:\-]?\s*(?:INR|Rs\.?|₹)?\s*' .
            '(\d+(?:\.\d+)?)\s*' .
            '(LPA|Lakhs?|Lacs?|Per Annum|PA|Monthly|Per Month)?/i',

            '/(?:INR|Rs\.?|₹)\s*' .
            '(\d+(?:\.\d+)?)\s*' .
            '(LPA|Lakhs?|Lacs?)\s*' .
            $label . '/i',
        ];

        foreach ($patterns as $pattern) {
            if (
                ! preg_match(
                    $pattern,
                    $text,
                    $matches
                )
            ) {
                continue;
            }

            $rawUnit = strtolower(
                trim($matches[2] ?? '')
            );

            $unit = match (true) {
                str_contains($rawUnit, 'month') =>
                    'monthly',

                str_contains($rawUnit, 'lpa'),
                str_contains($rawUnit, 'lakh'),
                str_contains($rawUnit, 'lac') =>
                    'lpa',

                default =>
                    'lpa',
            };

            return [
                'amount' => (float) $matches[1],
                'currency' => 'INR',
                'unit' => $unit,
            ];
        }

        return [
            'amount' => null,
            'currency' => null,
            'unit' => null,
        ];
    }
    private function extractSkills(string $text): array
    {
        $skillsMap = [
            'PHP' => ['PHP'],
            'Laravel' => ['Laravel'],
            'CodeIgniter' => ['CodeIgniter', 'Code Igniter'],
            'JavaScript' => ['JavaScript', 'Javascript'],
            'TypeScript' => ['TypeScript'],
            'React.js' => ['React.js', 'ReactJS', 'React JS', 'React'],
            'Next.js' => ['Next.js', 'NextJS', 'Next JS'],
            'Vue.js' => ['Vue.js', 'VueJS', 'Vue JS'],
            'Angular' => ['Angular'],
            'Node.js' => ['Node.js', 'NodeJS', 'Node JS'],
            'HTML' => ['HTML', 'HTML5'],
            'CSS' => ['CSS', 'CSS3'],
            'Tailwind CSS' => ['Tailwind CSS'],
            'Bootstrap' => ['Bootstrap'],
            'MySQL' => ['MySQL'],
            'MongoDB' => ['MongoDB'],
            'PostgreSQL' => ['PostgreSQL'],
            'Redis' => ['Redis'],
            'REST API' => ['REST API', 'RESTful API', 'RESTful APIs'],
            'AWS' => ['AWS', 'Amazon Web Services'],
            'Git' => ['Git'],
            'Docker' => ['Docker'],
            'Java' => ['Java'],
            'Python' => ['Python'],
            'Recruitment' => ['Recruitment'],
            'Talent Acquisition' => ['Talent Acquisition'],
            'Employee Engagement' => ['Employee Engagement'],
            'Onboarding' => ['Onboarding'],
            'Payroll' => ['Payroll'],
            'HR Operations' => ['HR Operations'],
            'Performance Management' => ['Performance Management'],
            'Training and Development' => ['Training and Development', 'Learning and Development'],
            'MS Office' => ['MS Office', 'Microsoft Office'],
            'Excel' => ['Excel', 'Microsoft Excel'],
            'Communication' => ['Communication Skills'],
            'Relationship Management' => ['Relationship Management'],
            'Retail Banking' => ['Retail Banking'],
            'Branch Banking' => ['Branch Banking'],
            'Customer Acquisition' => ['Customer Acquisition'],
            'Portfolio Management' => ['Portfolio Management'],
            'Credit Analysis' => ['Credit Analysis'],
            'Loan Processing' => ['Loan Processing', 'Loan process'],
            'Loan Scrutiny' => ['Loan scrutiny'],
            'NPA Management' => ['NPA management'],
            'Loan Recovery' => ['Loan recovery'],
            'TDS' => ['TDS'],
            'Tally' => ['Tally'],
            'PowerPoint' => ['PowerPoint'],
            'System Administration' => ['System Administration'],
            'Risk Assessment' => ['Risk assessment'],
            'Cash Handling' => ['Cash Handling'],
            'Account Maintenance' => ['Account Maintenance'],
            'Negotiation' => ['Negotiation'],
            'Time Management' => ['Time Management'],
            'Digital Transformation' => ['Digital transformation'],
            'Capital Allocation' => ['Capital allocation'],
            'Strategic Decision Making' => ['Strategic decision making'],
            'KYC' => ['KYC'],
            'AML' => ['AML'],
            'CASA' => ['CASA'],
            'Cross Selling' => ['Cross Selling', 'Cross-selling'],
            'Sales' => ['Sales'],
            'Risk Management' => ['Risk Management'],
        ];

        /*
         * First search only dedicated skill/competency sections. This prevents a
         * word mentioned in responsibilities or summary from becoming a skill.
         */
        $skillSection = $this->extractSection(
            $text,
            [
                'TECHNICAL SKILLS', 'KEY SKILLS', 'CORE SKILLS', 'PROFESSIONAL SKILLS',
                'SKILLS', 'SKILLS SUMMARY', 'CORE COMPETENCIES', 'KEY COMPETENCIES', 'COMPETENCIES',
                'AREAS OF EXPERTISE', 'EXPERTISE', 'COMPUTER KNOWLEDGE', 'PROFESSIONAL ACCOMPLISHMENTS',
            ],
            [
                'PROFESSIONAL EXPERIENCE', 'WORK EXPERIENCE', 'EMPLOYMENT HISTORY',
                'WORK HISTORY', 'EXPERIENCE', 'PROJECTS', 'EDUCATION',
                'EDUCATION AND TRAINING', 'ACADEMIA', 'CERTIFICATIONS',
                'ACHIEVEMENTS', 'OTHER INTEREST', 'OTHER INTERESTS', 'PERSONAL DETAILS', 'DECLARATION', 'AVOWAL',
            ]
        );

        $searchText = $skillSection ?: '';
        $skills = [];

        if ($searchText !== '') {
            foreach ($skillsMap as $canonical => $aliases) {
                foreach ($aliases as $alias) {
                    if ($this->containsExactTerm($searchText, $alias)) {
                        $skills[] = $canonical;
                        break;
                    }
                }
            }
        }

        /*
         * Conservative fallback for resumes without a skill heading. Only highly
         * specific technical/acronym skills are searched globally. Generic words
         * such as Sales/Communication/Recruitment are intentionally excluded here.
         */
        {
            $safeGlobalSkills = [
                'PHP', 'Laravel', 'CodeIgniter', 'JavaScript', 'TypeScript',
                'React.js', 'Next.js', 'Vue.js', 'Angular', 'Node.js', 'HTML', 'CSS',
                'Tailwind CSS', 'Bootstrap', 'MySQL', 'MongoDB', 'PostgreSQL', 'Redis',
                'REST API', 'AWS', 'Git', 'Docker', 'Java', 'Python', 'KYC', 'AML', 'CASA',
                'MS Office', 'Excel', 'Tally', 'PowerPoint', 'Loan Processing', 'Loan Scrutiny', 'NPA Management', 'Loan Recovery', 'TDS', 'System Administration', 'Risk Assessment', 'Cash Handling', 'Account Maintenance', 'Negotiation', 'Time Management', 'Digital Transformation', 'Capital Allocation', 'Strategic Decision Making',
            ];

            foreach ($safeGlobalSkills as $canonical) {
                foreach ($skillsMap[$canonical] as $alias) {
                    if ($this->containsExactTerm($text, $alias)) {
                        $skills[] = $canonical;
                        break;
                    }
                }
            }
        }

        foreach (explode("\n", $skillSection ?? '') as $line) {
            $line = trim(preg_replace('/^[\s•●▪*–-]+/u','',$line));
            $line = preg_replace('/^[\p{L} &\/]{2,45}:\s*/u','',$line);
            if ($line === '') continue;
            foreach (preg_split('/[,;•●|]/u',$line) as $part) {
                $part = trim($part, " \t.");
                if ($part === '' || strlen($part)>85 || str_word_count($part)>9 || preg_match('/[@:]|\b(?:worked|working|date of birth|responsible for|ability to|declaration)\b/i',$part)) continue;
                if (!preg_match('/\p{L}/u',$part)) continue;
                if (preg_match('/^(?:Microsoft |MS )?Excel\s*(?:&|and)\s*(?:Microsoft |MS )?PowerPoint$/i', $part)) { $skills[] = 'Excel'; $skills[] = 'PowerPoint'; continue; }
                $duplicate=false;
                foreach ($skills as $existing) if (strcasecmp($existing,$part)===0 || strcasecmp('MS '.$existing,$part)===0) $duplicate=true;
                if (!$duplicate) $skills[]=$part;
            }
        }
        $aliases = ['loan scrutiny work'=>'Loan Scrutiny','loan process'=>'Loan Processing','microsoft office like excel'=>'MS Office','microsoft office'=>'MS Office','cross-selling financial products'=>'Cross Selling'];
        $joined = ['Risk Assessment'=>['Risk','assessment'], 'NPA Management'=>['NPA','management And Loan Recovery'], 'Deposit and Withdrawals'=>['Deposit and','Withdrawals'], 'Strategic Decision Making'=>['Strategic decision','making']];
        $flat = preg_replace('/\s+/u',' ', $text) ?? $text;
        foreach ($joined as $whole=>$parts) {
            if (stripos($flat,$whole) !== false) {
                $skills = array_values(array_filter($skills, static fn($v)=>!in_array(strtolower($v),array_map('strtolower',$parts),true)));
                $skills[]=$whole;
            }
        }
        $explicitTerms = ['Wealth Management','Financial Products Distribution','Mutual Funds','Fixed Income','P2P Investment Products','Insurance','Capital Market Products','Partner Acquisition','AUM Growth','Relationship Management','MIS Reporting','Finacle','Outlook','EWS','Colors','CRM','Microsoft 365','Documentation Verification','Audit Compliance','Balancing Ledgers','Hardware Knowledge','Software Knowledge','Multitasking','Retail Banking Compliance','Customer Service'];
        $evidence = implode(' ', array_filter([$this->extractSummary($text), $skillSection, ...array_column($this->extractEmploymentHistory($text), 'description')]));
        $evidence = preg_replace('/\s+/u', ' ', $evidence) ?? $evidence;
        foreach ($explicitTerms as $term) if ($this->containsExactTerm($evidence, $term)) $skills[] = $term;
        foreach (['EDD','CDD'] as $term) if ($this->containsExactTerm($text,$term)) $skills[]=$term;
        $unique=[];
        foreach ($skills as $skill) {
            $skill=$this->repairJoinedWords(trim($skill));
            if (preg_match('/^(?:personal details|passport details|male|female|married|unmarried|single|other interests?|hobbies|and\s+.*|\d.*)$/i',$skill)) continue;
            if (preg_match('/^(AML|KYC)\s*\([^)]*\)$/i',$skill,$m)) $skill=strtoupper($m[1]);
            $skill=$aliases[strtolower($skill)]??$skill;
            if (preg_match('/^power\s*point$/i', $skill)) $skill='PowerPoint';
            if (strcasecmp($skill,'AML/KYC')===0 && in_array('AML',$skills,true) && in_array('KYC',$skills,true)) continue;
            if (strcasecmp($skill,'Onboarding')===0 && in_array('Client Onboarding',$skills,true)) continue;
            $unique[strtolower($skill)]=$unique[strtolower($skill)]??$skill;
        }
        return array_values($unique);

    }


    private function repairJoinedWords(string $value): string
    {
        // Limit repairs to ordinary capitalized words; preserve product identifiers.
        return preg_replace('/\b([A-Z][a-z]{3,})(?=[A-Z][a-z]{3,}\b)/', '$1 ', $value) ?? $value;
    }

    private function containsExactTerm(
        string $text,
        string $term
    ): bool {
        return preg_match(
            '/(?<![a-zA-Z0-9])' .
            preg_quote($term, '/') .
            '(?![a-zA-Z0-9])/i',
            $text
        ) === 1;
    }

    private function extractPreferredLocations(
        string $text
    ): array {
        $patterns = [
            '/preferred\s+locations?\s*[:\-]\s*([^\n]+)/i',

            '/location\s+preference\s*[:\-]\s*([^\n]+)/i',

            '/preferred\s+job\s+locations?\s*[:\-]\s*([^\n]+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (
                ! preg_match(
                    $pattern,
                    $text,
                    $matches
                )
            ) {
                continue;
            }

            $locations = preg_split(
                '/,|\/|\||;/',
                $matches[1]
            );

            return array_values(
                array_unique(
                    array_filter(
                        array_map(
                            static function (
                                string $location
                            ): string {
                                return trim($location);
                            },
                            $locations ?: []
                        )
                    )
                )
            );
        }

        return [];
    }

    private function extractSection(
        string $text,
        array $startHeadings,
        array $endHeadings
    ): ?string {
        $startPattern = implode(
            '|',
            array_map(
                static fn (
                    string $heading
                ): string =>
                    preg_quote($heading, '/'),
                $startHeadings
            )
        );

         $endHeadings = array_values(array_diff(array_unique(array_merge($endHeadings, ['KEY SKILLS','CORE SKILLS','TECHNICAL SKILLS','COURSES & CERTIFICATIONS','COURSES AND CERTIFICATIONS','LANGUAGES','HOBBIES & INTERESTS','HOBBIES','STRENGTHS','EDUCATION','CERTIFICATIONS','PROFESSIONAL EXPERIENCE','WORK EXPERIENCE','PROFESSIONAL SUMMARY'])), $startHeadings));
        $endPattern = implode(
            '|',
            array_map(
                static fn (
                    string $heading
                ): string =>
                    preg_quote($heading, '/'),
                $endHeadings
            )
        );

        $pattern =
            '/(?:^|\n)\s*(?:' .
            $startPattern .
            ')[ \t]*:?[ \t]*\n' .
            '(.*?)' .
            '(?=\n\s*(?:' .
            $endPattern .
            ')[ \t]*:?[ \t]*(?:\n|$)|\\z)/is';

        if (
            ! preg_match(
                $pattern,
                $text,
                $matches
            )
        ) {
            return null;
        }

        $section = trim(
            $matches[1] ?? ''
        );

        return $section !== ''
            ? $section
            : null;
    }

   private function calculateConfidence(array $data): int
{
    $candidate = $data['candidate'] ?? [];
    $professional = $data['professional_details'] ?? [];

    $fields = [
        $candidate['full_name'] ?? null,
        $candidate['email'] ?? null,
        $candidate['mobile_number'] ?? null,
        $candidate['current_location'] ?? null,
        $candidate['notice_period'] ?? null,
        $candidate['gender'] ?? null,
        $candidate['date_of_birth'] ?? null,
        $candidate['linkedin_profile'] ?? null,
        $candidate['current_job_status'] ?? null,
        $candidate['relocation_preference'] ?? null,

        $professional['current_job_title'] ?? null,
        $professional['current_company'] ?? null,
        $professional['total_experience_year'] ?? null,
        $professional['highest_education'] ?? null,
        $professional['expected_ctc'] ?? null,

        $data['summary'] ?? null,

        !empty($data['skills']) ? $data['skills'] : null,
        !empty($data['employment_history']) ? $data['employment_history'] : null,
        !empty($data['preferred_locations']) ? $data['preferred_locations'] : null,
    ];

    $total = count($fields);
    $matched = 0;

    foreach ($fields as $field) {
        if (
            $field !== null &&
            $field !== '' &&
            $field !== false &&
            $field !== []
        ) {
            $matched++;
        }
    }

    return (int) round(($matched / $total) * 100);
}
}