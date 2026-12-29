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
        $parsedData = $this->parseResumeText($resumeText);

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
        // Canonicalize complete section headings, not their content.
        $resumeText = preg_replace('/^[ \t]*CAREER OBJECTIVES[ \t]*:?[ \t]*$/mi', 'CAREER OBJECTIVE', $resumeText) ?? $resumeText;
        $resumeText = preg_replace('/^[ \t]*EDUCATIONAL QUALIFICATION[ \t]*:?[ \t]*$/mi', 'EDUCATIONAL QUALIFICATIONS', $resumeText) ?? $resumeText;
        $resumeText = preg_replace('/^[ \t]*H\.S\.C\.?(?=\s|$)/mi', 'HSC', $resumeText) ?? $resumeText;
        $resumeText = preg_replace('/^[ \t]*S\.S\.C\.?(?=\s|$)/mi', 'SSC', $resumeText) ?? $resumeText;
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
                $this->extractSkills($resumeText, $employmentHistory),

            /*
             * Response structure same rakhne ke liye
             * ye keys retain ki gayi hain.
             */
            'education' => $this->extractEducation($resumeText),
            'previous_experiences' => $this->extractPreviousExperiences($employmentHistory),

            'employment_history' =>
                array_map(static function ($row) { unset($row['_duration_months'], $row['_invalid_dates']); return $row; }, $employmentHistory),

            'certifications' => $this->extractCertifications($resumeText),

            'preferred_locations' =>
                $this->extractPreferredLocations(
                    $resumeText
                ),
        ];

        // Phase 2: enrich existing response fields using explicit resume evidence.
        $parsedData = (new \App\Services\ResumeCapture\ResumeProfileEnricher())
            ->enrich($resumeText, $parsedData);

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
                if (preg_match('~^(?:[A-Z]{2,3}|Maharashtra|Karnataka|Gujarat|Delhi|Uttar Pradesh|Tamil Nadu|West Bengal)\s*[-,]?\s*India$~iu', $city)) {
                    $addressLine = trim(explode("\n", $address[1], 2)[0]);
                    $knownCity = $this->extractKnownIndianCity($addressLine);
                    if ($knownCity !== null && $this->isValidLocation($knownCity, true)) return $knownCity;
                }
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
                $monthPattern . '\s+(?:\d{1,2},?\s+)?(?:19|20)\d{2}' . '|\d{1,2}[\s.\-]+' . $monthPattern . '[\s.\-]+(?:\d{4}|\d{2})' . '|\d{1,2}[\/.\-]\d{1,2}[\/.\-](?:19|20)\d{2}' .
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
        $labeled = $this->extractLabeledEmployment($text);
        $history = array_merge($labeled, $this->extractInlineJobs($text), $this->extractStructuredJobs($text));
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
            $matchedLabeled = false;
            foreach ($labeled as $explicit) {
                if ($row === $explicit) continue;
                if (strcasecmp($row['company_name'], $explicit['company_name']) === 0
                    && $this->parseResumeDate($row['start_date'] ?? null, false)?->format('Y-m-d') === $this->parseResumeDate($explicit['start_date'], false)?->format('Y-m-d')) {
                    $matchedLabeled = true; break;
                }
            }
            if ($matchedLabeled) continue;
            $row['job_title'] = $this->cleanParsedJobTitle($row['job_title']);
            $row['company_name'] = $this->repairJoinedWords($row['company_name']);
            $key=strtolower(trim($row['company_name']).'|'.trim($row['job_title']).'|'.($this->parseResumeDate($row['start_date'] ?? null,false)?->format('Y-m') ?? $row['start_date']));
            if (!isset($unique[$key])) $unique[$key]=$row;
            elseif (empty($unique[$key]['description']) && !empty($row['description'])) $unique[$key]['description']=$row['description'];
        }
        // Prefer a fully evidenced company-first section over incomplete/mislabelled rows.
        $companyFirstExtractor = new \App\Services\ResumeCapture\CompanyFirstEmploymentExtractor();
        $companyFirst = $companyFirstExtractor->extract($text);
        if ($companyFirstExtractor->preferOver($companyFirst, array_values($unique))) {
            return $this->validateEmploymentDates($companyFirst);
        }

        // Existing parsers take precedence. Date-first resumes are a fallback.
        if (!$unique) {
            $dateFirst = $this->validateEmploymentDates(
                $this->extractDateFirstEmployment($text)
            );

            if ($dateFirst !== []) {
                return $dateFirst;
            }

            // Phase 1: explicit employer/designation/date fallback.
            return $this->validateEmploymentDates(
                (new \App\Services\ResumeCapture\ResumeCaptureService())
                    ->captureEmployment($text)
            );
        }
        return $this->validateEmploymentDates(array_values($unique));
    }

    /**
     * Preserve verified company/role information, but never expose an
     * impossible range or invent a correction. An unknown endpoint is not
     * an invalid endpoint; genuinely undated records keep their old logic.
     */
    private function validateEmploymentDates(array $history): array
    {
        foreach ($history as &$row) {
            $startText = trim((string) ($row['start_date'] ?? ''));
            $endText = trim((string) ($row['end_date'] ?? ''));
            $start = $this->parseResumeDate($startText !== '' ? $startText : null, false);
            $current = $endText !== '' && $this->isCurrentDate($endText);
            $end = $current ? new DateTimeImmutable('today') : $this->parseResumeDate($endText !== '' ? $endText : null, false);
            $badStart = $startText !== '' && $start === null;
            $badEnd = $endText !== '' && $end === null;
            $reversed = $start !== null && $end !== null && $start > $end;
            if (!$badStart && !$badEnd && !$reversed) continue;
            // Do not swap dates or assume which endpoint of a reversed
            // range was mistyped. For a single invalid endpoint preserve
            // the other endpoint and any independently explicit Present.
            if ($reversed || $badStart) $row['start_date'] = null;
            if ($reversed || $badEnd) {
                $row['end_date'] = null;
                $row['is_current'] = false;
            }
            unset($row['_duration_months']);
            $row['_invalid_dates'] = true;
        }
        unset($row);
        return $history;
    }

    /**
     * Company (date range), followed by Designation/Position/Role and optional
     * Location. Scan through embedded competency subsections; a job header,
     * education or personal section is a real boundary.
     */
    private function extractLabeledEmployment(string $text): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), 'strlen'));
        $rows = [];
        $active = null;
        $inWork = false;
        $inSkills = false;
        foreach ($lines as $i => $line) {
            $kind = $this->resumeSectionType($line);
            if ($kind === 'work') {
                $inWork = true;
                $active = null;
                $inSkills = false;
                continue;
            }
            if ($kind !== null && !in_array($kind, ['skills', 'skill_group'], true)) {
                $inWork = false;
                $active = null;
                continue;
            }
            if (!$inWork) continue;
            if ($kind === 'skills' || $kind === 'skill_group') {
                $inSkills = true;
                continue;
            }

            if (preg_match('/^(.{2,180}?)\s*\(([^()]*)\)\s*$/u', $line, $m)) {
                $range = $this->parseEmploymentDateRangeLine($m[2]);
                if ($range && !preg_match('/^[➢•●▪*\-]/u', $m[1])) {
                    $active = null;
                    $title = null;
                    $location = null;
                    $lastHeader = $i;
                    for ($j = $i + 1; $j <= min($i + 4, count($lines) - 1); $j++) {
                        if (preg_match('/^(?:designation|job\s+title|position|role)\s*:?\s*$/i', $lines[$j]) && isset($lines[$j+1])) {
                            $title = $lines[++$j]; $lastHeader = $j;
                        } elseif (preg_match('/^(?:designation|job\s+title|position|role)\s*:\s*(.+)$/i', $lines[$j], $v)) {
                            $title = $v[1]; $lastHeader = $j;
                        } elseif (preg_match('/^(?:location|job\s+location|place)\s*:\s*(.+)$/i', $lines[$j], $v)) {
                            $location = $this->cleanParsedFragment($v[1]); $lastHeader = $j;
                        } else {
                            break;
                        }
                    }
                    $company = $this->cleanParsedCompanyName($m[1]);
                    $title = $title === null ? '' : $this->cleanParsedJobTitle($title);
                    if (!$this->validJobPair($title, $company)) continue;
                    $current = $this->isCurrentDate($range['end_date']);
                    // Date validation runs after merging. Keep the explicitly
                    // labelled employer/designation even if a date is invalid.
                    $rows[] = [
                        'company_name' => $company, 'job_title' => $title,
                        'start_date' => $range['start_date'],
                        'end_date' => $current ? 'Present' : $range['end_date'],
                        'is_current' => $current,
                        'location' => $location,
                        'description' => null,
                    ];
                    $active = count($rows) - 1;
                    $inSkills = false;
                    $skipThrough = $lastHeader;
                    continue;
                }
            }
            if ($active === null || $inSkills || $i <= ($skipThrough ?? -1)) continue;
            if (preg_match('/^(?:designation|job\s+title|position|role|location|job\s+location|place)\s*:/i', $line)) continue;
            if (preg_match('/^(?:contact|address|mobile|phone|email)\b/i', $line) || str_contains($line, '@')) continue;
            $description = $this->cleanParsedFragment($line);
            if ($description !== '') {
                $rows[$active]['description'] = trim(($rows[$active]['description'] ?? '') . ' ' . $description);
            }
        }
        return $rows;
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
                $next=preg_replace('/\s*\([^()]*\)\s*$/u','',$lines[$i+1]) ?? '';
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


    /**
     * Some CVs place dates before the designation and employer, with the
     * end date in a separate table cell or paragraph. Keep this format local
     * so previously supported date/title/company layouts are unchanged.
     */
    private function readDateFirstRange(array $lines, int $index, bool $allowInvalidEmployment = false): ?array
    {
        $line = $lines[$index] ?? '';
        $line = preg_replace('~\b(?:onwards?|to\s+date|till\s+now)\s*$~iu', 'Present', $line) ?? $line;
        $range = $this->parseEmploymentDateRangeLine($line);
        $last = $index;
        if (!$range && preg_match('~(?:[–—-]|\bto|\buntil|\bthrough)\s*$~iu', $line) && isset($lines[$index + 1])) {
            $endpoint = preg_replace('~^(?:onwards?|to\s+date|till\s+now)$~iu', 'Present', $lines[$index+1]) ?? $lines[$index+1];
            $range = $this->parseEmploymentDateRangeLine($line . ' ' . $endpoint);
            if ($range) $last++;
        }
        if (!$range) return null;
        $start = $this->parseResumeDate($range['start_date'], false);
        $end = $this->parseResumeDate($range['end_date'], true);
        $endForValidation = $this->isCurrentDate($range['end_date']) ? new DateTimeImmutable('today') : $end;
        if (!$allowInvalidEmployment && (!$start || !$endForValidation || $start > $endForValidation)) return null;
        $range['last_index'] = $last;
        return $range;
    }

    private function extractDateFirstEmployment(string $text): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), 'strlen'));
        $rows = [];
        $inside = false;
        $active = null;
        $description = [];
        $productOverview = false;
        $flush = function () use (&$rows, &$active, &$description): void {
            if ($active !== null && $description) {
                $rows[$active]['description'] = implode(' ', $description);
            }
            $active = null;
            $description = [];
        };
        for ($i = 0; $i < count($lines); $i++) {
            $line = trim($lines[$i], " \t:");
            if (preg_match('~^(?:industrial (?:core )?(?:explorance|exploration|exposure|experience)|industry (?:experience|exposure)|industrial experience|professional experience|work experience|employment history|career history|career journey|career timeline|professional history|work history|employment details|experience)$~iu', $line)) {
                $flush();
                $inside = true;
                $productOverview = false;
                continue;
            }
            if (!$inside) continue;
            if (preg_match('~^(?:academia|academic(?: background| qualifications?| credentials?| records?)|education(?:al)?(?: background| details| history| qualifications?)?|skills|key skills|technical purview|technical skills|certifications?|affiliations?|personal (?:details|vitae|information)|interests|languages(?: known)?|declaration|references)$~iu', $line)) {
                $flush();
                $inside = false;
                continue;
            }
            $range = $this->readDateFirstRange($lines, $i, true);
            if ($range) {
                $flush();
                $productOverview = false;
                $roleIndex = $range['last_index'] + 1;
                $title = rtrim(trim($lines[$roleIndex] ?? ''), " |\t");
                $companyIndex = $roleIndex + 1;
                // A parenthetical career progression note is not the employer.
                if (preg_match('~^\([^()]*\b(?:succession|career|progression|promotion)\b[^()]*\)$~iu', $lines[$companyIndex] ?? '')) $companyIndex++;
                $companyLine = trim($lines[$companyIndex] ?? '');
                $parts = explode(',', $companyLine, 2);
                $company = trim($parts[0]);
                $location = isset($parts[1]) ? trim($parts[1]) : null;
                if (!$this->looksLikeCompanyName($company)
                    || !$this->validJobPair($title, $company)
                    || !preg_match('~\b(?:manager|officer|analyst|executive|director|consultant|engineer|developer|specialist|lead|trainee|associate|recruiter|coordinator|supervisor|head|president|clerk|accountant|designer|architect|teacher|technician|intern|nurse)\b~iu', $title)
                    || preg_match('~\b(?:19|20)\d{2}\b|@~u', $company)) {
                    $i = $range['last_index'];
                    continue;
                }
                // Keep explicitly stated multi-city locations; remove an office
                // address prefix or regional note when a city is identifiable.
                if ($location !== null) {
                    $city = $this->extractKnownIndianCity($location);
                    if ($city !== null && !preg_match('~^[\p{L} .-]+(?:,\s*[\p{L} .-]+)?\s*(?:&|and)\s*[\p{L} .-]+$~iu', $location)) $location = $city;
                }
                $current = $this->isCurrentDate($range['end_date']);
                $rows[] = [
                    'company_name' => $company,
                    'job_title' => $title,
                    'start_date' => $range['start_date'],
                    'end_date' => $current ? 'Present' : $range['end_date'],
                    'is_current' => $current,
                    'location' => $location,
                    'description' => null,
                ];
                $active = count($rows) - 1;
                $i = $companyIndex;
                continue;
            }
            if ($active === null) continue;
            if (preg_match('~^(?:product\s+(?:variance|range|ranges|portfolio|offerings|knowledge|exposure|handled)|products\s+(?:handled|offered|covered))\s*(?::|$)~iu', $line)) {
                $productOverview = true;
                continue;
            }
            if (preg_match('~^(?:key responsibilities|responsibilities|roles? (?:&|and) responsibilities|key achievements|achievements)\s*:?(?:\s*)$~iu', $line)) {
                $productOverview = false;
                continue;
            }
            if ($productOverview) continue;
            $fragment = trim(preg_replace('~^[\s•●▪*➢►–—-]+~u', '', $lines[$i]) ?? $lines[$i]);
            if ($fragment !== '') $description[] = $fragment;
        }
        $flush();
        return $rows;
    }

    private function extractDateFirstEducation(string $text): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), 'strlen'));
        $inside = false;
        $rows = [];
        for ($i = 0; $i < count($lines); $i++) {
            $line = trim($lines[$i], " \t:");
            if (preg_match('~^(?:academia|education(?:al)?(?: background| details| history| qualifications?)?|academic(?: background| qualifications?| credentials?| records?))$~iu', $line)) {
                $inside = true;
                continue;
            }
            if (!$inside) continue;
            if (preg_match('~^(?:affiliations?|certifications?|technical purview|technical skills|skills|key skills|work experience|professional experience|employment history|personal (?:details|vitae|information)|research papers?|interests|languages(?: known)?|declaration|references)$~iu', $line)) break;
            $range = $this->readDateFirstRange($lines, $i);
            if (!$range || $this->isCurrentDate($range['end_date'])) continue;
            $degreeIndex = $range['last_index'] + 1;
            $degree = $lines[$degreeIndex] ?? '';
            $qualification = $this->extractHighestEducation($degree);
            $institution = trim($lines[$degreeIndex + 1] ?? '');
            if (!$qualification || !preg_match('~^(?:master|bachelor|mba|mca|bca|bba|bms|bbi|mms|pgdbm|[bm]\.?(?:com|tech|sc|a|e)|ph\.?d|diploma|post graduate diploma|hsc|ssc|puc|12th|10th|higher secondary|secondary)\b~iu', $degree)) continue;
            if ($institution === '' || $this->readDateFirstRange($lines, $degreeIndex + 1) || $this->skillSectionKind($institution) !== null) continue;
            $end = $this->parseResumeDate($range['end_date'], false);
            if (!$end) continue;
            $rows[] = ['qualification' => $qualification, 'institution' => $institution, 'year' => $end->format('Y')];
            $i = $degreeIndex + 1;
        }
        return $rows;
    }

    private function extractEducation(string $text): array
    {
        $tableRows = $this->extractEducationTable($text);
        if ($tableRows) return $tableRows;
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
        if (!$rows) return $this->extractDateFirstEducation($text);
        return $rows;
    }

    private function extractEducationTable(string $text): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), 'strlen'));
        $start = null;
        foreach ($lines as $i => $line) {
            if ($this->resumeSectionType($line) !== 'education') continue;
            $header = implode(' ', array_slice($lines, $i + 1, 5));
            if (preg_match('/\b(?:course|qualification|degree|examination)\b/i', $header)
                && preg_match('/\b(?:college|institute|institution|university|school|board)\b/i', $header)
                && preg_match('/\b(?:year|passing|graduation)\b/i', $header)) {
                $start = $i + 1; break;
            }
        }
        if ($start === null) return [];
        $rows = [];
        $qualification = null;
        $cells = [];
        for ($i = $start; $i < count($lines); $i++) {
            $line = $lines[$i];
            if ($this->resumeSectionType($line) !== null) break;
            // Column headings are not values, even though "University" can be
            // a valid word in an institution name.
            if ($qualification === null && preg_match('~^(?:course|qualification|degree|examination|college(?:/institute)?|institute|institution|university|board|school|year(?: of passing)?|percentage|marks|grade)$~i', $line)) continue;
            if (preg_match('/^(?:MBA|MCA|BCA|BBA|BMS|BBI|MMS|PGDBM|(?:[BM]\.?(?:Com|Tech|Sc|A|E))|Ph\.?D|Diploma|Post Graduate Diploma|HSC|SSC|PUC|12th|10th|Bachelor|Master)\b/i', $line)) {
                $qualification = $this->extractHighestEducation($line) ?? $line;
                $cells = [];
                continue;
            }
            if ($qualification === null) continue;
            if (preg_match('/^(?:19|20)\d{2}$/', $line)) {
                $institution = null;
                foreach ($cells as $cellIndex => $cell) {
                    if (preg_match('/\b(?:university|college|institute|institution|academy|school|board|vidyalaya)\b/i', $cell)) {
                        // A cell may contain wrapped institution text (e.g. school
                        // name carried into the next paragraph).
                        $institution = implode(' ', array_slice($cells, 0, $cellIndex + 1));
                        break;
                    }
                }
                if ($institution === null && $cells) $institution = $cells[0];
                $rows[] = ['qualification' => $qualification, 'institution' => $institution, 'year' => $line];
                $qualification = null;
                $cells = [];
            } elseif (count($cells) < 6 && !preg_match('/^\d+(?:\.\d+)?%?$/', $line)) {
                $cells[] = $line;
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

    private function parseEmploymentDateRangeLine(?string $line): ?array
    {
        // Failed regex cleanup or missing text must not abort resume parsing.
        if ($line === null || trim($line) === '') return null;
        $line = $this->cleanParsedFragment($line);

        $monthPattern =
            '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|' .
            'Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|' .
            'Aug(?:ust)?|Sep(?:t(?:ember)?)?|' .
            'Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)';

        $datePattern =
            '(?:' .
                $monthPattern . '\s+(?:\d{1,2},?\s+)?(?:19|20)\d{2}' . '|\d{1,2}[\s.\-]+' . $monthPattern . '[\s.\-]+(?:(?:19|20)\d{2}|\d{2})' . '|\d{1,2}[\/.\-]\d{1,2}[\/.\-](?:19|20)\d{2}' .
                '|' .
                '\d{1,2}[\/\-](?:19|20)\d{2}' .
                '|' .
                '(?:19|20)\d{2}' .
            ')';

        $endPattern =
            '(?:Present|Current|Till\s+Date|Ongoing|Now|' .
            $datePattern . ')';

        if (! preg_match(
            '/^(' . $datePattern . ')\s*(?:[–—-]|\bto\b|\buntil\b|\bthrough\b)\s*(' . $endPattern . ')$/iu',
            $line,
            $matches
        )) {
            return null;
        }

        return [
            'start_date' => $this->normalizeEmploymentDay($matches[1]),
            'end_date' => $this->normalizeEmploymentDay($matches[2]),
        ];
    }

    private function normalizeEmploymentDay(string $value): string
    {
        $value = trim($value);
        // Day + named month + two/four digit year; preserve source precision.
        if (preg_match('/^(\d{1,2})[\s.\-]+([A-Za-z]{3,9})[\s.\-]+(\d{4}|\d{2})$/', $value, $m)) {
            $year = (int) $m[3];
            if (strlen($m[3]) === 2) {
                $year += $year <= (int) date('y') ? 2000 : 1900;
            }
            $candidate = $m[1] . ' ' . $m[2] . ' ' . $year;
            foreach (['!j M Y', '!j F Y'] as $format) {
                $date = DateTimeImmutable::createFromFormat($format, $candidate);
                $errors = DateTimeImmutable::getLastErrors();
                if ($date && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))) {
                    return $date->format('d/m/Y');
                }
            }
        }
        return $value;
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
            '/\b(head|manager|vice\s+president|president|director|lead|officer|executive|analyst|developer|engineer|consultant|specialist|associate|relationship|branch|cluster|area|regional|business|sales|service|rm|recruiter|coordinator|architect|designer|teacher|accountant|intern|trainee|technician|supervisor|officer|clerk|cashier|nurse|driver|chef|mechanic|electrician)\b/i',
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
        // Invalid source dates cannot add duration or alter exact/month
        // precision selection for the remaining verified employment.
        $employmentHistory = array_values(array_filter(
            $employmentHistory, static fn (array $row): bool => empty($row['_invalid_dates'])
        ));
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
            if (!$start || !$end) { $exact=false; break; }
            if ($end < $start) continue;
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
                ($this->isCurrentDate((string) ($employment['end_date'] ?? ''))
                    ? new DateTimeImmutable('today') < $startDate
                    : $endDate < $startDate)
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
    /**
     * A heading must occupy the line (or an explicit label ending in a colon).
     * A heading embedded in a sentence is not a section switch.
     */
    private function resumeSectionType(string $line): ?string
    {
        $line = trim($this->cleanParsedFragment($line), " \t:");
        $groups = [
            'skill_group' => 'soft skills|software expertise|technical expertise|computer skills|software skills|tools and technologies|tools & technologies|technical skills|computer knowledge',
            'skills' => 'skills|skills summary|key skills|core skills|professional skills|skills and competencies|core competencies|key competencies|competencies|areas of expertise|expertise|professional accomplishments|technical competencies|professional competencies|technical proficiencies',
            'work' => 'professional experience|work experience|employment history|work history|career history|career experience|career highlights|experience|employment|professional background',
            'education' => 'education|educational history|educational details|educational qualifications?|education qualifications?|academic qualifications?|academic background|education and training|academia|academic details|academic profile',
            'summary' => 'professional summary|profile summary|career summary|executive summary|personal profile|summary|profile|career objectives?|objectives?|about me',
            'other' => 'courses\s*(?:&|and)\s*certifications|certifications?|certificates?|professional certificates?|professional certifications?|courses|training|achievements?|awards(?: and recognition)?|projects|personal details|communication\s*(?:&|and)\s*personal details|personal information|personal profile details|passport details|languages?(?: known| knowledge)?|other interests?|hobbies(?:\s*(?:&|and)\s*interests)?|interests|strengths|contact(?: me at| address| details| information)?|address|declaration|avowal|references|value proposition\s*(?:&|and)\s*declaration',
        ];
        foreach ($groups as $kind => $pattern) {
            if (preg_match('~^(?:' . $pattern . ')$~iu', $line)) return $kind;
        }
        if (preg_match('~^(?:KEY|CORE|TECHNICAL|PROFESSIONAL|FUNCTIONAL) [A-Z &/,-]{2,55} SKILLS$~u', $line)) return 'skills';
        return null;
    }

    private function extractSkills(string $text, array $employmentHistory = []): array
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
            'Training and Development' => ['Training and Development', 'Training & Development', 'Learning and Development'],
            'MS Office' => ['MS Office', 'MS-Office', 'Microsoft Office'],
            'Excel' => ['Excel', 'Microsoft Excel', 'MS-Excel'],
            'Communication' => ['Communication Skills', 'Good Communication skills', 'client communication'],
            'Relationship Management' => ['Relationship Management'],
            'Retail Banking' => ['Retail Banking'],
            'Branch Banking' => ['Branch Banking'],
            'Customer Acquisition' => ['Customer Acquisition'],
            'Portfolio Management' => ['Portfolio Management'],
            'Credit Analysis' => ['Credit Analysis', 'Credit Assessments', 'Credit Assessment'],
            'Loan Processing' => ['Loan Processing', 'Loan process'],
            'Loan Scrutiny' => ['Loan scrutiny'],
            'NPA Management' => ['NPA management'],
            'Loan Recovery' => ['Loan recovery'],
            'TDS' => ['TDS'],
            'Tally' => ['Tally ERP', 'TallyPrime', 'Tally with VAT', 'Tally software'],
            'PowerPoint' => ['PowerPoint', 'Power Point', 'MS PowerPoint'],
            'System Administration' => ['System Administration'],
            'Risk Assessment' => ['Risk assessment', 'degree of risk involved'],
            'Cash Handling' => ['Cash Handling'],
            'Account Maintenance' => ['Account Maintenance'],
            'Negotiation' => ['Negotiation', 'negotiate deals'],
            'Time Management' => ['Time Management'],
            'Digital Transformation' => ['Digital transformation'],
            'Capital Allocation' => ['Capital allocation'],
            'Strategic Decision Making' => ['Strategic decision making'],
            'Decision Making' => ['make effective decisions', 'decision making'],
            'KYC' => ['KYC'],
            'AML' => ['AML'],
            'CASA' => ['CASA'],
            'Cross Selling' => ['Cross Selling', 'Cross-selling', 'Xselling', 'Xsell', 'cross sale', 'Cross-selling Financial Products'],
            'Sales' => ['Sales'],
            'EWS' => ['EWS'],
            'Colors' => ['Colors'],
            'Audit Compliance' => ['Audit Compliance'],
            'Hardware Knowledge' => ['Hardware Knowledge'],
            'Software Knowledge' => ['Software Knowledge'],
            'Multitasking' => ['Multitasking', 'multitask'],
            'Insurance' => ['Insurance'],
            'Loan Legal Checking' => ['Loan legal checking'],
            'Safety Deposit Lockers' => ['Safety Deposit Lockers'],
            'Teamwork' => ['Team work', 'Teamwork'],
            'Application Portfolio Rationalization' => ['Application portfolio rationalization'],
            'Mortgages and Loans' => ['Mortgages and loans'],
            'Excellent Communicator' => ['Excellent Communicator'],
            'Risk Management' => ['Risk Management'],

            'Credit Appraisal' => ['credit appraisal', 'credit appraisals', 'appraisal of the proposals'],
            'Creditworthiness Assessment' => ['credit worthiness', 'creditworthiness'],
            'Financial Statement Analysis' => ['analysis of financial statements', 'financial statement analysis', 'assess the company’s financials'],
            'Cash Flow Analysis' => ['cash flow analysis', 'analysis of cash flows'],
            'Working Capital Finance' => ['working capital finance', 'working capital loans', 'working capital', 'working capital lending'],
            'Term Loans' => ['term loan', 'term loans'],
            'Portfolio Monitoring' => ['portfolio monitoring'],
            'Teller Operations' => ['teller operations'],
            'ATM Replenishment' => ['ATM replenishment'],
            'Vault Management' => ['vault key', 'vault management'],
            'RTGS/NEFT' => ['RTGS/NEFT'],
            'Account Opening' => ['account opening'],
            'Cheque Clearing' => ['cheque clearing', 'cheques presented in clearing'],
            'Receivables and Payables Management' => ['management of receivables and payables'],
            'Nostro Reconciliation' => ['reconciliation of nostro accounts', 'nostro reconciliation'],
            'Suspense Account Management' => ['monitor all suspense accounts', 'suspense account management'],
            'MIS Reporting' => ['MIS reporting', 'reporting of suspense entries and MIS', 'MIS reports'],
            'Problem Solving' => ['problem solving', 'problem-solving', 'complex problems'],
            'Documentation Verification' => ['documentation verification', 'verifying applications and other documents'],
            'Audit Verification' => ['audit related verification'],
            'Regulatory Compliance' => ['regulatory compliance', 'lending procedures comply with regulations'],
            'Team Management' => ['handling a team', 'team management'],
            'Cash Management' => ['cash management', 'remittance of surplus cash'],
            'Wealth Management' => ['Wealth Management'],
            'Financial Products Distribution' => ['Financial Products Distribution'],
            'Mutual Funds' => ['Mutual Funds', 'Mutual Fund'],
            'Fixed Income' => ['Fixed Income', 'Fixed-income'],
            'P2P Investment Products' => ['P2P investment products'],
            'Capital Market Products' => ['Capital market products'],
            'Partner Acquisition' => ['Partner acquisition'],
            'AUM Growth' => ['AUM growth'],
            'Client Onboarding' => ['Client Onboarding', 'Customer Onboarding', 'onboarding New to Bank', 'customer onboarding', 'onboarding customers', 'onboarding clients'],
            'Finacle' => ['Finacle'],
            'Outlook' => ['Microsoft Outlook', 'MS Outlook'],
            'CRM' => ['CRM'],
            'Microsoft 365' => ['Microsoft 365'],
            'Retail Banking Compliance' => ['Retail Banking Compliance'],
            'Customer Service' => ['Customer Service', 'Client Service', 'Client Serviceability'],
            'Balancing Ledgers' => ['Balancing Ledgers'],
            'EDD' => ['EDD', 'Enhanced Due Diligence'],
            'CDD' => ['CDD', 'Customer Due Diligence'],
            'C++' => ['C++'],
            'C#' => ['C#'],
            '.NET' => ['.NET'],
            'Power BI' => ['Power BI', 'PowerBI'],
            'SQL' => ['SQL'],
            'MS Word' => ['MS Word', 'Microsoft Word'],
            'Financial Analysis' => ['Financial Analysis', 'Financial Analyses'],
            'Financial Ratio Analysis' => ['Financial Ratio Analysis', 'Financial Ratios'],
            'Business Development' => ['Business Development'],
            'Business Process Optimization' => ['Business Process Optimization'],
            'Product Development' => ['Product Development'],
            'Client Relationship Management' => ['Client Relationship Management', 'Customer Relationship Management'],
            'Dealer Relationship Management' => ['Dealer Relationship Management', 'Relationship building with all dealer principals', 'Dealership Management'],
            'Channel Management' => ['Channel Management', 'Alternate Channel Management'],
            'Asset Finance' => ['Asset Finance', 'Asset Financing', 'Asset Funding', 'Asset Fundings'],
            'Commercial Vehicle Finance' => ['Commercial Vehicle Finance', 'Commercial Vehicle Financing', 'Commercial Vehicle Lending', 'Commercial Vehicle Loan', 'Commercial Vehicle Loans'],
            'Loan Disbursement' => ['Loan Disbursement', 'Disbursement Process', 'Disbursement', 'Disbursements'],
            'Credit Documentation' => ['Credit Documentation', 'Legal Documentation'],
            'Credit Appraisal Memo' => ['Credit Appraisal Memo', 'CAM Generation', 'CAM Finalisation', 'CAM Finalization'],
            'Client Acquisition' => ['Client Acquisition'],
            'Client Retention' => ['Client Retention'],
            'Lead Generation' => ['Lead Generation', 'Lead-Generation'],
            'Lead Conversion' => ['Lead Conversion'],
            'Open Market Sourcing' => ['Open Market Sourcing', 'Open-Market Sourcing'],
            'Home Loans' => ['Home Loans', 'Home Loan'],
            'Loan Against Property' => ['Loan Against Property'],
            'Balance Transfers' => ['Balance Transfers'],
            'Direct Sales Team (DST)' => ['Direct Sales Team', 'Direct Sales Teams'],
            'Alternate Channels' => ['Alternate Channels', 'Alternate Channel'],
            'Referral Networks' => ['Referral Networks'],
            'Team Mentoring' => ['Team Mentoring'],
            'Pipeline Management' => ['Pipeline Management'],
            'Target Forecasting' => ['Target Forecasting'],
            'Financial Accounting' => ['Financial Accounting'],
            'Credit Documentation Coordination' => ['Credit Documentation Coordination'],
            'Online Reputation Management' => ['Online Reputation Management'],
            'Social Media Management' => ['Social Media Management'],
            'Crisis Management' => ['Crisis Management'],
            'Analytics & Reporting' => ['Analytics & Reporting', 'Analytics and Reporting'],
            'Team Coordination' => ['Team Coordination'],
            'Investment Research' => ['Investment Research'],
            'Portfolio Analysis' => ['Portfolio Analysis'],
            'Asset Allocation' => ['Asset Allocation'],
            'Performance Analysis' => ['Performance Analysis'],
            'Risk Analysis' => ['Risk Analysis'],
            'Investment Reporting' => ['Investment Reporting'],
            'Investment Advisory' => ['Investment Advisory'],
            'Financial Advisory' => ['Financial Advisory', 'Financial Consultation', 'Investment Consultation'],
            'PMS' => ['PMS'],
            'AIF' => ['AIF', 'AIFs'],
            'NPS' => ['NPS'],
            'Fixed Deposits' => ['Fixed Deposits'],
            'Retirement Planning' => ['Retirement Planning'],
            'Demat Operations' => ['Demat Operations', 'Demat & Trading Operations'],
            'Trading Operations' => ['Trading Operations'],
            'Kubernetes' => ['Kubernetes', 'K8s'],
            'Linux' => ['Linux'],
            'Selenium' => ['Selenium'],
            'Figma' => ['Figma'],
            'Tableau' => ['Tableau', 'Tableu'],
            'Jira' => ['Jira'],
            'SAP' => ['SAP'],
            'AutoCAD' => ['AutoCAD'],
            'Visual Basic' => ['Visual Basic'],
            'SQL Server' => ['SQL Server', 'Microsoft SQL Server'],
            'Dashboarding' => ['Dashboarding'],
            'Data Visualization' => ['Data Visualization', 'Data Visualisation'],
            'Kotlin' => ['Kotlin'],
            'Swift' => ['Swift'],
            'Rust' => ['Rust'],
            'MATLAB' => ['MATLAB'],
            'Ansible' => ['Ansible'],
            'Terraform' => ['Terraform'],
            'Jenkins' => ['Jenkins'],
            'Salesforce' => ['Salesforce'],
            'Oracle' => ['Oracle'],
            'Workday' => ['Workday'],
            'Target Achievement' => ['Target Achievement'],
            'Typing' => ['Typing Skills', 'Typing'],
            'Marketing' => ['Marketing'],
            'Django' => ['Django'],
            'Flask' => ['Flask'],
            'Spring Boot' => ['Spring Boot'],
            'Azure' => ['Microsoft Azure', 'Azure'],
            'Google Cloud' => ['Google Cloud', 'GCP'],
            'Machine Learning' => ['Machine Learning'],
            'Data Analysis' => ['Data Analysis'],
            'Data Engineering' => ['Data Engineering'],
            'Project Management' => ['Project Management'],
            'Stakeholder Management' => ['Stakeholder Management', 'managing stakeholders', 'stakeholder coordination'],
            'Process Improvement' => ['Process Improvement'],
            'Automation' => ['Automation'],
            'Underwriting' => ['Underwriting'],
            'Due Diligence' => ['Due Diligence'],
            'Sanctions Screening' => ['Sanctions Screening'],
            'PEP' => ['PEP'],
            'Sanctions' => ['Sanctions'],
            'PEP Screening' => ['PEP Screening'],
            'DSA Management' => ['DSA Management', 'DSA Network Management'],
            'Repossession' => ['Repossession'],
            'Credit Risk Management' => ['Credit Risk Management'],
            'Business Banking' => ['Business Banking'],
            'Mortgage Banking' => ['Mortgage Banking'],
            'Housing Finance' => ['Housing Finance'],
            'Corporate Banking' => ['Corporate Banking', 'Corp. Banking', 'Corporate Banking Operations'],
            'Corporate Finance' => ['Corporate Finance', 'Corporate Financing'],
            'Supply Chain Finance' => ['Supply Chain Finance', 'Supply Chain Funding', 'Supply Chain Financing'],
            'Inventory Funding' => ['Inventory Funding', 'Inventory Financing', 'Dealer Inventory Funding'],
            'Collateral Management' => ['Collateral Management', 'Collateral Verification'],
            'Stock Audit' => ['Stock Audit', 'Stock Audits', 'Stock Audit Execution'],
            'Balance Sheet Analysis' => ['Balance Sheet Analysis', 'analysis of balance sheets', 'analysis of balance sheet', 'Financial Analysis including Balance Sheet'],
            'Financial Reporting' => ['Financial Reporting', 'Financial Reports'],
            'Working Capital Gap Analysis' => ['Working Capital Gap Analysis', 'analyzing Working Capital Gap', 'analyze the working capital gaps'],
            'Secured Lending' => ['Secured Lending', 'Secured Loans'],
            'Unsecured Lending' => ['Unsecured Lending', 'Unsecured Loans'],
            'Business Lending' => ['Business Lending', 'Business Loans'],
            'Credit Compliance' => ['Credit Compliance', 'Credit Policy Compliance', 'Bank Compliances'],
            'RBI Regulatory Compliance' => ['RBI Compliance', 'RBI Norms', 'RBI Circulars', 'RBI Regulatory Compliance'],
            'Branch Compliance' => ['Branch Compliance', 'Statutory Branch Banking Norms'],
            'HNI Portfolio Management' => ['HNI Portfolio Management', 'HNI Client Portfolio', 'HNI Client Portfolios'],
            'HNI Client Management' => ['HNI Client Management', 'HNI Client Servicing', 'HNI Client Relationships'],
            'Wealth Client Management' => ['Wealth Client Management'],
            'Customer Complaint Resolution' => ['Customer Complaint Resolution', 'Customer Complaint Handling', 'Customer Complain handling', 'Handling all type of customer complaints'],
            'Forex Operations' => ['Forex Operations', 'Forex Transactions', 'Outward Remittances'],
            'Fraud Risk Management' => ['Fraud Risk Management', 'Fraud Risk Mitigation'],
            'Fraud Detection and Prevention' => ['Fraud Detection and Prevention', 'Fraud Detection & Prevention'],
            'High-Value Transaction Compliance' => ['High-Value Transaction Monitoring', 'High-Value Transaction Compliance', 'monitor high-value transactions', 'compliance with high-value transactions', 'HVT (High Value Transactions)'],
            'Trade Finance' => ['Trade Finance', 'Trade Financing', 'Trade Products'],
            'Bills Discounting' => ['Bills Discounting', 'Bill Discounting'],
            'Project Finance' => ['Project Finance', 'Project Funding', 'Project Financing'],
            'Construction Equipment Finance' => ['Construction Equipment Finance', 'Construction Equipment Lending', 'Construction Equipment Loans'],
            'Cash Credit' => ['Cash Credit', 'Cash Credit Facilities'],
            'Overdraft' => ['Overdraft', 'Overdraft Facilities'],
            'Bank Guarantee' => ['Bank Guarantee', 'Bank Guarantees'],
            'Letter of Credit' => ['Letter of Credit', 'Letters of Credit'],
            'Asset and Liability Management' => ['Asset and Liability Management', 'Asset & Liability Management'],
            'Credit Renewal' => ['Credit Renewal', 'renewal of credit limits', 'Annual Renewals'],
            'Co-Lending' => ['Co-Lending', 'Co Lending'],
            'Digital Lending' => ['Digital Lending', 'Digital Lending Platform'],
            'Fintech Partnerships' => ['Fintech Partnerships', 'Fintech Partnership'],
            'Data Analytics' => ['Data Analytics', 'Data Analytics Tool'],
            'Business Analysis' => ['Business Analysis'],
            'Budget Analysis' => ['Budget Analysis'],
            'Debt Settlement' => ['Debt Settlement', 'Debt Settlements'],
            'Collections Management' => ['Collections Management', 'Collection Management', 'Sales & Collection', 'delinquency control'],
            'Brand Management' => ['Brand Management'],
            'Business Strategy' => ['Business Strategy', 'Business Strategies'],
            'Strategic Development' => ['Strategic Development', 'Strategy Development', 'Strategy Formulation'],
            'Credit Approval' => ['Credit Approval', 'Credit Approvals'],
            'Financial Assessment' => ['Financial Assessment', 'Financial Assessments'],
        ];

        // Skill extraction must never treat a whole employment/education section
        // as an open-ended list. Gather evidence by section before normalizing.
        $metadata = [];
        foreach ($employmentHistory as $row) {
            foreach (['company_name', 'job_title', 'location'] as $field) {
                if (!empty($row[$field]) && is_string($row[$field])) {
                    $metadata[$this->skillKey($row[$field])] = true;
                }
            }
        }
        $section = null;
        $explicit = [];
        $professional = [];
        $roleEvidence = [];
        $summaryEvidence = [];
        $productEvidence = [];
        $inProductOverview = false;
        $achievementEvidence = [];
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), 'strlen'));
        foreach ($lines as $index => $raw) {
            $line = $this->cleanParsedFragment($raw);
            if ($line === '') continue;

            $kind = $this->skillSectionKind($line);
            if ($kind !== null) {
                $section = $kind;
                $inProductOverview = false;
                continue;
            }
            // Inline headings and list categories, e.g. "Key Skills: Excel, SQL".
            if (preg_match('~^([^:]{2,65}):\s*(.+)$~u', $line, $label)) {
                $kind = $this->skillSectionKind($label[1]);
                if ($kind !== null) {
                    $section = $kind;
                    $inProductOverview = false;
                    $line = trim($label[2]);
                    if (!in_array($section, ['skills', 'work', 'summary', 'achievements'], true)) continue;
                }
            }
            $dateHeader = $this->parseEmploymentDateRangeLine($line)
                || preg_match('~^(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\s+(?:19|20)\d{2}\s*[-–—]\s*$~iu', $line)
                || (preg_match('~\(([^()]*)\)\s*$~u', $line, $range)
                    && $this->parseEmploymentDateRangeLine($range[1]))
                || (preg_match('~(?:\||[–—])\s*([^|]+)$~u', $line, $range)
                    && $this->parseEmploymentDateRangeLine(trim($range[1])));
            $jobLabel = preg_match('~^(?:designation|job\s+title|position|employer|company\s+name|job\s+location)\s*:~iu', $line);
            $roleOrEmployer = isset($metadata[$this->skillKey($line)])
                || $this->isSkillRoleOrEmployer($line);
            // A job/date header ends a skill list even when headings are missing.
            if ($dateHeader || $jobLabel || $roleOrEmployer) {
                $inProductOverview = false;
                if ($section === 'skills' || ($section === null && ($jobLabel || $roleOrEmployer))) {
                    $section = 'work';
                }
                // Keep only an identifiable designation as possible evidence of
                // a specialized domain, not a company/location or a whole title.
                if ($section === 'work' && preg_match('~^(?:(?:sr\.?|jr\.?|senior|junior|assistant|deputy|chief|regional|branch|location|relationship|sales|credit|operations|product|business)\s+)?(?:manager|officer|analyst|executive|director|consultant|engineer|developer|specialist|lead|trainee)\b~iu', $line)) {
                    $roleEvidence[] = $line;
                }
                continue;
            }
            // Separate a list of products handled from actual professional
            // work. It can establish the broad practice area, but is not an
            // invitation to turn every product or acronym into a skill tag.
            if ($section === 'work' && preg_match('~^(?:product\s+(?:variance|range|ranges|portfolio|offerings|knowledge|exposure|handled)|products\s+(?:handled|offered|covered))\s*(?::|$)~iu', $line)) {
                $inProductOverview = true;
                if (str_contains($line, ':')) $productEvidence[] = trim(explode(':', $line, 2)[1]);
                continue;
            }
            if ($section === 'work' && $inProductOverview) {
                // A heading, new role, or clear action statement closes the
                // product list, including CVs without a Responsibilities heading.
                if (preg_match('~^(?:managed|managing|handled|handling|led|leading|responsible|conducted|developed|performed|track|analy[sz]e|executed|maintained|maintaining|this role|working as)\b~iu', $line)) {
                    $inProductOverview = false;
                } else {
                    $productEvidence[] = $line;
                    continue;
                }
            }
            if ($section === 'achievements') {
                // An award name is not a skill. Only an explicitly described
                // professional reason is eligible for known, substantive terms.
                if (preg_match('~^(?:awarded|recognised|recognized|received|honou?red)\b.+?\bfor\s+(.+)$~iu', $line, $award)) {
                    $achievementEvidence[] = $award[1];
                }
                continue;
            }
            if ($this->isSkillContextMetadata($line, $metadata)) {
                // A genuine responsibility can contain dates, years or monetary
                // figures. In narrative sections only, keep such evidence when
                // a clear professional activity is present.
                if (in_array($section, ['work', 'summary'], true)
                    && !preg_match('~^(?:location|contact|email|mobile|phone|address|dob|date of birth|salary|ctc|nationality|marital status)\s*:~iu', $line)
                    && preg_match('~\b(?:experience|expertise|skilled|proficient|managing|managed|handling|handled|leading|led|developed|implemented|conducted|performing|performed|responsible|delivered|manage|analy[sz](?:e|ed|ing)|portfolio|financ(?:e|ing|ial)|lending|monitor(?:ed|ing)?|assess(?:ed|ment|ing)?|compliance|operating|operations|develop(?:ment|ing)?|maintain(?:ing|ed)?)\b~iu', $line)) {
                    $professional[] = $line;
                    if ($section === 'summary') $summaryEvidence[] = $line;
                }
                continue;
            }
            if ($section === 'skills') {
                // Keep category-labelled skill lists, but do not treat the
                // category itself as a competency. No arbitrary text from work.
                if (preg_match('~^[\p{L} &/()-]{2,48}:\s*(.+)$~u', $line, $group)) {
                    $line = trim($group[1]);
                }
                $explicit[] = $line;
            } elseif (in_array($section, ['work', 'summary'], true)) {
                $professional[] = $line;
                if ($section === 'summary') $summaryEvidence[] = $line;
            } elseif ($section === null && preg_match('~\b(?:professional experience|years? of experience|expertise|speciali[sz]ing|skilled at|proficient in|experience in|financial studies|strong problem solving)\b~iu', $line)) {
                // A small number of CVs have a profile paragraph without a heading.
                // Use known skills from explicit capability statements only.
                $professional[] = $line;
                $summaryEvidence[] = $line;
            }
        }
        // Parsed responsibility text is an additional, role-specific source.
        foreach ($employmentHistory as $row) {
            if (!empty($row['job_title']) && is_string($row['job_title'])) {
                $roleEvidence[] = $row['job_title'];
            }
            if (!empty($row['description']) && is_string($row['description'])) {
                $professional[] = $row['description'];
            }
        }

        $aliases = [];
        foreach ($skillsMap as $canonical => $variants) {
            foreach (array_merge([$canonical], $variants) as $variant) {
                $aliases[$this->skillKey($variant)] ??= $canonical;
            }
        }
        foreach ([
            'ms excel' => 'Excel', 'ms-excel' => 'Excel',
            'ms word' => 'MS Word', 'power point' => 'PowerPoint',
            'loan scrutiny work' => 'Loan Scrutiny',
            'communication skills' => 'Communication',
            'good communication skills' => 'Communication',
            'problem-solving' => 'Problem Solving',
            'team work' => 'Teamwork',
            'tally' => 'Tally',
            'corp. banking' => 'Corporate Banking',
            'credit appraisals' => 'Credit Appraisal',
            'loan against property (lap)' => 'Loan Against Property (LAP)',
            'open market sourcing' => 'Open Market Sourcing',
        ] as $alias => $canonical) {
            $aliases[$this->skillKey($alias)] = $canonical;
        }

        // First accept exact, compact skills explicitly stated by the candidate.
        // Do not accept arbitrary short text as a skill merely due to position.
        $skills = [];
        foreach ($explicit as $line) {
            $line = trim(preg_replace('~^[\s•●▪*–—➢►◆✓✔■-]+~u', '', $line) ?? $line);
            foreach (preg_split('~[,;•●|](?![^()]*\))~u', $line) ?: [] as $part) {
                $part = $this->cleanSkillLabel($part);
                if ($part === '' || $this->isSkillContextMetadata($part, $metadata)) continue;
                $key = $this->skillKey($part);
                if (isset($aliases[$key])) {
                    $this->addProfileSkill($skills, $aliases[$key], $metadata);
                } elseif ($this->isPlausibleSkill($part)) {
                    // Do not store an accidentally concatenated line containing
                    // multiple independent skills; the known terms below are
                    // recovered separately.
                    $embedded = [];
                    foreach ($skillsMap as $canonical => $variants) {
                        foreach ($variants as $variant) {
                            if ($this->containsExactTerm($part, $variant)) {
                                $embedded[$canonical] = true;
                                break;
                            }
                        }
                    }
                    if (count($embedded) < 2 || preg_match('~\b(?:research|analysis|management|planning|operations|reporting)\s*$~iu', $part)
                        && !preg_match('~\b(?:management|optimization|analysis|development)\s+(?:team|ms[- ]?office|financial|portfolio|business)\b~iu', $part)) {
                        $this->addProfileSkill($skills, $part, $metadata);
                    }
                }
            }
        }

        // Use only known competency terms from descriptive text. Exact phrase
        // matching can recover a real skill from a responsibility without
        // returning the sentence itself. Never scan the entire resume.
        $explicitEvidence = implode("\n", $explicit);
        $explicitEvidence = preg_replace('~\s+~u', ' ', $explicitEvidence) ?? $explicitEvidence;
        $professionalEvidence = implode("\n", $professional);
        $professionalEvidence = preg_replace('~\s+~u', ' ', $professionalEvidence) ?? $professionalEvidence;
        $weakInNarrative = ['Sales', 'Insurance', 'Recruitment', 'Payroll', 'Colors',
            'EWS', 'Swift', 'Rust', 'Oracle', 'Workday', 'Marketing', 'PEP', 'Sanctions', 'Java', 'Python', 'Git', 'HTML', 'CSS', 'SQL', 'SAP', 'PMS', 'AIF', 'NPS'];
        // Opt out of narrative matching for single ambiguous words unless the
        // actual summary/description explicitly lists or uses them as skills.
        foreach ($skillsMap as $canonical => $variants) {
            foreach ($variants as $variant) {
                if ($this->containsExactTerm($explicitEvidence, $variant)) {
                    if (in_array($canonical, $weakInNarrative, true)
                        && !isset($skills[$this->skillKey($canonical)])
                        && !$this->hasProfessionalSkillContext($explicitEvidence, $variant)
                        && !preg_match('~(?:^|[,;|\n])\s*' . preg_quote($variant, '~') . '\s*(?:[,;|\n]|$)~imu', implode("\n", $explicit))) continue;
                    $this->addProfileSkill($skills, $canonical, $metadata);
                    break;
                }
            }
        }
        $explicitSkillKeys = array_fill_keys(array_keys($skills), true);
        $summaryText = implode("\n", $summaryEvidence);
        $productText = implode("\n", $productEvidence);
        $protected = $explicitSkillKeys;
        $supporting = [
            'Communication', 'Teamwork', 'Time Management', 'Negotiation',
            'Decision Making', 'Problem Solving', 'Excellent Communicator',
            'Business Strategy', 'Strategic Development', 'Brand Management',
            'Marketing', 'Training and Development', 'Target Achievement',
            'Budget Analysis', 'Team Coordination',
        ];
        // Every CV profile is considered even when an explicit skills list
        // already contains many entries. Only canonical, directly evidenced
        // competencies may come from summary / role responsibilities.
        // Product names, personal data and entire responsibility sentences are
        // never added. Do not stop early at a fixed number of skills.
        $domainRoleSkills = [
            'Corporate Banking', 'Corporate Finance', 'Supply Chain Finance',
            'Working Capital Finance', 'Asset Finance', 'Wealth Management',
            'Business Banking', 'Retail Banking', 'Branch Banking',
            'Mortgage Banking', 'Housing Finance', 'Trade Finance', 'Commercial Vehicle Finance',
            'Construction Equipment Finance', 'Home Loans',
            'Investment Research', 'Investment Advisory', 'HR Operations',
            'Talent Acquisition', 'Software Testing', 'Data Engineering',
        ];
        $roleText = implode("\n", $roleEvidence);
        $awardText = implode("\n", $achievementEvidence);
        foreach ($skillsMap as $canonical => $variants) {
            if (isset($skills[$this->skillKey($canonical)])) continue;
            foreach ($variants as $variant) {
                $match = $this->containsExactTerm($professionalEvidence, $variant);
                if ($match && in_array($canonical, $weakInNarrative, true)) {
                    $match = $this->hasProfessionalSkillContext($professionalEvidence, $variant);
                    // Explicitly enumerated banking products in work experience
                    // may support specialized, unambiguous product acronyms.
                    if (!$match && in_array($canonical, ['PMS', 'AIF', 'NPS', 'PEP', 'Sanctions'], true)) {
                        foreach ($professional as $statement) {
                            if ($this->containsExactTerm($statement, $variant)
                                && preg_match('~\b(?:wealth management|investment|equity|mutual funds?|compliance|KYC|AML|EDD|CDD|financial products)\b~iu', $statement)) {
                                $match = true;
                                break;
                            }
                        }
                    }
                }
                if (!$match && in_array($canonical, $domainRoleSkills, true)) {
                    $match = $this->containsExactTerm($roleText, $variant)
                        || $this->containsExactTerm($productText, $variant);
                }
                if (!$match && $canonical === 'Fraud Detection and Prevention') {
                    $match = $this->containsExactTerm($awardText, $variant);
                }
                if ($match) {
                    $summaryMatch = $this->containsExactTerm($summaryText, $variant);
                    if ($summaryMatch) $protected[$this->skillKey($canonical)] = true;
                    if (!$summaryMatch && in_array($canonical, $supporting, true)) {
                        $mentions = 0;
                        foreach ($professional as $statement) {
                            if ($this->containsExactTerm($statement, $variant)) $mentions++;
                            if ($mentions >= 2) break;
                        }
                        if ($mentions < 2) continue;
                    }
                    // An ambiguous CRM acronym in a loan/portfolio amount is
                    // not sufficient proof of customer-relationship software.
                    if ($canonical === 'CRM' && !preg_match('~\b(?:CRM\s+(?:software|system|tool|platform)|(?:using|used|proficient in|knowledge of)\s+(?:a\s+)?CRM|customer relationship management (?:software|system|tool|platform))\b~iu', $professionalEvidence)) {
                        $toolContext = false;
                        foreach ($professional as $statement) {
                            if ($this->containsExactTerm($statement, 'CRM')
                                && preg_match('~\b(?:tools?|systems?|software|platforms?|proficient|Finacle|Salesforce|Microsoft 365|Outlook)\b~iu', $statement)) {
                                $toolContext = true;
                                break;
                            }
                        }
                        if (!$toolContext) continue;
                    }
                    // Individual financial products mentioned in a catalogue
                    // are not separate inferred skills unless applied in work.
                    if (!$summaryMatch && in_array($canonical, ['Bank Guarantee', 'Letter of Credit', 'Cash Credit', 'Overdraft'], true)) {
                        $applied = false;
                        foreach ($professional as $statement) {
                            if ($this->containsExactTerm($statement, $variant)
                                && preg_match('~\b(?:issu(?:ed|ing|ance)|process(?:ed|ing)|manag(?:ed|ing)|handl(?:ed|ing)|approv(?:ed|ing)|underwrit(?:ing|ten)|disburs(?:ed|ing)|structur(?:ed|ing))\b~iu', $statement)) {
                                $applied = true;
                                break;
                            }
                        }
                        if (!$applied) continue;
                    }
                    $this->addProfileSkill($skills, $canonical, $metadata);
                    break;
                }
            }
        }

        // Remove broad duplicates only when a more specific equivalent exists.
        foreach ([
            'Decision Making' => 'Strategic Decision Making',
            'Onboarding' => 'Client Onboarding',
            'Relationship Management' => 'Client Relationship Management',
            'Credit Documentation' => 'Credit Documentation Coordination',
            'Risk Management' => 'Credit Risk Management',
            'PEP' => 'PEP Screening',
            'Sanctions' => 'Sanctions Screening',
            'Customer Onboarding' => 'Client Onboarding',
            'HNI Client Management' => 'HNI Portfolio Management',
            'Data Analysis' => 'Data Analytics',
            'SQL' => 'SQL Server',
            'Typing' => 'Typing Skills (Good Speed & Accuracy)',
            'Loan Against Property' => 'Loan Against Property (LAP)',
        ] as $generic => $specific) {
            if (isset($skills[$this->skillKey($specific)])) unset($skills[$this->skillKey($generic)]);
        }
        if (isset($skills[$this->skillKey('AML')], $skills[$this->skillKey('KYC')])) {
            unset($skills[$this->skillKey('AML/KYC')]);
        }
        $relatedGroups = [
            'Working Capital Finance' => ['Cash Credit', 'Overdraft', 'Credit Renewal'],
            'Trade Finance' => ['Bank Guarantee', 'Letter of Credit'],
            'Wealth Management' => ['PMS', 'AIF', 'NPS'],
            'Credit Appraisal' => ['Credit Analysis', 'Credit Approval', 'Credit Appraisal Memo'],
            'Risk Management' => ['Risk Analysis'],
            'Credit Risk Management' => ['Risk Analysis'],
            'Financial Analysis' => ['Financial Assessment', 'Business Analysis'],
            'Collections Management' => ['Debt Settlement', 'Repossession'],
            'HNI Portfolio Management' => ['HNI Client Management'],
            'Retail Banking Compliance' => ['Branch Compliance'],
        ];
        foreach ($relatedGroups as $broader => $members) {
            if (!isset($skills[$this->skillKey($broader)])) continue;
            foreach ($members as $member) {
                $key = $this->skillKey($member);
                // CAM, PMS, AIF, etc. remain if the candidate specifically
                // presents them as skills or summary expertise.
                if (!isset($protected[$key])) unset($skills[$key]);
            }
        }
        return $this->selectTopProfileSkills(
            $skills, $skillsMap, $employmentHistory, $roleText, $summaryText,
            $explicitEvidence, $professionalEvidence, $explicitSkillKeys
        );
    }


    /**
     * Rank only already validated, resume-evidenced skills. Prefer the most
     * recent role and its actual responsibilities to older roles and tool lists.
     * Never pad the list with invented skills; the maximum is ten.
     */
    private function selectTopProfileSkills(
        array $skills, array $skillsMap, array $employmentHistory,
        string $roleText, string $summaryText, string $explicitEvidence,
        string $professionalEvidence, array $explicitSkillKeys
    ): array {
        $primary = $this->getCurrentEmployment($employmentHistory);
        if ($primary === null) {
            $latest = null;
            foreach ($employmentHistory as $job) {
                if (!empty($job['_invalid_dates'])) continue;
                $date = $this->parseResumeDate($job['end_date'] ?? $job['start_date'] ?? null, true);
                if ($date && ($latest === null || $date > $latest)) {
                    $latest = $date;
                    $primary = $job;
                }
            }
        }
        $title = (string) ($primary['job_title'] ?? '');
        $responsibilities = (string) ($primary['description'] ?? '');
        // Use title evidence even for CV layouts that could not yield a row.
        if ($title === '' && $roleText !== '') $title = trim(explode("\n", $roleText)[0]);
        $responsibilities = preg_replace('~\s+~u', ' ', $responsibilities) ?? $responsibilities;
        $summaryText = preg_replace('~\s+~u', ' ', $summaryText) ?? $summaryText;
        $recentRoles = $this->rankPreviousRoleEvidence($employmentHistory, $primary);
        // A role with actual responsibilities should dominate history. When
        // its description is missing, use summary and most recent verified
        // previous jobs instead of frequency across a long, older career.
        $hasCurrentResponsibilities = trim($responsibilities) !== '';
        $generic = array_fill_keys([
            'Communication', 'Excellent Communicator', 'Teamwork', 'Time Management',
            'Negotiation', 'Decision Making', 'Problem Solving', 'Strategic Development',
            'Customer Service', 'MS Office', 'MS Word', 'PowerPoint', 'Excel',
        ], true);
        $ranked = [];
        foreach ($skills as $key => $skill) {
            $variants = array_unique(array_merge([$skill], $skillsMap[$skill] ?? []));
            $titleHit = $this->profileSkillMentions($title, $variants) > 0;
            // A shortened domain phrase in a designation can identify the
            // specialty, but only for a skill that was already evidenced.
            if (!$titleHit) {
                $shortDomain = preg_replace('~\s+(?:Finance|Financing|Management|Operations|Banking)$~iu', '', $skill) ?? $skill;
                if ($shortDomain !== $skill && str_word_count($shortDomain) >= 2) {
                    $titleHit = $this->containsExactTerm($title, $shortDomain);
                }
            }
            $currentHits = $this->profileSkillMentions($responsibilities, $variants);
            $summaryHits = $this->profileSkillMentions($summaryText, $variants);
            $workHits = $this->profileSkillMentions($professionalEvidence, $variants);
            $otherRoleHits = $this->profileSkillMentions($roleText, $variants);
            $explicit = isset($explicitSkillKeys[$key]) || $this->profileSkillMentions($explicitEvidence, $variants) > 0;
            $recentScore = 0;
            foreach ($recentRoles as $index => $role) {
                $hits = $this->profileSkillMentions($role['evidence'], $variants);
                if (!$hits) continue;
                $weights = $hasCurrentResponsibilities ? [24, 14, 7, 3] : [72, 50, 14, 5];
                $weight = $weights[min($index, 3)];
                // Old repeated responsibilities must not multiply relevance.
                $recentScore = max($recentScore, $weight + min(3, $hits) * 3);
            }
            $score = ($titleHit ? 160 : 0)
                + ($currentHits ? 105 + 8 * min(4, $currentHits) : 0)
                + ($summaryHits ? ($hasCurrentResponsibilities ? 43 : 70) + 4 * min(3, $summaryHits) : 0)
                + $recentScore
                + ($otherRoleHits ? ($primary !== null ? 5 : 18) : 0)
                + ($workHits ? 8 + 2 * min(3, $workHits) : 0)
                + ($explicit ? 14 : 0);
            // Generic office/soft skills should not crowd out core specialist
            // competencies. If actually used in the role, retain their evidence.
            if (isset($generic[$skill]) && !$titleHit) $score -= 16;
            // A tool listed only under technical proficiency is lower priority
            // than directly applied competencies in a known professional role.
            if ($title !== '' && !$titleHit && !$currentHits && !$summaryHits && !$workHits && !$otherRoleHits) $score -= 12;
            $ranked[] = ['skill'=>$skill, 'score'=>$score, 'order'=>count($ranked)];
        }
        usort($ranked, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['order'] <=> $b['order']));
        return array_column(array_slice($ranked, 0, 10), 'skill');
    }

    private function rankPreviousRoleEvidence(array $employmentHistory, ?array $primary): array
    {
        $roles = [];
        foreach ($employmentHistory as $index => $job) {
            if (!empty($job['_invalid_dates'])) continue;
            if ($primary !== null
                && strcasecmp((string) ($job['company_name'] ?? ''), (string) ($primary['company_name'] ?? '')) === 0
                && strcasecmp((string) ($job['job_title'] ?? ''), (string) ($primary['job_title'] ?? '')) === 0
                && ($job['start_date'] ?? null) === ($primary['start_date'] ?? null)) continue;
            $end = $this->parseResumeDate($job['end_date'] ?? null, true);
            $start = $this->parseResumeDate($job['start_date'] ?? null, false);
            if (!$end || !$start || $end < $start) continue;
            $evidence = trim((string) ($job['job_title'] ?? '') . ' ' . (string) ($job['description'] ?? ''));
            if ($evidence === '') continue;
            $roles[] = ['evidence'=>$evidence, 'date'=>$end->getTimestamp(), 'order'=>$index];
        }
        usort($roles, static fn (array $a, array $b): int => ($b['date'] <=> $a['date']) ?: ($a['order'] <=> $b['order']));
        return $roles;
    }

    private function profileSkillMentions(string $text, array $variants): int
    {
        if ($text === '') return 0;
        // Take the maximum across aliases instead of double-counting the
        // same wording when canonical and alternate labels overlap.
        $best = 0;
        foreach ($variants as $variant) {
            if ($variant === '') continue;
            $count = preg_match_all('~(?<![\p{L}\p{N}])' . preg_quote($variant, '~') . '(?![\p{L}\p{N}])~iu', $text);
            if ($count !== false) $best = max($best, $count);
        }
        return $best;
    }

    private function skillSectionKind(string $line): ?string
    {
        $line = trim($line, " \t:");
        if (preg_match('~^(?:professional accomplishments|responsibilities|key responsibilities|roles? (?:&|and) responsibilities|employment details|professional experience details|career progression|career journey|career timeline|work profile|work experience details|career overview|experience summary|professional history|employment summary|job profile|work details|professional assignments|industry experience|industrial experience|industry exposure|industrial exposure|industrial (?:core )?(?:explorance|exploration|exposure)|industry overview|career experience|employment record|professional engagements|professional journey)$~iu', $line)) return 'work';
        if (preg_match('~^(?:professional profile|professional overview|career profile|profile overview)$~iu', $line)) return 'summary';
        if (preg_match('~^(?:skill levels?|proficiency levels?|languages? proficiency|personal particulars|academic records?|academic credentials|professional qualifications?|training (?:&|and) certifications?|hobbies (?:&|and) interests|career achievements|key achievements|affiliations?|research papers?|publications?|personal vitae|personal particulars|personal information|academic awards|professional memberships)$~iu', $line)) return 'other';
        if (preg_match('~^(?:technical purview|technical proficiency|technical proficiencies|technical knowledge|computer proficiency|computer proficiencies|computer literacy|it proficiency|tools(?: &| and) software|software tools|digital skills|technical capabilities|technology stack|tech stack)$~iu', $line)) return 'skills';
        if (preg_match('~^(?:achievements?|awards(?: & recognition| and recognition)?|honou?rs(?: & awards| and awards)?)$~iu', $line)) return 'achievements';
        $kind = $this->resumeSectionType($line);
        return $kind === 'skill_group' ? 'skills' : $kind;
    }

    private function skillKey(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        // Do not strip '+' or '#' (C++, C# must stay distinct from C).
        $value = preg_replace('~\s+~u', ' ', $value) ?? $value;
        $value = preg_replace('~\s*[-–—]\s*~u', '-', $value) ?? $value;
        return $value;
    }

    private function cleanSkillLabel(string $value): string
    {
        $value = rtrim(trim($value), '.');
        if (strcasecmp($value, 'Visual Basic') === 0) return 'Visual Basic';
        // A level can qualify a named skill, but is not a skill on its own.
        $value = preg_replace('~(?:\s+|\s*\(\s*|\s*[-–—:]\s*)(?:upper\s+intermediate|lower\s+intermediate|intermediate|advanced|beginner|basic|expert|proficient)(?:\s*\))?\s*$~iu', '', $value) ?? $value;
        return rtrim(trim($this->repairJoinedWords($value)), '.-');
    }

    private function addProfileSkill(array &$skills, string $skill, array $metadata): void
    {
        $skill = trim($skill);
        if ($skill === '' || mb_strlen($skill) > 72 || $this->isSkillContextMetadata($skill, $metadata)) return;
        $key = $this->skillKey($skill);
        $skills[$key] ??= $skill;
    }

    private function hasProfessionalSkillContext(string $text, string $term): bool
    {
        // Generic words should not be recovered from a mere job/department
        // reference. Require a clear competence/usage cue nearby.
        $term = preg_quote($term, '~');
        return preg_match('~(?:\b(?:expertise|experience|proficient|skilled|knowledge|speciali[sz]ing|worked|working|using|used|developed|handling|managed|managing|including|across|tools?|technologies|technical skills|technical purview|proficiency|platforms?)\b[^.!?]{0,65}(?<![\p{L}\p{N}])' . $term . '(?![\p{L}\p{N}])|(?<![\p{L}\p{N}])' . $term . '(?![\p{L}\p{N}])\s+(?:skills|management|operations|development|distribution|products|analysis|screening|reporting))~iu', $text) === 1;
    }

    private function isSkillRoleOrEmployer(string $value): bool
    {
        if (preg_match('~^(?:(?:sr\.?|jr\.?|senior|junior|assistant|deputy|chief|regional|branch|location|area|relationship|sales|credit|operations|product|business)\s+)?(?:manager|officer|analyst|executive|director|consultant|engineer|developer|specialist|lead|trainee)\s*:\s*\S~iu', $value)) return true;
        if (preg_match('~^[\p{L}\p{N}][\p{L}\p{N}.& -]{1,90}\b(?:ltd\.?|limited|llp|inc\.?|bank|securities|corporation|company)\s*[,|]\s*\p{L}~iu', $value)) return true;
        // Only unambiguous title/company patterns (not loose words such as
        // finance, sales, management, or development on their own).
        if (preg_match('~^(?:senior|junior|assistant|deputy|chief|regional|branch|location|area|relationship|sales|product|credit|operations|business|general|management)\s+(?:[\p{L}]+\s+){0,2}(?:manager|officer|analyst|executive|trainee|director|associate|developer|engineer|consultant|recruiter|clerk|supervisor)\b(?:\s*[-–—(/|].*)?$~iu', $value)) return true;
        if (preg_match('~^(?:vice president|assistant vice president|assistant manager|manager|director|officer|analyst|engineer|developer|consultant|management trainee)\s*[-–—(/|]\s*.+$~iu', $value)) return true;
        if (preg_match('~\b(?:ltd\.?|limited|pvt\.?|private limited|llp|inc\.?|corporation)\s*(?:\([^)]*\))?$~iu', $value)) return true;
        if (preg_match('~^[\p{Lu}\p{N}][\p{Lu}\p{N}&.-]{1,15}\s+[^\n]{0,45}\b(?:bank|securities|venture house|group|holdings|corporation)$~u', $value)) return true;
        if (preg_match('~^[\p{Lu}\p{N}][\p{Lu}\p{N}&.-]{1,15}\s+(?:Securities|Bank|Venture House)\b~u', $value)) return true;
        return false;
    }

    private function isSkillContextMetadata(string $value, array $metadata = []): bool
    {
        $value = trim($value, " \t.:");
        if ($value === '' || $this->skillSectionKind($value) !== null
            || isset($metadata[$this->skillKey($value)])
            || $this->isNonSkillMetadata($value)
            || $this->isSkillRoleOrEmployer($value)) return true;
        if (preg_match('~^(?:(?:upper|lower)\s+)?(?:advanced|intermediate|beginner|basic|expert|proficient|proficiency)(?:\s+(?:(?:upper|lower)\s+)?(?:advanced|intermediate|beginner|basic|expert|proficient|proficiency))*$~iu', $value)) return true;
        if (preg_match('~^(?:onwards?|present|current|ongoing|till date|from|ratio|rating|loss|management|analysis|development|operations|research|reporting|assessment|appraisal|planning|strategy|documentation|coordination|execution|closure|risk|making|hard[ -]?working|punctual|self[ -]?motivated|new to bank|existing to bank)$~iu', $value)) return true;
        if (preg_match('~\b(?:succession paths?|venture house|office address|financial year|proficiency level|certified by|certification examination)\b~iu', $value)) return true;
        $city = $this->extractKnownIndianCity($value);
        if ($city !== null && (preg_match('~^(?:[\p{L} .-]{2,35}\s*(?:\([^)]*\)|\s*(?:,|&|/|and)\s*[\p{L} .,&/-]+))$~iu', $value)
            || strcasecmp($city, $value) === 0)) return true;
        return false;
    }

    private function isNonSkillMetadata(string $value): bool
    {
        $value = trim($value, " \t.:");
        if ($this->resumeSectionType($value) !== null) return true;
        if (preg_match('~^(?:personal details|passport details|date of birth|dob|contact address|address|email(?: id)?|mobile|phone|nationality|marital status|gender|sex|father.s name|name|salary|current ctc|expected ctc|notice period|course|college(?:/institute)?|university|institution|year|percentage|marks|grade|location|designation|job title|company(?: name)?|employer)(?:\s*[:=]|$)~iu', $value)) return true;
        if (preg_match('~^(?:male|female|married|unmarried|single|indian|english|hindi|marathi|kannada|tamil|telugu|gujarati|bengali|punjabi|malayalam|urdu|reading|painting|cooking|gardening|photography|music|singing|cricket)(?:\s*\([^)]*\))?$~iu', $value)) return true;
        if (preg_match('~^(?:MBA|MCA|BCA|BBA|BBI|BMS|MMS|PGDBM|[BM]\.?\s*(?:Com|Tech|Sc|A|E)|H\.?S\.?C\.?|S\.?S\.?C\.?|PUC|12th|10th|Diploma|Bachelor|Master)\b~iu', $value)) return true;
        if (preg_match('~@|https?://|\b(?:19|20)\d{2}\b|\b\d{1,2}[-/.]\d{1,2}[-/.]\d{2,4}\b|\b\d{6,}\b|\b\d+\s*(?:cr|crores?|lpa|lakhs?|years?|months?)\b~iu', $value)) return true;
        if (preg_match('~\b(?:university|college|high school|institute|institution|flat\s*(?:no\.?|number|\d)|pin\s*code|road|street|nationality|passport)\b~iu', $value)) return true;
        if (!preg_match('~^(?:new|existing) to bank$~iu', $value) && preg_match('~\b(?:bank|ltd\.?|limited|pvt\.?|inc\.?|llp|corp\.?)\s*(?:\(|$)~iu', $value) && $this->looksLikeCompanyName($value)) return true;
        if (preg_match('~^(?:senior |junior |assistant |deputy |chief |regional |branch |relationship |sales |account |project |product |business |software |credit |operations |general )*(?:manager|officer|analyst|executive|trainee|director|associate|developer|engineer|consultant|recruiter|clerk|cashier|supervisor)(?:\s*\([^)]*\))?$~iu', $value)) return true;
        return false;
    }

    private function isPlausibleSkill(string $value): bool
    {
        if ($value === '' || mb_strlen($value) > 62 || !preg_match('~\p{L}~u', $value)) return false;
        if ($this->isSkillContextMetadata($value)) return false;
        if (substr_count($value, '(') !== substr_count($value, ')')) return false;
        if (preg_match('~[@:;]|^\d|\d+\s*%|\b(?:etc\.?|i\.e\.|e\.g\.|w\.r\.t\.?|including|as per|for the|of the|to the|with|across|through|from|within|among|along|towards|in organization|of branch|on time|as needed|to customer)\b~iu', $value)) return false;
        if (preg_match('~^(?:ability to|strong\b|proven\b|responsible\b|worked\b|working (?:at|with|in|on)\b|handling\b|handled\b|managing\b|managed\b|maintaining\b|maintained\b|verifying\b|verified\b|ensuring\b|ensured\b|conducting\b|conducted\b|developing\b|developed\b|performing\b|performed\b|monitoring of\b|monitored\b|providing\b|provided\b|building\b|sourcing the\b|increasing\b|adhered\b|successfully\b|input\b|raising\b|follow up of\b|i\b|we\b|and\b|or\b|of\b|to\b|for\b|with\b)~iu', $value)) return false;
        if (preg_match('~\b(?:skills?\s*levels?|management\s+cycle|team\s+management\s+team|progression tracking|industrial core|ops\. requirement|competency level)\b~iu', $value)) return false;
        // Unknown explicit items need positive competence evidence, not merely
        // a short length. Domain-independent noun phrases remain supported.
        if (str_word_count($value) > 7) return false;
        if (preg_match('~\b(?:and|or|of|the|to|for|with)$~iu', $value)) return false;
        $head = trim(preg_replace('~\s*\([^()]*\)\s*$~u', '', $value) ?? $value);
        return preg_match('~\b(?:management|analysis|analytics|assessment|appraisal|planning|strategy|forecasting|accounting|auditing|audit|reporting|research|reconciliation|compliance|documentation|coordination|operations|administration|engineering|programming|development|design|testing|debugging|optimization|optimisation|mentoring|training|coaching|communication|negotiation|sourcing|recruitment|acquisition|retention|onboarding|conversion|implementation|integration|processing|screening|verification|underwriting|budgeting|leadership|marketing|networking|security|automation|visualization|modelling|modeling|troubleshooting|support|advisory|financ(?:e|ing)|banking|loans?|investments?|funds?|insurance|transfers?|networks?|channels?|distribution|service|services|selling|sales|skill|skills|quality assurance|problem solving|decision making|risk mitigation|data entry|typing|achievement|coordination|forecasting)\s*$~iu', $head) === 1;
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

         $endHeadings = array_values(array_diff(array_unique(array_merge($endHeadings, ['KEY SKILLS','CORE SKILLS','TECHNICAL SKILLS','COURSES & CERTIFICATIONS','COURSES AND CERTIFICATIONS','LANGUAGES','HOBBIES & INTERESTS','HOBBIES','STRENGTHS','EDUCATION','CERTIFICATIONS','PROFESSIONAL EXPERIENCE','WORK EXPERIENCE','PROFESSIONAL SUMMARY','EDUCATIONAL QUALIFICATION','EDUCATIONAL QUALIFICATIONS','ACADEMIC QUALIFICATIONS','COMMUNICATION & PERSONAL DETAILS','COMMUNICATION AND PERSONAL DETAILS','PERSONAL DETAILS','LANGUAGES KNOWN','LANGUAGE KNOWLEDGE','CONTACT ADDRESS','NATIONALITY','MARITAL STATUS','PASSPORT DETAILS','VALUE PROPOSITION & DECLARATION'])), $startHeadings));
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